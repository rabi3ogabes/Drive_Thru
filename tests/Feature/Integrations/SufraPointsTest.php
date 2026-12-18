<?php

use App\Domain\Branches\Actions\CreateBranch;
use App\Domain\Customers\Models\Customer;
use App\Domain\Customers\Models\CustomerSession;
use App\Domain\Customers\Models\CustomerVehicle;
use App\Domain\Integrations\Actions\SaveIntegration;
use App\Domain\Integrations\Enums\IntegrationKind;
use App\Domain\Integrations\Models\Integration;
use App\Domain\Integrations\Sufra\EarnSufraPoints;
use App\Domain\Integrations\Sufra\ReverseSufraPoints;
use App\Domain\Integrations\Sufra\SufraPoints;
use App\Domain\Integrations\Webhooks\WebhookSignature;
use App\Domain\Menu\Models\Product;
use App\Domain\Ordering\Actions\TransitionOrder;
use App\Domain\Ordering\Cart;
use App\Domain\Ordering\Enums\OrderStatus;
use App\Domain\Ordering\Models\Order;
use App\Domain\Tenancy\TenantContext;
use App\Filament\App\Pages\Integrations;
use App\Livewire\Customer\Checkout;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;

const SUFRA_URL = 'https://sufra.example.com/api/v1/partners/loyalty';

beforeEach(function () {
    app()->setLocale('en');
    config(['integrations.webhooks.block_private_networks' => false]);
});

/**
 * A drive-thru connected to Sufra, a signed-in guest with a car, and a
 * QAR 50 burger. Sufra answers like the real one: 1,000 points, 5 dirhams a
 * point, at most half of what is left to pay.
 *
 * @return array{0: Customer, 1: Product, 2: string}
 */
function sufraShop(bool $enabled = true, int $redeemStatus = 201, int $balanceStatus = 200): array
{
    $restaurant = restaurant(slug: 'masar');
    $restaurant->forceFill(['currency' => 'QAR'])->save();
    app(SaveIntegration::class)->handle($restaurant, IntegrationKind::Loyalty, SufraPoints::NAME, Integration::LIVE, $enabled, [
        'url' => SUFRA_URL, 'partner_key' => 'ltp_drive', 'secret' => 'lts_secret',
    ], [], null);
    $customer = Customer::withoutTenancy()->create(['restaurant_id' => $restaurant->id, 'phone' => '+97455123456', 'name' => 'Mariam']);
    CustomerVehicle::withoutTenancy()->create(['restaurant_id' => $restaurant->id, 'customer_id' => $customer->id, 'plate' => '123456', 'color' => 'White', 'is_default' => true]);
    $branch = app(CreateBranch::class)->handle($restaurant, ['name' => ['en' => 'Lusail', 'ar' => 'لوسيل'], 'avg_prep_minutes' => 8]);
    $product = Product::factory()->create(['restaurant_id' => $restaurant->id, 'price_minor' => 5000, 'name' => ['en' => 'Burger', 'ar' => 'برجر']]);

    $token = Str::random(64);
    CustomerSession::withoutTenancy()->create(['restaurant_id' => $restaurant->id, 'customer_id' => $customer->id, 'token_hash' => hash('sha256', $token), 'last_active_at' => now()]);
    session()->put("customer.{$restaurant->id}", $token);
    app()->forgetScopedInstances();
    app(Cart::class)->add($restaurant->id, $product->id, 1);

    fakeSufra(redeemStatus: $redeemStatus, balanceStatus: $balanceStatus);

    return [$customer, $product, $branch->code];
}

