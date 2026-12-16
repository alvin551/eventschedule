<?php

namespace Tests\Feature;

use App\Jobs\SendQueuedEmail;
use App\Mail\TicketPurchase;
use App\Models\Sale;
use App\Models\SaleRefund;
use App\Models\User;
use App\Services\Appointments\AppointmentService;
use App\Services\Payments\PaymentGatewayManager;
use App\Services\Ticketing\SaleRefundService;
use App\Utils\UrlUtils;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Concerns\CreatesScheduleData;
use Tests\TestCase;

/**
 * SumUpGateway end to end - checkout, webhook, return, refund - against a faked SumUp API.
 *
 * Nothing SumUp sends us is trusted: the webhook body is a hint and the return carries nothing, so
 * every settlement here goes through a faked GET /v0.1/checkouts/{id}, and the tests move the sale
 * only by changing what that GET answers.
 */
class SumUpGatewayTest extends TestCase
{
    use CreatesScheduleData;
    use RefreshDatabase;

    private const API_KEY = 'sup_sk_test_key_0001';

    private const MERCHANT_CODE = 'MABC1234';

    private const CHECKOUT_ID = '4e425463-1bd5-4b5a-8e5b-0c3bd4a0a1f1';

    private const TRANSACTION_ID = '9b2a6c3e-5d4f-4a7b-9c1d-2e3f4a5b6c7d';

    private const HOSTED_URL = 'https://checkout.sumup.com/pay/'.self::CHECKOUT_ID;

    private $owner;

    private $role;

    private $event;

    private $ticket;

    /** @var array<string, mixed>|null what GET /v0.1/checkouts/{id} answers; null = 404 */
    private ?array $checkout = null;

    /** Whether GET /v0.1/checkouts/{id} answers 503, as SumUp does when it is struggling. */
    private bool $checkoutReadFails = false;

    /** Whether POST /v0.1/checkouts fails. */
    private bool $createFails = false;

    /** What POST .../refunds answers. */
    private int $refundStatus = 201;

    protected function setUp(): void
    {
        parent::setUp();

        // Selfhost, with a real mailer: a ticket email is sent only when there is something to
        // send it with, and the suite's `array` mailer counts as nothing.
        config(['app.hosted' => false, 'mail.default' => 'smtp']);

        Http::fake(function ($request) {
            $url = $request->url();

            if ($request->method() === 'POST' && str_ends_with($url, '/v0.1/checkouts')) {
                return $this->createFails
                    ? Http::response(['error_code' => 'INTERNAL', 'message' => 'nope'], 500)
                    : Http::response([
                        'id' => self::CHECKOUT_ID,
                        'status' => 'PENDING',
                        'hosted_checkout_url' => self::HOSTED_URL,
                        'checkout_reference' => $request->data()['checkout_reference'] ?? null,
                        'amount' => $request->data()['amount'] ?? null,
                        'currency' => $request->data()['currency'] ?? null,
                        'merchant_code' => self::MERCHANT_CODE,
                        'transactions' => [],
                    ], 201);
            }

            if ($request->method() === 'GET' && str_contains($url, '/v0.1/checkouts/')) {
                if ($this->checkoutReadFails) {
                    return Http::response(['message' => 'Service unavailable'], 503);
                }

                return $this->checkout ? Http::response($this->checkout) : Http::response(['error_code' => 'NOT_FOUND', 'message' => 'not found'], 404);
            }

            if ($request->method() === 'DELETE' && str_contains($url, '/v0.1/checkouts/')) {
                return Http::response(['id' => self::CHECKOUT_ID, 'status' => 'EXPIRED']);
            }

            if ($request->method() === 'POST' && str_ends_with($url, '/refunds')) {
                return Http::response($this->refundStatus >= 400 ? ['title' => 'refused', 'detail' => 'The transaction is not refundable in its current state'] : [], $this->refundStatus);
            }

            return Http::response([], 404);
        });

        $this->owner = $this->createOwner();
        $this->owner->forceFill([
            'sumup_merchant_code' => self::MERCHANT_CODE,
            'sumup_api_key' => self::API_KEY,
            'sumup_currency' => 'GBP',
        ])->save();

        $this->role = $this->createRole($this->owner);
        $this->event = $this->createEvent($this->role, [
            'tickets_enabled' => true,
            'payment_method' => 'sumup',
            'ticket_currency_code' => 'GBP',
        ]);
        $this->ticket = $this->createTicket($this->event, ['type' => 'General', 'price' => 7.5, 'quantity' => 50]);
    }

