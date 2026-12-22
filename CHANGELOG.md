# Changelog

All notable changes to `proton-labs/electron` will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com),
and this project adheres to [Semantic Versioning](https://semver.org).

## - 2026-12-22

### Added
- **Hybrid Saga Architecture (`Electron\Saga`)**: Unified `Saga` contract with `AbstractSaga`, state-based `AbstractStateSaga`, and event-sourced `AbstractEventSourcedSaga`.
- **Attribute-Based Correlation (`Electron\Routing`)**: `#[CorrelateBy]` attribute supporting property, method, and class targets resolved via `CorrelationResolver`.
- **Persistence & Outbox (`Electron\Persistence`)**: `InMemorySagaRepository`, `PdoSagaRepository` (SQLite, PostgreSQL, MySQL with automatic legacy schema migration), and `EventSourcedSagaRepository` backed by `Neutron\EventStore\EventStore` with atomic outbox recovery and optimistic concurrency control (`ConcurrencyException`).
- **Reactive Orchestration (`Electron\Execution`)**: `SagaManager` bridging `Proton\Event\EventBus` and `Proton\Command\CommandBus` with automatic command outbox recovery (`recover()`).
- **Architecture & Quality**: Deptrac 4.7 layer rules (`deptrac.yaml`), PHPStan (`level: max` + strict rules), PHPUnit 12 test suite, C4 architecture diagrams, and ADRs.
