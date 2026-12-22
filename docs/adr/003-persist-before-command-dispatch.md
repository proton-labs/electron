# ADR-003: Persist Saga State Before Command Dispatch

* **Status:** Accepted
* **Date:** 2026-12-22
* **Context:** `proton-labs/electron`

## Context

When `SagaManager` processes an incoming `DomainEvent`, the Saga transitions its internal state and emits one or more `Command` objects to trigger the next step in the business process. In applications using a synchronous `InMemoryCommandBus`, dispatching a command immediately executes its handler, which may publish a subsequent `DomainEvent` before `SagaManager::__invoke()` finishes.

## Decision

`SagaManager` must always persist the Saga (`$repository->save($saga)`) **before** dispatching any pulled commands onto `CommandBus`:

1. `$saga->handle($event)` updates state and buffers commands.
2. `$commands = $saga->pullCommands()` extracts outbound commands.
3. `$this->repository->save($saga)` commits the new version/events with optimistic concurrency verification.
4. `foreach ($commands as $command) { $this->commandBus->dispatch($command); }` triggers downstream execution.

## Consequences

* **Positive:** Prevents race conditions and stale-version `ConcurrencyException` errors when synchronous command handlers immediately emit follow-up events for the same Saga.
* **Positive:** Ensures an optimistic concurrency conflict aborts the transition before side-effect commands are dispatched.
* **Negative:** If command dispatch fails after repository persistence (e.g., transient transport failure in an async bus), recovery relies on outbox/retry mechanisms at the bus layer.
