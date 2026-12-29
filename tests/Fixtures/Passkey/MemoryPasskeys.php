<?php

namespace Omnibridge\Symfony\Tests\Fixtures\Passkey;

use Webauthn\Bundle\Repository\CanSaveCredentialRecord;
use Webauthn\Bundle\Repository\CredentialRecordRepositoryInterface;
use Webauthn\CredentialRecord;
use Webauthn\PublicKeyCredentialUserEntity;

/**
 * The passkeys, kept in memory as omnibase's repository keeps them: what it gives is a copy, and only what
 * saveCredentialRecord() is given back is kept.
 */
final class MemoryPasskeys implements CredentialRecordRepositoryInterface, CanSaveCredentialRecord
{
    /** @var array<string, CredentialRecord> */
    public array $kept = [];

    public function findAllForUserEntity(PublicKeyCredentialUserEntity $publicKeyCredentialUserEntity): array
    {
        return array_values(array_map(self::copy(...), array_filter($this->kept, static fn (CredentialRecord $passkey): bool => $passkey->userHandle === $publicKeyCredentialUserEntity->id)));
    }

    public function findOneByCredentialId(string $publicKeyCredentialId): ?CredentialRecord
    {
        return isset($this->kept[bin2hex($publicKeyCredentialId)]) ? self::copy($this->kept[bin2hex($publicKeyCredentialId)]) : null;
    }

    public function saveCredentialRecord(CredentialRecord $credentialRecord): void
    {
        $this->kept[bin2hex($credentialRecord->publicKeyCredentialId)] = self::copy($credentialRecord);
    }

    private static function copy(CredentialRecord $passkey): CredentialRecord
    {
        return clone $passkey;
    }
}
