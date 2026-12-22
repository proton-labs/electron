<?php

declare(strict_types=1);

namespace Electron\Saga;

use Proton\Command\Command;
use Proton\Event\DomainEvent;
use \ReflectionClass;

abstract class AbstractEventSourcedSaga extends AbstractSaga
{
    private int $playhead = -1;
    private int $streamPlayhead = -1;

    /** @var list<DomainEvent> */
    private array $uncommittedEvents = [];

    /** @var list<Command> */
    private array $persistedOutboxCommands = [];

    public function playhead(): int
    {
        return $this->playhead;
    }

    public function streamPlayhead(): int
    {
        return $this->streamPlayhead;
    }

    public function syncStreamState(int $streamPlayhead): void
    {
        $this->streamPlayhead = $streamPlayhead;
        $this->persistedOutboxCommands = $this->pendingCommands();
    }

    public function hasPendingOutboxChanges(): bool
    {
        return $this->persistedOutboxCommands !== $this->pendingCommands();
    }

    /**
     * @return list<DomainEvent>
     */
    public function pullEvents(): array
    {
        $events = $this->uncommittedEvents;
        $this->uncommittedEvents = [];

        return $events;
    }

    /**
     * @param list<DomainEvent> $events
     */
    public function restoreEvents(array $events): void
    {
        $this->uncommittedEvents = [...$events, ...$this->uncommittedEvents];
    }

    /**
     * @param iterable<DomainEvent> $events
     */
    public static function reconstituteFromHistory(string $sagaId, iterable $events): static
    {
        /** @var static $saga */
        $saga = new (static::class)($sagaId);

        foreach ($events as $event) {
            $saga->applyEvent($event);
            $saga->playhead++;
            $saga->streamPlayhead++;
        }

        return $saga;
    }

    protected function recordThat(DomainEvent $event): void
    {
        $this->applyEvent($event);
        $this->playhead++;
        $this->streamPlayhead++;
        $this->uncommittedEvents[] = $event;
    }

    private function applyEvent(DomainEvent $event): void
    {
        $shortName = (new ReflectionClass($event))->getShortName();
        $handler = [$this, 'apply' . $shortName];

        if (\is_callable($handler)) {
            $handler($event);
        }
    }
}