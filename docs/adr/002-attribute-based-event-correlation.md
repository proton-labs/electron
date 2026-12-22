# ADR-002: Attribute-Based Event Correlation (`#[CorrelateBy]`)

* **Status:** Accepted
* **Date:** 2026-12-22
* **Context:** `proton-labs/electron`

## Context

Unlike Aggregates, which always use their own `aggregateId` as the stream identifier, a Saga orchestrates events emitted by multiple distinct aggregates (e.g., `Order`, `Payment`, `Shipment`). Each event carries the Saga's correlation identifier under a different property or method name, and domain events from `proton-labs/proton` should not be forced to implement a Saga-specific interface.

## Decision

Introduce a declarative PHP 8 attribute `#[CorrelateBy]` resolved at runtime by `CorrelationResolver`:

1. **Property target:** `#[CorrelateBy]` placed directly on a public, protected, or private property.
2. **Method target:** `#[CorrelateBy]` placed on a parameterless getter method (supporting encapsulated value objects or computed IDs).
3. **Class target:** `#[CorrelateBy('propertyOrMethod')]` placed on the event class itself.

Resolved values accept `non-empty-string`, `int` (cast to `string`), or `Stringable` value objects. Events without `#[CorrelateBy]` return `null` and are safely ignored by `SagaManager`.

## Consequences

* **Positive:** Zero coupling between domain event classes and Saga infrastructure interfaces.
* **Positive:** Supports both public readonly DTO properties and encapsulated domain objects.
* **Negative:** Relies on PHP Reflection during event dispatch (mitigated by lightweight single-class inspection).