function fakeSufra(int $balance = 1000, int $redeemStatus = 201, int $balanceStatus = 200): void
{
    Http::fake(function (Request $request) use ($balance, $redeemStatus, $balanceStatus) {
        $body = json_decode($request->body(), true) ?: [];

        return match (Str::afterLast($request->url(), '/')) {
            'balance' => Http::response($balanceStatus === 200 ? ['data' => [
                'member' => true, 'balance' => $balance, 'point_value' => 5, 'min_redeem_points' => 100,
                'max_redeem_points' => min($balance, intdiv(intdiv(($body['subtotal'] ?? 0) * 50, 100), 5)), 'currency' => 'QAR',
            ]] : ['message' => 'Server Error'], $balanceStatus),
            'redeem' => $redeemStatus === 201
                ? Http::response(['data' => ['points' => $body['points'], 'discount' => $body['points'] * 5, 'balance' => $balance - $body['points']]], 201)
                : Http::response(['message' => 'At most 100 points can be used on this order.', 'errors' => ['points' => ['At most 100 points can be used on this order.']]], $redeemStatus),
            'earn' => Http::response(['data' => ['points' => intdiv($body['subtotal'], 100), 'balance' => $balance]], 201),
            'reverse' => Http::response(['data' => ['points' => 0, 'balance' => $balance]]),
        };
    });
}

function sufraCheckout(Customer $customer, string $branchCode)
{
    return Livewire::test(Checkout::class, ['restaurant' => $customer->restaurant, 'branch' => $branchCode])->set('payment', 'pay_at_pickup');
}

function sentToSufra(string $action): array
{
    return Http::recorded(fn (Request $r) => Str::endsWith($r->url(), '/'.$action))->map(fn (array $pair) => $pair[0])->values()->all();
}

it('spends shared Sufra points at checkout, signed, within what the order allows', function () {
    [$customer, , $branch] = sufraShop();

    // Half of QAR 50 is QAR 25, or 500 points at 5 dirhams each.
    sufraCheckout($customer, $branch)
        ->assertSee(__('guest.savings.use_sufra', ['points' => '500']))
        ->assertSee(__('guest.savings.sufra_balance', ['points' => '1,000']))
        ->call('toggleSufra')->assertSet('useSufra', true)
        ->assertSee('500 Sufra points')
        ->call('place')->assertHasNoErrors()->assertSet('problem', null);

    $order = Order::withoutTenancy()->sole();
    expect($order)->discount_minor->toBe(2500)->sufra_points_redeemed->toBe(500)->sufra_ref->toStartWith('dt-');

    [$redeem] = sentToSufra('redeem');
    expect($redeem->url())->toBe(SUFRA_URL.'/redeem')
        ->and($redeem->header(SufraPoints::KEY_HEADER)[0])->toBe('ltp_drive')
        ->and(WebhookSignature::verify('lts_secret', $redeem->body(), $redeem->header(SufraPoints::SIGNATURE_HEADER)[0]))->toBeTrue()
        ->and(json_decode($redeem->body(), true))->toBe(['ref' => $order->sufra_ref, 'phone' => '+97455123456', 'points' => 500, 'subtotal' => 5000]);
});

it('refuses the order when Sufra says no, and gives back anything that may have been spent', function () {
    [$customer, , $branch] = sufraShop(redeemStatus: 422);
    Queue::fake([ReverseSufraPoints::class]);

    sufraCheckout($customer, $branch)
        ->call('toggleSufra')
        ->call('place')
        ->assertSet('problem', __('ordering.errors.sufra_refused'));

    expect(Order::withoutTenancy()->count())->toBe(0);
    Queue::assertPushed(ReverseSufraPoints::class, fn (ReverseSufraPoints $job) => Str::startsWith($job->ref, 'dt-'));
});

it('hides Sufra points when Sufra cannot be reached, and the order still goes through', function () {
    [$customer, , $branch] = sufraShop(balanceStatus: 500);

    sufraCheckout($customer, $branch)
        ->assertDontSee(__('guest.savings.use_sufra', ['points' => '500']))
        ->call('place')->assertHasNoErrors()->assertSet('problem', null);

    expect(Order::withoutTenancy()->sole())->discount_minor->toBe(0)->sufra_ref->toBeNull();
});

