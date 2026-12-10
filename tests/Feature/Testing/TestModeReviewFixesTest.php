<?php

use App\Domain\Branches\Models\Branch;
use App\Domain\Branches\Models\BranchHour;
use App\Domain\Customers\Models\Customer;
use App\Domain\Integrations\Actions\SaveWebhookEndpoint;
use App\Domain\Integrations\Enums\IntegrationKind;
use App\Domain\Integrations\Models\Integration;
use App\Domain\Menu\Models\BranchProduct;
use App\Domain\Menu\Models\Product;
use App\Domain\Ordering\Enums\OrderStatus;
use App\Domain\Ordering\Events\OrderStatusChanged;
use App\Domain\Ordering\Models\Order;
use App\Domain\Printing\Jobs\PrintOrderJob;
use App\Domain\Printing\Listeners\AutoPrintKitchenTicket;
use App\Domain\Promotions\Enums\PromotionType;
use App\Domain\Promotions\Models\Promotion;
use App\Domain\Tenancy\Models\Restaurant;
use App\Domain\Tenancy\TenantContext;
use App\Domain\Testing\TestGuests;
use App\Domain\Testing\TestMode;
use App\Domain\Testing\TestModeRunner;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/../../Support/PassHelpers.php';

function fixBranch(): Branch
{
    $branch = passBranch();
    foreach (range(0, 6) as $day) {
        BranchHour::withoutTenancy()->create(['restaurant_id' => $branch->restaurant_id, 'branch_id' => $branch->id, 'weekday' => $day, 'opens_at' => '00:00', 'closes_at' => '00:00']);
    }
    Product::factory()->create(['restaurant_id' => $branch->restaurant_id, 'price_minor' => 1500, 'is_available' => true]);

    return $branch;
}

function fixStart(Branch $branch): void
{
    app(TestMode::class)->start($branch->restaurant->fresh(), $branch, User::factory()->superAdmin()->create());
}

beforeEach(fn () => CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-10 08:00:00', 'UTC')));
afterEach(fn () => CarbonImmutable::setTestNow());

it('never sends a test order to the restaurant\'s POS or a webhook, from the real tick', function () {
    config(['integrations.webhooks.block_private_networks' => false]);
    Http::fake(['*' => Http::response('ok')]);
    $branch = fixBranch();
    Integration::withoutTenancy()->forceCreate(['restaurant_id' => $branch->restaurant_id, 'kind' => IntegrationKind::Pos->value, 'provider' => 'fake', 'is_enabled' => true, 'options' => []]);
    app(SaveWebhookEndpoint::class)->handle($branch->restaurant, ['url' => 'https://pos.example.com/hooks', 'events' => ['order.created', 'order.status_changed']], ownerOf($branch->restaurant));
    app(TenantContext::class)->set(null);
    fixStart($branch);

    $this->artisan('test-mode:tick')->assertSuccessful();

    $order = Order::withoutTenancy()->where('restaurant_id', $branch->restaurant_id)->sole();
    expect($order->is_test)->toBeTrue()
        ->and($order->pos_synced_at)->toBeNull()
        ->and($order->pos_reference)->toBeNull();
    Http::assertNothingSent();
});

it('places nothing when test mode was stopped after the tick loaded the restaurant', function () {
    $branch = fixBranch();
    fixStart($branch);
    $stale = Restaurant::query()->find($branch->restaurant_id);

    app(TestMode::class)->stop($branch->restaurant->fresh(), User::factory()->superAdmin()->create());
    app(TestModeRunner::class)->run($stale);

    expect(Order::withoutTenancy()->where('restaurant_id', $branch->restaurant_id)->count())->toBe(0)
        ->and(Customer::withoutTenancy()->where('restaurant_id', $branch->restaurant_id)->where('is_test', true)->count())->toBe(0)
        ->and($branch->restaurant->fresh()->test_mode_last_order_at)->toBeNull();
});

it('gives promotion uses back when test mode is switched off', function () {
    $branch = fixBranch();
    $branch->restaurant->forceFill(['feature_overrides' => ['promotions' => true]])->save();
    $promotion = Promotion::withoutTenancy()->create(['restaurant_id' => $branch->restaurant_id, 'name' => ['en' => 'Ten off', 'ar' => 'خصم'], 'type' => PromotionType::Percent, 'value_bp' => 1000]);
    fixStart($branch);

    $this->artisan('test-mode:tick')->assertSuccessful();
    expect($promotion->fresh()->used_count)->toBe(1);

    app(TestMode::class)->stop($branch->restaurant->fresh(), User::factory()->superAdmin()->create());

    expect($promotion->fresh()->used_count)->toBe(0);
});

it('leaves products with a daily stock alone', function () {
    $branch = fixBranch();
    Product::withoutTenancy()->where('restaurant_id', $branch->restaurant_id)->update(['is_available' => false]);
    $limited = Product::factory()->create(['restaurant_id' => $branch->restaurant_id, 'price_minor' => 1200, 'is_available' => true]);
    BranchProduct::withoutTenancy()->create(['restaurant_id' => $branch->restaurant_id, 'branch_id' => $branch->id, 'product_id' => $limited->id, 'is_available' => true, 'daily_stock' => 5]);
    fixStart($branch->fresh());

    $this->artisan('test-mode:tick')->assertSuccessful();

    expect(Order::withoutTenancy()->where('restaurant_id', $branch->restaurant_id)->count())->toBe(0);
});

it('never prints a test order on the kitchen printer', function () {
    Queue::fake();
    $branch = fixBranch();
    $branch->forceFill(['auto_print' => true])->save();
    $real = passOrder($branch);
    $test = passOrder($branch, ['is_test' => true]);

    app(AutoPrintKitchenTicket::class)->handle(new OrderStatusChanged($test, null, OrderStatus::Received));
    Queue::assertNothingPushed();

    app(AutoPrintKitchenTicket::class)->handle(new OrderStatusChanged($real, null, OrderStatus::Received));
    Queue::assertPushed(PrintOrderJob::class);
});

it('never takes over a real guest who happens to have a test number', function () {
    $branch = fixBranch();
    foreach (range(1, TestGuests::POOL) as $slot) {
        Customer::withoutTenancy()->create(['restaurant_id' => $branch->restaurant_id, 'phone' => '+9741000'.(9100 + $slot), 'name' => 'Real '.$slot]);
    }

    $guest = app(TestGuests::class)->pick($branch->restaurant);

    expect($guest)->toBeNull()
        ->and(Customer::withoutTenancy()->where('restaurant_id', $branch->restaurant_id)->where('is_test', true)->count())->toBe(0);
});

it('lets a crashed tick block test mode for minutes, not a day', function () {
    $event = collect(app(Schedule::class)->events())->first(fn ($e): bool => str_contains((string) $e->command, 'test-mode:tick'));

    expect($event->expiresAt)->toBe(10);
});
