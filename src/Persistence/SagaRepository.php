<?php

declare(strict_types=1);

namespace Electron\Persistence;

use Electron\Saga\Saga;

/**
 * @template T of Saga
 */
interface SagaRepository
{
    /**
     * @return T|null
     */
    public function load(string $sagaId): ?Saga;

    /**
     * @param T $saga
     */
    public function save(Saga $saga): void;
}
