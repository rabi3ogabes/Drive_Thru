<?php

declare(strict_types=1);

namespace App\Domain\Integrations\Enums;

use Filament\Support\Contracts\HasLabel;

/** What an integration does for a restaurant (one provider per kind). Loyalty: the group's shared points at Sufra. */
enum IntegrationKind: string implements HasLabel
{
    case Payments = 'payments';
    case Printing = 'printing';
    case Pos = 'pos';
    case Loyalty = 'loyalty';

    public function getLabel(): string
    {
        return __("integrations.kind.{$this->value}");
    }
}
