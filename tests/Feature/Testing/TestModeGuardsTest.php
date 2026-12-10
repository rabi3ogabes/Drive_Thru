<?php

use App\Domain\Customers\Models\Customer;
use App\Domain\Integrations\Actions\IssueApiClient;
use App\Domain\Integrations\Actions\SaveWebhookEndpoint;
use App\Domain\Integrations\Enums\IntegrationKind;
use App\Domain\Integrations\Models\Integration;
use App\Domain\Integrations\Pos\PushOrderToPos;
use App\Domain\Integrations\Pos\SendAcceptedOrdersToPos;
use App\Domain\Messaging\Data\Message;
use App\Domain\Messaging\Messenger;
use App\Domain\Messaging\Models\MessageDelivery;
use App\Domain\Notifications\Models\PushSubscription;
use App\Domain\Notifications\Push\PushTransport;
use App\Domain\Notifications\Push\WebPushSender;
use App\Domain\Ordering\Actions\TransitionOrder;
use App\Domain\Ordering\Enums\OrderStatus;
use App\Domain\Ordering\Events\OrderStatusChanged;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/../../Support/PassHelpers.php';

function guardGuest(int $restaurantId, bool $test): Customer
{
    return Customer::withoutTenancy()->forceCreate(['restaurant_id' => $restaurantId, 'phone' => $test ? '+97410009101' : '+97455551234', 'name' => $test ? 'Test · Noora' : 'Sara', 'is_test' => $test]);
}

it('sends no WhatsApp or SMS to a test guest, and still to a real one', function () {
    $branch = passBranch();
    $test = guardGuest($branch->restaurant_id, true);
    $real = guardGuest($branch->restaurant_id, false);
    $message = fn (Customer $c) => new Message(phone: $c->phone, purpose: Message::ORDER_READY, text: 'Ready', parameters: [], locale: 'en', restaurantId: $branch->restaurant_id);

    expect(app(Messenger::class)->send($message($test)))->toBeNull()
        ->and(MessageDelivery::withoutTenancy()->where('phone', $test->phone)->exists())->toBeFalse()
        ->and(app(Messenger::class)->send($message($real)))->not->toBeNull();
});

it('sends no web push to a test guest', function () {
    $branch = passBranch();
    $test = guardGuest($branch->restaurant_id, true);
    PushSubscription::query()->create(['subscriber_type' => $test->getMorphClass(), 'subscriber_id' => $test->id, 'endpoint' => 'https://push.example.test/1', 'public_key' => 'BKey', 'auth_token' => 'auth', 'locale' => 'en']);
    $transport = Mockery::mock(PushTransport::class);
    $transport->shouldReceive('configured')->andReturnTrue();
    $transport->shouldNotReceive('send');
    app()->instance(PushTransport::class, $transport);

    expect(app(WebPushSender::class)->send($test, ['title' => 'Ready', 'body' => 'Your order is ready']))->toBe(0)
        ->and(app(WebPushSender::class)->hasSubscribers($test))->toBeFalse();
});

it('never pushes a test order to the restaurant\'s POS', function () {
    Queue::fake();
    $branch = passBranch();
    Integration::withoutTenancy()->forceCreate(['restaurant_id' => $branch->restaurant_id, 'kind' => IntegrationKind::Pos->value, 'is_enabled' => true, 'provider' => 'fake', 'options' => []]);
    $order = passOrder($branch, ['customer_id' => guardGuest($branch->restaurant_id, true)->id, 'is_test' => true]);

    app(SendAcceptedOrdersToPos::class)->handle(new OrderStatusChanged($order, OrderStatus::PendingPayment, OrderStatus::Received));

    Queue::assertNotPushed(PushOrderToPos::class);
});

it('sends no webhook for a test order', function () {
    config(['integrations.webhooks.block_private_networks' => false]);
    Http::fake(['pos.example.com/*' => Http::response('ok')]);
    $branch = passBranch();
    app(SaveWebhookEndpoint::class)->handle($branch->restaurant, ['url' => 'https://pos.example.com/hooks', 'events' => ['order.status_changed']], ownerOf($branch->restaurant));
    app(TenantContext::class)->set(null);

    $order = passOrder($branch, ['customer_id' => guardGuest($branch->restaurant_id, true)->id, 'is_test' => true]);
    app(TransitionOrder::class)->handle($order, OrderStatus::Preparing, 'system:0');

    Http::assertNothingSent();
});

it('keeps test orders out of the public API', function () {
    $branch = passBranch();
    [, $key] = app(IssueApiClient::class)->handle($branch->restaurant, 'POS', ['orders:read'], ownerOf($branch->restaurant));
    app(TenantContext::class)->set(null);
    $real = passOrder($branch);
    $test = passOrder($branch, ['customer_id' => guardGuest($branch->restaurant_id, true)->id, 'is_test' => true]);

    $ids = collect($this->withToken($key)->getJson('/api/v1/orders')->assertOk()->json('data'))->pluck('id')->all();

    expect($ids)->toContain($real->id)->not->toContain($test->id);
    $this->withToken($key)->getJson('/api/v1/orders/'.$test->id)->assertNotFound();
});
