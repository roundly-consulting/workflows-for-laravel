<?php

declare(strict_types=1);

namespace RoundlyConsulting\Workflows\Support\Engine;

use Closure;
use Illuminate\Database\Connection;
use Throwable;

/**
 * Runs work in a transaction. When the work committed but an after-commit callback failed (a
 * host listener of a package event, a job dispatch), the data stands: the failure is reported and
 * the committed value comes back, so the caller neither retries a write that landed nor skips the
 * work that follows the commit.
 *
 * @internal
 */
final class Committed
{
    /**
     * @template TReturn
     *
     * @param  Closure(): TReturn  $work
     * @return TReturn
     */
    public static function run(Connection $connection, Closure $work): mixed
    {
        $committed = false;
        $value = null;

        try {
            return $connection->transaction(static function () use ($connection, $work, &$committed, &$value): mixed {
                // First in line: it runs before every callback the work queues.
                $connection->afterCommit(static function () use (&$committed): void {
                    $committed = true;
                });

                return $value = $work();
            });
        } catch (Throwable $exception) {
            if (! $committed) {
                throw $exception;
            }

            report($exception);

            /** @var TReturn $value */
            return $value;
        }
    }
}
