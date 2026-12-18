<?php

declare(strict_types=1);

namespace App\Domain\Integrations\Sufra;

use App\Domain\Ordering\Enums\OrderStatus;
use App\Domain\Ordering\Events\OrderStatusChanged;
use App\Domain\Ordering\Models\Order;
use App\Domain\Ordering\Models\Payment;
use App\Domain\Payments\Events\PaymentRefunded;
use App\Domain\Payments\Models\Refund;

/**
 * Keeps Sufra's shared points in step with the order: earned when the guest
 * drives off, undone when the order is cancelled or fully refunded. A
 * partial refund leaves the Sufra points as they are. Test orders never
 * reach Sufra.
 */
final class SyncSufraPoints
{
    public function handle(OrderStatusChanged $event): void
    {
        $order = $event->order;

        if ($order->is_test) {
            return;
        }

        if ($event->to === OrderStatus::PickedUp && SufraPoints::for($order->restaurant_id) !== null) {
            EarnSufraPoints::dispatch($order->id)->afterCommit();
        }

        if ($event->to === OrderStatus::Cancelled && $order->sufra_ref !== null) {
            ReverseSufraPoints::dispatch($order->restaurant_id, $order->sufra_ref, 'Order '.$order->number.' cancelled', $order->id)->afterCommit();
        }
    }

    public function refunded(PaymentRefunded $event): void
    {
        if ($event->refund->status !== Refund::SUCCEEDED) {
            return;
        }

        $payment = Payment::withoutTenancy()->find($event->refund->payment_id);
        $order = $payment === null ? null : Order::withoutTenancy()->find($payment->order_id);

        if ($payment === null || $order === null || $order->is_test || $order->sufra_ref === null || $payment->fresh()?->refundableMinor() !== 0) {
            return;
        }

        ReverseSufraPoints::dispatch($order->restaurant_id, $order->sufra_ref, 'Order '.$order->number.' refunded', $order->id)->afterCommit();
    }
}
