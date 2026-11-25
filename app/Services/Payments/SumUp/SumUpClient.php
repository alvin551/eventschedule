<?php

namespace App\Services\Payments\SumUp;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * SumUp's REST API, for the calls SumUpGateway makes.
 *
 * Built from a RESOLVED credential set, never from config() directly, for the same reason as
 * RazorpayClient: credentialsFor() is all-or-nothing, and a client reaching for config() itself could
 * pair one account's key with another's merchant code.
 *
 * Two API generations are in play, and both paths live here so a change at SumUp is one edit:
 * checkouts are v0.1 (`/v0.1/checkouts`), refunds are v1.0 (`/v1.0/merchants/{code}/payments/...`).
 * The older `/v0.1/me/refund/{id}` the integration spec named is no longer in SumUp's reference.
 *
 * Read calls that feed a buyer-facing decision throw on "could not ask" (a timeout, a 5xx, a 429) and
 * answer null only when SumUp ANSWERED that there is nothing (a 404), because a caller deciding
 * whether a checkout can still be paid must not read "could not ask" as "there is none".
 */
class SumUpClient
{
    public const BASE_URL = 'https://api.sumup.com';

    /** @param  array<string, mixed>  $credentials */
    public function __construct(private array $credentials) {}

    public function merchantCode(): string
    {
        return (string) ($this->credentials['sumup_merchant_code'] ?? '');
    }

    /**
     * Create a hosted checkout and return it, or null if SumUp refused or was unreachable.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>|null
     */
    public function createCheckout(array $payload): ?array
    {
        try {
            $response = $this->http()->post(self::BASE_URL.'/v0.1/checkouts', $payload);
        } catch (\Throwable $e) {
            Log::warning('SumUp checkout request failed', ['error' => $e->getMessage()]);

            return null;
        }

        if (! $response->successful()) {
            Log::warning('SumUp refused the checkout', [
                'status' => $response->status(),
                'error_code' => $response->json('error_code'),
                'message' => $response->json('message'),
            ]);

            return null;
        }

        return (array) $response->json();
    }

    /**
     * The checkout, or null when SumUp answers that there is none (a 4xx other than 429). Throws when
     * SumUp could not be asked, so a settlement path can tell "not paid" from "could not check".
     *
     * @return array<string, mixed>|null
     */
    public function findCheckout(string $id): ?array
    {
        $response = $this->http()->get(self::BASE_URL.'/v0.1/checkouts/'.rawurlencode($id));

        if ($response->successful()) {
            return (array) $response->json();
        }

        if ($response->clientError() && $response->status() !== 429) {
            return null;
        }

        throw new RequestException($response);
    }

    /**
     * Deactivate a checkout nobody should pay any more. Best effort: a checkout already processed
     * answers 409, and one past its validity has nothing left to deactivate.
     */
    public function deactivateCheckout(string $id): void
    {
        try {
            $this->http()->delete(self::BASE_URL.'/v0.1/checkouts/'.rawurlencode($id));
        } catch (\Throwable $e) {
            Log::info('SumUp checkout could not be deactivated', ['checkout_id' => $id, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Refund $amountMinor of a transaction (null = the whole of it). Throws on anything but a 2xx:
     * SaleRefundService needs to tell a definite refusal from an unknown outcome.
     *
     * SumUp's refund response carries no id of its own, so there is nothing to return; the caller
     * records the transaction it was issued against.
     */
    public function refund(string $transactionId, ?int $amountMinor): void
    {
        $url = self::BASE_URL.'/v1.0/merchants/'.rawurlencode($this->merchantCode())
            .'/payments/'.rawurlencode($transactionId).'/refunds';

        // A full refund is an EMPTY OBJECT, `{}`: SumUp validates the body as an object and answers a
        // bare `[]` (what an empty PHP array encodes to) with 400 Bad Request. Found on the first live
        // refund, which the faked tests could not see.
        $body = $amountMinor === null ? new \stdClass : ['amount' => $amountMinor];

        $response = $this->http()->post($url, $body);
        $response->throw();
    }

    private function http(): PendingRequest
    {
        return Http::withToken((string) ($this->credentials['sumup_api_key'] ?? ''))
            ->acceptJson()->asJson()->timeout(20)->connectTimeout(10);
    }
}
