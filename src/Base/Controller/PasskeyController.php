<?php

namespace Base\Controller;

use Base\Security\PasskeyAuthenticator;
use Base\Service\SecurityPolicy;
use Omnibridge\Symfony\Omnibase\PasskeyCeremonies;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Signing in with a passkey: what the browser asks its device, then the device's answer, which
 * Base\Security\PasskeyAuthenticator takes on the visitors' firewall before this page is reached.
 *
 * Its routes exist where omnibase serves the sign-in itself (Base\DependencyInjection\HostConfiguration::passkeys()):
 * not on a site whose security.yaml still has WebauthnBundle's `webauthn:`, nor one that signs in through omniauth.
 */
class PasskeyController extends AbstractController
{
    public function __construct(
        private readonly PasskeyCeremonies $ceremonies,
        private readonly SecurityPolicy $policy,
    ) {
    }

    #[Route('/login/passkey/options', name: 'security_passkeyOptions', methods: ['POST'])]
    public function Options(Request $request): Response
    {
        return $this->policy->arePasskeysAvailable() ? $this->ceremonies->signInOptions($request) : throw $this->createNotFoundException();
    }

    /** Reached only when the authenticator leaves the request alone: the administrator offers no passkeys. */
    #[Route('/login/passkey', name: PasskeyAuthenticator::LOGIN_ROUTE, methods: ['POST'])]
    public function Login(): never
    {
        throw $this->createNotFoundException();
    }
}