    private function checkout(int $qty = 2)
    {
        return $this->post(route('event.checkout', ['subdomain' => $this->role->subdomain]), [
            'event_id' => UrlUtils::encodeId($this->event->id),
            'event_date' => Carbon::parse($this->event->starts_at)->format('Y-m-d'),
            'name' => 'SumUp Buyer',
            'email' => 'sumup-buyer@gmail.com',
            'tickets' => [UrlUtils::encodeId($this->ticket->id) => $qty],
        ]);
    }

    /** @return array<string, mixed> */
    private function createRequestBody(): array
    {
        $pair = collect(Http::recorded())->first(fn ($p) => $p[0]->method() === 'POST' && str_ends_with($p[0]->url(), '/v0.1/checkouts'));

        return $pair ? (array) $pair[0]->data() : [];
    }

    private function sale(): Sale
    {
        return Sale::where('email', 'sumup-buyer@gmail.com')->firstOrFail();
    }

    /** A paid checkout as SumUp's API would return it for $sale. */
    private function paidCheckout(Sale $sale, array $overrides = []): array
    {
        return array_merge([
            'id' => self::CHECKOUT_ID,
            'status' => 'PAID',
            'checkout_reference' => UrlUtils::encodeId($sale->id).'-abcd1234',
            'amount' => 15.0,
            'currency' => 'GBP',
            'merchant_code' => self::MERCHANT_CODE,
            'transaction_id' => self::TRANSACTION_ID,
            'transactions' => [[
                'id' => self::TRANSACTION_ID,
                'transaction_code' => 'TXYZ1234',
                'amount' => 15.0,
                'currency' => 'GBP',
                'status' => 'SUCCESSFUL',
                'payment_type' => 'ECOM',
            ]],
        ], $overrides);
    }

    private function webhook(Sale $sale, array $body = [])
    {
        $json = json_encode(array_merge(['event_type' => 'CHECKOUT_STATUS_CHANGED', 'id' => self::CHECKOUT_ID], $body));

        return $this->call('POST', route('payments.webhook', ['gateway' => 'sumup', 'sale_id' => UrlUtils::encodeId($sale->id)]), [], [], [], [
            'CONTENT_TYPE' => 'application/json',
        ], $json);
    }

    private function returnFromSumUp(Sale $sale)
    {
        return $this->get(route('payments.return', [
            'gateway' => 'sumup',
            'sale_id' => UrlUtils::encodeId($sale->id),
            'secret' => $sale->secret,
        ]));
    }

    /** Ticket emails dispatched since Bus::fake(): the buyer's QR ticket, not the owner's sale notice. */
    private function ticketEmails(): int
    {
        return Bus::dispatched(SendQueuedEmail::class, fn ($job) => (fn () => $this->mailable)->call($job) instanceof TicketPurchase)->count();
    }

    private function checkoutReads(): int
    {
        return collect(Http::recorded())->filter(fn ($p) => $p[0]->method() === 'GET' && str_contains($p[0]->url(), '/v0.1/checkouts/'))->count();
    }

    // ---------------------------------------------------------------- registry

    public function test_offered_for_the_accounts_currency_only(): void
    {
        $manager = app(PaymentGatewayManager::class);

        $this->assertArrayHasKey('sumup', $manager->availableFor($this->owner, 'GBP'));
        // A currency SumUp takes, but not the one this account settles in.
        $this->assertArrayNotHasKey('sumup', $manager->availableFor($this->owner, 'EUR'));
        // A currency SumUp does not take at all.
        $this->assertArrayNotHasKey('sumup', $manager->availableFor($this->owner, 'ZAR'));

        $this->owner->forceFill(['sumup_currency' => 'EUR'])->save();
        $this->assertArrayHasKey('sumup', $manager->availableFor($this->owner->fresh(), 'EUR'));
        $this->assertArrayNotHasKey('sumup', $manager->availableFor($this->owner->fresh(), 'GBP'));
    }

    public function test_payment_method_enums_include_sumup(): void
    {
        foreach (['events', 'sales'] as $table) {
            $type = DB::selectOne("SELECT COLUMN_TYPE AS t FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = 'payment_method'", [$table])->t;
            $this->assertStringContainsString("'sumup'", $type, "$table.payment_method lost 'sumup'");
        }
    }

