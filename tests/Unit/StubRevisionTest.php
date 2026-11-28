<?php

declare(strict_types=1);

namespace Ship\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Ship\Support\StubRevision;
use Symfony\Component\Filesystem\Filesystem;

final class StubRevisionTest extends TestCase
{
    private string $projectRoot;

    protected function setUp(): void
    {
        $this->projectRoot = sys_get_temp_dir() . '/ship-stub-revision-' . bin2hex(random_bytes(8));
        mkdir($this->projectRoot . '/docker/ship', recursive: true);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->projectRoot);
    }

    /**
     * The revision `ship init` publishes is the latest one Ship knows.
     */
    public function test_the_published_stubs_carry_the_current_revision(): void
    {
        self::assertSame((string) StubRevision::CURRENT, trim((string) file_get_contents(dirname(__DIR__, 2) . '/stubs/docker/php/.stub-revision')));
    }

    public function test_stubs_published_before_revisions_existed_count_as_revision_one(): void
    {
        self::assertSame(1, StubRevision::published($this->projectRoot));
        self::assertStringContainsString('revision 1', (string) StubRevision::problem($this->projectRoot));
    }

    public function test_the_required_revision_or_a_newer_one_is_fine(): void
    {
        file_put_contents($this->projectRoot . '/docker/ship/.stub-revision', StubRevision::REQUIRED . "\n");
        self::assertNull(StubRevision::problem($this->projectRoot));

        file_put_contents($this->projectRoot . '/docker/ship/.stub-revision', (StubRevision::REQUIRED + 1) . "\n");
        self::assertNull(StubRevision::problem($this->projectRoot));
    }

    public function test_development_runtimes_that_need_newer_stubs_prompt_for_init(): void
    {
        file_put_contents($this->projectRoot . '/docker/ship/.stub-revision', "4\n");

        self::assertStringContainsString('php ship init', (string) StubRevision::developmentProblem($this->projectRoot, 'roadrunner'));
        self::assertStringContainsString('php ship init', (string) StubRevision::developmentProblem($this->projectRoot, 'tempest-frankenphp'));
        self::assertStringContainsString('php ship init', (string) StubRevision::developmentProblem($this->projectRoot, 'octane-roadrunner'));
        self::assertStringContainsString('revision 4; this one needs 5', (string) StubRevision::problem($this->projectRoot, 'symfony-frankenphp'));
        self::assertNull(StubRevision::problem($this->projectRoot, 'octane-frankenphp'));

        file_put_contents($this->projectRoot . '/docker/ship/.stub-revision', "5\n");

        self::assertNull(StubRevision::developmentProblem($this->projectRoot, 'roadrunner'));
        self::assertStringContainsString('revision 5; this one needs 6', (string) StubRevision::problem($this->projectRoot, 'octane-roadrunner'));

        file_put_contents($this->projectRoot . '/docker/ship/.stub-revision', "6\n");

        self::assertNull(StubRevision::developmentProblem($this->projectRoot, 'octane-roadrunner'));
    }
}
