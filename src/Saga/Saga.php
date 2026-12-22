<?php

declare(strict_types=1);

namespace Electron\Saga;

use Proton\Command\Command;
use Proton\Event\DomainEvent;

interface Saga
{
    public function __construct(string $sagaId);

    public function sagaId(): string;

    public function isCompleted(): bool;

    public function handle(DomainEvent $event): void;

    /**
     * @return list<Command>
     */
    public function pendingCommands(): array;

    public function acknowledgeCommand(int $count = 1): void;
}