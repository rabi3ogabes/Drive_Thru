<?php

declare(strict_types=1);

namespace App\Domain\Integrations\Sufra;

use App\Domain\Integrations\Enums\IntegrationKind;
use App\Domain\Integrations\Exceptions\ProviderUnavailable;
use App\Domain\Integrations\Models\Integration;
use App\Domain\Integrations\ProviderClient;
use App\Domain\Integrations\Webhooks\SafeUrl;
use App\Domain\Integrations\Webhooks\WebhookSignature;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * The group's shared points at Sufra, by the guest's phone. Sufra keeps the
 * balance and its rules; we only ask. Every call is signed with the
 * partner secret (X-Sufra-Signature, the same HMAC scheme as our webhooks)
 * and carries the order's own reference, so a retry never counts twice.
 * The phone goes to Sufra only, never to webhooks or the POS.
 */
final class SufraPoints
{
    public const NAME = 'sufra';

    public const SIGNATURE_HEADER = 'X-Sufra-Signature';

    public const KEY_HEADER = 'X-Sufra-Partner';

    /** A balance is asked for again after this long (checkout re-renders often). */
    private const QUOTE_SECONDS = 60;

    public function __construct(
        private readonly Integration $integration,
        private readonly ProviderClient $client,
        private readonly SafeUrl $safeUrl,
    ) {}

    /** The restaurant's switched-on Sufra connection, if any. */
    public static function for(int $restaurantId): ?self
    {
        $integration = Integration::withoutTenancy()
            ->where('restaurant_id', $restaurantId)
            ->where('kind', IntegrationKind::Loyalty->value)
            ->where('provider', self::NAME)
            ->where('is_enabled', true)
            ->first();

        return $integration === null ? null : app()->make(self::class, ['integration' => $integration]);
    }

    /**
     * What the guest has at Sufra and may use on an order of this amount, or
     * null when Sufra can't answer right now (checkout simply hides it).
     *
     * @return ?array{member: bool, balance: int, point_value: int, min_redeem_points: int, max_redeem_points: int, currency: string}
     */
    public function balance(string $phone, int $subtotalMinor): ?array
    {
        $key = $this->phoneKey($phone).':v'.(int) Cache::get($this->phoneKey($phone).':v', 0).':'.$subtotalMinor;
        $cached = Cache::get($key);

        if (is_array($cached)) {
            /** @var array{member: bool, balance: int, point_value: int, min_redeem_points: int, max_redeem_points: int, currency: string} $cached */
            return $cached;
        }

        try {
            $data = $this->post('balance', ['phone' => $phone, 'subtotal' => max(0, $subtotalMinor)], 6);
        } catch (SufraRefused|ProviderUnavailable) {
            return null;
        }

        $quote = [
            'member' => (bool) ($data['member'] ?? false),
            'balance' => max(0, (int) ($data['balance'] ?? 0)),
            'point_value' => max(0, (int) ($data['point_value'] ?? 0)),
            'min_redeem_points' => max(0, (int) ($data['min_redeem_points'] ?? 0)),
            'max_redeem_points' => max(0, (int) ($data['max_redeem_points'] ?? 0)),
            'currency' => strtoupper((string) ($data['currency'] ?? '')),
        ];
        Cache::put($key, $quote, self::QUOTE_SECONDS);

        return $quote;
    }

    /**
     * Points for an order the guest drove off with; a phone Sufra doesn't
     * know yet gets an account there.
     *
     * @throws SufraRefused|ProviderUnavailable
     */
    public function earn(string $ref, string $phone, int $subtotalMinor, ?string $name): int
    {
        $data = $this->post('earn', array_filter([
            'ref' => $ref, 'phone' => $phone, 'subtotal' => max(0, $subtotalMinor), 'name' => $name !== null && trim($name) !== '' ? trim($name) : null,
        ], fn ($v): bool => $v !== null));

        return (int) ($data['points'] ?? 0);
    }

    /**
     * Spends points on an order; Sufra checks the limits again.
     *
     * @return array{points: int, discount: int}
     *
     * @throws SufraRefused|ProviderUnavailable
     */
    public function redeem(string $ref, string $phone, int $points, int $subtotalMinor): array
    {
        $data = $this->post('redeem', ['ref' => $ref, 'phone' => $phone, 'points' => $points, 'subtotal' => max(0, $subtotalMinor)], 8);
        $this->forgetQuotes($phone);

        return ['points' => (int) ($data['points'] ?? 0), 'discount' => (int) ($data['discount'] ?? 0)];
    }

    /**
     * Undoes everything an order did at Sufra: gives back what it used,
     * takes back what it earned. Safe to send twice.
     *
     * @throws SufraRefused|ProviderUnavailable
     */
    public function reverse(string $ref, string $reason): void
    {
        $this->post('reverse', ['ref' => $ref, 'reason' => Str::limit($reason, 150, '')]);
    }

    /** Keys and address work: Sufra answers a signed balance call. */
    public function verifyConnection(): bool
    {
        try {
            $this->post('balance', ['phone' => '+97400000000'], 6);

            return true;
        } catch (SufraRefused|ProviderUnavailable) {
            return false;
        }
    }

    public function integration(): Integration
    {
        return $this->integration;
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     *
     * @throws SufraRefused|ProviderUnavailable
     */
    private function post(string $action, array $body, int $timeout = 15): array
    {
        $base = rtrim((string) $this->integration->credential('url'), '/');
        $key = (string) $this->integration->credential('partner_key');
        $secret = (string) $this->integration->credential('secret');

        if ($base === '' || $key === '' || $secret === '' || ! $this->safeUrl->allows($base.'/'.$action)) {
            throw new SufraRefused(0, 'not_configured');
        }

        $json = (string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $response = $this->client->call('sufra', $action, $this->integration->restaurant_id, fn (PendingRequest $http) => $http
            ->withoutRedirecting()
            ->withHeaders([
                'User-Agent' => 'DriveThruPlus-Sufra/1.0',
                self::KEY_HEADER => $key,
                self::SIGNATURE_HEADER => WebhookSignature::header($secret, $json, now()->getTimestamp()),
            ])
            ->accept('application/json')
            ->withBody($json, 'application/json')
            ->post($base.'/'.$action), $timeout);

        if ($response->serverError()) {
            throw ProviderUnavailable::because('sufra', 'HTTP '.$response->status());
        }

        if (! $response->successful()) {
            $errors = $response->json('errors');
            $first = is_array($errors) ? collect($errors)->flatten()->first() : null;

            throw new SufraRefused($response->status(), is_string($first) ? $first : (string) ($response->json('message') ?? 'HTTP '.$response->status()));
        }

        $data = $response->json('data');

        return is_array($data) ? $data : [];
    }

    /** A spend changes the balance: the guest's next checkout asks again. */
    private function forgetQuotes(string $phone): void
    {
        Cache::forever($this->phoneKey($phone).':v', (int) Cache::get($this->phoneKey($phone).':v', 0) + 1);
    }

    private function phoneKey(string $phone): string
    {
        return 'sufra:balance:'.$this->integration->id.':'.sha1($phone);
    }
}
