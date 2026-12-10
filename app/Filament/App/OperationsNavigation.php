<?php

declare(strict_types=1);

namespace App\Filament\App;

use App\Domain\Access\Enums\RestaurantPermission as P;
use App\Domain\Ordering\Realtime\ChannelAccess;
use App\Domain\Tenancy\Models\Restaurant;
use App\Http\Controllers\OpsController;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationItem;

/**
 * Sidebar links from the restaurant workspace to the live operations
 * screens, shown only to people whose position allows each screen. Each opens
 * in its own window, so the workspace stays open behind the screen. "Live
 * orders" opens the overview for people who see it (owners, managers of every
 * branch); everyone else gets their branch's live board.
 */
final class OperationsNavigation
{
    /**
     * @return list<NavigationItem>
     */
    public static function items(): array
    {
        $screens = [
            'live' => ['heroicon-o-queue-list', 1],
            'kitchen' => ['heroicon-o-fire', 2],
            'pickup' => ['heroicon-o-qr-code', 3],
            'tv' => ['heroicon-o-tv', 4],
        ];

        $items = [
            NavigationItem::make('ops-overview')
                ->label(fn (): string => __('ops.screens.overview'))
                ->icon('heroicon-o-squares-2x2')
                ->group(WorkspaceNavigationGroup::Operations)
                ->sort(0)
                ->url(fn (): string => route('ops.overview', self::restaurant()))
                ->openUrlInNewTab()
                ->visible(fn (): bool => self::seesOverview()),
        ];

        foreach ($screens as $screen => [$icon, $sort]) {
            $items[] = NavigationItem::make('ops-'.$screen)
                ->label(fn (): string => __('ops.screens.'.$screen))
                ->icon($icon)
                ->group(WorkspaceNavigationGroup::Operations)
                ->sort($sort)
                // Live orders opens the overview for those who see it; branch staff get their branch board.
                ->url(fn (): string => $screen === 'live' && self::seesOverview()
                    ? route('ops.overview', self::restaurant())
                    : route('ops.go', [self::restaurant(), $screen]))
                ->openUrlInNewTab()
                ->visible(fn (): bool => self::allowed(OpsController::SCREENS[$screen][1]));
        }

        return $items;
    }

    private static function seesOverview(): bool
    {
        $restaurant = self::restaurant();
        $user = self::user();

        return $restaurant !== null && $user !== null && app(ChannelAccess::class)->restaurantDashboard($user, $restaurant->id);
    }

    /**
     * @param  list<P>  $permissions
     */
    private static function allowed(array $permissions): bool
    {
        $restaurant = self::restaurant();
        $user = self::user();

        if ($restaurant === null || $user === null) {
            return false;
        }

        foreach ($permissions as $permission) {
            if ($user->hasRestaurantPermission($restaurant->id, $permission)) {
                return true;
            }
        }

        return false;
    }

    private static function restaurant(): ?Restaurant
    {
        $tenant = Filament::getTenant();

        return $tenant instanceof Restaurant ? $tenant : null;
    }

    private static function user(): ?User
    {
        $user = auth()->user();

        return $user instanceof User ? $user : null;
    }
}
