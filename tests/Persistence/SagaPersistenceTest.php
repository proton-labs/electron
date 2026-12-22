<?php

declare(strict_types=1);

namespace Electron\Tests\Persistence;

use Electron\Persistence\ConcurrencyException;
use Electron\Persistence\EventSourcedSagaRepository;
use Electron\Persistence\InMemorySagaRepository;
use Electron\Persistence\PdoSagaRepository;
use Electron\Tests\Fixtures\EventSourcedOrderSaga;
use Electron\Tests\Fixtures\OrderPlaced;
use Electron\Tests\Fixtures\PaymentConfirmed;
use Electron\Tests\Fixtures\ShipmentDispatched;
use Electron\Tests\Fixtures\StateOrderSaga;
use Neutron\EventStore\InMemoryEventStore;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use \PDO;

final class SagaPersistenceTest extends TestCase
{
    #[Test]
    public function in_memory_repository_persists_state_and_enforces_optimistic_concurrency(): void
    {
        /** @var InMemorySagaRepository<StateOrderSaga> $repository */
        $repository = new InMemorySagaRepository(StateOrderSaga::class);

        $saga = new StateOrderSaga('order-1');
        $saga->handle(new OrderPlaced('order-1', 500));
        $repository->save($saga);

        $loadedA = $repository->load('order-1');
        $loadedB = $repository->load('order-1');

        self::assertInstanceOf(StateOrderSaga::class, $loadedA);
        self::assertInstanceOf(StateOrderSaga::class, $loadedB);
        self::assertSame(1, $loadedA->version());

        $loadedA->handle(new PaymentConfirmed('pay-1', 'order-1'));
        $repository->save($loadedA);

        $loadedB->handle(new PaymentConfirmed('pay-2', 'order-1'));

        $this->expectException(ConcurrencyException::class);
        $repository->save($loadedB);
    }

    #[Test]
    public function pdo_repository_persists_and_reloads_state_saga(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        /** @var PdoSagaRepository<StateOrderSaga> $repository */
        $repository = new PdoSagaRepository($pdo, StateOrderSaga::class);
        $repository->initializeSchema();

        $saga = new StateOrderSaga('order-2');
        $saga->handle(new OrderPlaced('order-2', 1200));
        $repository->save($saga);

        $reloaded = $repository->load('order-2');
        self::assertInstanceOf(StateOrderSaga::class, $reloaded);
        self::assertFalse($reloaded->isPaid());
        self::assertSame(1, $reloaded->version());

        $reloaded->handle(new PaymentConfirmed('pay-1', 'order-2'));
        $reloaded->handle(new ShipmentDispatched('ship-1', 'order-2'));
        $repository->save($reloaded);

        $completed = $repository->load('order-2');
        self::assertInstanceOf(StateOrderSaga::class, $completed);
        self::assertTrue($completed->isPaid());
        self::assertTrue($completed->isShipped());
        self::assertTrue($completed->isCompleted());
        self::assertSame(2, $completed->version());
    }

    #[Test]
    public function pdo_repository_does_not_mutate_version_on_failed_write_allowing_safe_retry_rejection(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        /** @var PdoSagaRepository<StateOrderSaga> $repository */
        $repository = new PdoSagaRepository($pdo, StateOrderSaga::class);
        $repository->initializeSchema();

        $saga = new StateOrderSaga('order-3');
        $repository->save($saga);

        $winner = $repository->load('order-3');
        $stale = $repository->load('order-3');
        self::assertNotNull($winner);
        self::assertNotNull($stale);

        // Zwycięzca podbija wersję do 2
        $repository->save($winner);
        self::assertSame(2, $winner->version());

        // Pierwsza próba zapisu nieaktualnego obiektu (wersja 1) rzuca wyjątek i NIE zmienia jego wersji
        try {
            $repository->save($stale);
            self::fail('Expected ConcurrencyException was not thrown.');
        } catch (ConcurrencyException) {
            self::assertSame(1, $stale->version());
        }

        // Ponowna próba zapisu tego samego nieaktualnego obiektu nadal musi zostać odrzucona
        $this->expectException(ConcurrencyException::class);
        $repository->save($stale);
    }

    #[Test]
    public function event_sourced_repository_reconstitutes_saga_from_event_store_with_namespaced_stream(): void
    {
        $eventStore = new InMemoryEventStore();

        /** @var EventSourcedSagaRepository<EventSourcedOrderSaga> $repository */
        $repository = new EventSourcedSagaRepository($eventStore, EventSourcedOrderSaga::class);

        $saga = new EventSourcedOrderSaga('order-4');
        $saga->handle(new OrderPlaced('order-4', 990));
        $saga->handle(new PaymentConfirmed('pay-4', 'order-4'));
        $repository->save($saga);

        // Strumień w EventStore jest izolowany prefiksem klasy Sagi
        self::assertCount(2, $eventStore->load(EventSourcedOrderSaga::class . ':order-4'));
        self::assertCount(0, $eventStore->load('order-4'));

        $reloaded = $repository->load('order-4');
        self::assertInstanceOf(EventSourcedOrderSaga::class, $reloaded);
        self::assertTrue($reloaded->isPaid());
        self::assertFalse($reloaded->isShipped());
        self::assertFalse($reloaded->isCompleted());

        $reloaded->handle(new ShipmentDispatched('ship-4', 'order-4'));
        $repository->save($reloaded);

        $finished = $repository->load('order-4');
        self::assertInstanceOf(EventSourcedOrderSaga::class, $finished);
        self::assertTrue($finished->isShipped());
        self::assertTrue($finished->isCompleted());
    }
}