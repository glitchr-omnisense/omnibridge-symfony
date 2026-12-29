<?php

namespace Omnibridge\Symfony\Tests;

use Omniauth\WebAuthn\Testing\SoftwareAuthenticator;
use Omnibridge\Symfony\Omnibase\PasskeyCeremonies;
use Omnibridge\Symfony\Tests\Fixtures\Passkey\MemoryPasskeys;
use Omnibridge\Symfony\Tests\Fixtures\Passkey\PasskeyKernel;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;

/**
 * Adding a passkey and signing in with it, from the options to what is kept, by a real key (omniauth/webauthn's software
 * authenticator) on an application that writes nothing of WebauthnBundle's deprecated configuration.
 */
final class PasskeyCeremoniesTest extends TestCase
{
    private const SITE = 'https://example.org';
    private const ADA = '7';
    private const GRACE = '8';

    private PasskeyKernel $kernel;
    private Session $visit;
    /** @var list<string> */
    private array $deprecations = [];

    protected function setUp(): void
    {
        $this->kernel = new PasskeyKernel('test', true);
        (new Filesystem())->remove($this->kernel->getCacheDir());
        set_error_handler(function (int $level, string $message): bool {
            $this->deprecations[] = $message;

            return true;
        }, \E_USER_DEPRECATED);
        try {
            $this->kernel->boot();
        } finally {
            restore_error_handler();
        }
        $this->visit = new Session(new MockArraySessionStorage());
    }

    protected function tearDown(): void
    {
        $this->kernel->shutdown();
        (new Filesystem())->remove($this->kernel->getCacheDir());
        restore_exception_handler();
    }

    public function testTheBundleIsUsedWithoutAnythingItDeprecates(): void
    {
        self::assertSame([], array_values(array_filter($this->deprecations, static fn (string $message): bool => str_contains($message, 'webauthn'))));
    }

    public function testAPasskeyIsAddedThenSignsIn(): void
    {
        $key = new SoftwareAuthenticator(self::SITE);
        $this->add($key, self::ADA);

        self::assertCount(1, $this->passkeys()->kept);
        $passkey = $this->passkeys()->findOneByCredentialId($key->credentialId);
        self::assertSame(self::ADA, $passkey?->userHandle);
        $counter = $passkey->counter;

        self::assertSame(self::ADA, $this->ceremonies()->signIn($this->request($key->get($this->signInOptions())))->userHandle);
        self::assertGreaterThan($counter, $this->passkeys()->findOneByCredentialId($key->credentialId)?->counter, 'the key\'s counter is kept: a copy of it is told by it');
    }

    public function testTheOptionsTheBrowserIsGiven(): void
    {
        $sign = self::json($this->ceremonies()->signInOptions($this->request()));
        self::assertSame(['ok', '', 'example.org', 'required'], [$sign['status'], $sign['errorMessage'], $sign['rpId'], $sign['userVerification']]);
        self::assertSame([], $sign['allowCredentials'] ?? [], 'no passkey is named: the page says nothing of who has one');

        $key = new SoftwareAuthenticator(self::SITE);
        $this->add($key, self::ADA);
        $answer = $this->ceremonies()->registerOptions($this->request(), self::ADA);
        self::assertStringContainsString('no-store', (string) $answer->headers->get('Cache-Control'));
        $add = self::json($answer);
        self::assertSame(['id' => 'example.org', 'name' => 'example.org'], self::sorted($add['rp']));
        self::assertSame(['residentKey' => 'required', 'userVerification' => 'required'], array_intersect_key(self::sorted($add['authenticatorSelection']), ['residentKey' => 1, 'userVerification' => 1]));
        self::assertSame('none', $add['attestation'] ?? 'none');
        self::assertIsArray($add['excludeCredentials']);
        self::assertSame([SoftwareAuthenticator::encode($key->credentialId)], array_column($add['excludeCredentials'], 'id'), 'the account\'s own passkeys: the device says it holds one');
    }

    /** The browser asks for less than the site wants: it is not heard. */
    public function testTheBrowserChangesNothingOfTheOptions(): void
    {
        $sign = self::json($this->ceremonies()->signInOptions($this->request(['username' => 'ada', 'userVerification' => 'discouraged'])));
        self::assertSame('required', $sign['userVerification']);
        self::assertSame([], $sign['allowCredentials'] ?? []);

        $add = self::json($this->ceremonies()->registerOptions($this->request(['username' => 'grace', 'userVerification' => 'discouraged']), self::ADA));
        self::assertIsArray($add['user']);
        self::assertSame('ada', $add['user']['name'], 'the account signed in, whoever is named');
        self::assertSame('required', self::sorted($add['authenticatorSelection'])['userVerification']);
    }

    public function testWhoeverIsNotVerifiedByTheirDeviceIsRefused(): void
    {
        $key = new SoftwareAuthenticator(self::SITE);
        $this->add($key, self::ADA);
        $key->verified = false;

        $this->refused(fn () => $this->ceremonies()->signIn($this->request($key->get($this->signInOptions()))));
        $this->refused(fn () => $this->add(new SoftwareAuthenticator(self::SITE, verified: false), self::ADA));
        self::assertCount(1, $this->passkeys()->kept);
    }

