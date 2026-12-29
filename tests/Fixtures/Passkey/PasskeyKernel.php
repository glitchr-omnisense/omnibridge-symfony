<?php

namespace Omnibridge\Symfony\Tests\Fixtures\Passkey;

use Base\DependencyInjection\HostConfiguration;
use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Omnibridge\Symfony\Omnibase\PasskeyCeremonies;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;
use Webauthn\Bundle\WebauthnBundle;

/**
 * A Symfony application with WebauthnBundle and nothing written of it but its two repositories, which omnibase gives:
 * no `webauthn:` in a firewall, no profile. The ceremonies' service is the one HostConfiguration registers.
 */
final class PasskeyKernel extends Kernel implements CompilerPassInterface
{
    use MicroKernelTrait;

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new SecurityBundle();
        yield new DoctrineBundle(); // WebauthnBundle maps its classes where doctrine/orm is installed, and asks its bundle then
        yield new WebauthnBundle();
    }

    public function getProjectDir(): string
    {
        return \dirname(__DIR__, 3);
    }

    public function getCacheDir(): string
    {
        return $this->getProjectDir().'/var/cache/passkeys';
    }

    public function getLogDir(): string
    {
        return $this->getProjectDir().'/var/log';
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', ['secret' => 'passkey-secret', 'test' => true, 'session' => ['storage_factory_id' => 'session.storage.factory.mock_file'], 'handle_all_throwables' => true]);
        $container->extension('security', ['providers' => ['users' => ['memory' => null]], 'firewalls' => ['main' => ['provider' => 'users']]]);
        $container->extension('doctrine', ['dbal' => ['url' => 'sqlite:///:memory:'], 'orm' => []]);
        $container->extension('webauthn', ['credential_repository' => MemoryPasskeys::class, 'user_repository' => MemoryAccounts::class]);
        $container->services()->set(MemoryPasskeys::class)->public()->set(MemoryAccounts::class)->public();
    }

    protected function build(ContainerBuilder $container): void
    {
        $container->addCompilerPass($this, PassConfig::TYPE_BEFORE_OPTIMIZATION, 100);
    }

    public function process(ContainerBuilder $container): void
    {
        // The two pages' own services are the core's to test (they ask its SecurityPolicy); the ceremonies stand alone.
        $pages = new ContainerBuilder();
        $pages->setParameter(HostConfiguration::PASSKEY_PAGES, ['sign_in' => true, 'register' => false]);
        HostConfiguration::passkeyPages($pages);
        $container->setDefinition(PasskeyCeremonies::class, $pages->getDefinition(PasskeyCeremonies::class))->setPublic(true);
    }
}
