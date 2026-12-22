<?php

declare(strict_types=1);

namespace Electron\Persistence;

use Electron\Saga\AbstractStateSaga;
use Electron\Saga\Saga;
use \InvalidArgumentException;

/**
 * @template T of AbstractStateSaga
 * @implements SagaRepository<T>
 */
final class InMemorySagaRepository implements SagaRepository
{
    /** @var array<string, T> */
    private array $sagas = [];

    /**
     * @param class-string<T> $sagaClass
     */
    public function __construct(
        private readonly string $sagaClass,
    ) {}

    /**
     * @return T|null
     */
    public function load(string $sagaId): ?Saga
    {
        $key = $this->storageKey($sagaId);
        if (!isset($this->sagas[$key])) {
            return null;
        }

        return clone $this->sagas[$key];
    }

    /**
     * @param T $saga
     */
    public function save(Saga $saga): void
    {
        if (!$saga instanceof $this->sagaClass) {
            throw new InvalidArgumentException(\sprintf(
                '%s expects an instance of %s, %s given.',
                self::class,
                $this->sagaClass,
                $saga::class,
            ));
        }

        $sagaId = $saga->sagaId();
        $key = $this->storageKey($sagaId);
        $expectedVersion = $saga->version();

        if (isset($this->sagas[$key])) {
            $currentVersion = $this->sagas[$key]->version();
            if ($currentVersion !== $expectedVersion) {
                throw ConcurrencyException::versionMismatch($sagaId, $expectedVersion, $currentVersion);
            }
        } elseif ($expectedVersion !== 0) {
            throw ConcurrencyException::versionMismatch($sagaId, $expectedVersion, 0);
        }

        $saga->incrementVersion();
        $this->sagas[$key] = clone $saga;
    }

    private function storageKey(string $sagaId): string
    {
        return $this->sagaClass . ':' . $sagaId;
    }
}