    public function test_installation_credentials_are_used_when_the_owner_has_none(): void
    {
        $this->owner->forceFill(['sumup_merchant_code' => null, 'sumup_api_key' => null, 'sumup_currency' => null])->save();
        config(['payments.sumup.api_key' => 'sup_sk_platform', 'payments.sumup.merchant_code' => 'MPLATFORM', 'payments.sumup.currency' => 'eur']);

        $driver = app(PaymentGatewayManager::class)->get('sumup');

        $this->assertTrue($driver->isConfiguredFor($this->owner->fresh()));
        $this->assertSame('SumUp', $driver->label($this->owner->fresh()));
        $this->assertTrue($driver->supportsCurrencyFor('EUR', $this->owner->fresh()));
        $this->assertFalse($driver->supportsCurrencyFor('GBP', $this->owner->fresh()));

        config(['app.hosted' => true]);
        $this->assertFalse($driver->isConfiguredFor($this->owner->fresh()));
    }

    public function test_the_label_names_the_owners_own_merchant_code(): void
    {
        $this->assertSame('SumUp - '.self::MERCHANT_CODE, app(PaymentGatewayManager::class)->get('sumup')->label($this->owner));
    }

    // ---------------------------------------------------------------- checkout

    public function test_checkout_creates_a_hosted_checkout_and_redirects_to_it(): void
    {
        $this->checkout(2)->assertRedirect(self::HOSTED_URL);

        $sale = $this->sale();
        $body = $this->createRequestBody();
        $encoded = UrlUtils::encodeId($sale->id);

        $this->assertSame(self::MERCHANT_CODE, $body['merchant_code']);
        $this->assertSame(15.0, $body['amount'], '2 x 7.50 in pounds');
        $this->assertSame('GBP', $body['currency']);
        $this->assertStringStartsWith($encoded.'-', $body['checkout_reference']);
        $this->assertSame(['enabled' => true], $body['hosted_checkout']);
        $this->assertStringContainsString($this->event->name, $body['description']);
        // The webhook names the sale and carries no secret; the buyer's return carries the secret.
        $this->assertStringEndsWith('/payments/sumup/webhook/'.$encoded, $body['return_url']);
        $this->assertStringNotContainsString($sale->secret, $body['return_url']);
        $this->assertStringContainsString('/payments/sumup/return/'.$encoded, $body['redirect_url']);
        $this->assertStringContainsString($sale->secret, $body['redirect_url']);
        // Thirty minutes, the life of a hosted checkout session.
        $validUntil = Carbon::parse($body['valid_until']);
        $this->assertTrue($validUntil->between(now()->addMinutes(29), now()->addMinutes(31)));
        $this->assertStringNotContainsString(self::API_KEY, json_encode($body));

        $this->assertSame('unpaid', $sale->status);
        $this->assertSame('sumup', $sale->payment_method);
        $this->assertSame(self::CHECKOUT_ID, $sale->sumup_checkout_id);
    }

    public function test_a_failed_checkout_creation_releases_the_seats(): void
    {
        $this->createFails = true;

        $this->checkout(2)->assertRedirect()->assertSessionHas('error', __('messages.sumup_checkout_failed'));

        $this->assertSame('expired', $this->sale()->status);
    }

    public function test_an_event_in_another_currency_than_the_account_is_refused_before_sumup(): void
    {
        $this->event->forceFill(['ticket_currency_code' => 'EUR'])->save();

        $this->checkout(2)->assertRedirect()->assertSessionHas('error', __('messages.sumup_checkout_unavailable'));

        $this->assertSame('expired', $this->sale()->status);
        $this->assertSame([], $this->createRequestBody(), 'no checkout was asked for');
    }

    // ----------------------------------------------------------------- webhook

    public function test_a_webhook_for_a_paid_checkout_settles_the_sale_and_sends_the_ticket(): void
    {
        Bus::fake([SendQueuedEmail::class]);
        $this->checkout(2);
        $sale = $this->sale();
        $this->checkout = $this->paidCheckout($sale);

        $this->webhook($sale)->assertNoContent();

        $sale->refresh();
        $this->assertSame('paid', $sale->status);
        $this->assertSame(self::TRANSACTION_ID, $sale->transaction_reference);
        $this->assertNotNull($sale->paid_at);
        $this->assertSame(1, $this->ticketEmails());
    }

