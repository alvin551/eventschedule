<?php

namespace App\Services\Payments\Gateways;

use App\Models\Sale;
use App\Models\SaleInstallment;
use App\Models\User;
use App\Services\Payments\BuyerReturn;
use App\Services\Payments\CheckoutContext;
use App\Services\Payments\CredentialField;
use App\Services\Payments\NextPage;
use App\Services\Payments\PaymentGatewayDriver;
use App\Services\Payments\SumUp\SumUpClient;
use App\Services\Payments\WebhookAnswer;
use App\Services\Payments\WebhookNotice;
use App\Services\Ticketing\SaleSettlementService;
use App\Utils\UrlUtils;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * SumUp, through its Checkouts API with Hosted Checkout.
 *
 * A redirect-and-notify gateway in the shape every other driver here has: we create a checkout, send
 * the buyer to SumUp's hosted payment page, and SumUp tells us the checkout changed (a POST to
 * return_url) while the buyer comes back to redirect_url. Neither message is trusted on its own.
 * SumUp's webhook body carries only the checkout's id, and the buyer's return carries nothing, so
 * both paths re-read the checkout from SumUp with our own key and settle from THAT answer, once it
 * says PAID for the amount and currency this sale is owed under a reference naming this sale.
 *
 * A checkout is good for thirty minutes (the hosted session's life) and never outlives the sale's
 * hold, so a payment cannot land on a booking whose slot has already gone back. The checkout id is
 * kept on the sale (sales.sumup_checkout_id), which is what lets a booking's pay button go back to a
 * checkout that is still open instead of leaving two that can each be paid.
 *
 * Refunds go through SumUp's refunds endpoint against the transaction id the paid checkout carried,
 * which is what transaction_reference holds for a SumUp sale.
 */
class SumUpGateway extends PaymentGatewayDriver
{
    /** How long a checkout stays payable at most: the life of a Hosted Checkout session. */
    private const CHECKOUT_LIFETIME_MINUTES = 30;

    /**
     * A checkout given less than this is not worth making: the buyer would reach SumUp's page with
     * no time to type a card number before it expired.
     */
    private const SHORTEST_CHECKOUT_MINUTES = 2;

    /** SumUp's ids, for checkouts and transactions alike. */
    private const UUID_PATTERN = '/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/';

    /** The one webhook event SumUp documents. Anything else is acknowledged and ignored. */
    private const WEBHOOK_EVENT = 'CHECKOUT_STATUS_CHANGED';

    public function __construct(private SaleSettlementService $settlement) {}

    public function key(): string
    {
        return 'sumup';
    }

    public function label(?User $owner): string
    {
        // The merchant code is named only when it is the OWNER's: an installation-wide account is the
        // operator's, and the code has been through credentialRules()' charset rule, because this
        // label is echoed into a Vue-mounted <option> (which carries v-pre for the same reason).
        return $this->hasOwnCredentials($owner)
            ? 'SumUp - '.$owner->sumup_merchant_code
            : 'SumUp';
    }

    public function isConfiguredFor(?User $owner): bool
    {
        return $this->credentialsFor($owner) !== null;
    }

    /**
     * The installation's own SumUp account, from .env. Selfhost only, as for every gateway: hosted
     * settles into the event owner's own account, never the operator's.
     *
     * @return array<string, mixed>
     */
    public function platformCredentials(): array
    {
        if (config('app.hosted')) {
            return [];
        }

        $apiKey = (string) config('payments.sumup.api_key');
        $merchantCode = (string) config('payments.sumup.merchant_code');

        if ($apiKey === '' || $merchantCode === '') {
            return [];
        }

        return [
            'sumup_api_key' => $apiKey,
            'sumup_merchant_code' => $merchantCode,
            'sumup_currency' => strtoupper((string) (config('payments.sumup.currency') ?: 'GBP')),
        ];
    }

    /**
     * A currency SumUp settles at all. Which of them THIS owner's account settles is the question
     * supportsCurrencyFor() answers: a SumUp checkout is made in the merchant account's currency,
     * and the dropdown must not offer SumUp on a euro event to a sterling account.
     */
    public function supportsCurrency(string $currencyCode): bool
    {
        return in_array(strtoupper($currencyCode), array_map('strtoupper', (array) config('payments.sumup.currencies', [])), true);
    }

    public function supportsCurrencyFor(string $currencyCode, ?User $owner): bool
    {
        if (! $this->supportsCurrency($currencyCode)) {
            return false;
        }

        $credentials = $this->credentialsFor($owner);

        // No owner, or none we can resolve: the generic answer, as for every other gateway.
        if (! $credentials) {
            return true;
        }

        return strtoupper($currencyCode) === strtoupper((string) ($credentials['sumup_currency'] ?? ''));
    }

    /** One checkout for the whole order at the order total, as PayPal does with one purchase unit. */
    public function supportsCart(): bool
    {
        return true;
    }

    /**
     * SumUp tells us about a payment separately from the buyer's return, and the buyer is often
     * first, so a buyer who is back and still unpaid is told "Confirming your payment" rather than
     * NOT PAID.
     */
    public function awaitsConfirmation(Sale $sale): bool
    {
        return true;
    }

    // ----------------------------------------------------------------- refunds

    public function supportsRefunds(): bool
    {
        return true;
    }

    public function supportsPartialRefunds(): bool
    {
        return true;
    }

    /**
     * The transaction id of the paid checkout. transaction_reference also holds the translated
     * manual_payment sentinel for a sale marked paid by hand, which must get "Mark as refunded"
     * rather than a refund that 404s.
     */
    public function refundReferenceFor(Sale $sale, ?SaleInstallment $leg = null): ?string
    {
        $reference = trim((string) $sale->transaction_reference);

        return preg_match(self::UUID_PATTERN, $reference) ? $reference : null;
    }

    /**
     * SumUp's refund answers with no id of its own and offers no idempotency key, so what comes
     * back is the transaction the refund was issued against with the claim's key, and a retry is
     * what SaleRefundService's claim rows already prevent: a claim is sent once, and an unknown
     * outcome is parked for a person rather than sent again.
     */
    public function refund(Sale $sale, ?float $amount, string $idempotencyKey, ?SaleInstallment $leg = null, ?string $currency = null): string
    {
        $transactionId = $this->refundReferenceFor($sale, $leg);

        if (! $transactionId) {
            throw new \LogicException('SumUp transaction reference is missing for sale '.$sale->id.'.');
        }

        $candidates = $this->candidateCredentials($sale->event?->user);

        if (! $candidates) {
            throw new \LogicException('SumUp credentials are unavailable for sale '.$sale->id.'.');
        }

        // Minor units: every currency this driver offers has two decimals (config/payments.php says
        // why the others are left out), so the figure is cents.
        $amountMinor = $amount === null ? null : (int) round($amount * 100);
        $lastRefusal = null;

        foreach ($candidates as $credentials) {
            try {
                (new SumUpClient($credentials))->refund($transactionId, $amountMinor);

                return 'sumup:'.$transactionId.':'.$idempotencyKey;
            } catch (RequestException $e) {
                // Not this account's transaction: SumUp answers 404, and nothing has moved. Any
                // other refusal is the answer for this transaction, whichever account holds it.
                if ($e->response->status() === 404) {
                    $lastRefusal = $e;

                    continue;
                }

                throw $e;
            }
        }

        throw new \LogicException(
            'No SumUp account available to this install holds transaction '.$transactionId.' for sale '.$sale->id.'.',
            0,
            $lastRefusal,
        );
    }

    /**
     * Name the figure rather than omit it: SumUp documents an omitted amount as a full refund, and
     * after a partial refund that is not what is left.
     */
    public function omittedRefundAmountMeansRemainder(): bool
    {
        return false;
    }

    public function classifyRefundFailure(\Throwable $e): ?string
    {
        if ($e instanceof ConnectionException) {
            return 'park';
        }

        if ($e instanceof RequestException) {
            $status = $e->response->status();

            return ($status >= 500 || $status === 429) ? 'park' : 'fail';
        }

        return null;
    }

    public function referenceUrl(Sale $sale): ?string
    {
        // SumUp's dashboard has no stable per-transaction deep link, so the reference is shown as
        // plain text.
        return null;
    }

    // ----------------------------------------------------------- settings form

    /**
     * @return list<CredentialField>
     */
    public function credentialFields(): array
    {
        return [
            new CredentialField(
                name: 'sumup_merchant_code',
                label: 'messages.sumup_merchant_code',
                help: 'messages.sumup_merchant_code_help',
                required: true,
            ),
            new CredentialField(
                name: 'sumup_api_key',
                label: 'messages.sumup_api_key',
                type: 'password',
                help: 'messages.sumup_api_key_help',
                required: true,
            ),
            new CredentialField(
                name: 'sumup_currency',
                label: 'messages.sumup_currency',
                type: 'select',
                options: $this->currencyOptions(),
                help: 'messages.sumup_currency_help',
                required: true,
            ),
        ];
    }

    public function credentialRules(?User $owner): array
    {
        return [
            // Constrained to a plain code: the merchant code is echoed into the event dropdown's
            // option text inside a Vue mount, the same sink PayfastGateway guards its merchant id for.
            'sumup_merchant_code' => ['required', 'string', 'max:32', 'regex:/^[A-Za-z0-9_-]{3,32}$/'],
            'sumup_api_key' => [$this->requiredUnlessStored('sumup_api_key', $owner), 'string', 'max:200'],
            'sumup_currency' => ['required', 'string', 'size:3', 'in:'.implode(',', array_keys($this->currencyOptions()))],
        ];
    }

    public function credentialHelp(): ?string
    {
        return __('messages.sumup_help');
    }

    public function saveCredentials(User $owner, array $input): ?string
    {
        if (isset($input['sumup_merchant_code'])) {
            $input['sumup_merchant_code'] = strtoupper((string) $input['sumup_merchant_code']);
        }

        if (isset($input['sumup_currency'])) {
            $input['sumup_currency'] = strtoupper((string) $input['sumup_currency']);
        }

        return parent::saveCredentials($owner, $input);
    }

    /** @return array<string, string> code => code, in the order config lists them */
    private function currencyOptions(): array
    {
        $codes = array_map('strtoupper', (array) config('payments.sumup.currencies', []));

        return array_combine($codes, $codes) ?: [];
    }

    // ---------------------------------------------------------------- checkout

    public function startCheckout(CheckoutContext $context): NextPage
    {
        $sale = $context->sale;
        $credentials = $this->credentialsFor($context->owner());

        // Every refusal goes through refuseCheckout(): a ticket sale gives its seats back, and a
        // booking keeps its hold and goes back to its own page, which offers to pay again.
        if (! $credentials) {
            // An owner disconnected SumUp while an event still names it.
            Log::warning('SumUp checkout attempted with no credentials', ['sale_id' => $sale->id]);

            return $this->refuseCheckout($sale, 'sumup_unconfigured', __('messages.sumup_checkout_unavailable'));
        }

        $currency = strtoupper($context->currency());

        // Re-checked here, not just in the dropdown: the stored method outlives a currency edit and
        // can be set through the API, and a checkout in a currency the account does not settle is
        // refused on SumUp's own page, after the seats are held.
        if (! $this->supportsCurrencyFor($currency, $context->owner())) {
            Log::warning('SumUp checkout refused: unsupported currency', [
                'sale_id' => $sale->id,
                'currency' => $currency,
            ]);

            return $this->refuseCheckout($sale, 'sumup_refused', __('messages.sumup_checkout_unavailable'));
        }

        // The ROUNDED figure, because that is what is sent: payment_amount is decimal(13,3) and a
        // promo can land a total on 4.995, which SumUp receives as 5.00. The same figure is what the
        // settlement compares against, within its tolerance.
        $amount = round($context->total(), 2);
        $client = new SumUpClient($credentials);

        // A checkout already made for this sale and still open is where the buyer goes. A booking's
        // pay step can be pressed again (the guest backs out and comes back), and a second checkout
        // would leave two that can each be paid.
        $found = $this->openCheckoutFor($sale, $client, $credentials, $amount, $currency);

        // Paid already: the guest paid and never came back, and no webhook told us yet. Settled now
        // from SumUp's own answer, never charged again and never released.
        if ($found['state'] === 'paid') {
            return $this->purchaseLanding($sale, $sale->event, $context->isEmbed);
        }

        // A checkout of this sale's may still be payable and SumUp could not be asked. Neither a
        // second checkout nor a release: the booking keeps its hold and the guest tries again.
        if ($found['state'] === 'unknown') {
            Log::warning('SumUp checkout refused: the sale\'s checkout could not be read', ['sale_id' => $sale->id]);

            return $this->refuseCheckout($sale, 'sumup_checkout_unreadable', __('messages.sumup_checkout_failed'));
        }

        if ($found['state'] === 'open') {
            return NextPage::at($found['url']);
        }

        $validUntil = $this->checkoutExpiresAt($sale);

        if ($validUntil === null) {
            return $this->refuseTooLate($sale);
        }

        $encodedSaleId = UrlUtils::encodeId($sale->id);

        $callbackParams = [
            'gateway' => $this->key(),
            'sale_id' => $encodedSaleId,
            // The id alone is a Sqid and proves nothing; PaymentGatewayController::resolve() refuses
            // the return without the secret.
            'secret' => $sale->secret,
        ];

        if ($context->isEmbed) {
            $callbackParams['embed'] = 'true';
        }

        // Two different hosts, deliberately, as PayfastGateway spells out: the buyer comes back to
        // the host they checked out on (custom_domain_url), while the webhook is a machine-to-machine
        // call that must keep working whatever host the owner retires (app_url, with a relative
        // route so a selfhost base path is not doubled).
        $checkout = $client->createCheckout([
            'merchant_code' => (string) $credentials['sumup_merchant_code'],
            // Major units with two decimals, as a number.
            'amount' => $amount,
            'currency' => $currency,
            // SumUp refuses a reused reference while its checkout is open, and a booking can be sent
            // to pay more than once, so the sale id gets a random suffix. Every settlement path
            // checks the prefix against the sale.
            'checkout_reference' => $encodedSaleId.'-'.Str::lower(Str::random(8)),
            'description' => $this->description($context),
            'return_url' => app_url(route('payments.webhook', ['gateway' => $this->key(), 'sale_id' => $encodedSaleId], false)),
            'redirect_url' => custom_domain_url(route('payments.return', $callbackParams)),
            'valid_until' => Carbon::createFromTimestamp($validUntil)->toIso8601ZuluString(),
            'hosted_checkout' => ['enabled' => true],
        ]);

        $url = (string) ($checkout['hosted_checkout_url'] ?? '');
        $checkoutId = (string) ($checkout['id'] ?? '');

        if ($url === '' || $checkoutId === '') {
            // Usually a passing failure (SumUp's API timing out), so the buyer is asked to try
            // again rather than to contact the organizer.
            Log::warning('SumUp checkout could not be created', ['sale_id' => $sale->id]);

            return $this->refuseCheckout($sale, 'sumup_checkout_failed', __('messages.sumup_checkout_failed'));
        }

        $this->rememberCheckout($sale, $checkoutId);

        return NextPage::at($url);
    }

    /**
     * Keep the checkout's id on the sale, which the webhook and the return re-read it by. A direct
     * update, not save(): Sale::booted watches status changes and this is bookkeeping.
     */
    private function rememberCheckout(Sale $sale, string $checkoutId): void
    {
        Sale::whereKey($sale->id)->update(['sumup_checkout_id' => $checkoutId]);
        $sale->sumup_checkout_id = $checkoutId;
    }

    /**
     * What became of the checkout this sale was last sent to, asked before any new one is made:
     *  - open: SumUp still says it can be paid (PENDING, before its validity ends) for the amount
     *    now owed, and 'url' is its hosted page;
     *  - paid: it was paid, and is settled here from SumUp's answer;
     *  - unknown: there may be one, and it could not be read, so nothing may be made or released
     *    on the strength of "none";
     *  - none: there is no checkout of this sale's that can still be paid. One that was still
     *    PENDING for another amount is deactivated first, so it cannot be paid later.
     *
     * A ticket checkout always makes a fresh sale, so only a booking can have a checkout to find.
     *
     * @param  array<string, mixed>  $credentials
     * @return array{state: 'open'|'paid'|'unknown'|'none', url?: string}
     */
    private function openCheckoutFor(Sale $sale, SumUpClient $client, array $credentials, float $amount, string $currency): array
    {
        $checkoutId = (string) (Sale::whereKey($sale->id)->value('sumup_checkout_id') ?? '');

        if ($checkoutId === '') {
            return ['state' => 'none'];
        }

        try {
            $checkout = $client->findCheckout($checkoutId);
        } catch (\Throwable $e) {
            Log::warning('SumUp checkout could not be read', ['sale_id' => $sale->id, 'error' => $e->getMessage()]);

            return ['state' => 'unknown'];
        }

        if (! $checkout || ! $this->checkoutBelongsTo($sale, $checkout, $credentials)) {
            return ['state' => 'none'];
        }

        // Whatever the amount it was made for: money taken is never asked for twice.
        if (($checkout['status'] ?? null) === 'PAID') {
            $this->settleCheckout($sale, $checkout);

            return ['state' => 'paid'];
        }

        if (($checkout['status'] ?? null) !== 'PENDING') {
            return ['state' => 'none'];
        }

        $validUntil = isset($checkout['valid_until']) ? Carbon::parse($checkout['valid_until']) : null;
        $url = (string) ($checkout['hosted_checkout_url'] ?? '');

        if ($url !== ''
            && abs((float) ($checkout['amount'] ?? 0) - $amount) < 0.005
            && strtoupper((string) ($checkout['currency'] ?? '')) === $currency
            && ($validUntil === null || $validUntil->gt(Carbon::now()->addMinute()))) {
            return ['state' => 'open', 'url' => $url];
        }

        // Still PENDING but not what is owed now, or about to expire: close it before another is made.
        $client->deactivateCheckout($checkoutId);

        return ['state' => 'none'];
    }

    /**
     * When the checkout must stop being payable, or null when there is not enough of the sale's hold
     * left for one worth making.
     *
     * ReleaseTickets frees an unpaid sale once events.expire_unpaid_tickets hours have passed since
     * it was made, and an order at its shortest leg. A payment that lands after that cannot bring it
     * back - the seats or the slot may already be someone else's - so the checkout expires a minute
     * before. A ticket checkout always makes a fresh sale, so this only bites a booking, whose pay
     * step reuses the sale made when it was booked.
     */
    private function checkoutExpiresAt(Sale $sale): ?int
    {
        $now = Carbon::now();
        $expires = $now->copy()->addMinutes(self::CHECKOUT_LIFETIME_MINUTES);

        foreach ($sale->orderLegs() as $leg) {
            $hours = (int) ($leg->event->expire_unpaid_tickets ?? 0);

            if ($hours <= 0 || ! $leg->created_at) {
                continue;
            }

            $deadline = $leg->created_at->copy()->addHours($hours)->subMinute();

            if ($deadline->lt($expires)) {
                $expires = $deadline;
            }
        }

        return $expires->lt($now->copy()->addMinutes(self::SHORTEST_CHECKOUT_MINUTES))
            ? null
            : $expires->getTimestamp();
    }

    /**
     * Too little of the hold is left for a checkout worth making. As in RazorpayGateway, this is
     * the one refusal that does not keep a booking's hold: it can only get closer to its release,
     * so the booking is released now and its page offers to book again.
     */
    private function refuseTooLate(Sale $sale): NextPage
    {
        Log::info('SumUp checkout refused: too little of the hold left', ['sale_id' => $sale->id]);

        if (! $sale->event?->appointment_type_id) {
            return $this->refuseCheckout($sale, 'sumup_too_late', __('messages.sumup_checkout_failed'));
        }

        $this->releaseAbandonedSale($sale, 'sumup_too_late');

        return NextPage::at($this->appointmentManageUrl($sale))->saying('error', __('messages.sumup_too_late_to_pay'));
    }

    /**
     * What the buyer sees on SumUp's page under the amount: the event, and how many tickets.
     */
    private function description(CheckoutContext $context): string
    {
        $name = $this->clean($context->event->name ?: __('messages.tickets'), 200);
        $quantity = (int) $context->sale->orderLegs()->sum(fn (Sale $leg) => (int) $leg->saleTickets()->sum('quantity'));

        return $quantity > 0 ? $name.' - '.$quantity.' x '.__('messages.tickets') : $name;
    }

    // -------------------------------------------------------------- settlement

    /**
     * The buyer is back. Re-read the checkout this sale was sent to and act on what SumUp says it
     * is, never on the request, which carries nothing SumUp signed.
     *
     *  - PAID settles, and the buyer lands on their ticket.
     *  - PENDING lands too: the ticket says "Confirming your payment" while the webhook is on its
     *    way (awaitsConfirmation()).
     *  - FAILED or EXPIRED is the cancelled path: the checkout is deactivated so it cannot be paid
     *    afterwards, a ticket sale's seats go back and the buyer is offered to try again, and a
     *    booking keeps its hold and goes back to its own page (handleCancel()).
     *  - A checkout that cannot be read lands as PENDING would: the webhook settles it.
     */
    public function handleReturn(BuyerReturn $return, Sale $sale): NextPage
    {
        $landing = fn () => $this->purchaseLanding($sale, $sale->event, $return->isEmbed);
        $checkoutId = (string) ($sale->sumup_checkout_id ?? '');

        if ($checkoutId === '') {
            Log::info('SumUp return for a sale with no checkout', ['sale_id' => $sale->id]);

            return $landing();
        }

        foreach ($this->candidateCredentials($sale->event?->user) as $credentials) {
            $client = new SumUpClient($credentials);

            try {
                $checkout = $client->findCheckout($checkoutId);
            } catch (\Throwable $e) {
                Log::warning('SumUp return could not read the checkout', ['sale_id' => $sale->id, 'error' => $e->getMessage()]);

                return $landing();
            }

            if (! $checkout || ! $this->checkoutBelongsTo($sale, $checkout, $credentials)) {
                continue;
            }

            $status = (string) ($checkout['status'] ?? '');

            if ($status === 'PAID') {
                $this->settleCheckout($sale, $checkout);

                return $landing();
            }

            if (in_array($status, ['FAILED', 'EXPIRED'], true)) {
                Log::info('SumUp return with an unpaid checkout', ['sale_id' => $sale->id, 'status' => $status]);

                if ($status === 'FAILED') {
                    $client->deactivateCheckout($checkoutId);
                }

                return $this->handleCancel($return, $sale);
            }

            return $landing();
        }

        Log::warning('SumUp return: no account of this owner\'s holds the sale\'s checkout', ['sale_id' => $sale->id]);

        return $landing();
    }

    /**
     * SumUp's notice that a checkout changed, POSTed to the return_url the checkout was made with,
     * which names the sale. The body is a hint and nothing more: it carries no signature, so the
     * checkout it names is re-read from SumUp, and only a checkout whose reference names this sale
     * settles it. The sale's own stored checkout is read as well, so a notice with no usable id
     * still settles.
     *
     * Answers 2xx once SumUp has been asked, including for a duplicate (settle() is idempotent) and
     * for a notice about another sale's checkout; 503 when SumUp could not be asked, which earns a
     * retry; 400 for a sale this install cannot settle at all.
     */
    public function handleWebhook(WebhookNotice $notice, ?Sale $sale): WebhookAnswer
    {
        if (! $sale) {
            return WebhookAnswer::refused(400, 'missing sale');
        }

        $eventType = $notice->payload['event_type'] ?? null;

        if ($eventType !== null && $eventType !== self::WEBHOOK_EVENT) {
            // SumUp says new event types may appear and to ignore unknown ones.
            return WebhookAnswer::received();
        }

        $candidates = $this->candidateCredentials($sale->event?->user);

        if (! $candidates) {
            Log::warning('SumUp webhook for a sale whose owner has no credentials', ['sale_id' => $sale->id]);

            return WebhookAnswer::refused(400, 'not configured');
        }

        $hint = $notice->payload['id'] ?? null;
        $ids = array_values(array_unique(array_filter([
            is_string($hint) && preg_match(self::UUID_PATTERN, $hint) ? $hint : null,
            (string) ($sale->sumup_checkout_id ?? ''),
        ])));

        if ($ids === []) {
            Log::info('SumUp webhook named no checkout', ['sale_id' => $sale->id]);

            return WebhookAnswer::received();
        }

        foreach ($ids as $checkoutId) {
            foreach ($candidates as $credentials) {
                $client = new SumUpClient($credentials);

                try {
                    $checkout = $client->findCheckout($checkoutId);
                } catch (\Throwable $e) {
                    // Genuine or not, SumUp did not answer. A non-2xx earns a retry.
                    Log::warning('SumUp webhook could not read the checkout', ['sale_id' => $sale->id, 'error' => $e->getMessage()]);

                    return WebhookAnswer::refused(503, 'unconfirmed');
                }

                if (! $checkout || ! $this->checkoutBelongsTo($sale, $checkout, $credentials)) {
                    continue;
                }

                $status = (string) ($checkout['status'] ?? '');

                if ($status === 'PAID') {
                    $this->settleCheckout($sale, $checkout);
                } elseif ($status === 'EXPIRED') {
                    $this->releaseExpiredCheckout($sale);
                } else {
                    Log::info('SumUp webhook reported an unpaid checkout', ['sale_id' => $sale->id, 'status' => $status]);
                }

                return WebhookAnswer::received();
            }
        }

        Log::info('SumUp webhook named no checkout of this sale\'s', ['sale_id' => $sale->id]);

        return WebhookAnswer::received();
    }

    // ----------------------------------------------------------------- helpers

    /**
     * Cross-check SumUp's copy of the checkout against the sale, then settle.
     *
     * @param  array<string, mixed>  $checkout  as fetched from the API, not as received
     */
    private function settleCheckout(Sale $sale, array $checkout): void
    {
        if (($checkout['status'] ?? null) !== 'PAID') {
            return;
        }

        $currency = strtoupper((string) ($checkout['currency'] ?? ''));
        $eventCurrency = strtoupper((string) ($sale->event?->ticket_currency_code ?: 'USD'));

        if ($currency === '' || $currency !== $eventCurrency) {
            // The event's currency was changed while the buyer was on SumUp's page (it locks only
            // once money has settled). SumUp holds the money, so a person has to deal with it.
            Log::error('SumUp checkout currency did not match the event', ['sale_id' => $sale->id]);
            report(new \RuntimeException('SumUp payment for sale '.$sale->id.' is in '.$currency.', but the event is priced in '.$eventCurrency.' - not settled'));

            return;
        }

        $reference = $this->transactionId($checkout);
        $current = Sale::find($sale->id);

        // This payment already settled this sale, and the sale has moved on since: a refreshed
        // return, a repeated webhook, or Back to SumUp's page after a refund. settle() would read a
        // refunded or cancelled sale as released and report money with no ticket, when the money is
        // the very payment that was refunded.
        if ($current && $current->status !== 'unpaid' && $current->transaction_reference === $reference) {
            Log::info('SumUp payment already settled this sale', ['sale_id' => $sale->id, 'status' => $current->status]);

            return;
        }

        // Strict, so a sale already parked as amount_mismatch is not reconciled (and audited) again
        // on every refresh: it answers not_settleable instead.
        $outcome = $this->settlement->settle(
            $sale,
            $reference,
            isset($checkout['amount']) ? (float) $checkout['amount'] : null,
            $this->key(),
            onlyWhenUnpaid: true,
        );

        $this->recordOutcome($sale, $outcome, $reference);
    }

    /**
     * A ticket sale whose checkout can no longer be paid gives its seats back, as a cancel return
     * does. A booking is left alone: its hold has a clock of its own (ReleaseTickets), and a guest
     * who let one checkout lapse can still pay again.
     */
    private function releaseExpiredCheckout(Sale $sale): void
    {
        if ($sale->event?->appointment_type_id || $sale->status !== 'unpaid') {
            return;
        }

        Log::info('SumUp checkout expired unpaid - releasing the sale', ['sale_id' => $sale->id]);

        $this->releaseAbandonedSale($sale, 'sumup_checkout_expired');
    }

    /**
     * A valid checkout from the same account, but for a different sale, must not touch this one;
     * nor may one made under another merchant's code.
     *
     * @param  array<string, mixed>  $checkout
     * @param  array<string, mixed>  $credentials
     */
    private function checkoutBelongsTo(Sale $sale, array $checkout, array $credentials): bool
    {
        $encodedSaleId = UrlUtils::encodeId($sale->id);

        if (! str_starts_with((string) ($checkout['checkout_reference'] ?? ''), $encodedSaleId.'-')) {
            Log::warning('SumUp checkout named a different sale', ['sale_id' => $sale->id]);

            return false;
        }

        $merchantCode = (string) ($checkout['merchant_code'] ?? '');

        if ($merchantCode !== '' && ! hash_equals(strtoupper((string) $credentials['sumup_merchant_code']), strtoupper($merchantCode))) {
            Log::warning('SumUp checkout belongs to another merchant', ['sale_id' => $sale->id]);

            return false;
        }

        return true;
    }

    /**
     * The id of the successful transaction on a paid checkout, which a refund is issued against.
     * Falls back to the checkout's own id, so a paid sale always has a reference, though one a
     * refund cannot use (refundReferenceFor() still accepts it, and SumUp then answers 404, which
     * is a definite refusal).
     *
     * @param  array<string, mixed>  $checkout
     */
    private function transactionId(array $checkout): string
    {
        foreach ((array) ($checkout['transactions'] ?? []) as $transaction) {
            if (is_array($transaction) && ($transaction['status'] ?? null) === 'SUCCESSFUL' && ! empty($transaction['id'])) {
                return (string) $transaction['id'];
            }
        }

        if (! empty($checkout['transaction_id'])) {
            return (string) $checkout['transaction_id'];
        }

        return (string) ($checkout['id'] ?? '');
    }

    /**
     * Exhaustive on purpose, as in RazorpayGateway: some outcomes mean SumUp HAS the buyer's money
     * and this install cannot honour it, which a person has to act on.
     */
    private function recordOutcome(Sale $sale, string $outcome, string $reference): void
    {
        match ($outcome) {
            'released', 'deleted', 'missing' => (function () use ($sale, $outcome) {
                Log::error('SumUp payment received for a sale that can no longer be honoured', [
                    'sale_id' => $sale->id,
                    'outcome' => $outcome,
                ]);

                report(new \RuntimeException(
                    'SumUp payment received for sale '.$sale->id." that can no longer be honoured (outcome: {$outcome})"
                ));
            })(),

            // Paid already - by this payment (the return and the webhook raced), or by ANOTHER one.
            'already_paid' => (function () use ($sale, $reference) {
                $stored = (string) Sale::whereKey($sale->id)->value('transaction_reference');

                if ($stored === $reference) {
                    Log::info('SumUp payment settled', ['sale_id' => $sale->id, 'outcome' => 'already_paid']);

                    return;
                }

                // Marked paid by hand, perhaps for this very payment when its confirmation was
                // slow. Not necessarily money twice, so say what to check rather than what to refund.
                if (! preg_match(self::UUID_PATTERN, $stored)) {
                    Log::warning('SumUp payment arrived for a sale marked paid by hand', ['sale_id' => $sale->id]);

                    report(new \RuntimeException(
                        'SumUp transaction '.$reference.' arrived for sale '.$sale->id.', which had been marked paid by hand - check whether it was paid twice'
                    ));

                    return;
                }

                Log::error('SumUp took a second payment for a sale that was already paid', ['sale_id' => $sale->id]);

                report(new \RuntimeException(
                    'SumUp transaction '.$reference.' arrived for sale '.$sale->id.', which was already paid - refund it in SumUp'
                ));
            })(),

            'amount_mismatch' => Log::warning('SumUp amount mismatch - sale parked for review', [
                'sale_id' => $sale->id,
            ]),

            'not_settleable' => (function () use ($sale, $reference) {
                Log::error('SumUp took another payment for a sale awaiting review', ['sale_id' => $sale->id]);

                report(new \RuntimeException(
                    'SumUp transaction '.$reference.' arrived for sale '.$sale->id.', which is awaiting review for an earlier payment'
                ));
            })(),

            'paid' => Log::info('SumUp payment settled', ['sale_id' => $sale->id, 'outcome' => $outcome]),

            default => (function () use ($sale, $outcome) {
                Log::error('SumUp produced an unhandled settlement outcome', [
                    'sale_id' => $sale->id,
                    'outcome' => $outcome,
                ]);

                report(new \RuntimeException(
                    'SumUp produced an unhandled settlement outcome for sale '.$sale->id." (outcome: {$outcome})"
                ));
            })(),
        };
    }

    private function clean(?string $value, int $max): string
    {
        return mb_substr(trim(preg_replace('/\s+/u', ' ', (string) $value) ?? ''), 0, $max);
    }
}
