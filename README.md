# Electron

[![PDS Skeleton](https://img.shields.io/badge/pds-skeleton-blue.svg?style=flat)](https://github.com/php-pds/skeleton)
[![PHP Version](https://img.shields.io/badge/%5E8.6-blue?logo=php&label=php&color=%23777BB4)](https://php.net)
[![GitHub License](https://img.shields.io/github/license/proton-labs/electron)](LICENSE)


Reactive Saga and Process Manager library for **PHP 8.6+**, built on top of `proton-labs/proton` and `proton-labs/neutron`.

## Installation

```bash
composer require proton-labs/electron
```

## Features

* **Hybrid Saga Architecture** — choose between state-based (`AbstractStateSaga`) and event-sourced (`AbstractEventSourcedSaga`) process modeling under a unified `Saga` and `SagaRepository` contract.
* **Declarative Correlation** — route incoming `DomainEvent` instances via `#[CorrelateBy]` on properties, parameterless methods, or event classes.
* **Optimistic Concurrency** — built-in version/playhead checks throwing `ConcurrencyException` on conflicting writes.
* **Multiple Persistence Adapters** — `InMemorySagaRepository`, `PdoSagaRepository` (SQLite / PostgreSQL), and `EventSourcedSagaRepository` backed by `Neutron\EventStore\EventStore`.
* **Reactive Execution** — `SagaManager` connects `EventBus` and `CommandBus` with automatic lifecycle start, command dispatching, and completion guards.

## Event Correlation

Mark the property, getter method, or class target that holds the `sagaId`:

```php
// 1. Property correlation
final readonly class BookingRequested extends DomainEvent
{
    public function __construct(#[CorrelateBy] public string $bookingId)
    {
        parent::__construct($bookingId);
    }
}

// 2. Method correlation
final readonly class SeatReserved extends DomainEvent
{
    public function __construct(string $seatId, private string $bookingId)
    {
        parent::__construct($seatId);
    }

    #[CorrelateBy]
    public function bookingId(): string
    {
        return $this->bookingId;
    }
}

// 3. Class-level correlation
#[CorrelateBy('bookingId')]
final readonly class TicketIssued extends DomainEvent
{
    public function __construct(string $ticketId, public string $bookingId)
    {
        parent::__construct($ticketId);
    }
}
```

## State-Based Saga & PDO Persistence

```php
final class BookingStateSaga extends AbstractStateSaga
{
    private bool $seatReserved = false;

    protected function onBookingRequested(BookingRequested $event): void
    {
        $this->dispatch(new ReserveSeat($event->bookingId));
    }

    protected function onSeatReserved(SeatReserved $event): void
    {
        $this->seatReserved = true;
        $this->dispatch(new IssueTicket($event->bookingId()));
    }

    protected function onTicketIssued(TicketIssued $event): void
    {
        $this->complete();
    }
}

$pdo = new \PDO('sqlite::memory:');
$repository = new PdoSagaRepository($pdo, BookingStateSaga::class);
$repository->initializeSchema();
```

## Event-Sourced Saga

```php
final class BookingEventSourcedSaga extends AbstractEventSourcedSaga
{
    private bool $seatReserved = false;

    protected function onBookingRequested(BookingRequested $event): void
    {
        $this->recordThat($event);
        $this->dispatch(new ReserveSeat($event->bookingId));
    }

    protected function onSeatReserved(SeatReserved $event): void
    {
        $this->recordThat($event);
        $this->complete();
    }

    protected function applySeatReserved(SeatReserved $event): void
    {
        $this->seatReserved = true;
        $this->complete();
    }
}

$repository = new EventSourcedSagaRepository(
    new InMemoryEventStore(),
    BookingEventSourcedSaga::class,
);
```

## Wiring SagaManager

```php
$manager = new SagaManager(
    sagaClass: BookingStateSaga::class,
    repository: $repository,
    commandBus: $commandBus,
    startEvents: [BookingRequested::class],
);

$eventBus->subscribe(BookingRequested::class, $manager);
$eventBus->subscribe(SeatReserved::class, $manager);
$eventBus->subscribe(TicketIssued::class, $manager);
```

## CLI Outbox Recovery

Register your `SagaManager` instances in `SagaManagerRegistry` and expose `RecoverSagaCommand` in your Symfony Console application:

```php
\$registry = new SagaManagerRegistry([
    'booking' => \$bookingSagaManager,
]);

application->add(new RecoverSagaCommand(registry));
```

Re-dispatch pending outbox commands for a specific saga instance:

```bash
php bin/console electron:saga:recover booking booking-123
```

## Documentation


* **C4 Architecture Model** — System Context, Container, and Component diagrams in [`docs/architecture/c4-model.md`](docs/architecture/c4-model.md)
* **Architecture Decision Records (ADRs)** — key design decisions indexed in [`docs/adr/README.md`](docs/adr/README.md)

## Architecture Layers

Dependency boundaries enforced by Deptrac (`deptrac.yaml`):

* `Electron\Saga` -> `Proton`, `Neutron`
* `Electron\Routing` -> `Proton`
* `Electron\Persistence` -> `Proton`, `Neutron`, `Electron\Saga`
* `Electron\Execution` -> `Proton`, `Electron\Saga`, `Electron\Routing`, `Electron\Persistence`
* `Electron\Console` -> `Electron\Saga`, `Electron\Execution`

## Quality & Testing

```bash
docker compose run --rm php composer check
```

## License

[![GitHub License](https://img.shields.io/github/license/proton-labs/proton)](LICENSE)
