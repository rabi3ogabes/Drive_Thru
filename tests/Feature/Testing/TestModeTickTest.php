<?php

use App\Domain\Branches\Models\Branch;
use App\Domain\Branches\Models\BranchHour;
use App\Domain\Menu\Models\Product;
use App\Domain\Ordering\BranchPulse;
use App\Domain\Ordering\Enums\OrderStatus;
use App\Domain\Ordering\Enums\PaymentStatus;
use App\Domain\Ordering\Models\Order;
use App\Domain\Ordering\Operations\Operator;
use App\Domain\Ordering\Operations\OrderDesk;
use App\Domain\Services\Models\RestaurantService;
use App\Domain\Tenancy\Models\Restaurant;
use App\Domain\Testing\TestMode;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/../../Support/PassHelpers.php';

/** A branch open all day with one orderable item, in test mode. */
function tickBranch(?Restaurant $restaurant = null, bool $open = true): Branch
{
    $branch = passBranch($restaurant);
    // Open all day, or (closed) only on Mondays early morning; the tests run on a Thursday.
    foreach ($open ? range(0, 6) : [1] as $day) {
        BranchHour::withoutTenancy()->create(['restaurant_id' => $branch->restaurant_id, 'branch_id' => $branch->id, 'weekday' => $day, 'opens_at' => $open ? '00:00' : '05:00', 'closes_at' => $open ? '00:00' : '06:00']);
    }
    Product::factory()->create(['restaurant_id' => $branch->restaurant_id, 'price_minor' => 1500, 'is_available' => true, 'name' => ['en' => 'Karak', 'ar' => 'كرك']]);
    app(TestMode::class)->start($branch->restaurant, $branch, User::factory()->superAdmin()->create());

    return $branch;
}

function tickAt(string $time): void
{
    CarbonImmutable::setTestNow(CarbonImmutable::parse($time, 'UTC'));
    test()->artisan('test-mode:tick')->assertSuccessful();
}

function testOrders(Branch $branch)
{
    return Order::withoutTenancy()->with('customer')->where('branch_id', $branch->id)->where('is_test', true)->orderBy('id')->get();
}

beforeEach(fn () => CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-10 08:00:00', 'UTC')));
afterEach(fn () => CarbonImmutable::setTestNow());

it('places a test order at once and then every 5 minutes, not sooner', function () {
    $branch = tickBranch();

    tickAt('2026-12-10 08:00:30');
    expect(testOrders($branch))->toHaveCount(1);

    tickAt('2026-12-10 08:04:30');
    expect(testOrders($branch))->toHaveCount(1);

    tickAt('2026-12-10 08:05:30');
    expect(testOrders($branch))->toHaveCount(2)
        ->and(testOrders($branch)->first()->customer->is_test)->toBeTrue()
        ->and(testOrders($branch)->first()->customer->phone)->toStartWith('+9741000');
});

it('waits while the branch is closed', function () {
    $branch = tickBranch(open: false);

    tickAt('2026-12-10 08:00:30');

    expect(testOrders($branch))->toHaveCount(0);
});

it('places a single order after a long gap, not a burst', function () {
    $branch = tickBranch();
    tickAt('2026-12-10 08:00:30');

    tickAt('2026-12-10 09:01:00');

    expect(testOrders($branch))->toHaveCount(2);
});

it('takes each order through every step to pickup, as the system', function () {
    $branch = tickBranch();

    foreach (range(0, 15) as $minute) {
        tickAt('2026-12-10 08:'.str_pad((string) $minute, 2, '0', STR_PAD_LEFT).':30');
    }

    $first = testOrders($branch)->first()->fresh();
    $steps = DB::table('order_status_history')->where('order_id', $first->id)->orderBy('id')->pluck('to')->all();

    expect($first->status)->toBe(OrderStatus::PickedUp)
        ->and($first->payment_status)->toBe(PaymentStatus::Paid)
        ->and($first->arrived_at)->not->toBeNull()
        ->and($steps)->toContain('received', 'preparing', 'ready', 'picked_up')
        ->and(DB::table('order_status_history')->where('order_id', $first->id)->where('to', 'preparing')->value('actor_type'))->toBe('system');
});

it('carries on from wherever staff left an order', function () {
    $branch = tickBranch();
    tickAt('2026-12-10 08:00:30');
    $order = testOrders($branch)->first();

    $staff = Operator::staff(ownerOf($branch->restaurant), $branch->restaurant_id);
    app(OrderDesk::class)->advance($staff, $order->fresh());           // preparing
    app(OrderDesk::class)->advance($staff, $order->fresh());           // ready

    foreach (range(1, 6) as $minute) {
        tickAt('2026-12-10 08:0'.$minute.':45');
    }

    expect($order->fresh()->status)->toBe(OrderStatus::PickedUp);
});

it('records completed test orders in the day\'s sales', function () {
    $branch = tickBranch();
    foreach (range(0, 15) as $minute) {
        tickAt('2026-12-10 08:'.str_pad((string) $minute, 2, '0', STR_PAD_LEFT).':30');
    }

    $picked = testOrders($branch)->where('status', OrderStatus::PickedUp);

    expect($picked)->not->toBeEmpty()
        ->and(app(BranchPulse::class)->of($branch->fresh())['sales_today'])->toBeGreaterThanOrEqual((int) $picked->sum('total_minor'));
});

it('keeps each restaurant to its own test orders, and leaves others alone', function () {
    $one = tickBranch();
    $two = tickBranch(restaurant(['en' => 'Two', 'ar' => 'اثنان'], slug: 'two'));
    $off = passBranch(restaurant(['en' => 'Off', 'ar' => 'مغلق'], slug: 'off'));
    $real = passOrder($off);

    tickAt('2026-12-10 08:00:30');

    expect(testOrders($one))->toHaveCount(1)
        ->and(testOrders($two))->toHaveCount(1)
        ->and(Order::withoutTenancy()->where('restaurant_id', $off->restaurant_id)->where('is_test', true)->count())->toBe(0)
        ->and($real->fresh()->status)->toBe(OrderStatus::Received);
});

it('pauses when the restaurant\'s Drive-Thru service is switched off', function () {
    $branch = tickBranch();
    RestaurantService::withoutTenancy()->where('restaurant_id', $branch->restaurant_id)->where('service', 'drive_thru')->update(['status' => 'ended']);

    tickAt('2026-12-10 08:00:30');

    expect(testOrders($branch))->toHaveCount(0);
});
