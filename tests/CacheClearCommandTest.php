<?php

namespace Omnibridge\Symfony\Tests;

use Base\Console\Command\CacheClearCommand;
use Base\Notifier\Notifier;
use Base\Routing\AdvancedRouterInterface;
use Base\Service\Flysystem;
use Base\Service\LocalizerInterface;
use Base\Service\ParameterBagInterface;
use Base\Service\TranslatorInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * cache:clear with no entity manager - no persistence installed, or omnibridge/eloquent's: FrameworkBundle's clear runs
 * and the metadata factory is not asked (it read Doctrine's entity manager unguarded until 3.4).
 */
final class CacheClearCommandTest extends TestCase
{
    public function testItClearsWithoutAnEntityManager(): void
    {
        if (!class_exists(\Base\Console\Task\CacheClear::class)) {
            self::markTestSkipped('Needs omnisense/omnibase.');
        }
        $cacheDir = sys_get_temp_dir().'/omnibridge-symfony-cache-clear/cache/test';
        @mkdir($cacheDir, 0777, true);
        $cleared = new class extends Command {
            public int $runs = 0;

            public function __construct()
            {
                parent::__construct('cache:clear:inner');
            }

            protected function execute(InputInterface $input, OutputInterface $output): int
            {
                ++$this->runs;

                return 0;
            }
        };
        $router = $this->createMock(AdvancedRouterInterface::class);
        $router->method('isDebug')->willReturn(false);
        $command = new CacheClearCommand(
            $this->createMock(LocalizerInterface::class),
            $this->createMock(TranslatorInterface::class),
            null,
            $this->createMock(ParameterBagInterface::class),
            $cleared,
            $cleared,
            $this->createMock(Flysystem::class),
            $this->createMock(Notifier::class),
            $router,
            \dirname($cacheDir, 2),
            $cacheDir,
        );
        $input = new ArrayInput(['--no-extension' => true], $command->getDefinition());

        $status = (new \ReflectionMethod($command, 'execute'))->invoke($command, $input, new BufferedOutput());

        self::assertSame(0, $status);
        self::assertSame(1, $cleared->runs);
    }
}
