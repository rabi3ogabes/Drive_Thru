<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Whether live screens get pushed updates (Reverb) or refresh on a timer.
 * Without a realtime server every screen still stays current through polling,
 * and says so instead of showing an endless "Connecting…".
 */
final class Realtime
{
    public static function enabled(): bool
    {
        return config('broadcasting.default') === 'reverb'
            && filled(config('broadcasting.connections.reverb.key'));
    }
}
