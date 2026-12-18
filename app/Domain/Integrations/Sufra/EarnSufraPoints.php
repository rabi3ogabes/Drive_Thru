<?php

declare(strict_types=1);

namespace App\Domain\Integrations\Sufra;

use App\Domain\Integrations\Exceptions\ProviderUnavailable;
use App\Domain\Ordering\Models\Order;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Str;

/**
 * Sends a picked-up order to Sufra so the guest earns shared points on what
 * they paid for the food (after every discount, before fee and tax). Network
 * and server errors are retried; Sufra's "no" is kept on the order.
 */
final class EarnSufraPoints implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public function __construct(public readonly int $orderId) {}

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [30, 120, 600, 1800];
    }

    public function handle(): void
    {
        $order = Order::withoutTenancy()->with('customer')->find($this->orderId);

        if ($order === null || $order->is_test || $order->customer === null || $order->sufra_points_earned > 0 || $order->cancelled_at !== null) {
            return;
        }

        $sufra = SufraPoints::for($order->restaurant_id);

        if ($sufra === null || $order->customer->phone === '') {
            return;
        }

        if ($order->sufra_ref === null) {
            $order->forceFill(['sufra_ref' => 'dt-'.Str::uuid()])->save();
        }

        try {
            $points = $sufra->earn((string) $order->sufra_ref, (string) $order->customer->phone, $order->subtotal_minor - $order->discount_minor, $order->customer->name);
        } catch (SufraRefused $refused) {
            $order->forceFill(['sufra_error' => Str::limit($refused->getMessage(), 120, '')])->save();

            return;
        } catch (ProviderUnavailable) {
            $order->forceFill(['sufra_error' => 'unreachable'])->save();
            $this->release($this->backoff()[min($this->attempts() - 1, 3)]);

            return;
        }

        $order->forceFill(['sufra_points_earned' => $points, 'sufra_error' => null])->save();
    }
}
