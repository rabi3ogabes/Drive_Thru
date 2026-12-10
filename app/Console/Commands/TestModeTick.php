<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Branches\BranchSchedule;
use App\Domain\Branches\Enums\BranchState;
use App\Domain\Branches\Models\Branch;
use App\Domain\Ordering\Enums\OrderStatus;
use App\Domain\Ordering\Models\Order;
use App\Domain\Services\Enums\Service;
use App\Domain\Tenancy\Models\Restaurant;
use App\Domain\Testing\Stagehand;
use App\Domain\Testing\TestGuests;
use App\Domain\Testing\TestMode;
use App\Domain\Testing\TestOrderMaker;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Runs every minute: for each restaurant in test mode, a new test order every
 * TestMode::EVERY_MINUTES while its branch is open (never a catch-up burst),
 * then every open test order is moved on if its next step is due. A failure is
 * logged and skipped; it never stops the restaurant's real work.
 */
final class TestModeTick extends Command
{
    protected $signature = 'test-mode:tick';

    protected $description = 'Place and move test orders for restaurants in test mode';

    public function handle(TestGuests $guests, TestOrderMaker $maker, Stagehand $stagehand, BranchSchedule $schedule): int
    {
        $now = CarbonImmutable::now();

        Restaurant::withoutGlobalScopes()->whereNotNull('test_mode_started_at')->each(function (Restaurant $restaurant) use ($guests, $maker, $stagehand, $schedule, $now): void {
            $branch = $restaurant->test_mode_branch_id === null ? null
                : Branch::withoutTenancy()->with('restaurant')->find($restaurant->test_mode_branch_id);

            if ($branch === null) {
                return;
            }

            $due = $restaurant->test_mode_last_order_at === null
                || $restaurant->test_mode_last_order_at->addMinutes(TestMode::EVERY_MINUTES)->lessThanOrEqualTo($now);

            if ($due && $restaurant->hasService(Service::DriveThru) && in_array($schedule->state($branch), [BranchState::Open, BranchState::Busy], true)) {
                try {
                    $maker->make($branch, $guests->pick($restaurant));
                } catch (Throwable $e) {
                    Log::warning('Test mode could not place an order', ['restaurant' => $restaurant->id, 'error' => $e->getMessage()]);
                }

                // Counted even when the order failed, so a broken menu never retries every minute.
                $restaurant->forceFill(['test_mode_last_order_at' => $now])->save();
            }

            Order::withoutTenancy()
                ->with('branch', 'customer')
                ->where('restaurant_id', $restaurant->id)
                ->where('is_test', true)
                ->whereIn('status', [OrderStatus::Received->value, OrderStatus::Preparing->value, OrderStatus::Ready->value])
                ->each(function (Order $order) use ($stagehand): void {
                    try {
                        $stagehand->advance($order);
                    } catch (Throwable $e) {
                        Log::warning('Test mode could not move an order', ['order' => $order->id, 'error' => $e->getMessage()]);
                    }
                });
        });

        return self::SUCCESS;
    }
}
