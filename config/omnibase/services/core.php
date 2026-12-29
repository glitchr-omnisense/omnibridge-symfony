<?php

use Base\DependencyInjection\CacheWarmers;
use Base\DependencyInjection\Declarations;
use Base\DependencyInjection\Persistence;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use \Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Reference;


use function Symfony\Component\DependencyInjection\Loader\Configurator\closure;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service_closure;
use function Symfony\Component\DependencyInjection\Loader\Configurator\tagged_iterator;

return static function (ContainerConfigurator $container, ContainerBuilder $builder): void {
    $services = $container->services();

    $services->defaults()
        ->public(false);

    // Form proxy
    $services->set('Base\Form\FormProxy')
        ->public(true)
        ->args([service('form.factory')])
        ->tag('kernel.reset', ['method' => 'reset']);

    // Session storage
    $services->set('Base\Security\Session\DynamicSessionStorageFactory')
        ->public(true)
        ->parent('session.storage.factory.native');

    // Access token handler
    $services->set('Base\Security\AccessTokenHandler')
        ->args([service('Base\Repository\User\Tokens')]);
    // The visitors' firewall's Bearer tokens: omnibase's only (a package's own tokens go on to their own handling).
    $services->set('Omnibridge\Symfony\Omnibase\CoreAccessTokens')
        ->args([service('Base\Repository\User\Tokens')->nullOnInvalid()]);

    // CacheClearSessionsCommand
    $services->set('Base\Console\Command\CacheClearSessionsCommand')
        ->parent('Base\Console\Command')
        ->public(true)
        ->tag('console.command')
        ->bind('$projectDir', '%kernel.project_dir%');

    // Controllers
    $controllers = [
        'Base\Controller\MainController' => [],
        'Base\Controller\ProfilerController' => ['base.notifier', 'Base\Notifier\TestRecipient'],
        'Base\Controller\Client\ContactController' => ['form.proxy', 'Base\Notifier\ContactMessage'],
        'Base\Controller\LocalizerController' => ['advanced_router', 'Base\Request\LocaleSwitch', 'Base\Request\TimezoneSwitch'],
        'Base\Controller\UX\MediaController' => ['request_stack', 'flysystem', 'base.service.image', 'Base\Repository\Layout\ImageCrops'],
        'Base\Controller\UX\AutocompleteController' => ['request_stack', 'Omnibridge\Persistence\UnitOfWork', 'Base\Field\Search\RemoteSearch', '?Base\Field\Search\ExchangeRate'],
        'Base\Controller\WidgetController' => ['Base\Request\AttachmentDownload'],
        // The field's validation while a form is filled: never registered (constructor arguments, no service), so
        // /ux/validation answered 500 (plan "omnibase agnostic", step F5e slice 5b).
        'Base\Controller\UX\AutovalidateController' => ['Base\Field\Validation\Autovalidate'],
        // A file field's drop zone (several files, or FileType's `dropzone` option): never registered either.
        'Base\Controller\UX\DropzoneController' => ['Base\Field\Upload\Dropzone'],
        'Base\Controller\ShortLinkController' => ['Base\Request\ShortLinkRedirect'],
        // The like/follow/publish API. Was silently unregistered (constructor
        // arguments, no service): every /api/thread/{slug}/like answered 500
        // in production - "the like doesn't work".
        'Base\Controller\Api\ThreadController' => ['Base\Thread\ThreadActions'],
        'Base\Controller\Client\NotificationController' => ['Base\Notifier\NotificationCenter'],
    ];

    // A service named with a leading "?" is a suggested package's (the exchange rates: symfony/http-client's PSR-18
    // client; glitchr/ux-google's ga.service, symfony/webpack-encore-bundle's entry point lookup): null without it.
    $optional = static fn (string $id) => str_starts_with($id, '?') ? service(substr($id, 1))->nullOnInvalid() : service($id);

    foreach ($controllers as $id => $args) {
        $definition = $services->set($id)
            ->tag('controller.service_arguments')
            ->tag('container.service_subscriber')
            ->call('setContainer', [service('Psr\Container\ContainerInterface')]);
        foreach ($args as $i => $arg) {
            $definition->arg($i, $optional($arg));
        }
        if ($id === 'Base\Controller\UX\MediaController') {
            $definition->arg(4, new Reference('profiler', ContainerInterface::NULL_ON_INVALID_REFERENCE));
        }
        if ($id === 'Base\Controller\UX\AutocompleteController') {
            $definition->arg(4, new Reference('profiler', ContainerInterface::NULL_ON_INVALID_REFERENCE));
            // An entity whose repository is a plain Doctrine one is searched through omnibase's, built for it.
            $definition->arg(5, service('doctrine')->nullOnInvalid());
        }
    }

    // The editor's endpoints (uploads, mentions, autosave, collab ticket):
    // never registered either - constructor arguments, no service - so every
    // /ux/editorjs/* answered 500, the editor's uploads and autosave included.
    // Autowired: its arguments are all typed.
    $services->set('Base\Controller\UX\EditorController')
        ->autowire()
        ->tag('controller.service_arguments')
        ->tag('container.service_subscriber')
        ->call('setContainer', [service('Psr\Container\ContainerInterface')]);

    // Subscribers
    $subscribers = [
        'Base\Subscriber\RouterSubscriber' => ['security.authorization_checker', 'advanced_router', 'parameter_bag'],
        'Base\Subscriber\ProfilerSubscriber' => ['advanced_router'],
        'Base\Subscriber\HotParameterBagSubscriber' => ['parameter_bag', 'setting_bag'],
        'Base\Subscriber\AnalyticsSubscriber' => ['security.token_storage', 'advanced_router', 'translator', 'twig', 'Base\Repository\Users', '?ga.service'],
        'Base\Subscriber\PageViewSubscriber' => ['Base\Service\Analytics', 'Symfony\Bundle\SecurityBundle\Security', '$excludedPrefixes' => ['/admin', '/_', '/api']],
    ];

    foreach ($subscribers as $id => $args) {
        $definition = $services->set($id)
            ->tag('kernel.event_subscriber');
        foreach ($args as $k => $v) {
            if (is_int($k)) {
                $definition->arg($k, $optional($v));
            } else {
                $definition->bind($k, $v);
            }
        }
    }

    // Request-scoped statics for processes that outlive a request (FrankenPHP
    // worker mode, messenger consumers). Both tags on purpose: kernel.reset never
    // runs on a cloned kernel, kernel.request never runs between messenger
    // messages - see the class docblock.
    $services->set('Base\Subscriber\EntityDispatcherFlushSubscriber')
        ->tag('kernel.event_subscriber');

    $services->set('Base\Subscriber\RequestScopedStateSubscriber')
        ->tag('kernel.event_subscriber')
        ->tag('kernel.reset', ['method' => 'reset']);

    // cache:clear empties what remembers the code: the mapping's metadata, the parsed DQL, the routes
    $services->set('Base\Cache\Clearer\CodeCachesClearer')
        ->args([[
            service('doctrine.orm.default_metadata_cache')->nullOnInvalid(),
            service('doctrine.orm.default_query_cache')->nullOnInvalid(),
            service('cache.adapter')->nullOnInvalid(),
        ]])
        ->tag('kernel.cache_clearer');

    // AdvancedRouter
    $services->set('Base\Routing\AdvancedRouter')
        ->tag('twig.runtime')
        ->tag('kernel.reset', ['method' => 'reset'])
        ->args([
            service('router'),
            service('request_stack'),
            service('security.firewall.map'),
            service('parameter_bag'),
            service('localizer'),
            service('twig.extension.assets'),
            service('cache.adapter'),
        ])
        ->bind('$debug', '%kernel.debug%')
        ->bind('$environment', '%kernel.environment%');

    // The core's (Base\Services, group "core"; plan "omnibase agnostic", step F5e slice 4): the referrer, the analytics,
    // the setting bag, the security policy, the entity dispatchers, the group, trash and version managers, the thread and
    // user subscribers, the notifier, the local caches, the entities' nouns, the host-neutral actions, the account's
    // screens, the localizer, the themizer, maintenance, launch, the breadcrumb, the widgets, the mail trap, the
    // TimeMachine (glitchr/backup-manager, where installed). After omnibase's router and before the routing loaders: the
    // services a tag collects stay in the order they were (SettingSubscriber's Doctrine listener, below, before the
    // core's ThreadSubscriber and UserSubscriber).
    // Keeps the SettingBag snapshot in sync with every Setting/SettingIntl
    // write, including the admin CRUD's plain flush() (which bypasses
    // SettingBag::set() entirely). service_closure, NOT service: Doctrine
    // instantiates listeners while initializing the event manager, and
    // constructing SettingBag there (repository -> getClassMetadata) triggers
    // a re-entrant resolveDiscriminator dispatch on the half-initialized
    // event manager.
    // Doctrine's listener only where Doctrine is there (plan "omnibase agnostic", step B3).
    if (Persistence::hasDoctrine($builder)) {
        $services->set('Base\EntitySubscriber\SettingSubscriber')
            ->tag('doctrine.event_listener', ['event' => 'postPersist'])
            ->tag('doctrine.event_listener', ['event' => 'postUpdate'])
            ->tag('doctrine.event_listener', ['event' => 'postRemove'])
            ->args([service_closure('Base\Service\SettingBagInterface')]);
    }
    Declarations::group($builder, 'core');

    // Tracks config/routes_paths.yaml (the Base\Attributes\Attribute\Route
    // translationKey dictionary) as a routing resource, so the route cache
    // invalidates when it changes even though no loader reads routes from it.
    $services->set('Base\Routing\Loader\RouteTranslationsResourceLoader')
        ->args([service('file_locator'), '%kernel.environment%'])
        ->tag('routing.loader');

    // The routes of omnibase's controllers, this package's and the core's (`type: omnibase`, step F6).
    $services->set('Base\Routing\Loader\ControllerLoader')
        ->args([null, '%'.\Base\DependencyInjection\HostConfiguration::PASSKEY_PAGES.'%'])
        ->tag('routing.loader');

    // Compiles+persists the settings snapshot at warmup so the first request after a
    // deploy/cache:clear hits a warm cache instead of compiling on-demand (C9: the
    // warmer is the bridge's, SettingBag stands on psr/cache).
    $services->set('Omnibridge\Symfony\Omnibase\SettingBagWarmer')
        ->args([service('Base\Service\SettingBag')])
        ->tag('kernel.cache_warmer');

    // Steers a signed-in user to the enrolment prompt while the administrator
    // requires a second factor they do not have.
    $services->set('Base\\Subscriber\\SecurityEnrolmentSubscriber')
        ->autowire()
        ->tag('kernel.event_subscriber');

    // An account made with a password it did not choose (user:create): its owner chooses one first.
    $services->set('Base\\Subscriber\\PasswordChangeSubscriber')
        ->autowire()
        ->tag('kernel.event_subscriber');

    // Emails the account holder when their account is signed into from a
    // browser it has not been signed into before.
    $services->set('Base\\Subscriber\\NewDeviceSubscriber')
        ->autowire()
        ->tag('kernel.event_subscriber');



    // LocalCache / CacheWarmers: those whose packages are installed (CacheWarmers).
    $cacheServices = CacheWarmers::declarations();

    foreach ($cacheServices as $id => $args) {
        $definition = $services->set($id);
        if (str_contains($id, 'Warmer')) {
            $definition->tag('kernel.cache_warmer');
        }
        foreach ($args as $k => $v) {
            if (is_int($k)) {
                $definition->arg($k, $optional($v));
            } else {
                $definition->bind($k, $v);
            }
        }
        if (str_contains($id, 'Warmer')) {
            $definition->public(true);
        }
    }

    // Lazy runtime locator backing BaseTrait/BaseCommonTrait static accessors.
    // A compile-time ServiceLocator: constructing it costs nothing (it holds
    // closures), and each service is only instantiated on the FIRST actual
    // static accessor call. Seeded in BaseBundle::boot(), so the statics work
    // in every context (HTTP, console, bare kernel boots) without eagerly
    // building BaseService's full dependency graph. Keys mirror the ids
    // BaseTrait::runtimeGet() requests.
    $services->set('base.runtime', \Symfony\Component\DependencyInjection\ServiceLocator::class)
        ->public(true)
        ->tag('container.service_locator')
        ->args([[
            'base.service' => new Reference('base.service'),
            'setting_bag' => new Reference('setting_bag'),
            'doctrine' => new Reference('doctrine', ContainerInterface::IGNORE_ON_INVALID_REFERENCE),
            'base.database.metadata_manipulator' => new Reference('base.database.metadata_manipulator'),
            'security.token_storage' => new Reference('security.token_storage'),
            'request_stack' => new Reference('request_stack'),
            'base.database.entity_hydrator' => new Reference('base.database.entity_hydrator'),
            'base.service.image' => new Reference('base.service.image'),
            'obfuscator' => new Reference('obfuscator'),
            'base.service.icon' => new Reference('base.service.icon'),
            'localizer' => new Reference('localizer'),
            'advanced_router' => new Reference('advanced_router'),
            'security.firewall.map' => new Reference('security.firewall.map'),
            'twig' => new Reference('twig'),
            'base.notifier' => new Reference('base.notifier'),
            'translator' => new Reference('translator'),
            'slugger' => new Reference('slugger'),
            'trading_market' => new Reference('trading_market'),
            'parameter_bag' => new Reference('parameter_bag'),
        ]]);

    // The contracts of the Foundation and their Symfony adapters (plan
    // "omnibase agnostique", C4): what omnibase's framework-free code asks
    // through Base\Contract\Runtime, each bound to its interface's name (an
    // application rebinds one by aliasing that name). The host's contracts are
    // omnisense/omnibridge's since A2 (Omnibridge\Contract\*), bound under
    // that name (their former names, Base\Contract\Urls... and
    // Omnibridge\Twig\Contract\*, are gone since omnibase 4's final pass). The registry gets them
    // from the `base.contracts` locator (Base\Discovery's `contracts`, DiscoveryPass), with the framework's
    // clock, event dispatcher and mailer, seeded in BaseBundle::boot().
    //
    // Since A1 the adapters over Symfony's own services are omnibridge/symfony's
    // (Omnibridge\Symfony\*) and so is their wiring: its config/services.php
    // binds Urls, Translations, Environment, Access, Sessions and Tokens, and
    // omnibase gives two of them its own router - addresses through
    // advanced_router, the remember-me cookie's domain from it (their former
    // names, Base\Bridge\Symfony\RouterUrls..., are gone since omnibase 4's
    // final pass). omnibase's own adapters, over its own services
    // (Localizer, Flysystem, MediaService, its router's route names and icons,
    // the screens), stay Base\Bridge\Symfony.
    $container->import(\Omnibridge\Symfony\OmnibridgeBundle::SERVICES);
    $services->get('Omnibridge\Symfony\RouterUrls')
        ->args([service('advanced_router'), service('assets.packages')->nullOnInvalid()]);
    $services->get('Omnibridge\Symfony\Contract\SecuritySessions')
        ->args([service('security.token_storage'), closure([service('advanced_router'), 'getDomain'])]);
    $services->set('Omnibridge\Symfony\Omnibase\RouterRoutes')
        ->args([service('advanced_router'), service('base.service.icon')->nullOnInvalid()]);
    $services->alias('Omnibridge\Contract\Routes', 'Omnibridge\Symfony\Omnibase\RouterRoutes');
    $services->set('Omnibridge\Symfony\Omnibase\LocalizerLocales')
        ->args([service('localizer')]);
    $services->alias('Omnibridge\Contract\Locales', 'Omnibridge\Symfony\Omnibase\LocalizerLocales');
    $services->set('Omnibridge\Symfony\Omnibase\FlysystemFiles')
        ->args([service('flysystem'), service('base.service.image')->nullOnInvalid()]);
    $services->alias('Omnibridge\Contract\Files', 'Omnibridge\Symfony\Omnibase\FlysystemFiles');
    $services->set('Omnibridge\Symfony\Omnibase\MediaPictures')
        ->args([service('Base\View\Commons')]);
    $services->alias('Base\Contract\Pictures', 'Omnibridge\Symfony\Omnibase\MediaPictures');
    $services->set('Omnibridge\Symfony\Omnibase\ServiceMedia')
        ->args([service('base.service.image')]);
    $services->alias('Base\Contract\Media', 'Omnibridge\Symfony\Omnibase\ServiceMedia');
    $services->set('Omnibridge\Symfony\Omnibase\WysiwygTexts')
        ->args([service('Base\View\Wysiwyg'), service('editor_enhancer')]);
    $services->alias('Base\Contract\Texts', 'Omnibridge\Symfony\Omnibase\WysiwygTexts');

    // The screens (plan "omnibase agnostique", C5): a controller hands a
    // template and a view model (Base\Screen\View) to the ScreenResponder,
    // which renders it with the frame of the request (the ContextProvider:
    // a site decorates it to add its own fields) or gives it to a front end
    // in JSON. Stories builds the threads' view models.
    $services->set('Omnibridge\Symfony\Omnibase\SymfonyScreenContext')
        ->args([
            service('request_stack'),
            service('Omnibridge\Contract\Urls')->nullOnInvalid(),
            service('Omnibridge\Contract\Access')->nullOnInvalid(),
            service('Omnibridge\Contract\Locales')->nullOnInvalid(),
            service('Base\Service\SettingBagInterface')->nullOnInvalid(),
            service('Base\Service\Themizer')->nullOnInvalid(),
            service('twig')->nullOnInvalid(),
            service('twig.app_variable')->nullOnInvalid(),
            service('Omnibridge\Contract\Tokens')->nullOnInvalid(),
        ]);
    $services->alias('Base\Screen\ContextProvider', 'Omnibridge\Symfony\Omnibase\SymfonyScreenContext')->public();
    $services->alias('Base\Screen\Responder', 'Omnibridge\Symfony\Omnibase\ScreenResponder')->public();
    $services->set('Omnibridge\Symfony\Omnibase\ScreenResponder')->public()
        ->args([service('Omnibridge\Contract\Views'), service('Base\Screen\ContextProvider'), '%base.screens.version%']);
    // Actions written once for every host (audit "lesringostars face au master plan", R27): plain
    // classes whose #[Route] the router reads (a site's src/Action; the core's src/Controller/Action, which the
    // routes import of an omnibase site, @BaseBundle/Controller, reads) and
    // whose result - a View, a Template, Json, a Shell, a File, or null for no such page - the
    // ScreenResponder answers; `array $query` is the query string's values, as under Laravel.
    $services->set('Omnibridge\Symfony\Omnibase\ActionResults')
        ->args([service('Omnibridge\Symfony\Omnibase\ScreenResponder')])
        ->tag('kernel.event_listener', ['event' => 'kernel.view']);
    $services->set('Omnibridge\Symfony\Omnibase\ActionArguments')
        ->tag('controller.argument_value_resolver', ['priority' => 50]);
    // An action's entity arguments from the route, through omnibase's repositories (Base\Controller\Attribute\MapRecord):
    // before Symfony's doctrine-bridge resolver (priority 110 in DoctrineBundle), which still answers what omnibase does not know.
    $services->set('Omnibridge\Symfony\Omnibase\RecordArguments')
        ->args([service('Base\Database\Repository\Finders'), service('Base\Database\Repository\Repositories')])
        ->tag('controller.argument_value_resolver', ['priority' => 120]);

    // BaseService: a lazy facade (plan "omnibase agnostique", C9). Lazy, it is a ghost
    // of the class until one of its methods reads a property: injecting it builds
    // none of its 23 services. The core's facade is framework-neutral (plan "omnibase
    // agnostic", step F5c, item 3; Base\Services lists it for every host); under Symfony
    // it is omnibridge/symfony's SymfonyBaseService, its host half (kernel, console, form
    // factory, profiler, Symfony's request, routes and responses).
    $services->get('Base\Service\BaseService')->class(\Omnibridge\Symfony\Omnibase\Service\SymfonyBaseService::class)
        ->autowire(false)
        ->public(true)
        ->lazy()
        ->args([
            service('kernel'),
            service('request_stack'),
            service('security.firewall.map'),
            service('twig'),
            service('slugger'),
            service('doctrine')->nullOnInvalid(),
            service('security.authorization_checker'),
            service('security.token_storage'),
            service('security.csrf.token_manager'),
            service('parameter_bag'),
            service('base.notifier'),
            service('form.factory'),
            service('localizer'),
            service('trading_market'),
            service('obfuscator'),
            service('setting_bag'),
            service('base.service.image'),
            service('base.service.icon'),
            service('translator'),
            service('advanced_router'),
            service('base.database.entity_hydrator'),
            service('base.database.metadata_manipulator'),
            new Reference('profiler', ContainerInterface::NULL_ON_INVALID_REFERENCE),
        ]);

    // Form extensions
    $services->set('Base\Form\Extension\FormTypeTranslateExtension')->tag('form.type_extension');

    // The forms' guard: the option `guard` (trap, time, lists, captcha) and `spam_protection`
    // (the classifier), Base\Service\FormGuard. FormTypeSpamExtension is folded into it.
    $services->set('Base\Form\Extension\FormTypeGuardExtension')
        ->tag('form.type_extension')
        ->args([
            service('Base\Service\FormGuard'),
            service('spam_checker'),
            service('advanced_router'),
            service('translator')->nullOnInvalid(),
            service('request_stack')->nullOnInvalid(),
        ]);

    $services->set('Base\Subscriber\MailTrapSubscriber')
        ->args([service('Base\Mailer\MailTrap')])
        ->tag('kernel.event_subscriber');

    // Console
    $services->set('Base\Console\Console')->public(true)->args([service('kernel')]);
    // Every command's unit of work is the persistence's chosen (omnisense/omnibase's plan "omnibase agnostic", step B4):
    // Doctrine's over the same entity manager on doctrine, omnibridge/eloquent's on eloquent, so that a command reads and
    // writes where the site does. The commands named after Doctrine (doctrine:schema:charset, doctrine:array:upgrade,
    // doctrine:database:import, base:mapping) use the entity manager itself, as before.
    $services->set('Base\Console\Command')->public(true)->args([service('localizer'), service('translator'), service('Omnibridge\Persistence\UnitOfWork')->nullOnInvalid(), service('parameter_bag')]);

    $commandServices = [
        'Base\Console\Command\NotifierCommand',
        'Base\Console\Command\DoctrineSchemaCharsetCommand',
        'Base\Console\Command\DoctrineArrayUpgradeCommand',
        'Base\Console\Command\BaseMappingCommand',
        'Base\Console\Command\ThreadPublishableCommand',
        'Base\Console\Command\EntityDiscriminatorCommand',
        'Base\Console\Command\NotifierMailTestCommand',
        'Base\Console\Command\MailTrapCommand',
        'Base\Console\Command\TrashPurgeCommand',
        // The developer's lookups: which entities complete what, the enums' icons,
        // the translation keys of entities, enums and CRUD pages.
        'Base\Console\Command\AutocompleteEntitiesCommand',
        'Base\Console\Command\IconEnumsCommand',
        'Base\Console\Command\TranslationCrudCommand',
        'Base\Console\Command\TranslationEntitiesCommand',
        'Base\Console\Command\TranslationEnumsCommand',
    ];

    // The commands named after Doctrine read Doctrine's metadata or DBAL by nature: only where Doctrine is there (plan
    // "omnibase agnostic", step B3).
    if (!Persistence::hasDoctrine($builder)) {
        $commandServices = array_values(array_diff($commandServices, [
            'Base\Console\Command\DoctrineSchemaCharsetCommand',
            'Base\Console\Command\DoctrineArrayUpgradeCommand',
            'Base\Console\Command\BaseMappingCommand',
            'Base\Console\Command\EntityDiscriminatorCommand',
        ]));
    }

    // The TimeMachine (the backups) and its commands, only where glitchr/backup-manager is
    // installed, a suggestion since 4.0: Base\Service\TimeMachine extends its Manager, and a
    // definition of a class whose parent is missing would fail the container.
    // Its dumps go through DoctrineBundle's registry (3.2): without Doctrine (omnibridge/eloquent), none either.
    $timeMachine = class_exists(\Backup\Manager\Manager::class) && class_exists(\Doctrine\Bundle\DoctrineBundle\Registry::class);
    if ($timeMachine) {
        array_push($commandServices,
            'Base\Console\Command\TimeMachineSnapshotCommand',
            'Base\Console\Command\TimeMachineSnapshotBackupCommand',
            'Base\Console\Command\TimeMachineSnapshotRestoreCommand',
            'Base\Console\Command\TimeMachineStorageCommand',
        );
    }

    foreach ($commandServices as $command) {
        $definition = $services->set($command)
            ->parent('Base\Console\Command')
            ->tag('console.command');
        // Add specific arguments for certain commands
        // The commands named after Doctrine take its entity manager where the others take the unit of work.
        if ($command === 'Base\Console\Command\DoctrineArrayUpgradeCommand') {
            $definition->arg('index_2', service('doctrine.orm.entity_manager')->nullOnInvalid());
        }
        if ($command === 'Base\Console\Command\EntityDiscriminatorCommand') {
            $definition->arg(0, service('base.database.metadata_manipulator'));
        }
        if ($command === 'Base\Console\Command\NotifierMailTestCommand') {
            // On 5.x the task reads the accounts through the command's unit of work (the persistence chosen); 4.x's
            // former code still asks Doctrine's App\Repository\UserRepository.
            $definition->args(class_exists(\Base\Console\Task\NotifierMailTest::class)
                ? [service('base.notifier')]
                : [service('base.notifier'), service('App\Repository\UserRepository')]);
        }
        if ($command === 'Base\Console\Command\AutocompleteEntitiesCommand') {
            $definition->args([service('base.database.metadata_manipulator')]);
        }
        if (str_contains($command, 'TimeMachineSnapshot') || $command === 'Base\Console\Command\TimeMachineStorageCommand') {
            $definition->args([service('time_machine'), service('flysystem')]);
        }
        if ($command === 'Base\Console\Command\ThreadPublishableCommand') {
            // Its threads by their interface (step F7f of omnisense/omnibase's plan; its writes through the same
            // persistence's unit of work, which every command now gets from Base\Console\Command's definition: B4).
            $definition->call('setThreads', [service(\Base\Repository\Threads::class)]);
        }
        if ($command === 'Base\Console\Command\TrashPurgeCommand') {
            $definition->call('setTrashManager', [service('Base\Service\TrashManager')]);
        }
        // Setters, not args(): args() would replace the parent definition's
        // own four arguments, which every Base\Console\Command constructor
        // still expects.
        //
        // mailer.transports (the real transport chain), not the Mailer
        // service: releasing a held message through Mailer would hand it
        // straight back to the armed trap and capture it again.
        if ($command === 'Base\Console\Command\MailTrapCommand') {
            $definition
                ->call('setMailTrap', [service('Base\Mailer\MailTrap')])
                ->call('setMailerTransport', [service('mailer.transports')]);
        }
    }

    // omnibridge:schema:create (plan "omnibase agnostic", step F7a): the installed entities' tables from their
    // description, where the core describes them with no persistence (5.x) and omnisense/omnibridge writes them.
    if (class_exists(\Base\Database\Schema\EntitySchema::class) && class_exists(\Omnibridge\Schema\Database\SchemaCreator::class)) {
        $services->set(\Base\Console\Command\SchemaCreateCommand::class)
            ->args([service('doctrine.orm.entity_manager')->nullOnInvalid(), '%kernel.project_dir%', service('omnibridge.eloquent.connection')->nullOnInvalid(), '%base.database.entities%'])
            ->tag('console.command');
    }
    // omnibridge:schema:update (3.2): an existing database brought to the installed entities' description, where
    // omnisense/omnibridge writes the ALTERs (2.1, AlterStatements).
    if (class_exists(\Base\Database\Schema\EntitySchema::class) && interface_exists(\Omnibridge\Schema\Database\AlterStatements::class)) {
        $services->set(\Base\Console\Command\SchemaUpdateCommand::class)
            ->args([service('doctrine.orm.entity_manager')->nullOnInvalid(), '%kernel.project_dir%', service('omnibridge.eloquent.connection')->nullOnInvalid(), '%base.database.entities%'])
            ->tag('console.command');
    }

    // Console commands
    $services->set('Base\Console\Command\UserNotificationCommand')
        ->parent('Base\Console\Command')
        ->tag('console.command');

    $services->set('Base\Console\Command\UserCreateCommand')
        ->autowire()
        ->tag('console.command');

    $services->set('Base\Console\Command\UploaderEntitiesCommand')
        ->parent('Base\Console\Command')
        ->tag('console.command')
        ->call('setRepositories', [service('Base\Database\Repository\Repositories')]);

    $services->set('Base\Console\Command\UploaderImagesCommand')
        ->parent('Base\Console\Command\UploaderEntitiesCommand')
        ->tag('console.command')
        ->args([
            new Reference('base.service.image'),
            new Reference('Base\Controller\UX\MediaController'),
        ]);

    $services->set('Base\Console\Command\UploaderImagesCropCommand')
        ->parent('Base\Console\Command\UploaderImagesCommand')
        ->tag('console.command');

    $services->set('Base\Console\Command\TranslationControllersCommand')
        ->parent('Base\Console\Command')
        ->tag('console.command');

    $services->set('Base\Console\Command\TranslationSettingsCommand')
        ->parent('Base\Console\Command')
        ->tag('console.command')
        ->args([new Reference('setting_bag')]);

    $services->set('Base\Console\Command\IconEntitiesCommand')
        ->parent('Base\Console\Command')
        ->tag('console.command')
        ->args([new Reference('base.database.metadata_manipulator')]);

    // doctrine:database:import, on Doctrine's metadata: only where Doctrine is there (plan "omnibase agnostic", step B3).
    if (Persistence::hasDoctrine($builder)) {
        $services->set('Base\Console\Command\DoctrineDatabaseImportCommand')
            ->parent('Base\Console\Command')
            ->tag('console.command')
            ->args([
                new Reference('base.database.entity_hydrator'),
                new Reference('base.database.metadata_manipulator'),
                new Reference('base.notifier'),
            ])
            // After args(): args() replaces the whole list, an index set before it with it.
            ->arg('index_2', service('doctrine.orm.entity_manager')->nullOnInvalid());
    }
};
