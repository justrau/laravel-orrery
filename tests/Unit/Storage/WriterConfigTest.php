<?php

declare(strict_types=1);

namespace Justrau\Orrery\Tests\Unit\Storage;

use Justrau\Orrery\Storage\HostFiles;
use Justrau\Orrery\Storage\PackageSession;
use PHPUnit\Framework\TestCase;

/**
 * The writer configuration follows Laravel's ConnectionFactory: the `write`
 * block applies only when a `read` block is set. Without `read`, Laravel
 * connects to the top-level endpoint and ignores `write`.
 */
final class WriterConfigTest extends TestCase
{
    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }

        parent::tearDown();
    }

    /**
     * Rejects: a guard that checks that the `read` key exists instead of
     * `isset()`: a config like `'read' => env('DB_READ_HOST') ? [...] : null`
     * gives Laravel a single connection on the top-level host.
     */
    public function test_a_null_read_block_keeps_the_top_level_host(): void
    {
        $writer = PackageSession::writerConfigOf(['driver' => 'mysql', 'host' => 'a', 'read' => null, 'write' => ['host' => 'b']]);

        self::assertSame('a', $writer['host']);
    }

    /**
     * Rejects: merging `write` without a `read` block, so the package reaches
     * another server than the application.
     */
    public function test_write_without_read_keeps_the_top_level_host(): void
    {
        $writer = PackageSession::writerConfigOf(['driver' => 'mysql', 'host' => 'a', 'write' => ['host' => 'b']]);

        self::assertSame('a', $writer['host']);
        self::assertArrayNotHasKey('write', $writer);
    }

    /**
     * Rejects: merging a list of writers without a `read` block.
     */
    public function test_a_writer_list_without_read_keeps_the_top_level_host(): void
    {
        $writer = PackageSession::writerConfigOf(['driver' => 'mysql', 'host' => 'a', 'write' => [['host' => 'b'], ['host' => 'c']]]);

        self::assertSame('a', $writer['host']);
    }

    /**
     * Rejects: ignoring `write` also when `read` is set (the split connection
     * writes to the write host).
     */
    public function test_a_writer_list_with_read_gives_its_first_writer(): void
    {
        $writer = PackageSession::writerConfigOf(['driver' => 'mysql', 'host' => 'a', 'read' => ['host' => 'r'], 'write' => [['host' => 'b'], ['host' => 'c']]]);

        self::assertSame('b', $writer['host']);
        self::assertArrayNotHasKey('read', $writer);
    }

    /**
     * Rejects: deciding D17 and D18 on the `write` file of a SQLite
     * connection that has no `read` block, not on the file the application uses.
     */
    public function test_host_file_of_sqlite_write_without_read_is_the_top_level_file(): void
    {
        $used = $this->file();
        $other = $this->file();

        self::assertSame(realpath($used), HostFiles::realFileOf(['driver' => 'sqlite', 'database' => $used, 'write' => ['database' => $other]]));
        self::assertSame(realpath($other), HostFiles::realFileOf(['driver' => 'sqlite', 'database' => $used, 'read' => ['database' => $used], 'write' => ['database' => $other]]), 'The control: with `read`, the writer file is the `write` file.');
    }

    private function file(): string
    {
        $file = tempnam(sys_get_temp_dir(), 'orrery-writer-');
        self::assertIsString($file);

        return $this->files[] = $file;
    }
}
