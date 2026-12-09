<?php

use App\Domain\Branches\Actions\CreateBranch;
use App\Domain\Ordering\Enums\OpsBoardStyle;
use App\Domain\Tenancy\TenantContext;
use App\Filament\App\Pages\RestaurantSettings;
use App\Livewire\Ops\PassBoard;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;

beforeEach(fn () => Notification::fake());

it('lets the owner choose the live overview style in restaurant settings, and logs it', function () {
    $restaurant = restaurant(slug: 'tea-time');
    app(CreateBranch::class)->handle($restaurant, ['name' => ['en' => 'Lusail Marina', 'ar' => 'لوسيل مارينا']]);
    $this->actingAs(ownerOf($restaurant));
    Filament::setCurrentPanel(Filament::getPanel('app'));
    Filament::setTenant($restaurant);
    app(TenantContext::class)->set($restaurant);

    Livewire::test(RestaurantSettings::class)
        ->assertFormFieldExists('ops_board')
        ->assertFormSet(['ops_board' => OpsBoardStyle::Classic])
        ->fillForm(['ops_board' => OpsBoardStyle::Pass->value])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($restaurant->fresh()->ops_board)->toBe(OpsBoardStyle::Pass);

    $logged = Activity::query()->where('subject_type', $restaurant->getMorphClass())->where('subject_id', $restaurant->id)->latest('id')->first();
    expect($logged?->attribute_changes['attributes']['ops_board'] ?? null)->toBe('pass');

    $this->get(route('ops.overview', $restaurant))->assertOk()->assertSeeLivewire(PassBoard::class);
});