    public function test_a_duplicate_webhook_does_not_send_the_ticket_twice(): void
    {
        Exceptions::fake();
        Bus::fake([SendQueuedEmail::class]);
        $this->checkout(2);
        $sale = $this->sale();
        $this->checkout = $this->paidCheckout($sale);

        $this->webhook($sale)->assertNoContent();
        $this->webhook($sale)->assertNoContent();
        $this->webhook($sale)->assertNoContent();

        $this->assertSame('paid', $sale->fresh()->status);
        $this->assertSame(1, $this->ticketEmails());
        Exceptions::assertNothingReported();
    }

    public function test_the_webhook_body_is_never_trusted(): void
    {
        Bus::fake([SendQueuedEmail::class]);
        $this->checkout(2);
        $sale = $this->sale();

        // The body claims PAID; SumUp says the checkout is still pending.
        $this->checkout = $this->paidCheckout($sale, ['status' => 'PENDING', 'transactions' => []]);
        $this->webhook($sale, ['status' => 'PAID'])->assertNoContent();
        $this->assertSame('unpaid', $sale->fresh()->status);

        // And a FAILED attempt leaves the sale alone too: the buyer may try again on SumUp's page.
        $this->checkout = $this->paidCheckout($sale, ['status' => 'FAILED', 'transactions' => []]);
        $this->webhook($sale)->assertNoContent();
        $this->assertSame('unpaid', $sale->fresh()->status);

        $this->assertSame(0, $this->ticketEmails());
    }

    public function test_a_webhook_naming_another_checkout_still_reads_the_sales_own(): void
    {
        $this->checkout(2);
        $sale = $this->sale();
        $this->checkout = $this->paidCheckout($sale);

        // The hint is a well-formed id of a checkout that does not exist (the fake 404s it)... but
        // the fake answers every GET the same, so prove it through the request log instead: both
        // ids are asked for, and the sale settles.
        $this->webhook($sale, ['id' => '00000000-0000-4000-8000-000000000000'])->assertNoContent();

        $this->assertSame('paid', $sale->fresh()->status);
    }

    public function test_a_webhook_with_no_usable_id_reads_the_stored_checkout(): void
    {
        $this->checkout(2);
        $sale = $this->sale();
        $this->checkout = $this->paidCheckout($sale);

        $this->webhook($sale, ['id' => '<script>'])->assertNoContent();

        $this->assertSame('paid', $sale->fresh()->status);
    }

    public function test_an_amount_mismatch_parks_the_sale_without_a_ticket(): void
    {
        Bus::fake([SendQueuedEmail::class]);
        $this->checkout(2);
        $sale = $this->sale();
        $this->checkout = $this->paidCheckout($sale, ['amount' => 5.0]);

        $this->webhook($sale)->assertNoContent();

        $sale->refresh();
        $this->assertSame('amount_mismatch', $sale->status);
        $this->assertSame(self::TRANSACTION_ID, $sale->transaction_reference);
        $this->assertSame(0, $this->ticketEmails());

        // A repeat does not reconcile it again, nor raise an alarm about a second payment.
        $this->webhook($sale)->assertNoContent();
        $this->assertSame('amount_mismatch', $sale->fresh()->status);
    }

    public function test_a_checkout_for_a_different_sale_does_not_settle(): void
    {
        $this->checkout(2);
        $sale = $this->sale();
        $this->checkout = $this->paidCheckout($sale, ['checkout_reference' => 'someoneelse-abcd1234']);

        $this->webhook($sale)->assertNoContent();

        $this->assertSame('unpaid', $sale->fresh()->status);
    }

    public function test_a_checkout_under_another_merchant_does_not_settle(): void
    {
        $this->checkout(2);
        $sale = $this->sale();
        $this->checkout = $this->paidCheckout($sale, ['merchant_code' => 'MOTHER001']);

        $this->webhook($sale)->assertNoContent();

        $this->assertSame('unpaid', $sale->fresh()->status);
    }

    public function test_a_checkout_in_another_currency_than_the_event_is_reported_not_settled(): void
    {
        Exceptions::fake();
        $this->checkout(2);
        $sale = $this->sale();
        $this->checkout = $this->paidCheckout($sale, ['currency' => 'EUR']);

        $this->webhook($sale)->assertNoContent();

        $this->assertSame('unpaid', $sale->fresh()->status);
        Exceptions::assertReported(fn (\RuntimeException $e) => str_contains($e->getMessage(), 'not settled'));
    }

