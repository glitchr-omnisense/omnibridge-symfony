<?php

namespace Omnibridge\Symfony\Omnibase;

use App\Enum\UserRole;
use Base\Entity\User;
use Base\Repository\Users;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * An account brought up to date as it signs in, by the form or with a passkey.
 *
 * @internal plumbing of omnibridge/symfony (Base\Security\LoginFormAuthenticator, Base\Security\PasskeyAuthenticator)
 */
final class AccountArrival
{
    public static function update(?UserInterface $user, Users $users): void
    {
        if (!$user instanceof User) {
            return;
        }

        // A role the application's UserRole enum no longer knows is dropped
        // from the account's own roles - the `roles` column, getOwnRoles().
        // Never from getRoles(): it adds the roles of the account's groups,
        // which are free names (ROLE_PRACTITIONER, ROLE_SECRETARY...), are
        // not stored on the account and are not this method's to take away.
        $ownRoles = $user->getOwnRoles();
        $knownRoles = array_values(array_intersect($ownRoles, UserRole::getPermittedValues()));
        if (\count($knownRoles) !== \count($ownRoles)) {
            $user->setRoles($knownRoles);
        }

        $user->setTimezone();
        $user->setLocale();
        $user->kick(false);

        $users->flush();
    }
}
