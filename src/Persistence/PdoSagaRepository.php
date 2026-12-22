<?php

declare(strict_types=1);

namespace Electron\Persistence;

use Electron\Saga\AbstractStateSaga;
use Electron\Saga\Saga;
use Proton\Command\Command;
use \DateTimeImmutable;
use \DateTimeInterface;
use \InvalidArgumentException;
use \PDO;
use \PDOException;
use \RuntimeException;

/**
 * @template T of AbstractStateSaga
 * @implements SagaRepository<T>
 */
final readonly class PdoSagaRepository implements SagaRepository
{
    /**
     * @param class-string<T> $sagaClass
     */
    public function __construct(
        private PDO $pdo,
        private string $sagaClass,
        private string $tableName = 'electron_sagas',
    ) {}

    public function initializeSchema(): void
    {
        $sql = \sprintf(
            'CREATE TABLE IF NOT EXISTS %s (
                saga_type VARCHAR(255) NOT NULL,
                saga_id VARCHAR(255) NOT NULL,
                payload TEXT NOT NULL,
                outbox_payload TEXT NOT NULL,
                version INT NOT NULL,
                completed SMALLINT NOT NULL DEFAULT 0,
                updated_at VARCHAR(64) NOT NULL,
                PRIMARY KEY (saga_type, saga_id)
            )',
            $this->tableName,
        );

        $this->pdo->exec($sql);
        $this->migrateLegacySchemaIfNeeded();
    }

    /**
     * @return T|null
     */
    public function load(string $sagaId): ?Saga
    {
        $sql = \sprintf(
            'SELECT payload, outbox_payload FROM %s WHERE saga_type = :saga_type AND saga_id = :saga_id',
            $this->tableName,
        );

        $statement = $this->pdo->prepare($sql);
        $statement->execute([
            'saga_type' => $this->sagaClass,
            'saga_id' => $sagaId,
        ]);

        /** @var array{payload: string, outbox_payload: string}|false $row */
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }

        $saga = \unserialize($row['payload'], ['allowed_classes' => [$this->sagaClass]]);
        if (!$saga instanceof $this->sagaClass) {
            throw new RuntimeException(\sprintf(
                'Failed to unserialize saga "%s" into instance of %s.',
                $sagaId,
                $this->sagaClass,
            ));
        }

        $commands = $this->unserializeOutbox($row['outbox_payload']);
        $saga->restorePendingCommands($commands);

        return $saga;
    }

    /**
     * @param T $saga
     */
    public function save(Saga $saga): void
    {
        if (!$saga instanceof $this->sagaClass) {
            throw new InvalidArgumentException(\sprintf(
                '%s expects an instance of %s, %s given.',
                self::class,
                $this->sagaClass,
                $saga::class,
            ));
        }

        $sagaId = $saga->sagaId();
        $expectedVersion = $saga->version();
        $nextVersion = $expectedVersion + 1;

        $outboxPayload = $this->serializeOutbox($saga->pendingCommands());

        $snapshot = clone $saga;
        $snapshot->restorePendingCommands([]);
        $snapshot->incrementVersion();

        $payload = \serialize($snapshot);
        $updatedAt = (new DateTimeImmutable())->format(DateTimeInterface::ATOM);

        if ($expectedVersion === 0) {
            $this->insertNew($sagaId, $payload, $outboxPayload, $nextVersion, $saga->isCompleted(), $updatedAt);
            $saga->incrementVersion();

            return;
        }

        $sql = \sprintf(
            'UPDATE %s
             SET payload = :payload,
                 outbox_payload = :outbox_payload,
                 version = :next_version,
                 completed = :completed,
                 updated_at = :updated_at
             WHERE saga_type = :saga_type
               AND saga_id = :saga_id
               AND version = :expected_version',
            $this->tableName,
        );

        $statement = $this->pdo->prepare($sql);
        $statement->execute([
            'payload' => $payload,
            'outbox_payload' => $outboxPayload,
            'next_version' => $nextVersion,
            'completed' => $saga->isCompleted() ? 1 : 0,
            'updated_at' => $updatedAt,
            'saga_type' => $this->sagaClass,
            'saga_id' => $sagaId,
            'expected_version' => $expectedVersion,
        ]);

        if ($statement->rowCount() === 0) {
            $actualVersion = $this->fetchCurrentVersion($sagaId);
            throw ConcurrencyException::versionMismatch($sagaId, $expectedVersion, $actualVersion);
        }

        $saga->incrementVersion();
    }

    private function driverName(): string
    {
        $driver = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);

        return \is_string($driver) ? $driver : '';
    }

    private function migrateLegacySchemaIfNeeded(): void
    {
        if (!$this->needsLegacyMigration()) {
            return;
        }

        $driver = $this->driverName();
        $hasOutbox = $this->hasColumn('outbox_payload');
        $outboxSelect = $hasOutbox ? 'outbox_payload' : "'[]'";

        if ($driver === 'sqlite') {
            $tempTable = $this->tableName . '_new';

            $this->pdo->exec(\sprintf('DROP TABLE IF EXISTS %s', $tempTable));
            $this->pdo->exec(\sprintf(
                'CREATE TABLE %s (
                    saga_type VARCHAR(255) NOT NULL,
                    saga_id VARCHAR(255) NOT NULL,
                    payload TEXT NOT NULL,
                    outbox_payload TEXT NOT NULL,
                    version INT NOT NULL,
                    completed SMALLINT NOT NULL DEFAULT 0,
                    updated_at VARCHAR(64) NOT NULL,
                    PRIMARY KEY (saga_type, saga_id)
                )',
                $tempTable,
            ));

            $this->pdo->exec(\sprintf(
                'INSERT INTO %s (saga_type, saga_id, payload, outbox_payload, version, completed, updated_at)
                 SELECT saga_type, saga_id, payload, %s, version, completed, updated_at FROM %s',
                $tempTable,
                $outboxSelect,
                $this->tableName,
            ));

            $this->pdo->exec(\sprintf('DROP TABLE %s', $this->tableName));
            $this->pdo->exec(\sprintf('ALTER TABLE %s RENAME TO %s', $tempTable, $this->tableName));

            return;
        }

        if ($driver === 'pgsql') {
            if (!$hasOutbox) {
                $this->pdo->exec(\sprintf(
                    "ALTER TABLE %s ADD COLUMN outbox_payload TEXT NOT NULL DEFAULT '[]'",
                    $this->tableName,
                ));
            }

            if (!$this->hasCompositePrimaryKey()) {
                $pkConstraint = $this->findPostgresPrimaryKeyConstraint();
                if ($pkConstraint !== null) {
                    $this->pdo->exec(\sprintf(
                        'ALTER TABLE %s DROP CONSTRAINT %s',
                        $this->tableName,
                        $pkConstraint,
                    ));
                }

                $this->pdo->exec(\sprintf(
                    'ALTER TABLE %s ADD PRIMARY KEY (saga_type, saga_id)',
                    $this->tableName,
                ));
            }

            return;
        }

        if ($driver === 'mysql') {
            if (!$hasOutbox) {
                $this->pdo->exec(\sprintf(
                    "ALTER TABLE %s ADD COLUMN outbox_payload TEXT NOT NULL DEFAULT ('[]')",
                    $this->tableName,
                ));
            }

            if (!$this->hasCompositePrimaryKey()) {
                $this->pdo->exec(\sprintf('ALTER TABLE %s DROP PRIMARY KEY', $this->tableName));
                $this->pdo->exec(\sprintf(
                    'ALTER TABLE %s ADD PRIMARY KEY (saga_type, saga_id)',
                    $this->tableName,
                ));
            }

            return;
        }

        throw new RuntimeException(\sprintf(
            'Unsupported PDO driver "%s" for automatic legacy schema migration of table "%s".',
            $driver,
            $this->tableName,
        ));
    }

    private function needsLegacyMigration(): bool
    {
        if (!$this->hasColumn('outbox_payload')) {
            return true;
        }

        return !$this->hasCompositePrimaryKey();
    }

    private function hasColumn(string $columnName): bool
    {
        $driver = $this->driverName();

        if ($driver === 'sqlite') {
            $statement = $this->pdo->query(\sprintf('PRAGMA table_info(%s)', $this->tableName));
            if ($statement === false) {
                return false;
            }

            /** @var list<array{name: string}> $columns */
            $columns = $statement->fetchAll(PDO::FETCH_ASSOC);
            foreach ($columns as $column) {
                if ($column['name'] === $columnName) {
                    return true;
                }
            }

            return false;
        }

        if ($driver === 'pgsql') {
            $statement = $this->pdo->prepare(
                'SELECT 1 FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = :table_name AND column_name = :column_name',
            );
            $statement->execute([
                'table_name' => $this->tableName,
                'column_name' => $columnName,
            ]);

            return $statement->fetchColumn() !== false;
        }

        $statement = $this->pdo->prepare(
            'SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = :table_name AND column_name = :column_name',
        );
        $statement->execute([
            'table_name' => $this->tableName,
            'column_name' => $columnName,
        ]);

        return $statement->fetchColumn() !== false;
    }

    private function hasCompositePrimaryKey(): bool
    {
        $driver = $this->driverName();

        if ($driver === 'sqlite') {
            $statement = $this->pdo->query(\sprintf('PRAGMA table_info(%s)', $this->tableName));
            if ($statement === false) {
                return false;
            }

            /** @var list<array{name: string, pk: int|string}> $columns */
            $columns = $statement->fetchAll(PDO::FETCH_ASSOC);
            $pkColumns = [];
            foreach ($columns as $column) {
                if ((int) $column['pk'] > 0) {
                    $pkColumns[] = $column['name'];
                }
            }

            return \in_array('saga_type', $pkColumns, true) && \in_array('saga_id', $pkColumns, true);
        }

        if ($driver === 'pgsql') {
            $statement = $this->pdo->prepare(
                "SELECT COUNT(*) FROM information_schema.table_constraints tc
                 JOIN information_schema.key_column_usage kcu
                   ON tc.constraint_name = kcu.constraint_name
                  AND tc.table_schema = kcu.table_schema
                 WHERE tc.table_schema = current_schema()
                   AND tc.table_name = :table_name
                   AND tc.constraint_type = 'PRIMARY KEY'",
            );
            $statement->execute(['table_name' => $this->tableName]);

            return (int) $statement->fetchColumn() >= 2;
        }

        $statement = $this->pdo->prepare(
            "SELECT COUNT(*) FROM information_schema.key_column_usage
             WHERE table_schema = DATABASE()
               AND table_name = :table_name
               AND constraint_name = 'PRIMARY'",
        );
        $statement->execute(['table_name' => $this->tableName]);

        return (int) $statement->fetchColumn() >= 2;
    }

    private function findPostgresPrimaryKeyConstraint(): ?string
    {
        $statement = $this->pdo->prepare(
            "SELECT constraint_name FROM information_schema.table_constraints
             WHERE table_schema = current_schema()
               AND table_name = :table_name
               AND constraint_type = 'PRIMARY KEY'",
        );
        $statement->execute(['table_name' => $this->tableName]);

        $name = $statement->fetchColumn();

        return \is_string($name) && $name !== '' ? $name : null;
    }

    /**
     * @param list<Command> $commands
     */
    private function serializeOutbox(array $commands): string
    {
        $entries = [];
        foreach ($commands as $command) {
            $entries[] = [
                'class' => $command::class,
                'data' => \serialize($command),
            ];
        }

        return \json_encode($entries, \JSON_THROW_ON_ERROR);
    }

    /**
     * @return list<Command>
     */
    private function unserializeOutbox(string $outboxPayload): array
    {
        /** @var list<array{class: class-string<Command>, data: string}> $entries */
        $entries = \json_decode($outboxPayload, true, 512, \JSON_THROW_ON_ERROR);
        $commands = [];

        foreach ($entries as $entry) {
            $commandClass = $entry['class'];
            if (!\class_exists($commandClass) || !\is_subclass_of($commandClass, Command::class)) {
                throw new RuntimeException(\sprintf('Invalid outbox command class "%s".', $commandClass));
            }

            $command = \unserialize($entry['data'], ['allowed_classes' => [$commandClass]]);
            if (!$command instanceof $commandClass) {
                throw new RuntimeException(\sprintf('Failed to unserialize outbox command "%s".', $commandClass));
            }

            $commands[] = $command;
        }

        return $commands;
    }

    private function insertNew(
        string $sagaId,
        string $payload,
        string $outboxPayload,
        int $version,
        bool $completed,
        string $updatedAt,
    ): void {
        $sql = \sprintf(
            'INSERT INTO %s (saga_type, saga_id, payload, outbox_payload, version, completed, updated_at)
             VALUES (:saga_type, :saga_id, :payload, :outbox_payload, :version, :completed, :updated_at)',
            $this->tableName,
        );

        try {
            $statement = $this->pdo->prepare($sql);
            $statement->execute([
                'saga_type' => $this->sagaClass,
                'saga_id' => $sagaId,
                'payload' => $payload,
                'outbox_payload' => $outboxPayload,
                'version' => $version,
                'completed' => $completed ? 1 : 0,
                'updated_at' => $updatedAt,
            ]);
        } catch (PDOException $e) {
            $actualVersion = $this->fetchCurrentVersion($sagaId);
            if ($actualVersion > 0) {
                throw ConcurrencyException::versionMismatch($sagaId, 0, $actualVersion);
            }

            throw $e;
        }
    }

    private function fetchCurrentVersion(string $sagaId): int
    {
        $sql = \sprintf(
            'SELECT version FROM %s WHERE saga_type = :saga_type AND saga_id = :saga_id',
            $this->tableName,
        );

        $statement = $this->pdo->prepare($sql);
        $statement->execute([
            'saga_type' => $this->sagaClass,
            'saga_id' => $sagaId,
        ]);

        /** @var array{version: int|string}|false $row */
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return $row !== false ? (int) $row['version'] : 0;
    }
}