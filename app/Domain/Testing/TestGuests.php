<?php

declare(strict_types=1);

namespace App\Domain\Testing;

use App\Domain\Customers\Models\Customer;
use App\Domain\Tenancy\Models\Restaurant;

/**
 * The test guests of a restaurant in test mode: a pool of twelve, reused so
 * they build a little history. Their numbers (+974 1000 91xx) cannot exist in
 * Qatar, they never agree to offers, and nothing is ever sent to them.
 */
final class TestGuests
{
    public const POOL = 12;

    public function pick(Restaurant $restaurant): Customer
    {
        $slot = random_int(1, self::POOL);
        $names = (array) __('testing.guests', [], $restaurant->default_locale ?: 'ar');
        $name = (string) ($names[($slot - 1) % max(1, count($names))] ?? 'Guest');

        $guest = Customer::withoutTenancy()->firstOrNew(['restaurant_id' => $restaurant->id, 'phone' => '+9741000'.(9100 + $slot)]);

        if (! $guest->exists) {
            // is_test is never mass-assignable: only test mode marks a guest as test.
            $guest->forceFill([
                'name' => __('testing.guest_prefix', [], $restaurant->default_locale ?: 'ar').' '.$name,
                'locale' => $restaurant->default_locale ?: 'ar',
                'is_test' => true,
            ])->save();
        }

        return $guest;
    }
}
