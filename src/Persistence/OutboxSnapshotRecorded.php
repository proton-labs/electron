<?php

declare(strict_types=1);

namespace Electron\Persistence;

use Proton\Command\Command;
use Proton\Event\DomainEvent;

/**
 * @internal
 */
final readonly class OutboxSnapshotRecorded extends DomainEvent
{
    /**
     * @param list<Command> $commands
     */
    public function __construct(
        string $sagaStreamId,
        public array $commands,
    ) {
        parent::__construct($sagaStreamId);
    }
}