# Changelog

All notable changes to this project will be documented in this file.

## [v2.1.0] - 2026-12-22

Adds optional Symfony Console integration for manual recovery of pending saga outbox commands.

### Features

- **console**: add `electron:saga:recover` CLI command (`RecoverSagaCommand`) and `SagaManagerRegistry` for manually re-dispatching pending outbox commands

### Documentation & Tooling

- Document CLI outbox recovery usage in `README.md`
- Add `Console` architectural layer boundary to `deptrac.yaml` and PHPUnit 12 command tests

## [v2.0.0] - 2026-12-22

Initial release targeting **PHP 8.6+** providing a hybrid Saga & Process Manager engine built on top of `proton-labs/proton` and `proton-labs/neutron`.

### Features

- **saga**: add `Saga` contract, `AbstractSaga` base class, state-based `AbstractStateSaga`, and event-sourced `AbstractEventSourcedSaga`
- **routing**: add declarative `#[CorrelateBy]` attribute (property, method, and class targets) with `CorrelationResolver`
- **persistence**: add `InMemorySagaRepository`, `PdoSagaRepository` (SQLite, PostgreSQL, MySQL with legacy schema migration), and `EventSourcedSagaRepository` with atomic outbox recovery and optimistic concurrency (`ConcurrencyException`)
- **execution**: add reactive `SagaManager` orchestrating `EventBus` and `CommandBus` with automatic outbox reconciliation (`recover()`)

### Tooling & Architecture

- Configure PHP 8.6 Docker setup, PHPStan max level, Deptrac rules, and PHPUnit 12 tests
- Provide C4 architecture diagrams and Architecture Decision Records
