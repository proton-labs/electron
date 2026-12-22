# C4 Architecture Model — Electron

This document describes the architecture of **proton-labs/electron** using the **C4 Model** (Levels 1–4).

---

## Level 1: System Context

Shows how a consumer PHP 8.6+ application interacts with **Electron**, the **Proton** CQRS core, and **Neutron** Event Sourcing.

```mermaid
flowchart TD
    dev["<b>Application Developer</b><br/><i>[Person]</i><br/>Builds long-running business processes in PHP 8.6+"]
    app["<b>Consumer Application</b><br/><i>[Software System]</i><br/>Domain logic, Sagas, Handlers & Infrastructure"]
    electron["<b>proton-labs/electron</b><br/><i>[Software System]</i><br/>Reactive Saga & Process Manager engine"]
    proton["<b>proton-labs/proton</b><br/><i>[External System]</i><br/>Zero-dependency CQRS core (EventBus, CommandBus)"]
    neutron["<b>proton-labs/neutron</b><br/><i>[External System]</i><br/>Event Sourcing & EventStore persistence"]

    dev -->|Develops| app
    app -->|Defines Sagas using| electron
    electron -->|Subscribes & Dispatches| proton
    electron -->|Persists Event-Sourced Sagas| neutron
    neutron -->|Extends| proton

    classDef person fill:#08427b,stroke:#052e56,color:#ffffff
    classDef system fill:#1168bd,stroke:#0b4884,color:#ffffff
    classDef ext fill:#666666,stroke:#444444,color:#ffffff

    class dev person
    class app,electron system
    class proton,neutron ext
```

---

## Level 2: Ecosystem & Package Containers

Shows the boundary between the Electron runtime library, underlying Proton/Neutron packages, storage engines, and the CI pipeline.

```mermaid
flowchart TD
    electron_pkg["<b>Electron Runtime Library</b><br/><i>[Container: PHP 8.6+]</i><br/>src/ — Sagas, Correlation Routing, Repositories & SagaManager"]
    proton_pkg["<b>Proton CQRS Core</b><br/><i>[Container: PHP 8.6+]</i><br/>DomainEvent, Command, EventBus & CommandBus"]
    neutron_pkg["<b>Neutron Event Store</b><br/><i>[Container: PHP 8.6+]</i><br/>EventStore & ConcurrencyException"]
    sql_db["<b>Relational Database</b><br/><i>[Container: SQLite / PostgreSQL]</i><br/>Stores serialized State-Based Sagas with version column"]
    ci["<b>Quality & Release Pipeline</b><br/><i>[Container: Docker / GitHub Actions]</i><br/>PHPStan (max), Deptrac 4.7, PHPUnit 12 & tag releases"]

    electron_pkg -->|Subscribes & Dispatches| proton_pkg
    electron_pkg -->|Appends & Loads streams| neutron_pkg
    electron_pkg -->|Persists state via PDO| sql_db
    ci -->|Validates| electron_pkg

    classDef container fill:#438dd5,stroke:#2e6295,color:#ffffff
    classDef db fill:#2f6690,stroke:#1d4361,color:#ffffff

    class electron_pkg,proton_pkg,neutron_pkg,ci container
    class sql_db db
```

---

## Level 3: Component Diagram (Internal Layers)

Maps directly to the 4 internal architectural layers inside `src/` enforced by **`deptrac.yaml`**.

```mermaid
flowchart TD
    subgraph electron_src ["Electron Core (src/) — Deptrac Enforced Layers"]
        direction TB

        subgraph exec_layer ["Orchestration & Entry Point"]
            direction TB
            execution["<b>Execution Layer</b><br/><i>[Electron\Execution]</i><br/>SagaManager"]
        end

        subgraph mid_layers ["Routing & Persistence"]
            direction LR
            routing["<b>Routing Layer</b><br/><i>[Electron\Routing]</i><br/>#[CorrelateBy], CorrelationResolver"]
            persistence["<b>Persistence Layer</b><br/><i>[Electron\Persistence]</i><br/>SagaRepository, ConcurrencyException,<br/>InMemorySagaRepository, PdoSagaRepository,<br/>EventSourcedSagaRepository"]
        end

        subgraph core_layer ["Process Domain Core"]
            direction TB
            saga["<b>Saga Layer</b><br/><i>[Electron\Saga]</i><br/>Saga, AbstractSaga,<br/>AbstractStateSaga, AbstractEventSourcedSaga"]
        end

        execution -->|Resolves sagaId via| routing
        execution -->|Loads & Saves via| persistence
        execution -->|Drives lifecycle of| saga

        persistence -->|Hydrates & Persists| saga
    end

    classDef component fill:#85bbf0,stroke:#5d82a8,color:#000000
    class execution,routing,persistence,saga component
```

---

## Level 4: Code (Key Abstractions)

Detailed class-level contracts are documented in:
- [`README.md`](../../README.md) — Quick Start & usage examples
- [`docs/adr/`](../adr/README.md) — Architecture Decision Records
- [`deptrac.yaml`](../../deptrac.yaml) — Machine-verified dependency rules
