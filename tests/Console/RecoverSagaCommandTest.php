<?php

declare(strict_types=1);

namespace Electron\Tests\Console;

use Electron\Console\RecoverSagaCommand;
use Electron\Console\SagaManagerRegistry;
use Electron\Execution\SagaManager;
use Electron\Persistence\InMemorySagaRepository;
use Electron\Tests\Fixtures\OrderPlaced;
use Electron\Tests\Fixtures\RequestPayment;
use Electron\Tests\Fixtures\StateOrderSaga;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Proton\Bus\InMemoryCommandBus;
use Proton\Command\Command as DomainCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use \RuntimeException;

final class RecoverSagaCommandTest extends TestCase
{
    #[Test]
    public function recovers_pending_outbox_commands_via_cli(): void
    {
        $attempts = 0;
        /** @var list<DomainCommand> $dispatched */
        $dispatched = [];

        $commandBus = new InMemoryCommandBus();
        $commandBus->register(RequestPayment::class, static function (DomainCommand $command) use (&$attempts, &$dispatched): void {
            $attempts++;
            if ($attempts === 1) {
                throw new RuntimeException('Broker offline');
            }
            $dispatched[] = $command;
        });

        /** @var InMemorySagaRepository<StateOrderSaga> $repository */
        $repository = new InMemorySagaRepository(StateOrderSaga::class);

        $manager = new SagaManager(
            sagaClass: StateOrderSaga::class,
            repository: $repository,
            commandBus: $commandBus,
            startEvents: [OrderPlaced::class],
        );

        try {
            $manager(new OrderPlaced('order-cli-1', 1900));
        } catch (RuntimeException) {
            // Komenda utrwalona w outboxie po błędzie wysyłki
        }

        $registry = new SagaManagerRegistry();
        $registry->register('order', $manager);

        $tester = new CommandTester(new RecoverSagaCommand($registry));
        $exitCode = $tester->execute([
            'saga' => 'order',
            'saga-id' => 'order-cli-1',
        ]);

        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertCount(1, $dispatched);
        self::assertInstanceOf(RequestPayment::class, $dispatched[0]);
        self::assertStringContainsString('Recovered pending outbox commands', $tester->getDisplay());
    }

    #[Test]
    public function returns_invalid_exit_code_for_unknown_saga_name(): void
    {
        $registry = new SagaManagerRegistry();
        $tester = new CommandTester(new RecoverSagaCommand($registry));

        $exitCode = $tester->execute([
            'saga' => 'non-existent',
            'saga-id' => 'order-1',
        ]);

        self::assertSame(Command::INVALID, $exitCode);
        self::assertStringContainsString('Unknown saga "non-existent"', $tester->getDisplay());
    }

    #[Test]
    public function returns_failure_exit_code_when_dispatch_still_fails(): void
    {
        $commandBus = new InMemoryCommandBus();
        $commandBus->register(RequestPayment::class, static function (): void {
            throw new RuntimeException('Broker still down');
        });

        /** @var InMemorySagaRepository<StateOrderSaga> $repository */
        $repository = new InMemorySagaRepository(StateOrderSaga::class);

        $manager = new SagaManager(
            sagaClass: StateOrderSaga::class,
            repository: $repository,
            commandBus: $commandBus,
            startEvents: [OrderPlaced::class],
        );

        try {
            $manager(new OrderPlaced('order-cli-2', 2500));
        } catch (RuntimeException) {
        }

        $registry = new SagaManagerRegistry([
            StateOrderSaga::class => $manager,
        ]);

        $tester = new CommandTester(new RecoverSagaCommand($registry));
        $exitCode = $tester->execute([
            'saga' => StateOrderSaga::class,
            'saga-id' => 'order-cli-2',
        ]);

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertStringContainsString('Broker still down', (string) preg_replace('/\s+/', ' ', $tester->getDisplay()));
    }
}
