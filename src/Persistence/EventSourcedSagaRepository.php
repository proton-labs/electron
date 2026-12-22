<?php

declare(strict_types=1);

namespace Electron\Persistence;

use Electron\Saga\AbstractEventSourcedSaga;
use Electron\Saga\Saga;
use Neutron\EventStore\ConcurrencyException as NeutronConcurrencyException;
use Neutron\EventStore\EventStore;
use Proton\Command\Command;
use Proton\Event\DomainEvent;
use \InvalidArgumentException;
use \Throwable;

/**
 * @template T of AbstractEventSourcedSaga
 * @implements SagaRepository<T>
 */
final readonly class EventSourcedSagaRepository implements SagaRepository
{
    /**
     * @param class-string<T> $sagaClass
     */
    public function __construct(
        private EventStore $eventStore,
        private string $sagaClass,
    ) {}

    /**
     * @return T|null
     */
    public function load(string $sagaId): ?Saga
    {
        $streamEvents = $this->eventStore->load($this->streamId($sagaId));

        if ($streamEvents === []) {
            return null;
        }

        /** @var list<DomainEvent> $domainEvents */
        $domainEvents = [];
        /** @var list<Command> $latestOutboxCommands */
        $latestOutboxCommands = [];

        foreach ($streamEvents as $event) {
            if ($event instanceof OutboxSnapshotRecorded) {
                $latestOutboxCommands = $event->commands;
                continue;
            }

            $domainEvents[] = $event;
        }

        if ($domainEvents === []) {
            return null;
        }

        $saga = ($this->sagaClass)::reconstituteFromHistory($sagaId, $domainEvents);
        $saga->restorePendingCommands($latestOutboxCommands);

        return $saga;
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

        $streamId = $this->streamId($saga->sagaId());
        $existingStream = $this->eventStore->load($streamId);
        $currentStreamPlayhead = \count($existingStream) - 1;

        /** @var list<Command> $persistedOutbox */
        $persistedOutbox = [];
        foreach ($existingStream as $event) {
            if ($event instanceof OutboxSnapshotRecorded) {
                $persistedOutbox = $event->commands;
            }
        }

        $uncommittedEvents = $saga->pullEvents();
        $currentPendingCommands = $saga->pendingCommands();
        $outboxChanged = $persistedOutbox !== $currentPendingCommands;

        if ($uncommittedEvents === [] && !$outboxChanged) {
            return;
        }

        /** @var list<DomainEvent> $eventsToAppend */
        $eventsToAppend = $uncommittedEvents;

        if ($outboxChanged) {
            $eventsToAppend[] = new OutboxSnapshotRecorded($streamId, $currentPendingCommands);
        }

        try {
            $this->eventStore->append($streamId, $eventsToAppend, $currentStreamPlayhead);
        } catch (NeutronConcurrencyException $e) {
            if ($uncommittedEvents !== []) {
                $saga->restoreEvents($uncommittedEvents);
            }

            throw new ConcurrencyException($e->getMessage(), 0, $e);
        } catch (Throwable $e) {
            if ($uncommittedEvents !== []) {
                $saga->restoreEvents($uncommittedEvents);
            }

            throw $e;
        }
    }

    private function streamId(string $sagaId): string
    {
        return $this->sagaClass . ':' . $sagaId;
    }
}