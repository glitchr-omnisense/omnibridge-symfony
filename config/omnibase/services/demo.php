<?php

use Base\Demo\DemoMode;
use Base\DependencyInjection\Declarations;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/*
 * The `demo` environment: omnibridge/demo's (omnibase 7.4, its docs/demo.md), hooked into Symfony here where it is
 * installed - nothing is registered without it. The package's rules are framework-free; what Symfony answers (its
 * events, its sign-in form, its console) stays this bridge's, as Laravel's stays omnibridge/laravel's.
 *
 * What declares and creates the demonstration accounts exists everywhere:
 * the fixtures of dev and test build the same accounts. What acts on them -
 * the one-click sign-in, the locks, the headers, the mail that goes nowhere -
 * is registered when the kernel runs `demo`, and only then: in any other
 * environment these services are not in the container at all.
 */
return static function (ContainerConfigurator $container, ContainerBuilder $builder): void {
    if (!class_exists(DemoMode::class)) {
        return;
    }

    // The package's list, the core's group "demo" (Base\Services; plan "omnibase agnostic", step F5e slice 4): the
    // mode, the accounts' registry and factory, the guard, and in `demo` only the two secrets where omniauth checks the
    // password.
    Declarations::group($builder, 'demo');

    $services = $container->services();
    $services->defaults()
        ->public(false)
        ->autowire()
        ->autoconfigure();

    // demo_mode() and demo_accounts() in a template: with the Twig layer (config/services/twig.php).

    // Registered everywhere, so that it can say why it refuses outside `demo`.
    $services->set('Base\Console\Command\DemoResetCommand')
        ->arg('$doctrine', service('doctrine')->nullOnInvalid())
        ->arg('$lockFactory', service('lock.factory')->nullOnInvalid())
        ->arg('$secondLevelCache', service('Base\Subscriber\SecondLevelCacheConsoleSubscriber')->nullOnInvalid())
        ->arg('$logger', service('logger')->nullOnInvalid())
        ->tag('console.command');

    if (!$builder->hasParameter('kernel.environment') || DemoMode::ENVIRONMENT !== $builder->getParameter('kernel.environment')) {
        return;
    }

    // The sign-in in one click (its route is declared for `demo` only too).
    $services->set('Base\Controller\DemoController')
        ->public()
        ->tag('controller.service_arguments')
        ->tag('container.service_subscriber')
        ->call('setContainer', [service('Psr\Container\ContainerInterface')]);

    // noindex on every response; no e-mail leaves.
    $services->set('Base\Subscriber\DemoSubscriber')
        ->arg('$logger', service('logger')->nullOnInvalid())
        ->tag('kernel.event_subscriber')
        ->tag('monolog.logger', ['channel' => 'demo']);

    // The back office is not public: its accounts and the super-administrator sign in with a secret each, or not at all.
    $services->set('Base\Subscriber\DemoBackOfficeSubscriber')
        ->tag('kernel.event_subscriber');

    // A demonstration account keeps its identifier, address, password and second factor.
    $services->set('Base\DatabaseSubscriber\DemoAccountLockSubscriber')
        ->arg('$translator', service('translator')->nullOnInvalid())
        ->tag('doctrine.event_listener', ['event' => 'preFlush'])
        ->tag('kernel.reset', ['method' => 'reset']);
};
