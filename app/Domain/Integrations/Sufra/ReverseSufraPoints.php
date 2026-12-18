<?php

declare(strict_types=1);

namespace App\Domain\Integrations\Sufra;

use App\Domain\Integrations\Exceptions\ProviderUnavailable;
use App\Domain\Ordering\Models\Order;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Undoes an order at Sufra (cancelled, fully refunded, or never placed after
 * its points were spent): the points it used come back, the points it earned
 * go. Retried until Sufra answers; repeating it changes nothing.
 */
final class ReverseSufraPoints implements ShouldQueue
{
    use Queueable;

    public int $tries = 8;

    public function __construct(
        public readonly int $restaurantId,
        public readonly string $ref,
        public readonly string $reason,
        public readonly ?int $orderId = null,
    ) {}

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [30, 120, 600, 1800, 3600];
    }

    public function handle(): void
    {
        $sufra = SufraPoints::for($this->restaurantId);

        if ($sufra === null) {
            return;
        }

        try {
            $sufra->reverse($this->ref, $this->reason);
        } catch (SufraRefused) {
            return;
        } catch (ProviderUnavailable) {
            $this->release($this->backoff()[min($this->attempts() - 1, 4)]);

            return;
        }

        if ($this->orderId !== null) {
            Order::withoutTenancy()->whereKey($this->orderId)->update(['sufra_points_earned' => 0, 'sufra_error' => null]);
        }
    }
}
