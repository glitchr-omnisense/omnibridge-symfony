<?php

namespace Omnibridge\Symfony\Omnibase;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Contracts\Translation\TranslatorInterface;
use Webauthn\AuthenticatorSelectionCriteria;
use Webauthn\Bundle\Repository\CanSaveCredentialRecord;
use Webauthn\Bundle\Repository\CredentialRecordRepositoryInterface;
use Webauthn\Bundle\Repository\PublicKeyCredentialUserEntityRepositoryInterface;
use Webauthn\Bundle\Service\WebauthnOptionsResponse;
use Webauthn\Bundle\Service\WebauthnResponseVerifier;
use Webauthn\CredentialRecord;
use Webauthn\PublicKeyCredentialCreationOptions;

/**
 * A passkey's two ceremonies, on WebauthnBundle's helpers (5.4): signing in with one, and adding one to the account
 * signed in. They stand for what a site wrote in its security.yaml (the firewall's `webauthn:`) and its webauthn.yaml
 * (`creation_profiles`, `request_profiles`), which the bundle deprecates and removes in its 6.0.
 *
 * Nothing of the options is the browser's to choose, and each ceremony has its scope: options asked for the one are
 * refused by the other. The person is verified (the device's fingerprint, face or code) at both: a passkey is asked no
 * second factor.
 *
 * @internal plumbing of omnibridge/symfony (Base\Security\PasskeyAuthenticator, Base\Controller\PasskeyController,
 *           Base\Controller\Client\UserPasskeyController)
 */
final class PasskeyCeremonies
{
    private const SIGN_IN = 'base.sign_in';
    private const REGISTER = 'base.register';

    /** @param string|null $relyingParty the domain the passkeys are made for (RELYING_PARTY_ID); the request's host without it */
    public function __construct(
        private readonly WebauthnOptionsResponse $options,
        private readonly WebauthnResponseVerifier $responses,
        private readonly CredentialRecordRepositoryInterface $passkeys,
        private readonly PublicKeyCredentialUserEntityRepositoryInterface $accounts,
        private readonly ?string $relyingParty = null,
        private readonly ?TranslatorInterface $translator = null,
    ) {
    }

    /** What navigator.credentials.get() asks: any passkey of this site - no account is named, so none is told to exist. */
    public function signInOptions(Request $request): Response
    {
        return self::options($this->options->forRequest($this->relyingParty($request))
            ->withFakeCredentialGenerator(null)
            ->withUserVerification(AuthenticatorSelectionCriteria::USER_VERIFICATION_REQUIREMENT_REQUIRED)
            ->withScope(self::SIGN_IN)
            ->build($request));
    }

    /**
     * The passkey the browser answered with, verified, its counter kept.
     *
     * @throws BadCredentialsException whatever is wrong with the answer: the reason is for the log (its previous one)
     */
    public function signIn(Request $request): CredentialRecord
    {
        try {
            $passkey = $this->responses->forAssertion($this->relyingParty($request))->withScope(self::SIGN_IN)->verify($request)->credentialRecord;
        } catch (HttpExceptionInterface|AuthenticationException $refused) {
            throw new BadCredentialsException('The passkey is refused.', 0, $refused);
        }
        $this->save($passkey);

        return $passkey;
    }

    /**
     * What navigator.credentials.create() asks, for this account: a passkey the device finds without a name typed. The
     * account's own passkeys are given, so that a device says it already holds one.
     */
    public function registerOptions(Request $request, string $account): Response
    {
        $entity = $this->accounts->findOneByUserHandle($account) ?? throw new AuthenticationException('No such account.');

        return self::options($this->options->forCreation($this->relyingParty($request), $entity)
            ->withAuthenticatorSelectionCriteria(AuthenticatorSelectionCriteria::create(
                userVerification: AuthenticatorSelectionCriteria::USER_VERIFICATION_REQUIREMENT_REQUIRED,
                residentKey: AuthenticatorSelectionCriteria::RESIDENT_KEY_REQUIREMENT_REQUIRED,
            ))
            ->withAttestation(PublicKeyCredentialCreationOptions::ATTESTATION_CONVEYANCE_PREFERENCE_NONE)
            ->withScope(self::REGISTER)
            ->build($request));
    }

    /**
     * The passkey the browser made, kept on this account: the one its options were made for. One already known is
     * refused, whoever's it is: the repository would write over it.
     *
     * @throws AuthenticationException whatever is wrong with the answer: the reason is for the log (its previous one)
     */
    public function register(Request $request, string $account): void
    {
        try {
            $passkey = $this->responses->forAttestation($this->relyingParty($request))->withScope(self::REGISTER)->withSaveCredential(false)->verify($request)->credentialRecord;
        } catch (HttpExceptionInterface|AuthenticationException $refused) {
            throw new AuthenticationException('The passkey is refused.', 0, $refused);
        }
        if (!hash_equals($account, $passkey->userHandle)) {
            throw new AuthenticationException('The passkey was asked for another account.');
        }
        if (null !== $this->passkeys->findOneByCredentialId($passkey->publicKeyCredentialId)) {
            throw new AuthenticationException('The passkey is already known.');
        }
        $this->save($passkey);
    }

    /** The answer the sites' script reads (`status`, `errorMessage`), as the bundle's former endpoints wrote it. */
    public static function answer(string $error = '', int $status = Response::HTTP_CREATED): Response
    {
        return self::json(['status' => '' === $error ? 'ok' : 'error', 'errorMessage' => $error], $status);
    }

    /** The refusal, said in the visitor's language. */
    public function refused(AuthenticationException $refused, int $status): Response
    {
        [$message, $with] = [$refused->getMessageKey(), $refused->getMessageData()];

        return self::answer($this->translator?->trans($message, $with, 'security') ?? strtr($message, $with), $status);
    }

    /** The options, as an object: an empty one (`extensions`) stays one. */
    private static function options(JsonResponse $options): Response
    {
        $data = json_decode((string) $options->getContent(), false, 512, \JSON_THROW_ON_ERROR);
        \assert($data instanceof \stdClass);
        $data->status = 'ok';
        $data->errorMessage = '';

        return self::json($data, Response::HTTP_OK);
    }

    /**
     * Not a JsonResponse: the messages waiting for the visitor would be moved into it (FlashBagSubscriber), and lost by
     * the script, which opens a page as soon as it has its answer. They are for that page.
     */
    private static function json(mixed $data, int $status): Response
    {
        return new Response((string) json_encode($data, \JSON_THROW_ON_ERROR | JsonResponse::DEFAULT_ENCODING_OPTIONS), $status, ['Content-Type' => 'application/json', 'Cache-Control' => 'no-store']);
    }

    private function relyingParty(Request $request): string
    {
        return null !== $this->relyingParty && '' !== $this->relyingParty ? $this->relyingParty : $request->getHost();
    }

    private function save(CredentialRecord $passkey): void
    {
        $this->passkeys instanceof CanSaveCredentialRecord || throw new \LogicException(\sprintf('The passkeys\' repository, %s, keeps none: it is no %s.', get_debug_type($this->passkeys), CanSaveCredentialRecord::class));
        $this->passkeys->saveCredentialRecord($passkey);
    }
}
