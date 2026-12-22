<?php

declare(strict_types=1);

namespace Electron\Persistence;

use Electron\Saga\AbstractEventSourcedSaga;
use Electron\Saga\Saga;
use Neutron\EventStore\ConcurrencyException as NeutronConcurrencyException;
use Neutron\EventStore\EventStore;
use Proton\Command\Command;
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
        $events = $this->eventStore->load($this->streamId($sagaId));

        if ($events === []) {
            return null;
        }

        $saga = ($this->sagaClass)::reconstituteFromHistory($sagaId, $events);
        $pendingCommands = $this->loadOutboxCommands($sagaId);
        $saga->restorePendingCommands($pendingCommands);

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

        $uncommittedEvents = $saga->pullEvents();
        if ($uncommittedEvents !== []) {
            $expectedPlayhead = $saga->playhead() - \count($uncommittedEvents);

            try {
                $this->eventStore->append($this->streamId($saga->sagaId()), $uncommittedEvents, $expectedPlayhead);
            } catch (NeutronConcurrencyException $e) {
                $saga->restoreEvents($uncommittedEvents);

                throw new ConcurrencyException($e->getMessage(), 0, $e);
            } catch (Throwable $e) {
                $saga->restoreEvents($uncommittedEvents);

                throw $e;
            }
        }

        $this->persistOutboxCommands($saga->sagaId(), $saga->pendingCommands());
    }

    /**
     * @return list<Command>
     */
    private function loadOutboxCommands(string $sagaId): array
    {
        $outboxEvents = $this->eventStore->load($this->outboxStreamId($sagaId));
        if ($outboxEvents === []) {
            return [];
        }

        $lastEvent = $outboxEvents[\array_key_last($outboxEvents)];
        if (!$lastEvent instanceof OutboxSnapshotRecorded) {
            return [];
        }

        return $lastEvent->commands;
    }

    /**
     * @param list<Command> $commands
     */
    private function persistOutboxCommands(string $sagaId, array $commands): void
    {
        $currentOutbox = $this->loadOutboxCommands($sagaId);
        if ($currentOutbox === $commands) {
            return;
        }

        $outboxStreamId = $this->outboxStreamId($sagaId);
        $this->eventStore->append($outboxStreamId, [
            new OutboxSnapshotRecorded($outboxStreamId, $commands),
        ]);
    }

    private function streamId(string $sagaId): string
    {
        return $this->sagaClass . ':' . $sagaId;
    }

    private function outboxStreamId(string $sagaId): string
    {
        return $this->sagaClass . ':outbox:' . $sagaId;
    }
}