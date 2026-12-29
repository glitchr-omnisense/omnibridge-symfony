# omnibridge/symfony

The Symfony host of [omnisense/omnibridge](https://github.com/glitchr-omnisense/omnibridge)'s
contracts, and the Symfony side of omnisense/omnibase: the adapters of the host's contracts over
Symfony's own services (router, translator, security, CSRF, kernel), their container wiring, and the
framework packages the core no longer requires. The mirror of
[omnibridge/laravel](https://github.com/glitchr-omnisense/omnibridge-laravel) for Laravel.

A Symfony site requires it beside the core:

```sh
composer require omnisense/omnibase omnibridge/symfony
```

omnibase's `BaseBundle` refuses to start without it. A Laravel site does not require it: it requires
omnibridge/laravel instead. A Symfony application without omnibase registers `OmnibridgeBundle`
([Installation](installation.md)).

Beside the contracts, the package wires four families of the Omnisense catalogue into Symfony when
they are installed (each only suggested):

| Namespace | Family | What it wires | Configured by |
|---|---|---|---|
| `Omnibridge\Symfony\Auth\` | [omnisense/omniauth](https://github.com/glitchr-omnisense/omniauth) | one Symfony authenticator for every way of signing in, the second factor's token, voter, gate and page, the ceremonies' routes | `config/packages/omniauth.yaml` ([Signing in](omniauth.md)) |
| `Omnibridge\Symfony\Map\` | [omnisense/omnimap](https://github.com/glitchr-omnisense/omnimap) | the map providers, the map cache, the Twig functions, the cache's routes and controller | `config/packages/omnimap.yaml` ([Maps](omnimap.md)) |
| (`config/services.php`) | [omnisense/omnidrive](https://github.com/glitchr-omnisense/omnidrive) | `Omnidrive\Drives` over the application's Flysystem storages | nothing: the storages' own configuration ([Storages and static export](drives-static.md)) |
| `Omnibridge\Symfony\Static\` | [omnibridge/static](https://github.com/glitchr-omnisense/omnibridge-static) | the console command `omnibridge:static:build` | nothing ([Storages and static export](drives-static.md)) |

## The contracts

Each adapter is bound under its contract's name and reached through `Omnibridge\Runtime`
(`Runtime::urls()`...) or by autowiring the contract.

| Contract (`Omnibridge\Contract\`) | Symfony (`Omnibridge\Symfony\`) | Laravel (`Omnibridge\Laravel\`) | Answers |
|---|---|---|---|
| `Urls` | `RouterUrls` | `RouterUrls` | the router's `path()`/`url()`, the asset packages' `asset()`; `generate()` for any reference type |
| `Translations` | `TranslatorTranslations` | `CatalogueTranslations` | the `translator`'s `trans()`; `exists()` by its `transExists()` or its catalogue |
| `Environment` | `Contract\KernelEnvironment` | `Contract\AppEnvironment` | `kernel.environment`, `kernel.debug`, `kernel.secret` |
| `Access` | `Contract\SecurityAccess` | `Contract\GateAccess` | the authorization checker, the token's user |
| `Sessions` | `Contract\SecuritySessions` | `Contract\GuardSessions` | the token forgotten, the remember-me cookie cleared (its domain asked of a closure) |
| `Tokens` | `Contract\CsrfTokens` | `Contract\SessionTokens` | the CSRF token manager's token of an intent |
| PSR-20 clock, PSR-14 events | the framework's own services | `Contract\DateClock`, `Contract\DispatcherEvents` | listed when the container has them |
| `Locales`, `Files`, `Routes` | not bound here (see below) | `Contract\AppLocales`, `Contract\DiskFiles`, `Contract\RouterRoutes` | |

`Locales`, `Files` and `Routes` have no generic Symfony answer: an application's languages, storages
and route names are its own. omnibase binds them to its Localizer, its Flysystem storages and its
router (`Base\Bridge\Symfony\*`, below). Laravel's bridge binds them, and omnibase's own contracts,
itself, because Laravel has none of omnibase's services.

The pages' Twig functions on the contracts: omnibridge/twig's `AccessExtension` (`is_granted()` on
`Access`, `csrf_token()` on `Tokens`) is registered here, after twig-bridge's `SecurityExtension` and
`CsrfExtension` (TwigBundle adds the bridge's extensions first), so a page asks the same code under
Symfony as under Laravel (omnibridge/laravel's `View\Twig`), answered by the same services. Without
SecurityBundle or CSRF protection the contract is missing and its function left out.

Also here: `FileLinks`, the links of the error pages and the profiler mapped from the container to
the developer's machine (`APP_PATH`), Symfony's own `FileLinkFormatter` on a mapped format
([Contracts](contracts.md#filelinks)).

## The wiring

- `config/services.php` (`OmnibridgeBundle::SERVICES`): the six adapters, each aliased by its
  contract's name and tagged `omnibridge.adapter`.
- `DependencyInjection\ContractsPass`: the service locator `Omnibridge\Runtime` reads
  (`omnibridge.contracts`), of the contracts whose service exists; an adapter whose framework service
  is missing (no SecurityBundle, no CSRF protection) is removed with the aliases that lead to it, so
  such a container still compiles. An application may run it with its own list, former names and id.
- `OmnibridgeBundle`, for a Symfony application without omnibase: imports the services, adds the
  pass, hands the locator to `Runtime` at boot and takes it back at shutdown.

An omnibase site does not register `OmnibridgeBundle`: omnibase's `BaseBundle` imports the same
`config/services.php` (giving `RouterUrls` and `SecuritySessions` omnibase's router), runs the same
pass with omnibase's own contracts added (Nouns, Media, Pictures, Texts, the parameters, the mailer)
and seeds the registry itself.

## What moved from omnibase, what stayed

Plan "omnibase agnostique", step A1. The rule: an adapter moved when it adapts a contract to
Symfony's own services and nothing of omnibase; it stayed when it reads omnibase's own services or
models. This package does not require omnisense/omnibase, so nothing is circular: the core's Symfony
bundle stands on this package, never the reverse.

Moved:

| Former name | Now | Why |
|---|---|---|
| `Base\Bridge\Symfony\RouterUrls` | `Omnibridge\Symfony\RouterUrls` | a URL generator and asset packages, any Symfony router |
| `Base\Bridge\Symfony\TranslatorTranslations` | `Omnibridge\Symfony\TranslatorTranslations` | Symfony's translator contracts; omnibase's `transExists()` read when present |
| `Base\Bridge\Symfony\KernelEnvironment` | `Omnibridge\Symfony\Contract\KernelEnvironment` | three kernel parameters |
| `Base\Bridge\Symfony\SecurityAccess` | `Omnibridge\Symfony\Contract\SecurityAccess` | Security's checker and token storage |
| `Base\Bridge\Symfony\SecuritySessions` | `Omnibridge\Symfony\Contract\SecuritySessions` | the token storage and the cookie; omnibase's router now a closure for the domain |
| `Base\Bridge\Symfony\CsrfTokens` | `Omnibridge\Symfony\Contract\CsrfTokens` | the CSRF token manager |
| `Base\Bridge\Symfony\FileLinks` | `Omnibridge\Symfony\FileLinks` | ErrorHandler's formatter, `APP_PATH` |
| `Base\DependencyInjection\Compiler\Pass\ContractsPass` (the former pass, removed) | `Omnibridge\Symfony\DependencyInjection\ContractsPass` | a locator of contracts; omnibase's pass keeps its list and delegates |

The former names were aliases of the new classes (declared by omnibase's `src/Resources/Aliases.php`,
their service ids aliases of the new ones) until omnibase 4's final pass, which removed them
(omnibase commit 02682623): name the classes of the "Now" column.

Stayed in the core, `Base\` (omnibase's domain under Symfony, D3):

| Class | Why |
|---|---|
| `Omnibridge\Symfony\Omnibase\LocalizerLocales` | omnibase's Localizer (its `xx-XX` locales, its fallbacks) |
| `Omnibridge\Symfony\Omnibase\FlysystemFiles` | omnibase's Flysystem service and MediaService's image route |
| `Omnibridge\Symfony\Omnibase\RouterRoutes` | omnibase's router (localized route names) and IconProvider |
| `Omnibridge\Symfony\Omnibase\MediaPictures`, `ServiceMedia`, `WysiwygTexts` | omnibase's own contracts over its Twig extensions and MediaService |
| `Omnibridge\Symfony\Omnibase\SymfonyScreenContext`, `ScreenResponder`, `AccountScreens` | omnibase's screens (`Base\Screen`), its settings, Themizer, account builder |
| `Base\Bridge\Symfony\NotificationMessages` | the Symfony half of omnibase's Notification entity |
| `Omnibridge\Symfony\Omnibase\SettingBagWarmer` | omnibase's SettingBag |
| `Base\Bridge\Symfony\SecurityUser`, `TwoFactorUser` | what omnibase's `User` declares to Security and scheb/2fa (C7b) |
| `Base\Service\ParameterBag`, `HotParameterBag` | omnibase's parameters, the settings stored in its database over the container's |
| `Base\BaseBundle`, its extension, configuration and compiler passes | omnibase's bundle |
| forms, fields, controllers, subscribers | Symfony by nature, omnibase's (D3) |

Since omnibase's step F5d, the field types that held a rich kind's logic read it from omnibase's neutral
behaviours (`Base\Field\Behaviour\*`: the date picker, the slug, the switch, the colours, the number, select2's
settings), the objects omnibridge/laravel's renderer reads too; `Omnibase\Form\SymfonyKinds::COVERAGE` declares what
Symfony draws of every kind, and `Omnibase\Form\Conformance\SymfonyHost` runs omnibase's field conformance suite on it.

What is Symfony by nature in omnibase is this package's, under its `Base\` name (PSR-4 `Base\` => `src/Base/`):
`Base\BaseBundle`, `Base\Bundle\AbstractBase*`, `Base\Security\*`, `Base\Form\*`, `Base\Field\Type\*`,
`Base\Controller\*`, `Base\Console\*`, `Base\Subscriber\*`, `Base\DependencyInjection\*`, `Base\Routing\*`,
`Base\Cache\*`, `Base\Response\*`, `Base\Inspector\*`, `Base\Service\{ParameterBag, HotParameterBag}`. One
owner per class: a class exists either in the core or here (tests/SingleOwnerTest). Every service is registered
under its class's name. `Omnibridge\Symfony\Omnibase\` keeps the adapters of the core's contracts only (the table
above): a site or a bundle never names it - it types the contract (`Base\Contract\*`, `Base\Screen\Responder`,
`Base\Field\Conformance\Host`) and asks the container.

A site's configuration names no class of omnibase: `Base\DependencyInjection\HostConfiguration` prepends, from
`base.security` (`firewall`, `rescue`, `sign_in`, `access_token`, `provider`, `role_hierarchy`, `access_control`),
what security.yaml, doctrine.yaml, framework.yaml and webauthn.yaml used to name (tests/HostConfigurationTest).

With web-auth/webauthn-symfony-bundle 5.4 or later, it serves the passkeys' pages on the bundle's helpers, in place of the
firewall's `webauthn:` and of `webauthn.yaml`'s profiles, which the bundle deprecates: `Base\Security\PasskeyAuthenticator`
on the visitors' firewall, `Base\Controller\PasskeyController`, `Base\Controller\Client\UserPasskeyController`
(tests/PasskeyCeremoniesTest; omnibase's PasskeyHttpTest). They stand aside where the site still configures the bundle's
own (`HostConfiguration::passkeys()`). omnibase's manual, "Account security", says what a site takes out.

## The framework packages

composer.json requires what omnibase's Symfony side needs, so that the core does not: PHP 8.2 or
later, omnisense/omnibridge and omnibridge/twig 2.x, Symfony 6, 7 or 8 (asset, cache, config, console,
dependency-injection, dotenv, error-handler, event-dispatcher, expression-language, form,
framework-bundle, http-foundation, http-kernel, messenger, process, routing, security-bundle,
security-core, security-csrf, security-http, twig-bridge, twig-bundle, validator, var-dumper,
workflow), twig/extra-bundle 3. Doctrine (omnibridge/doctrine, doctrine/doctrine-bundle 2 or 3,
symfony/doctrine-bridge) and symfony/monolog-bundle 3.8 or 4 are suggestions: an application that
registers DoctrineBundle or MonologBundle requires it. The suite runs on Symfony 8.1 and PHP 8.4.

## How this manual is organised

- [Installation](installation.md): with omnibase, without it, the bundle's lifecycle.
- [Contracts](contracts.md): each adapter, the services and their ids, `ContractsPass`, the Twig
  functions, `FileLinks`.
- [Signing in](omniauth.md): `Omnibridge\Symfony\Auth\` - the full `omniauth` configuration tree,
  the services, the authenticator, the second factor, the routes.
- [Maps](omnimap.md): `Omnibridge\Symfony\Map\` - the full `omnimap` configuration tree, the
  services, the Twig functions, the cache's routes and controller.
- [Storages and static export](drives-static.md): `Omnidrive\Drives`, `omnibridge:static:build`.
- [Errors](errors.md), [Testing](testing.md), [Verified, and not](verified.md).

## Licence

MIT since 2026-10-09; earlier versions remain published under LGPL-3.0-or-later.
