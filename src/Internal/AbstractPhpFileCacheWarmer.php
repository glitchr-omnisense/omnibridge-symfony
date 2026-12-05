<?php

namespace Omnibridge\Symfony\Internal;

/*
 * Internal plumbing of omnibridge/symfony, not an API: Symfony's AbstractPhpFileCacheWarmer under one name, the parent
 * of the bridge's PHP-file cache warmers (Base\Cache\Abstract\AbstractLocalCacheWarmer and
 * Omnibridge\Symfony\Omnibase\Cache\Warmer\DoctrineMetadataCacheWarmer), autoloaded when the first of them is declared.
 * symfony/cache's class where it is: Symfony 8.2 moved it there, and FrameworkBundle's file now only triggers a
 * deprecation; FrameworkBundle's before (Symfony 7.4, 8.1). Both declare the same methods - the constructor's
 * $phpArrayFile, isOptional(), warmUp(), warmUpPhpArrayAdapter(), the abstract doWarmUp(string $cacheDir,
 * ArrayAdapter $arrayAdapter, ?string $buildDir = null): bool -, and symfony/cache 8.2 conflicts with
 * FrameworkBundle < 8.2: the class found is the one Symfony's own warmers of that version extend. An alias, not a class
 * of its own: a warmer's parent is Symfony's class itself.
 */
class_alias(
    class_exists('Symfony\Component\Cache\CacheWarmer\AbstractPhpFileCacheWarmer')
        ? 'Symfony\Component\Cache\CacheWarmer\AbstractPhpFileCacheWarmer'
        : 'Symfony\Bundle\FrameworkBundle\CacheWarmer\AbstractPhpFileCacheWarmer',
    AbstractPhpFileCacheWarmer::class,
);

// @phpstan-ignore if.alwaysFalse (never run: the declaration below is for static analysis and editors only)
if (false) {
    /**
     * Never declared: what static analysis and editors read for the alias above, FrameworkBundle's name, which every
     * Symfony this bridge supports answers to. Internal like the alias, though not tagged so: the warmers that extend
     * it live in other root namespaces (Base\), where a tag would read as a use of another package's internals.
     */
    abstract class AbstractPhpFileCacheWarmer extends \Symfony\Bundle\FrameworkBundle\CacheWarmer\AbstractPhpFileCacheWarmer
    {
    }
}
