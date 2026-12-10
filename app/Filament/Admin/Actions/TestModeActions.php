<?php

declare(strict_types=1);

namespace App\Filament\Admin\Actions;

use App\Domain\Branches\Models\Branch;
use App\Domain\Tenancy\Models\Restaurant;
use App\Domain\Testing\TestMode;
use App\Models\User;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;

/**
 * The client page's test mode switch: start (pick the branch) and stop (which
 * deletes every test order and test guest, after showing how many).
 */
final class TestModeActions
{
    public static function start(): Action
    {
        return Action::make('startTestMode')
            ->label(__('testing.actions.start'))
            ->icon(Heroicon::OutlinedBeaker)
            ->color('warning')
            ->modalHeading(fn (Restaurant $record): string => __('testing.actions.start_heading', ['restaurant' => $record->name]))
            ->modalDescription(__('testing.actions.start_description', ['minutes' => TestMode::EVERY_MINUTES]))
            ->modalSubmitActionLabel(__('testing.actions.start_submit'))
            ->schema([
                Select::make('branch_id')
                    ->label(__('testing.fields.branch'))
                    ->options(fn (Restaurant $record): array => Branch::withoutTenancy()->where('restaurant_id', $record->id)->orderBy('sort')->get()->mapWithKeys(fn (Branch $b): array => [$b->id => (string) $b->name])->all())
                    ->default(fn (Restaurant $record): ?int => Branch::withoutTenancy()->where('restaurant_id', $record->id)->orderBy('sort')->value('id'))
                    ->required()
                    ->native(false),
            ])
            ->visible(fn (Restaurant $record): bool => ! app(TestMode::class)->isOn($record) && Gate::allows('update', $record))
            ->action(function (Restaurant $record, array $data, Action $action): void {
                $branch = Branch::withoutTenancy()->where('restaurant_id', $record->id)->findOrFail((int) $data['branch_id']);
                /** @var User $admin */
                $admin = auth()->user();

                try {
                    app(TestMode::class)->start($record, $branch, $admin);
                } catch (DomainException $problem) {
                    Notification::make()->danger()->title($problem->getMessage())->send();
                    $action->halt();
                }

                Notification::make()->success()->title(__('testing.notifications.started'))->send();
            });
    }

    public static function stop(): Action
    {
        return Action::make('stopTestMode')
            ->label(__('testing.actions.stop'))
            ->icon(Heroicon::OutlinedStopCircle)
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading(__('testing.actions.stop_heading'))
            ->modalDescription(function (Restaurant $record): string {
                $counts = app(TestMode::class)->counts($record);

                return __('testing.actions.stop_description', ['orders' => $counts['orders'], 'guests' => $counts['guests']]);
            })
            ->modalSubmitActionLabel(__('testing.actions.stop_submit'))
            ->visible(fn (Restaurant $record): bool => app(TestMode::class)->isOn($record) && Gate::allows('update', $record))
            ->action(function (Restaurant $record): void {
                /** @var User $admin */
                $admin = auth()->user();
                $counts = app(TestMode::class)->stop($record, $admin);

                Notification::make()->success()->title(__('testing.notifications.stopped', ['orders' => $counts['orders']]))->send();
            });
    }
}
