<?php

declare(strict_types=1);

namespace Electron\Persistence;

use \RuntimeException;

final class ConcurrencyException extends RuntimeException
{
    public static function versionMismatch(string $sagaId, int $expectedVersion, int $actualVersion): self
    {
        return new self(sprintf(
            'Concurrency conflict for saga "%s": expected version %d, got %d.',
            $sagaId,
            $expectedVersion,
            $actualVersion,
        ));
    }
}
