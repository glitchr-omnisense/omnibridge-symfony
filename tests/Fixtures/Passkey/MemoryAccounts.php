<?php

namespace Omnibridge\Symfony\Tests\Fixtures\Passkey;

use Webauthn\Bundle\Repository\PublicKeyCredentialUserEntityRepositoryInterface;
use Webauthn\PublicKeyCredentialUserEntity;

/** Two accounts, as WebauthnBundle asks for them: ada (7) and grace (8). */
final class MemoryAccounts implements PublicKeyCredentialUserEntityRepositoryInterface
{
    private const NAMES = ['7' => 'ada', '8' => 'grace'];

    public function findOneByUsername(string $username): ?PublicKeyCredentialUserEntity
    {
        $id = array_search($username, self::NAMES, true);

        return false === $id ? null : $this->findOneByUserHandle((string) $id);
    }

    public function findOneByUserHandle(string $userHandle): ?PublicKeyCredentialUserEntity
    {
        return isset(self::NAMES[$userHandle]) ? PublicKeyCredentialUserEntity::create(self::NAMES[$userHandle], $userHandle, ucfirst(self::NAMES[$userHandle])) : null;
    }
}
