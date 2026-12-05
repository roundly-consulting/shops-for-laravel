<?php

declare(strict_types=1);

namespace RoundlyConsulting\Shops\Orders\NumberGenerators;

use Illuminate\Database\Query\Builder;
use RoundlyConsulting\Shops\Orders\Order;

/**
 * `<two-digit year><6-digit sequence>`, e.g. `24000001`: this year's order count (soft-deleted
 * orders included) plus one, moved past any number already taken — by a force-deleted
 * order's successors or an explicitly numbered order — so it never repeats one.
 *
 * Two checkouts racing on the same count still compute the same candidate; the `orders.number`
 * unique index refuses the second insert and the order asks for a fresh number (see
 * {@see Order}). On PostgreSQL that retry sees the first order. MySQL's REPEATABLE READ keeps a
 * transaction's snapshot from its first read, so the retry would generate the same number again
 * and fail every time: on every engine but SQLite (one writer at a time) the count and the probe
 * therefore also read the committed rows through a second connection beside the transaction, and
 * a number counts as taken when either view holds it.
 */
class DefaultNumberGenerator implements NumberGenerator
{
    public function generate(Order $order): string
    {
        $sequence = $this->getNextNumber($order);

        while ($this->isTaken($order, $number = $this->format($sequence))) {
            $sequence++;
        }

        return $number;
    }

    protected function getNextNumber(Order $order): int
    {
        $count = $order->newQueryWithoutRelationships()
            ->withTrashed()
            ->whereYear('created_at', (string) now()->year)
            ->count();

        $committed = $this->committed($order)?->whereYear('created_at', (string) now()->year)->count() ?? 0;

        return max($count, $committed) + 1;
    }

    protected function format(int $sequence): string
    {
        return now()->format('y').str_pad((string) $sequence, 6, '0', STR_PAD_LEFT);
    }

    protected function isTaken(Order $order, string $number): bool
    {
        return $order->newQueryWithoutRelationships()
            ->withTrashed()
            ->where('number', $number)
            ->exists()
            || ($this->committed($order)?->where('number', $number)->exists() ?? false);
    }

    /**
     * The orders table as committed right now, read on a second connection to the same database
     * (null on SQLite, and outside a transaction, where the order's own reads are already fresh).
     */
    protected function committed(Order $order): ?Builder
    {
        $connection = $order->getConnection();

        if ($connection->getDriverName() === 'sqlite' || $connection->transactionLevel() === 0) {
            return null;
        }

        $name = $connection->getName().'::shops-committed';
        $manager = app('db');
        $committed = $manager->getConnections()[$name]
            ?? $manager->connectUsing($name, $connection->getConfig());

        return $committed->table($order->getTable())->useWritePdo();
    }
}
