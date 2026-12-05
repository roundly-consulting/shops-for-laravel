<?php

declare(strict_types=1);

namespace RoundlyConsulting\Shops\Actions\Orders;

use RoundlyConsulting\Shops\Actions\Inventory\AdjustStockAction;
use RoundlyConsulting\Shops\Inventory\Enums\StockReason;
use RoundlyConsulting\Shops\Orders\Order;
use RoundlyConsulting\Shops\Support\VariantLocks;

/**
 * Releases the stock previously reserved for an order. Used when an order is
 * canceled (`sell: false` — quantity returns to availability) or fulfilled
 * (`sell: true` — the reservation is converted into an actual sale, decrementing
 * on-hand stock).
 *
 * Building block of the cancel/fulfil transitions ({@see TransitionOrderStatusAction}); not on
 * the facade.
 *
 * @internal
 */
final class ReleaseStockAction
{
    public function __construct(
        private readonly AdjustStockAction $adjustStock,
    ) {}

    public function execute(Order $order, bool $sell = false): void
    {
        $order->getConnection()->transaction(function () use ($order, $sell): void {
            // Key order, never line order: two orders holding the same variants in opposite order
            // must take the locks alike or deadlock.
            $items = $order->items()->with('variant')->get()->sortBy('product_variant_id')->values();
            VariantLocks::lock($items->pluck('product_variant_id'));

            foreach ($items as $item) {
                $variant = $item->variant;

                if ($variant === null) {
                    continue;
                }

                // Free the held reservation regardless of outcome.
                $this->adjustStock->execute(
                    $variant,
                    -$item->quantity,
                    StockReason::Released,
                    $order,
                );

                if ($sell) {
                    $this->adjustStock->execute(
                        $variant->refresh(),
                        -$item->quantity,
                        StockReason::Sold,
                        $order,
                    );
                }
            }
        });
    }
}
