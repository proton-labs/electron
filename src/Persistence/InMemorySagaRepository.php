<?php

declare(strict_types=1);

namespace Electron\Persistence;

use Electron\Saga\AbstractStateSaga;
use Electron\Saga\Saga;

/**
 * @template T of AbstractStateSaga
 * @implements SagaRepository<T>
 */
final class InMemorySagaRepository implements SagaRepository
{
    /** @var array<string, T> */
    private array $sagas = [];

    /**
     * @return T|null
     */
    public function load(string $sagaId): ?Saga
    {
        if (!isset($this->sagas[$sagaId])) {
            return null;
        }

        return clone $this->sagas[$sagaId];
    }

    /**
     * @param T $saga
     */
    public function save(Saga $saga): void
    {
        $sagaId = $saga->sagaId();
        $expectedVersion = $saga->version();

        if (isset($this->sagas[$sagaId])) {
            $currentVersion = $this->sagas[$sagaId]->version();
            if ($currentVersion !== $expectedVersion) {
                throw ConcurrencyException::versionMismatch($sagaId, $expectedVersion, $currentVersion);
            }
        } elseif ($expectedVersion !== 0) {
            throw ConcurrencyException::versionMismatch($sagaId, $expectedVersion, 0);
        }

        $saga->incrementVersion();
        $this->sagas[$sagaId] = clone $saga;
    }
}