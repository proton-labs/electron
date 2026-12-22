<?php

declare(strict_types=1);

namespace Electron\Tests\Execution;

use Electron\Execution\SagaManager;
use Electron\Persistence\EventSourcedSagaRepository;
use Electron\Persistence\InMemorySagaRepository;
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
    public function recovers_pending_commands_when_dispatch_fails_after_persistence(): void
    {
        $attempts = 0;
        /** @var list<Command> $dispatchedCommands */
        $dispatchedCommands = [];

        $commandBus = new InMemoryCommandBus();
        $commandBus->register(RequestPayment::class, static function (Command $command) use (&$attempts, &$dispatchedCommands): void {
            $attempts++;
            if ($attempts === 1) {
                throw new RuntimeException('Transient bus failure');
            }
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

        try {
            $manager(new OrderPlaced('order-800', 1500));
            self::fail('Expected RuntimeException was not thrown.');
        } catch (RuntimeException) {
            // Komenda została utrwalona w outboxie Sagi mimo błędu wysyłki
            $persisted = $repository->load('order-800');
            self::assertNotNull($persisted);
            self::assertCount(1, $persisted->pendingCommands());
        }

        // Kolejne zdarzenie najpierw domyka zaległą komendę z outboxa, a potem przetwarza bieżące zdarzenie
        $manager(new PaymentConfirmed('pay-800', 'order-800'));

        self::assertCount(2, $dispatchedCommands);
        self::assertInstanceOf(RequestPayment::class, $dispatchedCommands[0]);
        self::assertInstanceOf(ShipOrder::class, $dispatchedCommands[1]);

        $updated = $repository->load('order-800');
        self::assertNotNull($updated);
        self::assertSame([], $updated->pendingCommands());
    }

    #[Test]
    public function orchestrates_full_event_sourced_saga_lifecycle_through_event_and_command_buses(): void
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

        $eventStore = new InMemoryEventStore();

        /** @var EventSourcedSagaRepository<EventSourcedOrderSaga> $repository */
        $repository = new EventSourcedSagaRepository($eventStore, EventSourcedOrderSaga::class);

        $manager = new SagaManager(
            sagaClass: EventSourcedOrderSaga::class,
            repository: $repository,
            commandBus: $commandBus,
            startEvents: [OrderPlaced::class],
        );

        $eventBus = new InMemoryEventBus();
        $eventBus->subscribe(OrderPlaced::class, $manager);
        $eventBus->subscribe(PaymentConfirmed::class, $manager);
        $eventBus->subscribe(ShipmentDispatched::class, $manager);

        $eventBus->publish(new OrderPlaced('order-700', 4500));
        self::assertCount(1, $dispatchedCommands);
        self::assertInstanceOf(RequestPayment::class, $dispatchedCommands[0]);

        $eventBus->publish(new PaymentConfirmed('pay-700', 'order-700'));
        self::assertCount(2, $dispatchedCommands);
        self::assertInstanceOf(ShipOrder::class, $dispatchedCommands[1]);

        $eventBus->publish(new ShipmentDispatched('ship-700', 'order-700'));

        $completedSaga = $repository->load('order-700');
        self::assertInstanceOf(EventSourcedOrderSaga::class, $completedSaga);
        self::assertTrue($completedSaga->isPaid());
        self::assertTrue($completedSaga->isShipped());
        self::assertTrue($completedSaga->isCompleted());
        self::assertCount(3, $eventStore->load(EventSourcedOrderSaga::class . ':order-700'));
    }
}