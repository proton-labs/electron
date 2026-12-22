<?php

declare(strict_types=1);

namespace Electron\Tests\Fixtures;

use Proton\Event\DomainEvent;

final readonly class UncorrelatedEvent extends DomainEvent
{
    public function __construct(string $id)
    {
        parent::__construct($id);
    }
}
