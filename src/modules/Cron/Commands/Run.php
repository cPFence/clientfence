<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace ClientFence\Mod\Cron\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'cron:run',
    description: 'Executes the cron jobs',
    hidden: false
)]
class Run extends Command implements \ClientFence\InjectionAwareInterface
{
    protected $di;

    public function setDi($di): void
    {
        $this->di = $di;
    }

    public function getDi(): ?\Pimple\Container
    {
        return $this->di;
    }

    protected function configure(): void
    {
        // ClientFence core patch: the interval is not used: every run does all due jobs; kept so older cron lines that pass it still work.
        $this->addArgument('interval', InputArgument::OPTIONAL, 'Not used (accepted for older cron lines)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $service = $this->di['mod_service']('cron');
        // ClientFence core patch: a successful run prints only with -v.
        $service->verbose = $output->isVerbose();

        $output->writeln([
            'ClientFence Cron Job Runner',
            '============',
            'Last executed: ' . $service->getLastExecutionTime(),
            '',
        ], OutputInterface::VERBOSITY_VERBOSE);

        try {
            $success = $service->runCrons();
        } catch (\Exception $e) {
            $output->writeln("<error>An error occurred: {$e->getMessage()}</error>");

            return Command::FAILURE;
        }

        if (!$success) {
            $output->writeln('<error>Cron jobs finished with failures. Check the logs for details.</error>');

            return Command::FAILURE;
        }

        // ClientFence core patch: a run that found another one going did nothing.
        $output->writeln($service->skipped ? '<comment>Skipped: another cron run is still running.</comment>' : '<info>Successfully ran the cron jobs.</info>', OutputInterface::VERBOSITY_VERBOSE);

        return Command::SUCCESS;
    }
}
