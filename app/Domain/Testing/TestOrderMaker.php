<?php

declare(strict_types=1);

namespace App\Domain\Testing;

use App\Domain\Branches\Models\Branch;
use App\Domain\Customers\Models\Customer;
use App\Domain\Menu\Enums\ProductType;
use App\Domain\Menu\Models\BranchProduct;
use App\Domain\Menu\Models\ModifierGroup;
use App\Domain\Menu\Models\ModifierOption;
use App\Domain\Menu\Models\Product;
use App\Domain\Ordering\Actions\PlaceOrder;
use App\Domain\Ordering\Data\OrderRequest;
use App\Domain\Ordering\Enums\PaymentMethod;
use App\Domain\Ordering\Exceptions\OrderRejected;
use App\Domain\Ordering\InvalidChoice;
use App\Domain\Ordering\Models\Order;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * A test guest's order through the real checkout: one to three available
 * items with valid option choices, pay at pickup, a car. Items the branch
 * refuses are swapped for others; null when nothing can be ordered.
 */
final class TestOrderMaker
{
    private const CARS = [
        ['color' => 'White', 'make' => 'Land Cruiser', 'plate' => '214587'],
        ['color' => 'Black', 'make' => 'Patrol', 'plate' => '330912'],
        ['color' => 'Silver', 'make' => 'Camry', 'plate' => '118264'],
        ['color' => 'Red', 'make' => 'Mustang', 'plate' => '77410'],
        ['color' => 'Grey', 'make' => 'Prado', 'plate' => '452190'],
    ];

    public function __construct(private readonly PlaceOrder $place) {}

    public function make(Branch $branch, Customer $guest): ?Order
    {
        $products = Product::withoutTenancy()
            ->with(['modifierGroups.options'])
            ->where('restaurant_id', $branch->restaurant_id)
            ->where('is_available', true)
            ->where('type', '!=', ProductType::Combo->value)
            // Never touch the branch's real daily stock.
            ->whereNotIn('id', BranchProduct::withoutTenancy()->where('branch_id', $branch->id)->whereNotNull('daily_stock')->select('product_id'))
            ->inRandomOrder()
            ->limit(12)
            ->get();

        $pool = $products->values()->all();

        for ($attempt = 0; $attempt < 3; $attempt++) {
            if ($pool === []) {
                break;
            }

            /** @var list<Product> $chosen */
            $chosen = array_splice($pool, 0, random_int(1, min(3, count($pool))));
            $lines = [];
            foreach ($chosen as $i => $product) {
                $lines[] = ['key' => 'test-'.$i, 'product_id' => $product->id, 'quantity' => random_int(1, 2), 'options' => $this->choices($product)];
            }

            try {
                $order = $this->place->handle(new OrderRequest(
                    customer: $guest,
                    branch: $branch,
                    lines: $lines,
                    paymentMethod: PaymentMethod::PayAtPickup,
                    idempotencyKey: (string) Str::uuid(),
                    source: ['channel' => 'test_mode'],
                ));
            } catch (OrderRejected|InvalidChoice $e) {
                $reason = $e->getMessage();

                continue;
            }

            $order->forceFill(['is_test' => true, 'vehicle' => self::CARS[array_rand(self::CARS)]])->save();

            return $order;
        }

        Log::info('Test mode found nothing it could order', ['branch' => $branch->id, 'reason' => $reason ?? 'no products']);

        return null;
    }

    /**
     * The fewest available options each group needs (groups that need none keep their defaults).
     *
     * @return array<int, list<int>>
     */
    private function choices(Product $product): array
    {
        $choices = [];

        foreach ($product->modifierGroups as $group) {
            /** @var ModifierGroup $group */
            if ($group->min_select < 1) {
                continue;
            }

            $choices[$group->id] = array_values($group->options
                ->filter(fn (ModifierOption $o): bool => $o->is_available)
                ->take($group->min_select)
                ->map(fn (ModifierOption $o): int => $o->id)
                ->all());
        }

        return $choices;
    }
}
