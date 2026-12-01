<?php

namespace Base\Subscriber;

use Base\Demo\DemoAccountRegistry;
use Base\Demo\DemoSecrets;
use Base\Routing\AdvancedRouterInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Credentials\PasswordCredentials;
use Symfony\Component\Security\Http\Event\CheckPassportEvent;

/**
 * The back office in a demonstration (registered in the `demo` environment
 * only): open to nobody with a password everyone knows. Two tiers, a secret
 * each:
 *
 *  - the super-administrator, never a demonstration account, and never signed
 *    in with the password the fixtures gave it ("glitchr" / "glitchr"): its
 *    password is base.demo.superadmin_password (DEMO_SUPERADMIN_PASSWORD by
 *    default);
 *  - an account that opens the back office (base.demo.admin_roles - the
 *    shop's, the practice's, declared as a demonstration account or not):
 *    its password is base.demo.admin_password (DEMO_ADMIN_PASSWORD by
 *    default), the one given to whoever is shown the back office.
 *
 * What is typed is compared with what Base\Demo\DemoSecrets gives the
 * account (its tier's secret, or its identifier with
 * base.demo.identifier_passwords): the password stored in the database is not
 * looked at. Without one, the account cannot sign in at all, by any means.
 *
 * And no other account opens the back office, whatever its roles give it
 * elsewhere (the kitchen's ROLE_STAFF reading the orders under /admin): a
 * page of it answers 403 to anyone signed in below base.demo.admin_roles.
 */
class DemoBackOfficeSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly DemoAccountRegistry $accounts,
        private readonly DemoSecrets $secrets,
        #[Autowire(service: 'advanced_router')] private readonly ?AdvancedRouterInterface $router = null,
        private readonly ?TokenStorageInterface $tokens = null,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        // After the user is known (UserProviderListener, 1024) and checked
        // (UserCheckerListener, 256), before the stored password is (CheckCredentialsListener, 0).
        return [
            CheckPassportEvent::class => ['onCheckPassport', 128],
            // After the firewall (8) has signed the visitor in, before the controller.
            KernelEvents::REQUEST => ['onRequest', 4],
        ];
    }

    public function onRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest() || null === $this->router || null === $this->tokens) {
            return;
        }

        $user = $this->tokens->getToken()?->getUser();
        if (null === $user || $this->accounts->isAdministrator($user)) {
            return;
        }

        $request = $event->getRequest();
        $path = $request->getPathInfo();
        if ('/admin' === $path || str_starts_with($path, '/admin/') || ('security_rescue' !== $request->attributes->get('_route') && $this->router->isAdmin($request))) {
            throw new AccessDeniedHttpException('The back office is not part of the demonstration.');
        }
    }

    public function onCheckPassport(CheckPassportEvent $event): void
    {
        $passport = $event->getPassport();
        if (!$passport->hasBadge(UserBadge::class)) {
            return;
        }

        try {
            $user = $passport->getUser();
        } catch (AuthenticationException) {
            return; // nobody of that name: the sign-in fails as usual
        }

        $secret = $this->secrets->for($user);
        if (false === $secret) {
            return; // no account of the back office: its own password
        }
        if (null === $secret) {
            throw new CustomUserMessageAuthenticationException('This account is not available in the demonstration.');
        }

        if (!$passport->hasBadge(PasswordCredentials::class)) {
            return; // a passkey or a "remember me" set up once signed in with the secret
        }

        /** @var PasswordCredentials $credentials */
        $credentials = $passport->getBadge(PasswordCredentials::class);
        if ($credentials->isResolved()) {
            return;
        }

        if (!hash_equals($secret, $credentials->getPassword())) {
            throw new BadCredentialsException('The presented password is invalid.');
        }

        $credentials->markResolved();
    }
}
