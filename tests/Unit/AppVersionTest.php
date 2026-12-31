<?php

namespace App\Tests\Unit;

use App\Version\AppVersion;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * Against a throwaway git repository. Taking git off PATH shows whether an
 * answer came from git or from the cache.
 */
class AppVersionTest extends TestCase
{
    private string $repository;

    private string $path;

    protected function setUp(): void
    {
        if ('\\' === \DIRECTORY_SEPARATOR || 0 !== (new Process(['sh', '-c', 'command -v git']))->run()) {
            self::markTestSkipped('git is not installed.');
        }

        $this->path = (string) getenv('PATH');
        $this->repository = sys_get_temp_dir().'/bikelog-version-'.bin2hex(random_bytes(5));
        mkdir($this->repository, 0775, true);

        $this->git('init', '-q');
        $this->release('1.0.0');
    }

    protected function tearDown(): void
    {
        if (isset($this->path)) {
            putenv('PATH='.$this->path);
        }
        if (isset($this->repository)) {
            (new Filesystem())->remove($this->repository);
        }
    }

    public function testTheVersionIsTheNearestTag(): void
    {
        self::assertSame('1.0.0', (new AppVersion($this->repository, new ArrayAdapter()))->current());
        self::assertSame('1.0.0', (new AppVersion($this->repository))->current(), 'Also without a cache.');
    }

    public function testGitIsNotAskedAgainWhileTheCheckoutIsUnchanged(): void
    {
        $cache = new ArrayAdapter();
        self::assertSame('1.0.0', (new AppVersion($this->repository, $cache))->current());

        $this->takeGitAway();

        self::assertSame('dev', (new AppVersion($this->repository, new ArrayAdapter()))->current(), 'git really is out of reach.');
        self::assertSame('1.0.0', (new AppVersion($this->repository, $cache))->current());
    }

    public function testAnUpdateThatChecksOutANewTagIsSeenAtOnce(): void
    {
        $cache = new ArrayAdapter();
        $this->git('checkout', '-q', '--detach', '1.0.0');
        self::assertSame('1.0.0', (new AppVersion($this->repository, $cache))->current());

        // What Update.sh does: the new tag arrives, then HEAD moves to it.
        $this->git('checkout', '-q', 'main');
        $this->release('1.0.1');
        $this->git('checkout', '-q', '--detach', '1.0.0');
        $this->git('checkout', '-q', '--detach', '--force', '1.0.1');

        self::assertSame('1.0.1', (new AppVersion($this->repository, $cache))->current());

        // And back, as a rollback does.
        $this->git('checkout', '-q', '--detach', '--force', '1.0.0');

        self::assertSame('1.0.0', (new AppVersion($this->repository, $cache))->current());
    }

    public function testANewTagOnTheBranchIsSeenAtOnce(): void
    {
        $cache = new ArrayAdapter();
        self::assertSame('1.0.0', (new AppVersion($this->repository, $cache))->current());

        $this->release('1.1.0');

        self::assertSame('1.1.0', (new AppVersion($this->repository, $cache))->current());
    }

    public function testATagAddedToTheCommitThatIsCheckedOutIsSeenAtOnce(): void
    {
        $cache = new ArrayAdapter();
        file_put_contents($this->repository.'/release.txt', "not released yet\n");
        $this->git('commit', '-q', '-a', '-m', 'Work after 1.0.0');
        $this->git('checkout', '-q', '--detach', 'HEAD');
        self::assertSame('1.0.0', (new AppVersion($this->repository, $cache))->current());

        // HEAD does not move: only the tags change.
        $this->git('tag', '-a', '1.1.0', '-m', '1.1.0');

        self::assertSame('1.1.0', (new AppVersion($this->repository, $cache))->current());
    }

    public function testAFailedLookupIsNotRemembered(): void
    {
        $cache = new ArrayAdapter();
        $this->takeGitAway();
        self::assertSame('dev', (new AppVersion($this->repository, $cache))->current());

        putenv('PATH='.$this->path);

        self::assertSame('1.0.0', (new AppVersion($this->repository, $cache))->current());
    }

    public function testADirectoryThatIsNoCheckoutIsCalledDevWithoutAskingAnything(): void
    {
        $cache = new ArrayAdapter();
        $directory = $this->repository.'/not-a-checkout';
        mkdir($directory);

        self::assertSame('dev', (new AppVersion($directory, $cache))->current());
        self::assertSame([], $cache->getValues());
    }

    private function takeGitAway(): void
    {
        putenv('PATH='.$this->repository.'/no-such-directory');
    }

    private function release(string $tag): void
    {
        file_put_contents($this->repository.'/release.txt', $tag."\n");
        $this->git('add', '-A');
        $this->git('commit', '-q', '-m', 'Release '.$tag);
        $this->git('tag', '-a', $tag, '-m', $tag);
    }

    private function git(string ...$arguments): void
    {
        (new Process(['git', '-c', 'init.defaultBranch=main', '-c', 'advice.detachedHead=false', ...$arguments], $this->repository, [
            'PATH' => $this->path,
            'GIT_CONFIG_GLOBAL' => '/dev/null',
            'GIT_CONFIG_SYSTEM' => '/dev/null',
            'GIT_AUTHOR_NAME' => 'Test',
            'GIT_AUTHOR_EMAIL' => 'test@example.test',
            'GIT_COMMITTER_NAME' => 'Test',
            'GIT_COMMITTER_EMAIL' => 'test@example.test',
        ]))->mustRun();
    }
}
