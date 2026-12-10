<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Tenancy\Models\Restaurant;
use App\Domain\Testing\TestModeRunner;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Runs every minute: one TestModeRunner pass for each restaurant in test mode.
 * A failure is logged and skipped; it never stops another restaurant's run.
 */
final class TestModeTick extends Command
{
    protected $signature = 'test-mode:tick';

    protected $description = 'Place and move test orders for restaurants in test mode';

    public function handle(TestModeRunner $runner): int
    {
        Restaurant::withoutGlobalScopes()->whereNotNull('test_mode_started_at')->each(function (Restaurant $restaurant) use ($runner): void {
            try {
                $runner->run($restaurant);
            } catch (Throwable $e) {
                Log::warning('Test mode run failed', ['restaurant' => $restaurant->id, 'error' => $e->getMessage()]);
            }
        });

        return self::SUCCESS;
    }
}
