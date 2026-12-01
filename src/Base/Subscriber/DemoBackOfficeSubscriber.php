<?php

namespace Base\Subscriber;

use Base\Demo\DemoSafeguards;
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
 * The back office in a demonstration (registered in the `demo` environment only), hooked where Symfony signs someone
 * in and answers a page; the rules are omnibase's:
 *
 *  - the password an account of the back office signs in with is Base\Demo\DemoSecrets' (its tier's secret, or its
 *    identifier with base.demo.identifier_passwords), compared before the stored one is (a copy of the production's,
 *    never looked at); without one it cannot sign in at all, by any means;
 *  - a page of the back office (/admin, or the router's admin pages) answers 403 to whoever
 *    Base\Demo\DemoSafeguards::refusesBackOffice() refuses.
 */
class DemoBackOfficeSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly DemoSecrets $secrets,
        private readonly DemoSafeguards $safeguards,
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

        if (!$this->safeguards->refusesBackOffice($this->tokens->getToken()?->getUser())) {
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
