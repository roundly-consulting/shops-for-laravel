<?php

declare(strict_types=1);

namespace RoundlyConsulting\Shops\Support;

use RoundlyConsulting\Shops\Products\ProductVariant;

/**
 * Locks variant rows for update in ascending key order. Checkout, cancel and fulfilment all take
 * their variant locks this way, before anything references the rows, so two of them holding the
 * same variants in opposite line order wait for each other instead of deadlocking (a line's
 * foreign key takes a shared lock on its variant, which a later update lock would wait on).
 *
 * @internal
 */
final class VariantLocks
{
    /**
     * @param  iterable<int|string|null>  $ids
     */
    public static function lock(iterable $ids): void
    {
        $keys = [];

        foreach ($ids as $id) {
            if ($id !== null) {
                $keys[(string) $id] = $id;
            }
        }

        if ($keys === []) {
            return;
        }

        // The database orders the rows it locks, so integer and uuid/ulid keys lock alike.
        ProductVariant::query()
            ->withTrashed()
            ->whereKey(array_values($keys))
            ->orderBy((new ProductVariant)->getKeyName())
            ->lockForUpdate()
            ->get();
    }
}
