<?php

declare(strict_types=1);

namespace Electron\Execution;

use Electron\Persistence\SagaRepository;
use Electron\Routing\CorrelationResolver;
use Electron\Saga\Saga;
use Proton\Command\CommandBus;
use Proton\Event\DomainEvent;
use \InvalidArgumentException;

/**
 * @template T of Saga
 */
final readonly class SagaManager
{
    /** @var non-empty-list<class-string<DomainEvent>> */
    private array $startEvents;

    /**
     * @param class-string<T> $sagaClass
     * @param SagaRepository<T> $repository
     * @param list<class-string<DomainEvent>> $startEvents
     */
    public function __construct(
        private string $sagaClass,
        private SagaRepository $repository,
        private CommandBus $commandBus,
        array $startEvents,
        private CorrelationResolver $correlationResolver = new CorrelationResolver(),
    ) {
        if ($startEvents === []) {
            throw new InvalidArgumentException(\sprintf(
                '%s requires at least one start event class for saga %s.',
                self::class,
                $this->sagaClass,
            ));
        }

        $this->startEvents = $startEvents;
    }

    public function __invoke(DomainEvent $event): void
    {
        $sagaId = $this->correlationResolver->resolve($event);
        if ($sagaId === null) {
            return;
        }

        $saga = $this->repository->load($sagaId);

        if ($saga === null) {
            if (!$this->isStartEvent($event)) {
                return;
            }

            /** @var T $saga */
            $saga = new ($this->sagaClass)($sagaId);
        }

        if ($saga->isCompleted() && $saga->pendingCommands() === []) {
            return;
        }

        if (!$saga->isCompleted()) {
            $saga->handle($event);
            $this->repository->save($saga);
        }

        $this->flushPendingCommands($saga);
    }

    public function recover(string $sagaId): void
    {
        $saga = $this->repository->load($sagaId);
        if ($saga === null) {
            return;
        }

        $this->flushPendingCommands($saga);
    }

    /**
     * @param T $saga
     */
    private function flushPendingCommands(Saga $saga): void
    {
        $pending = $saga->pendingCommands();
        if ($pending === []) {
            return;
        }

        $dispatchedCount = 0;

        try {
            foreach ($pending as $command) {
                $this->commandBus->dispatch($command);
                $dispatchedCount++;
            }
        } finally {
            if ($dispatchedCount > 0) {
                $saga->acknowledgeCommand($dispatchedCount);
                $this->repository->save($saga);
            }
        }
    }

    private function isStartEvent(DomainEvent $event): bool
    {
        foreach ($this->startEvents as $startEventClass) {
            if ($event instanceof $startEventClass) {
                return true;
            }
        }

        return false;
    }
}