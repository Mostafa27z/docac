<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class StripeService
{
    protected string $secretKey;
    protected string $publishableKey;
    protected string $currency;
    protected ?string $webhookSecret;
    protected string $baseUrl = 'https://api.stripe.com/v1';

    public function __construct()
    {
        $this->secretKey = config('services.stripe.secret') ?? '';
        $this->publishableKey = config('services.stripe.key') ?? '';
        $this->currency = strtolower(config('services.stripe.currency', 'usd'));
        $this->webhookSecret = config('services.stripe.webhook_secret');
    }

    /**
     * Get configured publishable key.
     */
    public function getPublishableKey(): string
    {
        return $this->publishableKey;
    }

    /**
     * Get configured default currency.
     */
    public function getCurrency(): string
    {
        return $this->currency;
    }

    /**
     * Base HTTP client pre-configured with Stripe secret token.
     */
    protected function client(array $headers = [])
    {
        if (empty($this->secretKey)) {
            throw new \RuntimeException('Stripe secret key is not configured in .env or config/services.php.');
        }

        return Http::withToken($this->secretKey)
            ->withHeaders($headers)
            ->timeout(20);
    }

    /**
     * Retrieve a customer by Stripe Customer ID.
     */
    public function getCustomer(string $customerId): ?array
    {
        $response = $this->client()->get("{$this->baseUrl}/customers/{$customerId}");

        if ($response->successful()) {
            $data = $response->json();
            if (empty($data['deleted'])) {
                return $data;
            }
        }

        return null;
    }

    /**
     * Create or retrieve Stripe Customer for a given User.
     */
    public function getOrCreateCustomer(User $user): string
    {
        if (!empty($user->stripe_customer_id)) {
            $existing = $this->getCustomer($user->stripe_customer_id);
            if ($existing && !empty($existing['id'])) {
                return $existing['id'];
            }
        }

        $response = $this->client()->asForm()->post("{$this->baseUrl}/customers", [
            'email' => $user->email,
            'name' => $user->name,
            'metadata' => [
                'user_id' => (string) $user->id,
                'phone' => (string) ($user->phone ?? ''),
            ],
        ]);

        if (!$response->successful()) {
            Log::error('Stripe customer creation failed', [
                'user_id' => $user->id,
                'response' => $response->body()
            ]);
            throw new \RuntimeException('Failed to register customer in Stripe: ' . ($response->json('error.message') ?? $response->body()));
        }

        $customerId = $response->json('id');
        $user->update(['stripe_customer_id' => $customerId]);

        return $customerId;
    }

    /**
     * Create an Ephemeral Key for mobile SDKs (Flutter PaymentSheet).
     */
    public function createEphemeralKey(string $customerId, string $apiVersion = '2024-12-18.acacia'): array
    {
        $response = $this->client([
            'Stripe-Version' => $apiVersion,
        ])->asForm()->post("{$this->baseUrl}/ephemeral_keys", [
            'customer' => $customerId,
        ]);

        if (!$response->successful()) {
            Log::error('Stripe ephemeral key creation failed', [
                'customer_id' => $customerId,
                'response' => $response->body()
            ]);
            throw new \RuntimeException('Failed to create ephemeral key: ' . ($response->json('error.message') ?? $response->body()));
        }

        return $response->json();
    }

    /**
     * Create a PaymentIntent.
     */
    public function createPaymentIntent(int $amountInCents, string $customerId, string $description, array $metadata = []): array
    {
        $payload = [
            'amount' => $amountInCents,
            'currency' => $this->currency,
            'customer' => $customerId,
            'automatic_payment_methods' => [
                'enabled' => 'true',
            ],
            'description' => $description,
            'metadata' => $metadata,
        ];

        $response = $this->client()->asForm()->post("{$this->baseUrl}/payment_intents", $payload);

        if (!$response->successful()) {
            Log::error('Stripe PaymentIntent creation failed', [
                'payload' => $payload,
                'response' => $response->body()
            ]);
            throw new \RuntimeException('Failed to create PaymentIntent: ' . ($response->json('error.message') ?? $response->body()));
        }

        return $response->json();
    }

    /**
     * Retrieve a PaymentIntent by ID.
     */
    public function retrievePaymentIntent(string $paymentIntentId): array
    {
        $response = $this->client()->get("{$this->baseUrl}/payment_intents/{$paymentIntentId}");

        if (!$response->successful()) {
            Log::error('Stripe PaymentIntent retrieval failed', [
                'payment_intent_id' => $paymentIntentId,
                'response' => $response->body()
            ]);
            throw new \RuntimeException('Failed to retrieve PaymentIntent: ' . ($response->json('error.message') ?? $response->body()));
        }

        return $response->json();
    }

    /**
     * Verify Stripe Webhook Signature with HMAC-SHA256.
     */
    public function verifyWebhookSignature(string $payload, ?string $sigHeader, ?string $secret = null, int $tolerance = 300): bool
    {
        $signingSecret = $secret ?: $this->webhookSecret;

        // If no secret configured, allow payload for local/staging testing
        if (empty($signingSecret) || empty($sigHeader)) {
            return true;
        }

        $items = explode(',', $sigHeader);
        $timestamp = null;
        $signatures = [];

        foreach ($items as $item) {
            $parts = explode('=', trim($item), 2);
            if (count($parts) === 2) {
                if ($parts[0] === 't') {
                    $timestamp = $parts[1];
                } elseif ($parts[0] === 'v1') {
                    $signatures[] = $parts[1];
                }
            }
        }

        if (!$timestamp || empty($signatures)) {
            return false;
        }

        if ($tolerance > 0 && abs(time() - (int) $timestamp) > $tolerance) {
            return false;
        }

        $signedPayload = $timestamp . '.' . $payload;
        $expectedSignature = hash_hmac('sha256', $signedPayload, $signingSecret);

        foreach ($signatures as $sig) {
            if (hash_equals($expectedSignature, $sig)) {
                return true;
            }
        }

        return false;
    }
}
