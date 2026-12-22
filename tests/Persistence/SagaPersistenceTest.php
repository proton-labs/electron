<?php

declare(strict_types=1);

namespace Electron\Tests\Persistence;

use Electron\Persistence\ConcurrencyException;
use Electron\Persistence\EventSourcedSagaRepository;
use Electron\Persistence\InMemorySagaRepository;
use Electron\Persistence\PdoSagaRepository;
use Electron\Tests\Fixtures\SecondaryStateOrderSaga;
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

        try {
            $repository->save($loadedB);
            self::fail('Expected ConcurrencyException was not thrown.');
        } catch (ConcurrencyException) {
            self::assertSame(1, $loadedB->version());
        }
    }

    #[Test]
    public function pdo_repository_persists_and_reloads_state_saga_with_typed_outbox_commands(): void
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
        self::assertCount(1, $reloaded->pendingCommands());
        self::assertInstanceOf(RequestPayment::class, $reloaded->pendingCommands()[0]);
        self::assertSame('order-2', $reloaded->pendingCommands()[0]->orderId);
        self::assertSame(1200, $reloaded->pendingCommands()[0]->amount);

        $reloaded->acknowledgeCommand(1);
        $reloaded->handle(new PaymentConfirmed('pay-1', 'order-2'));
        $reloaded->acknowledgeCommand(1);
        $reloaded->handle(new ShipmentDispatched('ship-1', 'order-2'));
        $repository->save($reloaded);

        $completed = $repository->load('order-2');
        self::assertInstanceOf(StateOrderSaga::class, $completed);
        self::assertTrue($completed->isPaid());
        self::assertTrue($completed->isShipped());
        self::assertTrue($completed->isCompleted());
        self::assertSame([], $completed->pendingCommands());
        self::assertSame(2, $completed->version());
    }

    #[Test]
    public function pdo_repository_migrates_legacy_schema_and_composite_primary_key(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        $pdo->exec('CREATE TABLE electron_sagas (
            saga_id VARCHAR(255) NOT NULL PRIMARY KEY,
            saga_type VARCHAR(255) NOT NULL,
            payload TEXT NOT NULL,
            version INT NOT NULL,
            completed SMALLINT NOT NULL DEFAULT 0,
            updated_at VARCHAR(64) NOT NULL
        )');

        $legacySaga = new StateOrderSaga('legacy-1');
        $legacySaga->incrementVersion();
        $stmt = $pdo->prepare('INSERT INTO electron_sagas (saga_id, saga_type, payload, version, completed, updated_at) VALUES (?, ?, ?, ?, ?, ?)');
        $stmt->execute(['legacy-1', StateOrderSaga::class, \serialize($legacySaga), 1, 0, '2026-12-22T00:00:00+00:00']);

        /** @var PdoSagaRepository<StateOrderSaga> $repository */
        $repository = new PdoSagaRepository($pdo, StateOrderSaga::class);
        $repository->initializeSchema();

        $loaded = $repository->load('legacy-1');
        self::assertInstanceOf(StateOrderSaga::class, $loaded);
        self::assertSame([], $loaded->pendingCommands());

        $loaded->handle(new PaymentConfirmed('pay-legacy', 'legacy-1'));
        $repository->save($loaded);

        $otherSaga = new SecondaryStateOrderSaga('legacy-1');
        /** @var PdoSagaRepository<SecondaryStateOrderSaga> $otherRepository */
        $otherRepository = new PdoSagaRepository($pdo, SecondaryStateOrderSaga::class);
        $otherRepository->save($otherSaga);

        $reloaded = $repository->load('legacy-1');
        self::assertInstanceOf(StateOrderSaga::class, $reloaded);
        self::assertTrue($reloaded->isPaid());
        self::assertCount(1, $reloaded->pendingCommands());
        self::assertInstanceOf(ShipOrder::class, $reloaded->pendingCommands()[0]);
        self::assertNotNull($otherRepository->load('legacy-1'));
    }

    #[Test]
    public function pdo_repository_does_not_corrupt_version_after_failed_optimistic_write(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        /** @var PdoSagaRepository<StateOrderSaga> $repository */
        $repository = new PdoSagaRepository($pdo, StateOrderSaga::class);
        $repository->initializeSchema();

        $saga = new StateOrderSaga('order-3');
        $repository->save($saga);

        $copy1 = $repository->load('order-3');
        $copy2 = $repository->load('order-3');
        self::assertNotNull($copy1);
        self::assertNotNull($copy2);

        $repository->save($copy1);
        self::assertSame(2, $copy1->version());

        try {
            $repository->save($copy2);
            self::fail('Expected ConcurrencyException was not thrown.');
        } catch (ConcurrencyException) {
            self::assertSame(1, $copy2->version());
        }

        $this->expectException(ConcurrencyException::class);
        $repository->save($copy2);
    }

    #[Test]
    public function event_sourced_repository_persists_and_reloads_pending_outbox_commands(): void
    {
        $eventStore = new InMemoryEventStore();

        /** @var EventSourcedSagaRepository<EventSourcedOrderSaga> $repository */
        $repository = new EventSourcedSagaRepository($eventStore, EventSourcedOrderSaga::class);

        $saga = new EventSourcedOrderSaga('order-4');
        $saga->handle(new OrderPlaced('order-4', 990));
        $saga->handle(new PaymentConfirmed('pay-4', 'order-4'));
        $repository->save($saga);

        self::assertCount(3, $eventStore->load(EventSourcedOrderSaga::class . ':order-4'));
        self::assertCount(0, $eventStore->load('order-4'));

        $reloaded = $repository->load('order-4');
        self::assertInstanceOf(EventSourcedOrderSaga::class, $reloaded);
        self::assertTrue($reloaded->isPaid());
        self::assertFalse($reloaded->isShipped());
        self::assertCount(2, $reloaded->pendingCommands());
        self::assertInstanceOf(RequestPayment::class, $reloaded->pendingCommands()[0]);
        self::assertInstanceOf(ShipOrder::class, $reloaded->pendingCommands()[1]);

        $reloaded->acknowledgeCommand(1);
        $repository->save($reloaded);

        $afterPartialAck = $repository->load('order-4');
        self::assertInstanceOf(EventSourcedOrderSaga::class, $afterPartialAck);
        self::assertCount(1, $afterPartialAck->pendingCommands());
        self::assertInstanceOf(ShipOrder::class, $afterPartialAck->pendingCommands()[0]);

        $afterPartialAck->acknowledgeCommand(1);
        $afterPartialAck->handle(new ShipmentDispatched('ship-4', 'order-4'));
        $repository->save($afterPartialAck);

        $finished = $repository->load('order-4');
        self::assertInstanceOf(EventSourcedOrderSaga::class, $finished);
        self::assertTrue($finished->isShipped());
        self::assertTrue($finished->isCompleted());
        self::assertSame([], $finished->pendingCommands());
    }

    #[Test]
    public function event_sourced_repository_enforces_optimistic_concurrency_on_stale_saga(): void
    {
        $eventStore = new InMemoryEventStore();

        /** @var EventSourcedSagaRepository<EventSourcedOrderSaga> $repository */
        $repository = new EventSourcedSagaRepository($eventStore, EventSourcedOrderSaga::class);

        $saga = new EventSourcedOrderSaga('order-es-occ');
        $saga->handle(new OrderPlaced('order-es-occ', 1000));
        $repository->save($saga);

        $copy1 = $repository->load('order-es-occ');
        $copy2 = $repository->load('order-es-occ');
        self::assertNotNull($copy1);
        self::assertNotNull($copy2);

        $copy1->handle(new PaymentConfirmed('pay-1', 'order-es-occ'));
        $repository->save($copy1);

        $copy2->handle(new PaymentConfirmed('pay-2', 'order-es-occ'));

        $this->expectException(ConcurrencyException::class);
        $repository->save($copy2);
    }
}
