<?php

declare(strict_types=1);

namespace RoundlyConsulting\Shops\Support;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\Connection;
use Throwable;

/**
 * Fires the package's events once the write that caused them commits (at once outside a
 * transaction), each on its own: a listener's failure is reported, never thrown. The write has
 * committed by then, so a thrown error would invite a retry that books it twice (a second stock
 * receipt, a refund that can no longer run), and the events after it would never fire.
 *
 * @internal
 */
final class AfterCommit
{
    public static function dispatch(Connection $connection, object $event): void
    {
        $connection->afterCommit(static function () use ($event): void {
            try {
                event($event);
            } catch (Throwable $e) {
                app(ExceptionHandler::class)->report($e);
            }
        });
    }
}
