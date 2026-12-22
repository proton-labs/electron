# Changelog

## [v2.0.0] - 2026-12-22

- docs(changelog): prepare v2.0.0 release (0f50bc4)
- fix(persistence): enforce optimistic concurrency using tracked saga stream playhead (19433e1)
- fix(persistence): support driver-specific PDO legacy schema migration for pgsql, mysql, and sqlite (52b9401)
- fix(persistence): migrate legacy PDO primary key to composite (saga_type, saga_id) (b2733d9)
- fix(persistence): ensure atomic event-sourced outbox appends and migrate legacy PDO schema (43c79d9)
- fix(persistence): persist typed command outbox across PDO and event-sourced repositories (52f5b03)
- fix(saga): enforce type-namespaced IDs, safe OCC versioning, and command outbox recovery (52b75fe)
- docs(architecture): align C4 model diagrams with Proton style (c567b50)
- docs: add C4 architecture model, ADRs, and documentation links (fab0c5e)
- docs(readme): add status badges (47ebd50)
- ci: add GitHub Actions workflows, Dependabot, and release script (ac304fa)
- chore: setup PHP 8.6 package skeleton, Docker, and quality tools (f286971)
- test(architecture): add PHPUnit 12 suite, Deptrac rules, and README (bb0f461)
- feat(execution): add reactive SagaManager (ec8a1da)
- feat(persistence): add state-based and event-sourced saga repositories (3fb6327)
- feat(routing): add #[CorrelateBy] attribute and CorrelationResolver (a15d0d5)
- feat(saga): add Saga contract and hybrid base implementations (6633bfb)
- Update README.md (605affc)
- Initial commit (c3920ee)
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
