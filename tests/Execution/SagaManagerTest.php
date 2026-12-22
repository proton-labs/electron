<?php

declare(strict_types=1);

namespace Electron\Tests\Execution;

use Electron\Execution\SagaManager;
use Electron\Persistence\EventSourcedSagaRepository;
use Electron\Persistence\InMemorySagaRepository;
use Electron\Persistence\PdoSagaRepository;
use Electron\Tests\Fixtures\EventSourcedOrderSaga;
use Electron\Tests\Fixtures\OrderPlaced;
use Electron\Tests\Fixtures\PaymentConfirmed;
use Electron\Tests\Fixtures\RequestPayment;
use Electron\Tests\Fixtures\ShipmentDispatched;
use Electron\Tests\Fixtures\ShipOrder;
use Electron\Tests\Fixtures\StateOrderSaga;
use Neutron\EventStore\InMemoryEventStore;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Proton\Bus\InMemoryCommandBus;
use Proton\Bus\InMemoryEventBus;
use Proton\Command\Command;
use \PDO;
use \RuntimeException;

final class SagaManagerTest extends TestCase
{
    #[Test]
    public function orchestrates_full_state_saga_lifecycle_through_event_and_command_buses(): void
    {
        /** @var list<Command> $dispatchedCommands */
        $dispatchedCommands = [];

        $commandBus = new InMemoryCommandBus();
        $commandBus->register(RequestPayment::class, static function (Command $command) use (&$dispatchedCommands): void {
            $dispatchedCommands[] = $command;
        });
        $commandBus->register(ShipOrder::class, static function (Command $command) use (&$dispatchedCommands): void {
            $dispatchedCommands[] = $command;
        });

        /** @var InMemorySagaRepository<StateOrderSaga> $repository */
        $repository = new InMemorySagaRepository(StateOrderSaga::class);

        $manager = new SagaManager(
            sagaClass: StateOrderSaga::class,
            repository: $repository,
            commandBus: $commandBus,
            startEvents: [OrderPlaced::class],
        );

        $eventBus = new InMemoryEventBus();
        $eventBus->subscribe(OrderPlaced::class, $manager);
        $eventBus->subscribe(PaymentConfirmed::class, $manager);
        $eventBus->subscribe(ShipmentDispatched::class, $manager);

        $eventBus->publish(new PaymentConfirmed('pay-ignored', 'order-999'));
        self::assertNull($repository->load('order-999'));
        self::assertCount(0, $dispatchedCommands);

        $eventBus->publish(new OrderPlaced('order-500', 3000));
        self::assertCount(1, $dispatchedCommands);
        self::assertInstanceOf(RequestPayment::class, $dispatchedCommands[0]);
        self::assertSame('order-500', $dispatchedCommands[0]->orderId);

        $eventBus->publish(new PaymentConfirmed('pay-500', 'order-500'));
        self::assertCount(2, $dispatchedCommands);
        self::assertInstanceOf(ShipOrder::class, $dispatchedCommands[1]);

        $eventBus->publish(new ShipmentDispatched('ship-500', 'order-500'));
        $completedSaga = $repository->load('order-500');
        self::assertNotNull($completedSaga);
        self::assertTrue($completedSaga->isCompleted());
        self::assertSame([], $completedSaga->pendingCommands());

        $eventBus->publish(new PaymentConfirmed('pay-duplicate', 'order-500'));
        self::assertCount(2, $dispatchedCommands);
    }

