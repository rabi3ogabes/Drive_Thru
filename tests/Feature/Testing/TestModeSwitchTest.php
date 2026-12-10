<?php

use App\Domain\Access\Enums\PlatformPermission;
use App\Domain\Access\Models\PlatformRole;
use App\Domain\Customers\Models\Customer;
use App\Domain\Menu\Models\Product;
use App\Domain\Ordering\Models\Order;
use App\Domain\Services\Enums\Service;
use App\Domain\Testing\TestMode;
use App\Filament\Admin\Resources\Restaurants\Pages\ViewRestaurant;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;

require_once __DIR__.'/../../Support/PassHelpers.php';

/** A test order (with a test guest) at this branch, as the automation would leave it. */
function testModeOrder($branch, string $phone = '+97410009101'): Order
{
    $guest = Customer::withoutTenancy()->forceCreate(['restaurant_id' => $branch->restaurant_id, 'phone' => $phone, 'name' => 'Test · Noora', 'is_test' => true]);
    $order = passOrder($branch, ['customer_id' => $guest->id, 'is_test' => true]);
    DB::table('order_status_history')->insert(['restaurant_id' => $branch->restaurant_id, 'order_id' => $order->id, 'from' => 'pending_payment', 'to' => 'received', 'actor_type' => 'system', 'actor_id' => 0, 'created_at' => now()]);

    return $order;
}

it('starts test mode on a branch and logs it', function () {
    $branch = passBranch();
    Product::factory()->create(['restaurant_id' => $branch->restaurant_id, 'is_available' => true]);
    $admin = User::factory()->superAdmin()->create();

    app(TestMode::class)->start($branch->restaurant, $branch, $admin);

    $restaurant = $branch->restaurant->fresh();
    expect(app(TestMode::class)->isOn($restaurant))->toBeTrue()
        ->and($restaurant->test_mode_branch_id)->toBe($branch->id)
        ->and(Activity::query()->where('event', 'test_mode.started')->where('subject_id', $restaurant->id)->exists())->toBeTrue();
});

it('refuses to start when the branch has nothing to order', function () {
    $branch = passBranch();

    expect(fn () => app(TestMode::class)->start($branch->restaurant, $branch, User::factory()->superAdmin()->create()))
        ->toThrow(DomainException::class);
    expect(app(TestMode::class)->isOn($branch->restaurant->fresh()))->toBeFalse();
});

it('stops test mode and deletes every test order and test guest, and nothing real', function () {
    $branch = passBranch();
    $restaurant = $branch->restaurant;
    $restaurant->forceFill(['test_mode_started_at' => now(), 'test_mode_branch_id' => $branch->id])->save();

    $real = passOrder($branch);                       // real guest +97455550001
    $test1 = testModeOrder($branch, '+97410009101');
    $test2 = testModeOrder($branch, '+97410009102');

    $other = passBranch(restaurant(['en' => 'Other', 'ar' => 'آخر'], slug: 'other'));
    $otherTest = testModeOrder($other, '+97410009101');

    $counts = app(TestMode::class)->stop($restaurant, User::factory()->superAdmin()->create());

    expect($counts)->toMatchArray(['orders' => 2, 'guests' => 2])
        ->and(Order::withoutTenancy()->whereKey([$test1->id, $test2->id])->count())->toBe(0)
        ->and(DB::table('order_items')->whereIn('order_id', [$test1->id, $test2->id])->count())->toBe(0)
        ->and(DB::table('order_status_history')->whereIn('order_id', [$test1->id, $test2->id])->count())->toBe(0)
        ->and(Customer::withoutTenancy()->where('restaurant_id', $restaurant->id)->where('is_test', true)->count())->toBe(0)
        // real data and the other restaurant are untouched
        ->and(Order::withoutTenancy()->find($real->id))->not->toBeNull()
        ->and(DB::table('order_items')->where('order_id', $real->id)->count())->toBe(1)
        ->and(Customer::withoutTenancy()->find($real->customer_id))->not->toBeNull()
        ->and(Order::withoutTenancy()->find($otherTest->id))->not->toBeNull();

    $restaurant->refresh();
    expect(app(TestMode::class)->isOn($restaurant))->toBeFalse()
        ->and($restaurant->test_mode_branch_id)->toBeNull()
        ->and(Activity::query()->where('event', 'test_mode.stopped')->where('subject_id', $restaurant->id)->exists())->toBeTrue();
});

it('counts what switching off will delete', function () {
    $branch = passBranch();
    testModeOrder($branch, '+97410009101');
    passOrder($branch);

    expect(app(TestMode::class)->counts($branch->restaurant))->toMatchArray(['orders' => 1, 'guests' => 1]);
});

it('offers start and stop on the client page to platform staff who manage clients only', function () {
    $branch = passBranch();
    Product::factory()->create(['restaurant_id' => $branch->restaurant_id, 'is_available' => true]);
    $restaurant = $branch->restaurant;
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $this->actingAs(User::factory()->superAdmin()->create());
    Livewire::test(ViewRestaurant::class, ['record' => $restaurant->getRouteKey()])
        ->assertActionVisible('startTestMode')
        ->assertActionHidden('stopTestMode')
        ->callAction('startTestMode', data: ['branch_id' => $branch->id])
        ->assertHasNoActionErrors();
    expect(app(TestMode::class)->isOn($restaurant->fresh()))->toBeTrue();

    Livewire::test(ViewRestaurant::class, ['record' => $restaurant->getRouteKey()])
        ->assertActionVisible('stopTestMode')
        ->callAction('stopTestMode');
    expect(app(TestMode::class)->isOn($restaurant->fresh()))->toBeFalse();

    $viewer = User::factory()->create();
    $viewer->forceFill(['platform_role_id' => PlatformRole::factory()->granting([PlatformPermission::ViewClients])->create()->id])->save();
    $this->actingAs($viewer);
    Livewire::test(ViewRestaurant::class, ['record' => $restaurant->getRouteKey()])
        ->assertActionHidden('startTestMode');
});

it('shows the test mode ribbon on the workspace and the screens only while it is on', function (string $locale) {
    $branch = passBranch();
    Product::factory()->create(['restaurant_id' => $branch->restaurant_id, 'is_available' => true]);
    $restaurant = $branch->restaurant;
    $owner = ownerOf($restaurant);
    $ribbon = __('testing.ribbon', ['minutes' => TestMode::EVERY_MINUTES], $locale);

    $this->actingAs($owner)->withSession(['locale' => $locale])->get('/app/'.$restaurant->slug)->assertOk()->assertDontSee($ribbon);

    app(TestMode::class)->start($restaurant, $branch, User::factory()->superAdmin()->create());
    testModeOrder($branch);

    $this->actingAs($owner)->withSession(['locale' => $locale])->get('/app/'.$restaurant->slug)->assertOk()->assertSee($ribbon);
    $this->actingAs($owner)->withSession(['locale' => $locale])->get(route('ops.screen', [$restaurant, $branch->code, 'kitchen']))
        ->assertOk()
        ->assertSee($ribbon)
        ->assertSee(__('testing.tag', [], $locale));
})->with(['en', 'ar']);

it('refuses to start for a restaurant without the Drive-Thru service', function () {
    $branch = passBranch(restaurant(slug: 'pager-only', services: [Service::ReadyCall]));
    Product::factory()->create(['restaurant_id' => $branch->restaurant_id, 'is_available' => true]);

    expect(fn () => app(TestMode::class)->start($branch->restaurant, $branch, User::factory()->superAdmin()->create()))
        ->toThrow(DomainException::class, __('testing.errors.no_drive_thru'));
});
