<?php

use App\Domain\Branches\Actions\CreateBranch;
use App\Domain\Branches\Models\Branch;
use App\Domain\Customers\Models\Customer;
use App\Domain\Menu\Models\Product;
use App\Domain\Ordering\Actions\PlaceOrder;
use App\Domain\Ordering\Data\OrderRequest;
use App\Domain\Ordering\Enums\OrderStatus;
use App\Domain\Ordering\Enums\PaymentMethod;
use App\Domain\Ordering\Models\Order;
use App\Livewire\Ops\LiveBoard;
use Illuminate\Support\Str;
use Livewire\Livewire;

function livePassBranch(): Branch
{
    return app(CreateBranch::class)->handle(restaurant(slug: 'rail'), ['name' => ['en' => 'Lusail', 'ar' => 'لوسيل'], 'avg_prep_minutes' => 8]);
}

function livePassOrder(Branch $branch): Order
{
    $customer = Customer::withoutTenancy()->firstOrCreate(['restaurant_id' => $branch->restaurant_id, 'phone' => '+97455550101'], ['name' => 'Huda']);
    $product = Product::factory()->create(['restaurant_id' => $branch->restaurant_id, 'price_minor' => 1800, 'name' => ['en' => 'Saffron Karak', 'ar' => 'كرك بالزعفران']]);

    return app(PlaceOrder::class)->handle(new OrderRequest(
        customer: $customer,
        branch: $branch,
        lines: [['key' => 'a', 'product_id' => $product->id, 'quantity' => 2]],
        paymentMethod: PaymentMethod::PayAtPickup,
        idempotencyKey: (string) Str::uuid(),
    ));
}

it('offers the pass as a third view of the live orders page', function () {
    $branch = livePassBranch();
    $order = livePassOrder($branch);

    $this->actingAs(ownerOf($branch->restaurant))
        ->get(route('ops.screen', [$branch->restaurant, $branch->code, 'live']).'?view=pass')
        ->assertOk()
        ->assertSee('pass pass-embedded', false)
        ->assertSee(__('ops.board.pass'))
        ->assertSee('data-pass-ticket', false)
        ->assertSee('Saffron Karak');

    expect($order->fresh()->status)->toBe(OrderStatus::Received);
});

it('starts an order from the pass, and never moves one that already started', function () {
    $branch = livePassBranch();
    $order = livePassOrder($branch);

    $board = Livewire::actingAs(ownerOf($branch->restaurant))
        ->test(LiveBoard::class, ['branchId' => $branch->id])
        ->set('view', 'pass')
        ->assertSee(__('ops.pass.next'))
        ->call('start', $order->id)
        ->assertDispatched('ops-toast', tone: 'success');

    expect($order->fresh()->status)->toBe(OrderStatus::Preparing);

    $board->call('start', $order->id)->assertDispatched('ops-toast', tone: 'error');

    expect($order->fresh()->status)->toBe(OrderStatus::Preparing);
});

it('opens the order panel from a pass ticket and falls back to the list for an unknown view', function () {
    $branch = livePassBranch();
    $order = livePassOrder($branch);

    Livewire::actingAs(ownerOf($branch->restaurant))
        ->test(LiveBoard::class, ['branchId' => $branch->id])
        ->set('view', 'pass')
        ->call('select', $order->id)
        ->assertSet('selected', $order->id)
        ->assertDontSee(__('ops.pass.select_hint'))
        ->set('view', 'nonsense')
        ->assertSet('view', 'list');
});

it('says the screen refreshes on its own when no realtime server is set up', function (string $connection, ?string $key, string $state) {
    config(['broadcasting.default' => $connection, 'broadcasting.connections.reverb.key' => $key]);
    $branch = livePassBranch();

    $this->actingAs(ownerOf($branch->restaurant))
        ->get(route('ops.screen', [$branch->restaurant, $branch->code, 'live']))
        ->assertOk()
        ->assertSee('realtime: '.($state === 'polling' ? 'false' : 'true'), false)
        ->assertSee(__('ops.live.polling'));
})->with([
    'no realtime server' => ['null', null, 'polling'],
    'reverb' => ['reverb', 'local-key', 'connecting'],
]);
