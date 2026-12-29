<?php

namespace Base\Controller\Client;

use App\Entity\User;
use App\Entity\User\Notification;
use Base\Service\SecurityPolicy;
use Omnibridge\Symfony\Omnibase\PasskeyCeremonies;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\InsufficientAuthenticationException;

/**
 * Adding a passkey to one's own account, from its settings (renaming and deleting one: UserSettingsController). In
 * JSON, refusals included: the settings' script reads it.
 *
 * Its routes exist where the site declares no such endpoint of WebauthnBundle's
 * (Base\DependencyInjection\HostConfiguration::passkeys()).
 */
class UserPasskeyController extends AbstractController
{
    public function __construct(
        private readonly PasskeyCeremonies $ceremonies,
        private readonly SecurityPolicy $policy,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    #[Route('/settings/passkeys/register/options', name: 'user_settings_passkey_options', methods: ['POST'])]
    public function Options(Request $request): Response
    {
        return $this->own(fn (string $account): Response => $this->ceremonies->registerOptions($request, $account));
    }

    #[Route('/settings/passkeys/register', name: 'user_settings_passkey_register', methods: ['POST'])]
    public function Register(Request $request): Response
    {
        return $this->own(function (string $account) use ($request): Response {
            $this->ceremonies->register($request, $account);
            (new Notification('@notifications.settings.passkeyAdded'))->send('success');

            return PasskeyCeremonies::answer();
        });
    }

    /**
     * For the account signed in, and by its holder: not while a second factor is awaited (no role yet), not for an
     * administrator who took somebody's place, not on a demonstration account, which every visitor shares.
     *
     * @param \Closure(string): Response $page given the account's id
     */
    private function own(\Closure $page): Response
    {
        if (!$this->policy->arePasskeysAvailable()) {
            throw $this->createNotFoundException();
        }
        $user = $this->getUser();
        if (!$user instanceof User || !$this->isGranted('ROLE_USER') || $this->isGranted('IS_IMPERSONATOR') || !$this->policy->canChangeCredentials($user)) {
            return $this->ceremonies->refused(new InsufficientAuthenticationException(), Response::HTTP_FORBIDDEN);
        }

        try {
            return $page((string) $user->getId());
        } catch (AuthenticationException $refused) {
            $this->logger?->info('A passkey was not added.', ['exception' => $refused]);

            return $this->ceremonies->refused($refused, Response::HTTP_BAD_REQUEST);
        }
    }
}
