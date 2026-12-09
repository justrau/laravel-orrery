<?php

declare(strict_types=1);

namespace Justrau\Orrery\Tests\Unit\Lifecycle;

use Justrau\Orrery\Lifecycle\ExceptionText;
use Justrau\Orrery\Tests\Support\Fixtures\Lifecycle\QueryExceptionWithoutBindingMask;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The stored text of an exception.
 */
final class ExceptionTextTest extends TestCase
{
    /**
     * Rejects: passing Laravel 13's maskBindings argument to Laravel 12's constructor.
     * Still passes: the shared six-argument contract stores placeholder SQL and connection details.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_masked_query_rejects_a_laravel_13_only_constructor_argument(): void
    {
        class_alias(QueryExceptionWithoutBindingMask::class, 'Illuminate\\Database\\QueryException');
        $query = new QueryExceptionWithoutBindingMask('example', 'insert into notes values (?)', ['bound_canary'], new RuntimeException('query rejected'), ['driver' => 'sqlite', 'database' => 'example'], 'write');

        self::assertSame('query rejected (Connection: example, Database: example, SQL: insert into notes values (?))', ExceptionText::columns($query)['exception_message']);
    }

    /**
     * Rejects: the class name of an anonymous exception stored as PHP gives
     * it: a NUL byte (Postgres refuses it in a text column) and the path of
     * the server file that declared the class.
     */
    public function test_an_anonymous_exception_class_is_stored_without_its_file(): void
    {
        $error = new class('boom') extends RuntimeException {};
        self::assertStringContainsString("\0", $error::class, 'PHP names an anonymous class with a NUL byte and its file');

        $class = ExceptionText::columns($error)['exception_class'];

        self::assertSame('RuntimeException@anonymous', $class);
        self::assertSame('RuntimeException', ExceptionText::columns(new RuntimeException('boom'))['exception_class']);
    }
}
