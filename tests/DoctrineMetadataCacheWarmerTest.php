<?php

namespace Omnibridge\Symfony\Tests;

use Omnibridge\Symfony\Omnibase\Cache\Warmer\DoctrineMetadataCacheWarmer;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * The bridge's PHP-file cache warmers extend Symfony's AbstractPhpFileCacheWarmer through
 * Omnibridge\Symfony\Internal\AbstractPhpFileCacheWarmer: symfony/cache's class where Symfony has it (8.2, whose
 * FrameworkBundle file of that name only triggers a deprecation), FrameworkBundle's before. Loading a warmer loads
 * neither the deprecated file nor anything that triggers a deprecation (a process of its own: no class loaded before).
 */
#[Group('without-omniauth')]
final class DoctrineMetadataCacheWarmerTest extends TestCase
{
    #[RunInSeparateProcess]
    public function testTheWarmerExtendsSymfonysCurrentClassWithoutADeprecation(): void
    {
        $deprecations = [];
        set_error_handler(static function (int $type, string $message) use (&$deprecations): bool {
            $deprecations[] = $message;

            return true;
        }, \E_DEPRECATED | \E_USER_DEPRECATED);
        try {
            $parent = get_parent_class(DoctrineMetadataCacheWarmer::class);
        } finally {
            restore_error_handler();
        }

        self::assertSame([], $deprecations);
        self::assertSame(
            class_exists('Symfony\Component\Cache\CacheWarmer\AbstractPhpFileCacheWarmer')
                ? 'Symfony\Component\Cache\CacheWarmer\AbstractPhpFileCacheWarmer'
                : 'Symfony\Bundle\FrameworkBundle\CacheWarmer\AbstractPhpFileCacheWarmer',
            $parent,
        );
    }
}
