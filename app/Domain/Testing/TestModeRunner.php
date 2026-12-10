<?php

declare(strict_types=1);

namespace App\Domain\Testing;

use App\Domain\Branches\BranchSchedule;
use App\Domain\Branches\Enums\BranchState;
use App\Domain\Branches\Models\Branch;
use App\Domain\Ordering\Enums\OrderStatus;
use App\Domain\Ordering\Models\Order;
use App\Domain\Services\Enums\Service;
use App\Domain\Tenancy\Models\Restaurant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * One minute of test mode for one restaurant: a new test order every
 * TestMode::EVERY_MINUTES while its branch is open (never a catch-up burst),
 * then every open test order moves on if its next step is due.
 *
 * The new order is placed under the same restaurant lock that TestMode::stop
 * takes, after reading the switch again: an order is never placed for a
 * restaurant whose test mode was just switched off. Nothing is announced
 * (POS, webhooks, printers) until that transaction commits.
 */
final class TestModeRunner
{
    public function __construct(
        private readonly TestGuests $guests,
        private readonly TestOrderMaker $maker,
        private readonly Stagehand $stagehand,
        private readonly BranchSchedule $schedule,
    ) {}

    public function run(Restaurant $restaurant): void
    {
        $now = CarbonImmutable::now();

        DB::transaction(function () use ($restaurant, $now): void {
            $current = Restaurant::withoutGlobalScopes()->whereKey($restaurant->id)->lockForUpdate()->first();

            if ($current === null || $current->test_mode_started_at === null || $current->test_mode_branch_id === null) {
                return;
            }

            $due = $current->test_mode_last_order_at === null
                || $current->test_mode_last_order_at->addMinutes(TestMode::EVERY_MINUTES)->lessThanOrEqualTo($now);

            if (! $due || ! $current->hasService(Service::DriveThru)) {
                return;
            }

            $branch = Branch::withoutTenancy()->with('restaurant')->find($current->test_mode_branch_id);

            if ($branch === null || ! in_array($this->schedule->state($branch), [BranchState::Open, BranchState::Busy], true)) {
                return;
            }

            try {
                $guest = $this->guests->pick($current);

                if ($guest !== null) {
                    $this->maker->make($branch, $guest);
                } else {
                    Log::info('Test mode has no free test number for this restaurant', ['restaurant' => $current->id]);
                }
            } catch (Throwable $e) {
                Log::warning('Test mode could not place an order', ['restaurant' => $current->id, 'error' => $e->getMessage()]);
            }

            // Counted even when the order failed, so a broken menu never retries every minute.
            $current->forceFill(['test_mode_last_order_at' => $now])->save();
        });

        Order::withoutTenancy()
            ->with('branch', 'customer')
            ->where('restaurant_id', $restaurant->id)
            ->where('is_test', true)
            ->whereIn('status', [OrderStatus::Received->value, OrderStatus::Preparing->value, OrderStatus::Ready->value])
            ->each(function (Order $order): void {
                try {
                    $this->stagehand->advance($order);
                } catch (Throwable $e) {
                    Log::warning('Test mode could not move an order', ['order' => $order->id, 'error' => $e->getMessage()]);
                }
            });
    }
}
