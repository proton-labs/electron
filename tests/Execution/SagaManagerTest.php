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
        $repository = new InMemorySagaRepository();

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

        // 1. Zdarzenie niebędące startowym dla nieistniejącej Sagi zostaje zignorowane
        $eventBus->publish(new PaymentConfirmed('pay-ignored', 'order-999'));
        self::assertNull($repository->load('order-999'));
        self::assertCount(0, $dispatchedCommands);

        // 2. Start Sagi
        $eventBus->publish(new OrderPlaced('order-500', 3000));
        self::assertCount(1, $dispatchedCommands);
        self::assertInstanceOf(RequestPayment::class, $dispatchedCommands[0]);
        self::assertSame('order-500', $dispatchedCommands[0]->orderId);

        // 3. Krok pośredni
        $eventBus->publish(new PaymentConfirmed('pay-500', 'order-500'));
        self::assertCount(2, $dispatchedCommands);
        self::assertInstanceOf(ShipOrder::class, $dispatchedCommands[1]);

        // 4. Zakończenie procesu
        $eventBus->publish(new ShipmentDispatched('ship-500', 'order-500'));
        $completedSaga = $repository->load('order-500');
        self::assertNotNull($completedSaga);
        self::assertTrue($completedSaga->isCompleted());

        // 5. Kolejne zdarzenia po zakończeniu Sagi są ignorowane
        $eventBus->publish(new PaymentConfirmed('pay-duplicate', 'order-500'));
        self::assertCount(2, $dispatchedCommands);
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
        self::assertCount(3, $eventStore->load('order-700'));
    }
}