    #[Test]
    public function recovers_pending_commands_from_pdo_repository_after_dispatch_failures(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        /** @var PdoSagaRepository<StateOrderSaga> $repository */
        $repository = new PdoSagaRepository($pdo, StateOrderSaga::class);
        $repository->initializeSchema();

        $attempts = 0;
        /** @var list<Command> $dispatchedCommands */
        $dispatchedCommands = [];

        $commandBus = new InMemoryCommandBus();
        $commandBus->register(RequestPayment::class, static function (Command $command) use (&$attempts, &$dispatchedCommands): void {
            $attempts++;
            if ($attempts <= 2) {
                throw new RuntimeException('Transient PDO dispatch failure #' . $attempts);
            }
            $dispatchedCommands[] = $command;
        });
        $commandBus->register(ShipOrder::class, static function (Command $command) use (&$dispatchedCommands): void {
            $dispatchedCommands[] = $command;
        });

        $manager = new SagaManager(
            sagaClass: StateOrderSaga::class,
            repository: $repository,
            commandBus: $commandBus,
            startEvents: [OrderPlaced::class],
        );

        // Próba 1: błąd wysyłki po zapisie do PDO
        try {
            $manager(new OrderPlaced('order-pdo-800', 1500));
            self::fail('Expected RuntimeException on attempt 1.');
        } catch (RuntimeException) {
            $persisted = $repository->load('order-pdo-800');
            self::assertNotNull($persisted);
            self::assertFalse($persisted->isPaid());
            self::assertCount(1, $persisted->pendingCommands());
            self::assertInstanceOf(RequestPayment::class, $persisted->pendingCommands()[0]);
        }

        // Próba 2: ponowna próba recovery również kończy się błędem — outbox pozostaje nienaruszony
        try {
            $manager->recover('order-pdo-800');
            self::fail('Expected RuntimeException on attempt 2.');
        } catch (RuntimeException) {
            $persisted = $repository->load('order-pdo-800');
            self::assertNotNull($persisted);
            self::assertFalse($persisted->isPaid());
            self::assertCount(1, $persisted->pendingCommands());
            self::assertInstanceOf(RequestPayment::class, $persisted->pendingCommands()[0]);
        }

        // Próba 3: recovery odblokowuje outbox i czyści pendingCommands w PDO
        $manager->recover('order-pdo-800');

        self::assertCount(1, $dispatchedCommands);
        self::assertInstanceOf(RequestPayment::class, $dispatchedCommands[0]);

        $recovered = $repository->load('order-pdo-800');
        self::assertNotNull($recovered);
        self::assertSame([], $recovered->pendingCommands());

        // Kolejny krok procesu działa normalnie
        $manager(new PaymentConfirmed('pay-pdo-800', 'order-pdo-800'));

        self::assertCount(2, $dispatchedCommands);
        self::assertInstanceOf(ShipOrder::class, $dispatchedCommands[1]);

        $updated = $repository->load('order-pdo-800');
        self::assertNotNull($updated);
        self::assertTrue($updated->isPaid());
        self::assertSame([], $updated->pendingCommands());
    }

    #[Test]
    public function recovers_pending_commands_from_event_sourced_repository_after_dispatch_failure(): void
    {
        $eventStore = new InMemoryEventStore();

        /** @var EventSourcedSagaRepository<EventSourcedOrderSaga> $repository */
        $repository = new EventSourcedSagaRepository($eventStore, EventSourcedOrderSaga::class);

        $attempts = 0;
        /** @var list<Command> $dispatchedCommands */
        $dispatchedCommands = [];

        $commandBus = new InMemoryCommandBus();
        $commandBus->register(RequestPayment::class, static function (Command $command) use (&$attempts, &$dispatchedCommands): void {
            $attempts++;
            if ($attempts === 1) {
                throw new RuntimeException('Transient ES dispatch failure');
            }
            $dispatchedCommands[] = $command;
        });
        $commandBus->register(ShipOrder::class, static function (Command $command) use (&$dispatchedCommands): void {
            $dispatchedCommands[] = $command;
        });

        $manager = new SagaManager(
            sagaClass: EventSourcedOrderSaga::class,
            repository: $repository,
            commandBus: $commandBus,
            startEvents: [OrderPlaced::class],
        );

        try {
            $manager(new OrderPlaced('order-es-900', 4500));
            self::fail('Expected RuntimeException on ES dispatch.');
        } catch (RuntimeException) {
            $persisted = $repository->load('order-es-900');
            self::assertNotNull($persisted);
            self::assertCount(1, $persisted->pendingCommands());
            self::assertInstanceOf(RequestPayment::class, $persisted->pendingCommands()[0]);
        }

        // Recovery dla EventSourcedSagaRepository
        $manager->recover('order-es-900');

        self::assertCount(1, $dispatchedCommands);
        self::assertInstanceOf(RequestPayment::class, $dispatchedCommands[0]);

        $recovered = $repository->load('order-es-900');
        self::assertNotNull($recovered);
        self::assertSame([], $recovered->pendingCommands());

        // Dalszy przebieg Sagi po odzyskaniu
        $manager(new PaymentConfirmed('pay-es-900', 'order-es-900'));

        self::assertCount(2, $dispatchedCommands);
        self::assertInstanceOf(ShipOrder::class, $dispatchedCommands[1]);

        $completedCandidate = $repository->load('order-es-900');
        self::assertNotNull($completedCandidate);
        self::assertTrue($completedCandidate->isPaid());
        self::assertSame([], $completedCandidate->pendingCommands());
    }
}