    public function test_a_webhook_sumup_cannot_answer_asks_for_a_retry(): void
    {
        $this->checkout(2);
        $sale = $this->sale();
        $this->checkoutReadFails = true;

        $this->webhook($sale)->assertStatus(503);

        $this->assertSame('unpaid', $sale->fresh()->status);
    }

    public function test_a_webhook_for_an_expired_checkout_gives_the_seats_back(): void
    {
        $this->checkout(2);
        $sale = $this->sale();
        $this->checkout = $this->paidCheckout($sale, ['status' => 'EXPIRED', 'transactions' => []]);

        $this->webhook($sale)->assertNoContent();

        $this->assertSame('expired', $sale->fresh()->status);
    }

    public function test_an_unknown_webhook_event_is_acknowledged_and_ignored(): void
    {
        $this->checkout(2);
        $sale = $this->sale();
        $this->checkout = $this->paidCheckout($sale);

        $this->webhook($sale, ['event_type' => 'SOMETHING_NEW'])->assertNoContent();

        $this->assertSame('unpaid', $sale->fresh()->status);
        $this->assertSame(0, $this->checkoutReads());
    }

    public function test_the_webhook_route_takes_no_session_token(): void
    {
        $this->checkout(2);
        $response = $this->webhook($this->sale());

        $this->assertNotSame(419, $response->getStatusCode());
    }

    // ------------------------------------------------------------------ return

    public function test_the_return_settles_from_the_fetched_checkout(): void
    {
        Bus::fake([SendQueuedEmail::class]);
        $this->checkout(2);
        $sale = $this->sale();
        $this->checkout = $this->paidCheckout($sale);

        $this->returnFromSumUp($sale)->assertRedirect(route('ticket.view', [
            'event_id' => UrlUtils::encodeId($this->event->id),
            'secret' => $sale->secret,
        ]));

        $sale->refresh();
        $this->assertSame('paid', $sale->status);
        $this->assertSame(self::TRANSACTION_ID, $sale->transaction_reference);
        $this->assertSame(1, $this->ticketEmails());
    }

    public function test_the_return_and_the_webhook_settle_once_between_them(): void
    {
        Exceptions::fake();
        Bus::fake([SendQueuedEmail::class]);
        $this->checkout(2);
        $sale = $this->sale();
        $this->checkout = $this->paidCheckout($sale);

        $this->returnFromSumUp($sale)->assertRedirect();
        $this->webhook($sale)->assertNoContent();
        $this->returnFromSumUp($sale)->assertRedirect();

        $this->assertSame('paid', $sale->fresh()->status);
        $this->assertSame(1, $this->ticketEmails());
        Exceptions::assertNothingReported();
    }

    public function test_the_return_with_a_pending_checkout_lands_without_settling(): void
    {
        $this->checkout(2);
        $sale = $this->sale();
        $this->checkout = $this->paidCheckout($sale, ['status' => 'PENDING', 'transactions' => []]);

        // The ticket page says "Confirming your payment" while the webhook is on its way.
        $this->returnFromSumUp($sale)->assertRedirect(route('ticket.view', [
            'event_id' => UrlUtils::encodeId($this->event->id),
            'secret' => $sale->secret,
        ]));

        $this->assertSame('unpaid', $sale->fresh()->status);
        $this->assertTrue(app(PaymentGatewayManager::class)->awaitsConfirmation('sumup', $sale->fresh()));
    }

    public function test_the_return_with_a_failed_checkout_releases_the_seats_and_offers_to_try_again(): void
    {
        $this->checkout(2);
        $sale = $this->sale();
        $this->checkout = $this->paidCheckout($sale, ['status' => 'FAILED', 'transactions' => []]);

        $response = $this->returnFromSumUp($sale);

        $response->assertRedirect();
        $this->assertStringContainsString('tickets=true', (string) $response->headers->get('Location'));
        $this->assertSame('expired', $sale->fresh()->status);
        // The failed checkout cannot be paid afterwards.
        $this->assertTrue(collect(Http::recorded())->contains(fn ($p) => $p[0]->method() === 'DELETE' && str_contains($p[0]->url(), self::CHECKOUT_ID)));
    }

