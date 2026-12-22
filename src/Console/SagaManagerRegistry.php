<?php

declare(strict_types=1);

namespace Electron\Console;

use Electron\Execution\SagaManager;
use Electron\Saga\Saga;
use \InvalidArgumentException;

final class SagaManagerRegistry
{
    /** @var array<string, SagaManager<Saga>> */
    private array $managers = [];

    /**
     * @param iterable<string, SagaManager<covariant Saga>> $managers
     */
    public function __construct(iterable $managers = [])
    {
        foreach ($managers as $name => $manager) {
            $this->register($name, $manager);
        }
    }

    /**
     * @param SagaManager<covariant Saga> $manager
     */
    public function register(string $name, SagaManager $manager): void
    {
        if ($name === '') {
            throw new InvalidArgumentException('Saga manager name cannot be empty.');
        }

        /** @var SagaManager<Saga> $typedManager */
        $typedManager = $manager;
        $this->managers[$name] = $typedManager;
    }

    /**
     * @return SagaManager<Saga>
     */
    public function get(string $name): SagaManager
    {
        if (!isset($this->managers[$name])) {
            throw new InvalidArgumentException(\sprintf(
                'Unknown saga "%s". Available sagas: %s.',
                $name,
                $this->managers === [] ? 'none' : \implode(', ', \array_keys($this->managers)),
            ));
        }

        return $this->managers[$name];
    }

    /**
     * @return list<string>
     */
    public function names(): array
    {
        return \array_keys($this->managers);
    }
}
