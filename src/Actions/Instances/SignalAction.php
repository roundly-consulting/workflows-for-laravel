<?php

declare(strict_types=1);

namespace RoundlyConsulting\Workflows\Actions\Instances;

use Illuminate\Database\Eloquent\Model;
use RoundlyConsulting\Workflows\Support\Engine\Signals;
use RoundlyConsulting\Workflows\Support\Owners;

/**
 * Delivers a signal key to the pending event waits listening for it that the subject and owner
 * reach (the owner defaults to the subject's, as `emit` resolves it). Internal `@` keys
 * (approval rounds, child ends) are the engine's own: they reach nothing here.
 *
 * @internal
 */
final readonly class SignalAction
{
    public function __construct(
        private Signals $signals,
        private Owners $owners,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public function execute(string $key, ?Model $subject = null, array $payload = [], ?Model $owner = null): int
    {
        if (str_starts_with($key, '@')) {
            return 0;
        }

        if ($owner === null && $subject !== null) {
            $owner = $this->owners->ownerOf($subject);
        }

        return $this->signals->send($key, $subject, $payload, $owner);
    }
}
