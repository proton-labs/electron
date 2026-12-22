# ADR-001: Hybrid Saga Architecture (State-Based & Event-Sourced)

* **Status:** Accepted
* **Date:** 2026-12-22
* **Context:** `proton-labs/electron`

## Context

Long-running business processes (Sagas / Process Managers) vary in complexity. Simple coordination workflows only require tracking a few boolean flags or identifiers, whereas complex, audit-heavy workflows benefit from a full append-only history of process decisions.

## Decision

Provide a unified `Electron\Saga\Saga` and `Electron\Persistence\SagaRepository` contract supporting two complementary base implementations:

1. **State-Based Saga (`AbstractStateSaga`)**:
   * Stores process state as standard PHP object properties.
   * Persisted via `InMemorySagaRepository` or `PdoSagaRepository` using PHP serialization and optimistic concurrency control (`version`).
2. **Event-Sourced Saga (`AbstractEventSourcedSaga`)**:
   * Models process state transitions as an internal stream of `DomainEvent` objects recorded via `recordThat()` and replayed via `apply<ShortEventName>()`.
   * Persisted directly in `Neutron\EventStore\EventStore` through `EventSourcedSagaRepository`.

## Consequences

* **Positive:** Application developers can choose the simplest persistence strategy per business process while keeping `SagaManager` and routing completely agnostic to how the Saga is stored.
* **Positive:** Seamless integration with `proton-labs/neutron` without introducing redundant wrapper objects.
* **Negative:** State-based sagas using PHP native serialization require careful class migration strategies if internal property types change in long-lived production processes.
