<?php

namespace Base\Security;

use Base\Repository\Users;
use Base\Service\SecurityPolicy;
use Omnibridge\Symfony\Omnibase\AccountArrival;
use Omnibridge\Symfony\Omnibase\PasskeyCeremonies;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\InteractiveAuthenticatorInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\RememberMeBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;

/**
 * Signing in with a passkey on the visitors' firewall, beside the sign-in form (LoginFormAuthenticator): the browser
 * posts what its device answered to the options of Base\Controller\PasskeyController, in JSON, and is answered in JSON.
 *
 * It is a sign-in as the form's: the same checks of the account (UserChecker: banned, locked, disabled), the same limit
 * of tries (login_throttling), the same "remember me" where the site always remembers, the same update of the account.
 * No second factor is asked after it: the device verified the person.
 */
class PasskeyAuthenticator extends AbstractAuthenticator implements InteractiveAuthenticatorInterface
{
    public const LOGIN_ROUTE = 'security_passkey';

    /** scheb/2fa's TwoFactorAuthenticator::FLAG_2FA_COMPLETE, by its value: the package is optional. */
    private const SECOND_FACTOR_DONE = '2fa_complete';

    public function __construct(
        protected PasskeyCeremonies $ceremonies,
        protected Users $users,
        protected SecurityPolicy $policy,
    ) {
    }

    /** Not while the administrator offers no passkeys (base.settings.security.passkeys): the page answers 404 then. */
    public function supports(Request $request): bool
    {
        return self::LOGIN_ROUTE === $request->attributes->get('_route') && $request->isMethod('POST') && $this->policy->arePasskeysAvailable();
    }

    public function authenticate(Request $request): Passport
    {
        $passkey = $this->ceremonies->signIn($request);

        // The account the passkey was made for, by its id: a name typed nowhere needs no looking up.
        return new SelfValidatingPassport(
            new UserBadge($passkey->userHandle, fn (string $id): UserInterface => $this->users->find((int) $id) ?? throw new UserNotFoundException('The passkey\'s account is gone.')),
            [new RememberMeBadge()],
        );
    }

    public function createToken(Passport $passport, string $firewallName): TokenInterface
    {
        $token = parent::createToken($passport, $firewallName);
        $token->setAttribute(self::SECOND_FACTOR_DONE, true);

        return $token;
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): Response
    {
        AccountArrival::update($token->getUser(), $this->users);

        return PasskeyCeremonies::answer();
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response
    {
        return $this->ceremonies->refused($exception, Response::HTTP_UNAUTHORIZED);
    }

    public function isInteractive(): bool
    {
        return true;
    }
}
