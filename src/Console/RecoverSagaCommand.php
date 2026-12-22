<?php

declare(strict_types=1);

namespace Electron\Console;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use \InvalidArgumentException;
use \Throwable;

#[AsCommand(
    name: 'electron:saga:recover',
    description: 'Re-dispatches pending outbox commands for a given saga instance.',
)]
final class RecoverSagaCommand extends Command
{
    public function __construct(
        private readonly SagaManagerRegistry $registry,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('saga', InputArgument::REQUIRED, 'Registered saga name or FQCN')
            ->addArgument('saga-id', InputArgument::REQUIRED, 'Saga correlation identifier');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $sagaName = $input->getArgument('saga');
        $sagaId = $input->getArgument('saga-id');

        if (!\is_string($sagaName) || $sagaName === '' || !\is_string($sagaId) || $sagaId === '') {
            $io->error('Both "saga" and "saga-id" arguments must be non-empty strings.');

            return Command::INVALID;
        }

        try {
            $manager = $this->registry->get($sagaName);
            $manager->recover($sagaId);
        } catch (InvalidArgumentException $e) {
            $io->error($e->getMessage());

            return Command::INVALID;
        } catch (Throwable $e) {
            $io->error(\sprintf(
                'Failed to recover outbox for saga "%s" (%s): %s',
                $sagaName,
                $sagaId,
                $e->getMessage(),
            ));

            return Command::FAILURE;
        }

        $io->success(\sprintf(
            'Recovered pending outbox commands for saga "%s" (ID: %s).',
            $sagaName,
            $sagaId,
        ));

        return Command::SUCCESS;
    }
}