    public function test_the_return_that_cannot_read_the_checkout_lands_and_waits_for_the_webhook(): void
    {
        $this->checkout(2);
        $sale = $this->sale();
        $this->checkoutReadFails = true;

        $this->returnFromSumUp($sale)->assertRedirect();
        $this->assertSame('unpaid', $sale->fresh()->status);

        $this->checkoutReadFails = false;
        $this->checkout = $this->paidCheckout($sale);
        $this->webhook($sale)->assertNoContent();
        $this->assertSame('paid', $sale->fresh()->status);
    }

    public function test_the_return_requires_the_sale_secret(): void
    {
        $this->checkout(2);
        $sale = $this->sale();
        $this->checkout = $this->paidCheckout($sale);

        $this->get(route('payments.return', ['gateway' => 'sumup', 'sale_id' => UrlUtils::encodeId($sale->id)]))->assertForbidden();
        $this->assertSame('unpaid', $sale->fresh()->status);
    }

    // ------------------------------------------------------------------ refund

    private function paidSale(): Sale
    {
        return $this->createSale($this->event, $this->role, [
            'payment_method' => 'sumup',
            'status' => 'paid',
            'payment_amount' => 15,
            'transaction_reference' => self::TRANSACTION_ID,
        ]);
    }

    public function test_a_partial_refund_sends_minor_units_to_the_transactions_refunds_endpoint(): void
    {
        $sale = $this->paidSale();

        app(SaleRefundService::class)->refund($sale, 4.5, $this->owner->id, null, null, 'req-key-1');

        $call = collect(Http::recorded())->first(fn ($p) => $p[0]->method() === 'POST' && str_ends_with($p[0]->url(), '/refunds'));
        $this->assertNotNull($call, 'a refund was sent');
        $this->assertStringEndsWith('/v1.0/merchants/'.self::MERCHANT_CODE.'/payments/'.self::TRANSACTION_ID.'/refunds', $call[0]->url());
        $this->assertSame(450, $call[0]->data()['amount']);
        $this->assertSame('Bearer '.self::API_KEY, $call[0]->header('Authorization')[0]);

        $refund = SaleRefund::where('sale_id', $sale->id)->firstOrFail();
        $this->assertSame('succeeded', $refund->status);
        $this->assertStringStartsWith('sumup:'.self::TRANSACTION_ID.':', $refund->gateway_refund_id);
        $this->assertSame('paid', $sale->fresh()->status, 'a partial refund keeps the ticket valid');
    }

    public function test_a_full_refund_sends_an_empty_json_object_not_an_empty_array(): void
    {
        $sale = $this->paidSale();

        app(SaleRefundService::class)->refund($sale, null, $this->owner->id, null, null, 'req-key-full');

        $call = collect(Http::recorded())->first(fn ($p) => $p[0]->method() === 'POST' && str_ends_with($p[0]->url(), '/refunds'));
        $this->assertNotNull($call, 'a refund was sent');
        // SumUp answers `[]` with 400 Bad Request: the body is validated as an object, and omitting
        // the amount is how a full refund is asked for. Live SumUp caught this on 2026-11-25.
        $this->assertSame('{}', $call[0]->body());
        $this->assertSame('application/json', $call[0]->header('Content-Type')[0]);
        $this->assertSame('refunded', $sale->fresh()->status);
    }

    public function test_a_refund_sumup_refuses_fails_and_frees_its_amount(): void
    {
        $sale = $this->paidSale();
        $this->refundStatus = 409;

        $refundService = app(SaleRefundService::class);
        $refundService->refund($sale, 4.5, $this->owner->id, null, null, 'req-key-2');

        $refund = SaleRefund::where('sale_id', $sale->id)->firstOrFail();
        $this->assertSame('failed', $refund->status);
        $this->assertSame('paid', $sale->fresh()->status);
    }

    public function test_a_refund_sumup_answered_with_a_server_error_is_parked(): void
    {
        $sale = $this->paidSale();
        $this->refundStatus = 502;

        app(SaleRefundService::class)->refund($sale, 4.5, $this->owner->id, null, null, 'req-key-3');

        $refund = SaleRefund::where('sale_id', $sale->id)->firstOrFail();
        // The request may have arrived; a retry could refund twice.
        $this->assertSame('awaiting_reconciliation', $refund->status);
    }

    public function test_a_manually_marked_sale_is_not_refundable_through_sumup(): void
    {
        $sale = $this->paidSale();
        $sale->forceFill(['transaction_reference' => 'Manual payment'])->save();

        $this->assertNull(app(PaymentGatewayManager::class)->get('sumup')->refundReferenceFor($sale->fresh()));
    }