    public function testAnUnknownPasskeyAndAnotherKeysSignatureAreRefused(): void
    {
        $known = new SoftwareAuthenticator(self::SITE);
        $this->add($known, self::ADA);

        $stranger = (new SoftwareAuthenticator(self::SITE))->belongsTo(self::ADA);
        $this->refused(fn () => $this->ceremonies()->signIn($this->request($stranger->get($this->signInOptions()))));
        $forger = (new SoftwareAuthenticator(self::SITE, credentialId: $known->credentialId, counter: 50))->belongsTo(self::ADA);
        $this->refused(fn () => $this->ceremonies()->signIn($this->request($forger->get($this->signInOptions()))));
        $another = (new SoftwareAuthenticator(self::SITE, $known->privateKey(), $known->credentialId, 50))->belongsTo(self::GRACE);
        $this->refused(fn () => $this->ceremonies()->signIn($this->request($another->get($this->signInOptions()))));
    }

    public function testAnAnswerIsTakenOnceInTheVisitThatAskedForIt(): void
    {
        $key = new SoftwareAuthenticator(self::SITE);
        $this->add($key, self::ADA);

        $answer = $key->get($this->signInOptions());
        $this->ceremonies()->signIn($this->request($answer));
        $this->refused(fn () => $this->ceremonies()->signIn($this->request($answer)));

        $elsewhere = $key->get($this->signInOptions());
        $this->visit = new Session(new MockArraySessionStorage());
        $this->refused(fn () => $this->ceremonies()->signIn($this->request($elsewhere)));
    }

    public function testAnotherSitesAnswerIsRefused(): void
    {
        $key = new SoftwareAuthenticator('https://example.net');
        $options = self::json($this->ceremonies()->registerOptions($this->request(), self::ADA));
        $this->refused(fn () => $this->ceremonies()->register($this->request($key->create($options)), self::ADA));
        self::assertSame([], $this->passkeys()->kept);
    }

    /** What is asked for one ceremony, or for one account, answers no other. */
    public function testOptionsAreForTheirOwnUse(): void
    {
        $ada = new SoftwareAuthenticator(self::SITE);
        $this->add($ada, self::ADA);

        $options = self::json($this->ceremonies()->registerOptions($this->request(), self::ADA));
        $this->refused(fn () => $this->ceremonies()->signIn($this->request($ada->get($options + ['rpId' => 'example.org']))));

        $options = self::json($this->ceremonies()->registerOptions($this->request(), self::ADA));
        $this->refused(fn () => $this->ceremonies()->register($this->request((new SoftwareAuthenticator(self::SITE))->create($options)), self::GRACE));
        self::assertCount(1, $this->passkeys()->kept);
    }

    /** The repository writes a passkey it knows over: a second account never takes the first one's. */
    public function testAPasskeyAlreadyKnownIsNotAddedAgain(): void
    {
        $key = new SoftwareAuthenticator(self::SITE);
        $this->add($key, self::ADA);

        $this->refused(fn () => $this->add(new SoftwareAuthenticator(self::SITE, credentialId: $key->credentialId), self::GRACE));
        self::assertSame(self::ADA, $this->passkeys()->findOneByCredentialId($key->credentialId)?->userHandle);
    }

    public function testWhatIsNoAnswerIsRefusedAndNotAnError(): void
    {
        foreach (['', '{}', '[]', 'null', '{"id": 1}', 'no json'] as $body) {
            $request = Request::create(self::SITE.'/', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: $body);
            $this->refused(fn () => $this->ceremonies()->signIn($this->visiting($request)));
            $this->refused(fn () => $this->ceremonies()->register($this->visiting($request), self::ADA));
        }
    }

    private function add(SoftwareAuthenticator $key, string $account): void
    {
        $options = self::json($this->ceremonies()->registerOptions($this->request(), $account));
        $this->ceremonies()->register($this->request($key->create($options)), $account);
    }

    /** @return array<string, mixed> */
    private function signInOptions(): array
    {
        return self::json($this->ceremonies()->signInOptions($this->request()));
    }

    private function refused(\Closure $ceremony): void
    {
        try {
            $ceremony();
        } catch (AuthenticationException $refused) {
            self::assertContains($refused->getMessageKey(), [(new AuthenticationException())->getMessageKey(), (new BadCredentialsException())->getMessageKey()], 'the visitor is told nothing of the reason');

            return;
        }
        self::fail('It was taken.');
    }

    /** @param array<string, mixed>|null $body */
    private function request(?array $body = null): Request
    {
        return $this->visiting(Request::create(self::SITE.'/', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: null === $body ? '{}' : json_encode($body, \JSON_THROW_ON_ERROR)));
    }

    /** The request, of this visit, is the one being answered. */
    private function visiting(Request $request): Request
    {
        $request->setSession($this->visit);
        $stack = $this->service('request_stack', RequestStack::class);
        while (null !== $stack->pop()) {
        }
        $stack->push($request);

        return $request;
    }

    private function ceremonies(): PasskeyCeremonies
    {
        return $this->service(PasskeyCeremonies::class, PasskeyCeremonies::class);
    }

    private function passkeys(): MemoryPasskeys
    {
        return $this->service(MemoryPasskeys::class, MemoryPasskeys::class);
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function service(string $id, string $class): object
    {
        $service = $this->kernel->getContainer()->get($id);
        self::assertInstanceOf($class, $service);

        return $service;
    }

    /** @return array<string, mixed> */
    private static function json(Response $answer): array
    {
        $data = json_decode((string) $answer->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        /** @var array<string, mixed> $data */
        return $data;
    }

    /** @return array<array-key, mixed> */
    private static function sorted(mixed $data): array
    {
        self::assertIsArray($data);
        ksort($data);

        return $data;
    }
}
