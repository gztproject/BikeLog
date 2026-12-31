<?php

namespace App\Version;

use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The installed release: the nearest git tag of the checkout.
 *
 * Every page shows it, so "git describe" must not run on every request. The
 * answer is kept in the application cache together with a fingerprint of what
 * it depends on (where HEAD points and which tags exist). An update, a commit,
 * a new tag or a fetch changes the fingerprint, and the next request asks git
 * again, so the cached version cannot outlive the checkout it describes.
 */
final class AppVersion implements VersionSource
{
    private const CACHE_KEY = 'app.version';

    private ?string $version = null;

    public function __construct(
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
        #[Autowire(service: 'cache.app')]
        private readonly ?CacheItemPoolInterface $cache = null,
    ) {
    }

    public function current(): string
    {
        return $this->version ??= $this->resolve();
    }

    private function resolve(): string
    {
        $git = $this->projectDir.'/.git';
        if (!is_dir($git)) {
            return 'dev';
        }

        $fingerprint = self::fingerprint($git);
        $item = null;
        try {
            $item = $this->cache?->getItem(self::CACHE_KEY);
            $cached = $item?->isHit() ? $item->get() : null;
            if (is_array($cached) && ($cached['fingerprint'] ?? null) === $fingerprint && is_string($cached['version'] ?? null)) {
                return $cached['version'];
            }
        } catch (\Throwable) {
            // A cache that cannot be read only costs the call to git.
            $item = null;
        }

        $version = $this->describe();
        if (null === $version) {
            // Not kept: git may only be missing from PATH for a moment.
            return 'dev';
        }

        if (null !== $item) {
            try {
                $this->cache->save($item->set(['fingerprint' => $fingerprint, 'version' => $version]));
            } catch (\Throwable) {
            }
        }

        return $version;
    }

    private function describe(): ?string
    {
        $lines = [];
        $code = 0;
        exec(
            'git -C '.escapeshellarg($this->projectDir).' describe --tags --abbrev=0 2>/dev/null',
            $lines,
            $code
        );

        if (0 === $code && isset($lines[0]) && '' !== $lines[0]) {
            return $lines[0];
        }

        return null;
    }

    /**
     * Changes whenever the answer of "git describe --tags" may change: HEAD or
     * the branch it is on moves, or a tag is added, removed or packed.
     */
    private static function fingerprint(string $git): string
    {
        $head = (string) @file_get_contents($git.'/HEAD');
        $parts = [$head];

        if (str_starts_with($head, 'ref: ')) {
            $parts[] = (string) @file_get_contents($git.'/'.trim(substr($head, 5)));
        }

        foreach (['packed-refs', 'refs/tags', 'reftable/tables.list'] as $path) {
            $stat = @stat($git.'/'.$path);
            $parts[] = false === $stat ? '-' : $stat['mtime'].':'.$stat['size'].':'.$stat['ino'];
        }

        // Loose tags by name too: the time stamp of the directory has a
        // resolution of one second.
        $parts[] = implode(' ', @scandir($git.'/refs/tags') ?: []);

        return hash('sha256', implode("\n", $parts));
    }
}