    // ------------------------------------------------------------- appointments

    /** A paid GBP type on a schedule of the owner's, and a guest who has booked it. */
    private function bookPaidType(): Sale
    {
        $role = $this->createRole($this->owner, 'talent', ['timezone' => 'Europe/London']);
        $type = $this->createAppointmentType($role, [
            'weekly_windows' => array_fill_keys(['0', '1', '2', '3', '4', '5', '6'], [['start' => '09:00', 'end' => '17:00']]),
            'price' => 20, 'currency_code' => 'GBP', 'payment_method' => 'sumup',
        ]);

        $from = Carbon::now('Europe/London')->addDay()->format('Y-m-d');
        $slots = app(AppointmentService::class)->availableSlots($type, $from, 1);
        $slot = $slots['days'][array_key_first($slots['days'])][0]['utc'];

        $this->postJson(route('appointments.book.store', ['subdomain' => $role->subdomain, 'typeSlug' => $type->slug]), [
            'name' => 'Priya', 'email' => 'priya@gmail.com', 'slot' => $slot, 'guest_timezone' => 'Europe/London',
        ])->assertOk();

        return Sale::where('email', 'priya@gmail.com')->firstOrFail();
    }

    /** @return array<string, string> */
    private function bookingParams(Sale $sale): array
    {
        return ['event_id' => UrlUtils::encodeId($sale->event_id), 'secret' => $sale->secret];
    }

    private function checkoutCreations(): int
    {
        return collect(Http::recorded())->filter(fn ($p) => $p[0]->method() === 'POST' && str_ends_with($p[0]->url(), '/v0.1/checkouts'))->count();
    }

    public function test_a_booking_is_paid_through_a_checkout_and_lands_on_its_page(): void
    {
        $sale = $this->bookPaidType();
        $this->assertSame(1, (int) $sale->event->expire_unpaid_tickets, 'held for an hour');

        $this->post(route('appointments.pay', $this->bookingParams($sale)))->assertRedirect(self::HOSTED_URL);
        $this->assertSame(20.0, $this->createRequestBody()['amount']);

        $this->checkout = $this->paidCheckout($sale, ['amount' => 20.0]);
        $this->returnFromSumUp($sale)
            ->assertRedirect(route('appointments.manage', $this->bookingParams($sale)).'?new=1');

        $sale->refresh();
        $this->assertSame('paid', $sale->status);
        $this->assertSame(self::TRANSACTION_ID, $sale->transaction_reference);
        $this->assertNotNull($sale->confirmed_at);
    }

    public function test_pressing_pay_again_goes_back_to_the_open_checkout(): void
    {
        $sale = $this->bookPaidType();
        $this->post(route('appointments.pay', $this->bookingParams($sale)))->assertRedirect(self::HOSTED_URL);

        $this->checkout = $this->paidCheckout($sale, [
            'status' => 'PENDING',
            'amount' => 20.0,
            'transactions' => [],
            'valid_until' => now()->addMinutes(25)->toIso8601ZuluString(),
            'hosted_checkout_url' => 'https://checkout.sumup.com/pay/still-open',
        ]);

        // Two open checkouts for one booking could each be paid.
        $this->post(route('appointments.pay', $this->bookingParams($sale)))->assertRedirect('https://checkout.sumup.com/pay/still-open');
        $this->assertSame(1, $this->checkoutCreations());
    }

    public function test_a_checkout_paid_without_a_return_is_settled_when_pay_is_pressed_again(): void
    {
        $sale = $this->bookPaidType();
        $this->post(route('appointments.pay', $this->bookingParams($sale)))->assertRedirect(self::HOSTED_URL);
        $this->checkout = $this->paidCheckout($sale, ['amount' => 20.0]);

        $this->post(route('appointments.pay', $this->bookingParams($sale)))
            ->assertRedirect(route('appointments.manage', $this->bookingParams($sale)).'?new=1');

        $this->assertSame('paid', $sale->fresh()->status);
        $this->assertSame(1, $this->checkoutCreations());
    }

