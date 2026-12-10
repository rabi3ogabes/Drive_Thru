<?php

declare(strict_types=1);

namespace App\Domain\Testing;

use App\Domain\Feedback\Actions\RateOrder;
use App\Domain\Ordering\Enums\OrderStatus;
use App\Domain\Ordering\Enums\PaymentStatus;
use App\Domain\Ordering\Models\Order;
use App\Domain\Ordering\Operations\Operator;
use App\Domain\Ordering\Operations\OrderDesk;
use Carbon\CarbonImmutable;

/**
 * Moves a test order to its next step when that step's time has come since
 * the last change, through the real order desk as the test-mode operator.
 * Times run from the order's own timestamps, so a step a person already took
 * is simply where the automation carries on from.
 */
final class Stagehand
{
    /** Minutes from received to preparing, ready to the car arriving, and arriving to handover. */
    public const START_AFTER = 1;

    public const ARRIVE_AFTER = 1;

    public const HAND_OVER_AFTER = 1;

    /** The shortest prep the automation waits for, whatever the branch average. */
    public const MIN_PREP = 5;

    public function __construct(private readonly OrderDesk $desk, private readonly RateOrder $rate) {}

    public function advance(Order $order): void
    {
        $now = CarbonImmutable::now();
        $operator = Operator::testMode($order->restaurant_id);

        match ($order->status) {
            OrderStatus::Received => $this->after($order->received_at, self::START_AFTER, $now)
                && $this->desk->advance($operator, $order),
            OrderStatus::Preparing => $this->after($order->preparing_at ?? $order->received_at, max(self::MIN_PREP, (int) $order->branch->avg_prep_minutes), $now)
                && $this->desk->advance($operator, $order),
            OrderStatus::Ready => $this->handOver($order, $operator, $now),
            default => null,
        };
    }

    private function handOver(Order $order, Operator $operator, CarbonImmutable $now): void
    {
        if ($order->arrived_at === null) {
            if ($this->after($order->ready_at, self::ARRIVE_AFTER, $now)) {
                $this->desk->markArrived($operator, $order);
            }

            return;
        }

        if (! $this->after($order->arrived_at, self::HAND_OVER_AFTER, $now)) {
            return;
        }

        if ($order->payment_status !== PaymentStatus::Paid) {
            $order = $this->desk->collectPayment($operator, $order, 'cash');
        }

        $order = $this->desk->complete($operator, $order);

        // One order in three leaves a good rating, as real guests sometimes do.
        if ($order->id % 3 === 0 && $order->customer !== null) {
            $this->rate->handle($order, $order->customer, random_int(4, 5), [], null);
        }
    }

    private function after(?CarbonImmutable $from, int $minutes, CarbonImmutable $now): bool
    {
        return $from !== null && $from->addMinutes($minutes)->lessThanOrEqualTo($now);
    }
}
