<?php

declare(strict_types=1);

namespace Electron\Saga;

abstract class AbstractStateSaga extends AbstractSaga
{
    private int $version = 0;

    public function version(): int
    {
        return $this->version;
    }

    public function incrementVersion(): void
    {
        $this->version++;
    }
}