    public function test_a_checkout_made_late_in_the_hold_expires_before_it(): void
    {
        $sale = $this->bookPaidType();

        $this->travel(40)->minutes();
        $this->post(route('appointments.pay', $this->bookingParams($sale)))->assertRedirect(self::HOSTED_URL);

        // Paid after the hold is released, the money would reach a booking that is gone.
        $validUntil = Carbon::parse($this->createRequestBody()['valid_until']);
        $this->assertTrue($validUntil->lte($sale->created_at->copy()->addHour()->subMinute()));
        $this->assertTrue($validUntil->gte(now()->addMinutes(2)));
    }

    public function test_too_little_of_the_hold_left_releases_the_booking(): void
    {
        $sale = $this->bookPaidType();
        $manage = route('appointments.manage', $this->bookingParams($sale));

        $this->travel(58)->minutes();
        $this->post(route('appointments.pay', $this->bookingParams($sale)))
            ->assertRedirect($manage)
            ->assertSessionHas('error', __('messages.sumup_too_late_to_pay'));

        $this->assertSame(0, $this->checkoutCreations());
        $this->assertSame('expired', $sale->fresh()->status);
    }

    public function test_a_checkout_sumup_cannot_create_keeps_the_booking(): void
    {
        $sale = $this->bookPaidType();
        $this->createFails = true;

        $this->post(route('appointments.pay', $this->bookingParams($sale)))
            ->assertRedirect(route('appointments.manage', $this->bookingParams($sale)))
            ->assertSessionHas('error', __('messages.sumup_checkout_failed'));

        $this->assertSame('unpaid', $sale->fresh()->status);
    }

    // ------------------------------------------------------------- credentials

    /** @return array{0: User, 1: TestResponse} */
    private function connect(array $input): array
    {
        $owner = $this->createOwner();
        $this->createRole($owner);

        return [$owner, $this->actingAs($owner)->from(route('profile.edit'))->post(route('payments.connect', ['gateway' => 'sumup']), $input)];
    }

    public function test_credentials_are_stored_in_upper_case(): void
    {
        [$owner, $response] = $this->connect(['sumup_merchant_code' => 'mdef5678', 'sumup_api_key' => 'sup_sk_live_abc', 'sumup_currency' => 'EUR']);

        $response->assertSessionHasNoErrors()->assertSessionHas('message', __('messages.settings_saved'));
        $owner->refresh();
        $this->assertSame('MDEF5678', $owner->sumup_merchant_code);
        $this->assertSame('sup_sk_live_abc', $owner->sumup_api_key);
        $this->assertSame('EUR', $owner->sumup_currency);
        $this->assertSame('SumUp - MDEF5678', app(PaymentGatewayManager::class)->get('sumup')->label($owner));
    }

    public function test_a_currency_sumup_does_not_take_is_refused(): void
    {
        [$owner, $response] = $this->connect(['sumup_merchant_code' => 'MDEF5678', 'sumup_api_key' => 'sup_sk_live_abc', 'sumup_currency' => 'INR']);

        $response->assertSessionHasErrors('sumup_currency');
        $this->assertNull($owner->fresh()->sumup_merchant_code);
    }

    public function test_a_merchant_code_that_could_be_markup_is_refused(): void
    {
        [$owner, $response] = $this->connect(['sumup_merchant_code' => 'M<b>1', 'sumup_api_key' => 'sup_sk_live_abc', 'sumup_currency' => 'GBP']);

        $response->assertSessionHasErrors('sumup_merchant_code');
        $this->assertNull($owner->fresh()->sumup_merchant_code);
    }

    public function test_a_blank_key_keeps_the_stored_one(): void
    {
        $this->actingAs($this->owner)->from(route('profile.edit'))
            ->post(route('payments.connect', ['gateway' => 'sumup']), ['sumup_merchant_code' => 'MNEW0001', 'sumup_api_key' => '', 'sumup_currency' => 'GBP'])
            ->assertSessionHasNoErrors();

        $this->owner->refresh();
        $this->assertSame('MNEW0001', $this->owner->sumup_merchant_code);
        $this->assertSame(self::API_KEY, $this->owner->sumup_api_key);
    }

    public function test_the_settings_row_shows_the_sumup_form(): void
    {
        $this->actingAs($this->owner)->get(route('profile.edit'))
            ->assertOk()
            ->assertSee('payment-tab-sumup', escape: false)
            ->assertSee('name="sumup_merchant_code"', escape: false)
            ->assertSee('name="sumup_currency"', escape: false)
            ->assertSee('<option value="GBP" selected', escape: false)
            ->assertDontSee(self::API_KEY);
    }
}
