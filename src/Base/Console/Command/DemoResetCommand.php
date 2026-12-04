<?php

namespace Base\Console\Command;

use Base\Console\Task\DemoReset;
use Base\Console\Task\DemoResetInput;
use Base\Database\UnitOfWorks;
use Base\Demo\DemoAccountFactory;
use Base\Demo\DemoAccountRegistry;
use Base\Demo\DemoGuard;
use Base\Demo\DemoMode;
use Base\Exception\DemoRefusedException;
use Doctrine\Persistence\ManagerRegistry;
use Base\Console\ApplicationCommands;
use Base\Console\Reports;
use Base\Subscriber\SecondLevelCacheConsoleSubscriber;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\CommandNotFoundException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Lock\LockFactory;

/**
 * demo:reset: omnibase's DemoReset task (its plan, step F5e, slice 3), run with this console's commands
 * (doctrine:fixtures:load, uploader:entities, cache:pool:clear, and the application's own of
 * base.demo.reset.commands) and Doctrine's second-level cache, the Report printed.
 */
#[AsCommand(name: 'demo:reset', description: 'Reloads the demonstration: fixtures, uploaded files, caches (demo environment only)')]
class DemoResetCommand extends Command
{
    public const LOCK = 'base-demo-reset';

    /**
     * @param string[] $purge  directories emptied before the fixtures are loaded (base.demo.reset.purge)
     * @param string[] $groups the fixture groups loaded (base.demo.reset.groups); none: every fixture
     */
    public function __construct(
        protected readonly DemoMode $mode,
        protected readonly DemoGuard $guard,
        protected readonly DemoAccountFactory $accounts,
        protected readonly ?ManagerRegistry $doctrine = null,
        protected readonly ?LockFactory $lockFactory = null,
        protected readonly ?SecondLevelCacheConsoleSubscriber $secondLevelCache = null,
        protected readonly ?LoggerInterface $logger = null,
        #[Autowire('%base.demo.reset.purge%')] protected readonly array $purge = [],
        #[Autowire('%base.demo.reset.orphans%')] protected readonly bool $orphans = true,
        #[Autowire('%base.demo.reset.groups%')] protected readonly array $groups = [],
        protected readonly ?DemoAccountRegistry $registry = null,
        #[Autowire(service: 'parameter_bag')] protected readonly ?ParameterBagInterface $parameters = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('keep-files', null, InputOption::VALUE_NONE, 'Leave the uploaded files as they are (the database and the caches only)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $task = new DemoReset(
            $this->mode,
            $this->guard,
            $this->accounts,
            null !== $this->doctrine ? fn () => UnitOfWorks::of($this->doctrine->getManager()) : null,
            $this->lockFactory,
            $this->logger,
            $this->registry,
            null !== $this->secondLevelCache ? $this->secondLevelCache->evict(...) : null,
        );

        // The application's own commands run after the fixtures (base.demo.reset.commands, omnibridge/demo 1.4): read
        // where the package declares the option, handed only where some are named.
        $commands = $this->parameters?->has('base.demo.reset.commands') ? array_values(array_filter((array) $this->parameters->get('base.demo.reset.commands'), \is_string(...))) : [];

        return $task->run(new DemoResetInput((bool) $input->getOption('keep-files'), $this->purge, $this->orphans, $this->groups, ...($commands ? [$commands] : [])), new ApplicationCommands($this->getApplication(), $output), Reports::printer($input, $output))->status();
    }
}
