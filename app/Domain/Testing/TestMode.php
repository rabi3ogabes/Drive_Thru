<?php

declare(strict_types=1);

namespace App\Domain\Testing;

use App\Domain\Branches\Models\Branch;
use App\Domain\Customers\Models\Customer;
use App\Domain\Menu\Models\Product;
use App\Domain\Ordering\Models\Order;
use App\Domain\Promotions\Models\Coupon;
use App\Domain\Promotions\Models\Promotion;
use App\Domain\Promotions\Models\Redemption;
use App\Domain\Services\Enums\Service;
use App\Domain\Tenancy\Models\Restaurant;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Test mode for one restaurant, switched by the platform team: while it is on,
 * a test guest orders at the chosen branch every few minutes and the order runs
 * through the real flow (see TestModeTick). Switching it off deletes every test
 * order and test guest; the database cascades take their items, history,
 * payments, ratings, loyalty and the rest. Real rows are never touched.
 */
final class TestMode
{
    /** A new test order this often, while the branch is open. */
    public const EVERY_MINUTES = 5;

    public function isOn(Restaurant $restaurant): bool
    {
        return $restaurant->test_mode_started_at !== null;
    }

    /** @throws DomainException when the branch is not the restaurant's or has nothing to order */
    public function start(Restaurant $restaurant, Branch $branch, User $actor): void
    {
        if ($branch->restaurant_id !== $restaurant->id) {
            throw new DomainException(__('testing.errors.branch'));
        }

        if (! $restaurant->hasService(Service::DriveThru)) {
            throw new DomainException(__('testing.errors.no_drive_thru'));
        }

        if (! Product::withoutTenancy()->where('restaurant_id', $restaurant->id)->where('is_available', true)->exists()) {
            throw new DomainException(__('testing.errors.no_products'));
        }

        $restaurant->forceFill([
            'test_mode_started_at' => now(),
            'test_mode_branch_id' => $branch->id,
            'test_mode_last_order_at' => null,
        ])->save();

        activity()->performedOn($restaurant)->causedBy($actor)->event('test_mode.started')
            ->withProperties(['branch' => $branch->code])->log('Test mode started');
    }

    /**
     * Switches test mode off and deletes the test data.
     *
     * @return array{orders: int, guests: int}
     */
    public function stop(Restaurant $restaurant, User $actor): array
    {
        $counts = DB::transaction(function () use ($restaurant): array {
            // Same lock as the tick: a tick that is placing an order finishes first, the next one sees test mode off.
            Restaurant::withoutGlobalScopes()->whereKey($restaurant->id)->lockForUpdate()->first();

            $this->returnPromotionUses($restaurant);

            $orders = 0;
            Order::withoutTenancy()->where('restaurant_id', $restaurant->id)->where('is_test', true)
                ->select('id')->chunkById(200, function ($chunk) use (&$orders): void {
                    $orders += Order::withoutTenancy()->whereKey($chunk->modelKeys())->delete();
                });

            $guests = Customer::withoutTenancy()->where('restaurant_id', $restaurant->id)->where('is_test', true)->delete();

            $restaurant->forceFill([
                'test_mode_started_at' => null,
                'test_mode_branch_id' => null,
                'test_mode_last_order_at' => null,
            ])->save();

            return ['orders' => $orders, 'guests' => $guests];
        });

        activity()->performedOn($restaurant)->causedBy($actor)->event('test_mode.stopped')
            ->withProperties($counts)->log('Test mode stopped and test data deleted');

        return $counts;
    }

    /** @return array{orders: int, guests: int} */
    public function counts(Restaurant $restaurant): array
    {
        return [
            'orders' => Order::withoutTenancy()->where('restaurant_id', $restaurant->id)->where('is_test', true)->count(),
            'guests' => Customer::withoutTenancy()->where('restaurant_id', $restaurant->id)->where('is_test', true)->count(),
        ];
    }

    /** Promotion and coupon uses taken by test orders go back, so real guests keep limited offers. */
    private function returnPromotionUses(Restaurant $restaurant): void
    {
        Redemption::withoutTenancy()
            ->where('restaurant_id', $restaurant->id)
            ->whereNull('released_at')
            ->whereIn('order_id', Order::withoutTenancy()->where('restaurant_id', $restaurant->id)->where('is_test', true)->select('id'))
            ->get(['id', 'promotion_id', 'coupon_id'])
            ->each(function (Redemption $redemption): void {
                Promotion::withoutTenancy()->whereKey($redemption->promotion_id)->where('used_count', '>', 0)->decrement('used_count');

                if ($redemption->coupon_id !== null) {
                    Coupon::withoutTenancy()->whereKey($redemption->coupon_id)->where('used_count', '>', 0)->decrement('used_count');
                }
            });
    }
}
