<?php

declare(strict_types=1);

namespace Electron\Persistence;

use Electron\Saga\AbstractStateSaga;
use Electron\Saga\Saga;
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
                version INT NOT NULL,
                completed SMALLINT NOT NULL DEFAULT 0,
                updated_at VARCHAR(64) NOT NULL,
                PRIMARY KEY (saga_type, saga_id)
            )',
            $this->tableName,
        );

        $this->pdo->exec($sql);
    }

    /**
     * @return T|null
     */
    public function load(string $sagaId): ?Saga
    {
        $sql = \sprintf(
            'SELECT payload FROM %s WHERE saga_type = :saga_type AND saga_id = :saga_id',
            $this->tableName,
        );

        $statement = $this->pdo->prepare($sql);
        $statement->execute([
            'saga_type' => $this->sagaClass,
            'saga_id' => $sagaId,
        ]);

        /** @var array{payload: string}|false $row */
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

        $snapshot = clone $saga;
        $snapshot->incrementVersion();
        $payload = \serialize($snapshot);
        $updatedAt = (new DateTimeImmutable())->format(DateTimeInterface::ATOM);

        if ($expectedVersion === 0) {
            $this->insertNew($sagaId, $payload, $nextVersion, $saga->isCompleted(), $updatedAt);
            $saga->incrementVersion();

            return;
        }

        $sql = \sprintf(
            'UPDATE %s
             SET payload = :payload,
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

    private function insertNew(
        string $sagaId,
        string $payload,
        int $version,
        bool $completed,
        string $updatedAt,
    ): void {
        $sql = \sprintf(
            'INSERT INTO %s (saga_type, saga_id, payload, version, completed, updated_at)
             VALUES (:saga_type, :saga_id, :payload, :version, :completed, :updated_at)',
            $this->tableName,
        );

        try {
            $statement = $this->pdo->prepare($sql);
            $statement->execute([
                'saga_type' => $this->sagaClass,
                'saga_id' => $sagaId,
                'payload' => $payload,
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