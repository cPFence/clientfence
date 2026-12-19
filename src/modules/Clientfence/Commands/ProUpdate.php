<?php

declare(strict_types=1);

namespace ClientFence\Mod\Clientfence\Commands;

use ClientFence\Mod\Clientfence\Pro;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ConfirmationQuestion;

#[AsCommand(name: 'pro:update', description: 'Installs or updates the ClientFence Pro modules')]
class ProUpdate extends Command implements \ClientFence\InjectionAwareInterface
{
    private \Pimple\Container $di;
    /** @var array<int, mixed> the signal handlers holdSignals() replaced */
    private array $signals = [];

    public function setDi(\Pimple\Container $di): void
    {
        $this->di = $di;
    }

    protected function configure(): void
    {
        $this->addOption('check', null, InputOption::VALUE_NONE, 'Only check for an available Pro release');
        $this->addOption('yes', 'y', InputOption::VALUE_NONE, 'Install without asking first (scripts)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if ($this->isRoot()) {
            $output->writeln('<error>Do not run this as root. Run it as the site\'s user (for example with sudo -u).</error>');

            return Command::FAILURE;
        }

        $pro = $this->pro();
        try {
            $state = $pro->check();
            if (!$state['reachable']) {
                throw new \RuntimeException('The licence server could not be reached. Try again in a few minutes.');
            }
        } catch (\Throwable $e) {
            $output->writeln('<error>' . OutputFormatter::escape($e->getMessage()) . '</error>');

            return $input->getOption('check') ? 2 : Command::FAILURE;
        }

        if ($state['status'] !== 'Active') {
            $output->writeln(sprintf('<error>The licence is %s: nothing can be installed.</error>', OutputFormatter::escape($state['status'])));

            return $input->getOption('check') ? 2 : Command::FAILURE;
        }

        $installed = $pro->activeVersion();
        $offered = $installed === null ? ($state['available']['version'] ?? null) : $pro->pendingVersion();
        $output->writeln($installed === null ? 'ClientFence Pro is not installed.' : 'Installed: ClientFence Pro ' . $installed);
        $output->writeln($offered === null ? 'Nothing to update.' : 'Offered: ClientFence Pro ' . $offered);
        if ($offered === null || $input->getOption('check')) {
            return $offered === null ? Command::SUCCESS : Command::FAILURE;
        }

        if (!$input->getOption('yes')) {
            if (!$input->isInteractive()) {
                $output->writeln('<error>Add --yes to install without the question.</error>');

                return Command::FAILURE;
            }
            /** @var QuestionHelper $helper */
            $helper = $this->getHelper('question');
            try {
                $yes = $helper->ask($input, $output, new ConfirmationQuestion(sprintf('Install ClientFence Pro %s? [y/N] ', $offered), false));
            } catch (\Symfony\Component\Console\Exception\RuntimeException) {
                $yes = false;
            }
            if (!$yes) {
                $output->writeln('Cancelled.');

                return Command::FAILURE;
            }
        }

        // Killed half way, the install can leave the Pro modules half unpacked without rolling back.
        $held = $this->holdSignals(true);
        if (!$held) {
            $output->writeln('<comment>Do not interrupt the update or close this session (run it in screen or tmux): this PHP cannot hold off Ctrl-C or a dropped connection.</comment>');
        }
        try {
            try {
                $result = $pro->install();
            } finally {
                if ($held) {
                    $this->holdSignals(false);
                }
            }
        } catch (\Throwable $e) {
            $output->writeln('<error>' . OutputFormatter::escape($e->getMessage()) . '</error>');

            return Command::FAILURE;
        }
        $this->di['logger']->info('ClientFence: paid modules %s installed', $result['version']);
        $output->writeln(sprintf('<info>ClientFence Pro %s is installed.</info>', $result['version']));
        $output->writeln('Modules: ' . implode(', ', $result['modules']));
        $output->writeln('<comment>If the site still runs the old modules, restart the web server\'s PHP: its code cache (OPcache) can keep the old files.</comment>');

        return Command::SUCCESS;
    }

    protected function pro(): Pro
    {
        return new Pro($this->di);
    }

    protected function holdSignals(bool $hold): bool
    {
        if (!function_exists('pcntl_signal')) {
            return false;
        }
        foreach ([SIGINT, SIGHUP, SIGTERM] as $signal) {
            if ($hold) {
                $this->signals[$signal] = pcntl_signal_get_handler($signal);
            }
            pcntl_signal($signal, $hold ? SIG_IGN : ($this->signals[$signal] ?? SIG_DFL));
        }

        return true;
    }

    protected function isRoot(): bool
    {
        return function_exists('posix_geteuid') && posix_geteuid() === 0;
    }
}
