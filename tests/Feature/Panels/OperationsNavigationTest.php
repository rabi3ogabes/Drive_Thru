<?php

use App\Domain\Tenancy\TenantContext;
use App\Filament\App\OperationsNavigation;
use Filament\Facades\Filament;

it('opens every live operations screen in its own window, so the workspace stays open', function () {
    $restaurant = restaurant(slug: 'tea-time');
    $this->actingAs(ownerOf($restaurant));
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant($restaurant);
    app(TenantContext::class)->set($restaurant);

    $items = OperationsNavigation::items();

    expect($items)->not->toBeEmpty();
    foreach ($items as $item) {
        expect($item->shouldOpenUrlInNewTab())->toBeTrue("{$item->getLabel()} should open in a new window");
    }
});

it('renders the screen links with a new-window target in the sidebar', function () {
    $restaurant = restaurant(slug: 'tea-time');

    $this->actingAs(ownerOf($restaurant))->get('/app/tea-time')
        ->assertOk()
        ->assertSeeHtml('href="'.e(route('ops.go', [$restaurant, 'kitchen'])).'"')
        ->assertSee('target="_blank"', false);
});

it('points Live orders at the overview for people who see it, and at the branch board for everyone else', function () {
    $restaurant = restaurant(slug: 'tea-time');
    $this->actingAs(ownerOf($restaurant));
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant($restaurant);
    app(TenantContext::class)->set($restaurant);
    $live = fn () => collect(OperationsNavigation::items())->first(fn ($item): bool => $item->getLabel() === __('ops.screens.live'));

    expect($live()->getUrl())->toBe(route('ops.overview', $restaurant));

    $this->actingAs(employeeAt($restaurant, 'cashier'));
    expect($live()?->getUrl())->toBe(route('ops.go', [$restaurant, 'live']));
});
