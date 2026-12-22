# C4 Architecture Model — Electron

## 1. System Context Diagram (Level 1)

```mermaid
C4Context
    title System Context — Proton Labs Ecosystem

    Person(dev, "Application Developer", "Builds event-driven domain workflows and process managers")
    System(app, "Host Application", "PHP 8.6+ application using CQRS and Event Sourcing")

    System_Ext(proton, "proton-labs/proton", "Zero-dependency CQRS core (CommandBus, EventBus, DomainEvent)")
    System_Ext(neutron, "proton-labs/neutron", "Event Sourcing, EventStore, and Snapshots")
    System(electron, "proton-labs/electron", "Reactive Saga & Process Manager library")

    Rel(dev, app, "Implements Sagas and Domain Events")
    Rel(app, proton, "Dispatches Commands & Publishes Events")
    Rel(app, neutron, "Persists Event-Sourced Aggregates")
    Rel(electron, proton, "Subscribes to DomainEvents & Dispatches Commands")
    Rel(electron, neutron, "Persists Event-Sourced Sagas via EventStore")
```

## 2. Container Diagram (Level 2)

```mermaid
C4Container
    title Container Diagram — Electron Runtime

    Container_Boundary(electron_pkg, "proton-labs/electron") {
        Container(execution, "Execution Layer", "PHP 8.6", "SagaManager orchestrating incoming events and outgoing commands")
        Container(routing, "Routing Layer", "PHP 8.6", "Attribute-based #[CorrelateBy] CorrelationResolver")
        Container(saga_core, "Saga Domain Layer", "PHP 8.6", "Saga contract, AbstractSaga, State & Event-Sourced base classes")
        Container(persistence, "Persistence Layer", "PHP 8.6", "SagaRepository implementations (InMemory, PDO, EventSourced)")
    }

    ContainerDb(sql_db, "Relational Database", "SQLite / PostgreSQL", "Stores serialized State-Based Sagas with version column")
    ContainerDb(event_store, "Neutron EventStore", "InMemory / PDO", "Stores append-only event streams for Event-Sourced Sagas")

    Rel(execution, routing, "Resolves sagaId from DomainEvent")
    Rel(execution, persistence, "Loads and saves Saga instances")
    Rel(execution, saga_core, "Invokes handle() and pullCommands()")
    Rel(persistence, saga_core, "Hydrates and persists")
    Rel(persistence, sql_db, "Reads/Writes state via PDO")
    Rel(persistence, event_store, "Appends/Loads saga events")
```

## 3. Component Diagram (Level 3)

```mermaid
C4Component
    title Component Diagram — Electron Layers

    Component(saga_manager, "SagaManager", "Execution", "Invokable EventBus listener managing process lifecycle")
    Component(corr_resolver, "CorrelationResolver", "Routing", "Inspects #[CorrelateBy] on properties, methods, or classes")
    Component(saga_iface, "Saga / AbstractSaga", "Saga", "Dispatches events to on<Event>() and buffers Commands")
    Component(state_saga, "AbstractStateSaga", "Saga", "Tracks optimistic locking version")
    Component(es_saga, "AbstractEventSourcedSaga", "Saga", "Records and replays internal saga events via apply<Event>()")
    Component(pdo_repo, "PdoSagaRepository", "Persistence", "Persists serialized state with optimistic concurrency check")
    Component(es_repo, "EventSourcedSagaRepository", "Persistence", "Adapts Neutron EventStore to SagaRepository")

    Rel(saga_manager, corr_resolver, "1. resolve(event)")
    Rel(saga_manager, pdo_repo, "2a. load / save")
    Rel(saga_manager, es_repo, "2b. load / save")
    Rel(saga_manager, saga_iface, "3. handle(event) & pullCommands()")
    Rel(state_saga, saga_iface, "extends")
    Rel(es_saga, saga_iface, "extends")
```