it('earns Sufra points when the guest drives off, and takes them back on cancel', function () {
    [$customer, , $branch] = sufraShop();
    sufraCheckout($customer, $branch)->call('place')->assertHasNoErrors();
    $order = Order::withoutTenancy()->sole();

    app(TransitionOrder::class)->handle($order->fresh(), OrderStatus::Ready, TransitionOrder::STAFF, 1);
    expect(sentToSufra('earn'))->toBeEmpty();
    app(TransitionOrder::class)->handle($order->fresh(), OrderStatus::PickedUp, TransitionOrder::STAFF, 1);

    [$earn] = sentToSufra('earn');
    $order->refresh();
    expect(json_decode($earn->body(), true))->toBe(['ref' => $order->sufra_ref, 'phone' => '+97455123456', 'subtotal' => 5000, 'name' => 'Mariam'])
        ->and($order->sufra_points_earned)->toBe(50);

    // A second pick-up event changes nothing.
    (new EarnSufraPoints($order->id))->handle();
    expect(sentToSufra('earn'))->toHaveCount(1);
});

it('gives back the Sufra points of a cancelled order', function () {
    [$customer, , $branch] = sufraShop();
    sufraCheckout($customer, $branch)->call('toggleSufra')->call('place')->assertHasNoErrors();
    $order = Order::withoutTenancy()->sole();

    app(TransitionOrder::class)->handle($order->fresh(), OrderStatus::Cancelled, TransitionOrder::STAFF, 1);

    [$reverse] = sentToSufra('reverse');
    expect(json_decode($reverse->body(), true))->toBe(['ref' => $order->sufra_ref, 'reason' => 'Order '.$order->number.' cancelled']);
});

it('never sends test orders or a switched-off connection to Sufra', function () {
    [$customer, , $branch] = sufraShop(enabled: false);
    sufraCheckout($customer, $branch)->assertDontSee('Sufra')->call('place')->assertHasNoErrors();
    app(TransitionOrder::class)->handle(Order::withoutTenancy()->sole(), OrderStatus::Ready, TransitionOrder::STAFF, 1);
    app(TransitionOrder::class)->handle(Order::withoutTenancy()->sole()->fresh(), OrderStatus::PickedUp, TransitionOrder::STAFF, 1);
    Http::assertNothingSent();

    Integration::withoutTenancy()->update(['is_enabled' => true]);
    $customer->forceFill(['is_test' => true])->save();
    Order::withoutTenancy()->delete();
    app(Cart::class)->add($customer->restaurant_id, Product::withoutTenancy()->sole()->id, 1);
    app()->forgetScopedInstances();
    sufraCheckout($customer, $branch)->assertDontSee('Sufra')->call('place')->assertHasNoErrors();
    Http::assertNothingSent();
});

it('lets the owner connect Sufra points and test the connection, keeping the secret write-only', function () {
    $restaurant = restaurant(slug: 'masar');
    fakeSufra();
    $this->actingAs(ownerOf($restaurant));
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant($restaurant);
    app(TenantContext::class)->set($restaurant);

    Livewire::test(Integrations::class)
        ->fillForm(['sufra' => ['enabled' => true, 'url' => SUFRA_URL, 'partner_key' => 'ltp_drive', 'secret' => 'lts_secret']])
        ->call('save')
        ->assertHasNoFormErrors()
        ->assertFormSet(['sufra.secret' => null, 'sufra.partner_key' => 'ltp_drive'])
        ->call('testSufra')
        ->assertNotified(__('integrations.connection_ok'));

    $saved = Integration::withoutTenancy()->where('kind', IntegrationKind::Loyalty->value)->sole();
    expect($saved)->provider->toBe('sufra')->is_enabled->toBeTrue()->verified_at->not->toBeNull()
        ->and($saved->credential('secret'))->toBe('lts_secret');
});
