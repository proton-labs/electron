<?php

declare(strict_types=1);

namespace Electron\Persistence;

use Electron\Saga\AbstractEventSourcedSaga;
use Electron\Saga\Saga;
use Neutron\EventStore\ConcurrencyException as NeutronConcurrencyException;
use Neutron\EventStore\EventStore;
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

        return ($this->sagaClass)::reconstituteFromHistory($sagaId, $events);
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
        if ($uncommittedEvents === []) {
            return;
        }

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

    private function streamId(string $sagaId): string
    {
        return $this->sagaClass . ':' . $sagaId;
    }
}