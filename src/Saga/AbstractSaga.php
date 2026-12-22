<?php

declare(strict_types=1);

namespace Electron\Saga;

use Proton\Command\Command;
use Proton\Event\DomainEvent;
use \ReflectionClass;

/**
 * @phpstan-consistent-constructor
 */
abstract class AbstractSaga implements Saga
{
    private bool $completed = false;

    /** @var list<Command> */
    private array $pendingCommands = [];

    public function __construct(
        private readonly string $sagaId,
    ) {}

    public function sagaId(): string
    {
        return $this->sagaId;
    }

    public function isCompleted(): bool
    {
        return $this->completed;
    }

    public function handle(DomainEvent $event): void
    {
        if ($this->completed) {
            return;
        }

        $this->dispatchEventToHandler($event);
    }

    /**
     * @return list<Command>
     */
    public function pendingCommands(): array
    {
        return $this->pendingCommands;
    }

    /**
     * @param list<Command> $commands
     */
    public function restorePendingCommands(array $commands): void
    {
        $this->pendingCommands = $commands;
    }

    public function acknowledgeCommand(int $count = 1): void
    {
        if ($count <= 0) {
            return;
        }

        $this->pendingCommands = \array_slice($this->pendingCommands, $count);
    }

    protected function dispatch(Command $command): void
    {
        $this->pendingCommands[] = $command;
    }

    protected function complete(): void
    {
        $this->completed = true;
    }

    private function dispatchEventToHandler(DomainEvent $event): void
    {
        $shortName = (new ReflectionClass($event))->getShortName();
        $handler = [$this, 'on' . $shortName];

        if (\is_callable($handler)) {
            $handler($event);
        }
    }
}