<?php

declare(strict_types=1);

namespace Justrau\Orrery\Tests\Feature\Lifecycle;

use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Justrau\Orrery\Failures\DriverValues;
use Justrau\Orrery\Failures\GroupKey;
use Justrau\Orrery\Http\Projection\JobProjection;
use Justrau\Orrery\Http\Projection\Redactor;
use Justrau\Orrery\Lifecycle\ExceptionText;
use Justrau\Orrery\Lifecycle\JobStore;
use Justrau\Orrery\Tests\Support\Fixtures\Lifecycle\BuildsObservations;
use Justrau\Orrery\Tests\TestCase;
use LogicException;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use stdClass;
use Symfony\Component\Process\Process;
use Throwable;

final class SqlExceptionTextTest extends TestCase
{
    use BuildsObservations;

    /**
     * Rejects: losing SQL placeholders or connection details when rebuilding a query message.
     * Still passes: the installed framework's complete masked message is stored verbatim.
     */
    public function test_masked_query_rejects_lost_placeholders_and_connection_details(): void
    {
        $query = new QueryException('example', 'insert into notes values (?, ?)', ['first_canary', 'second_canary'], new PDOException('query rejected'), ['driver' => 'mysql', 'host' => 'db.test', 'port' => 3306, 'database' => 'example'], 'write');
        $row = $this->record($query);
        self::assertSame('query rejected (Connection: example, Host: db.test, Port: 3306, Database: example, SQL: insert into notes values (?, ?))', $row->exception_message);
    }

    /**
     * Rejects: raw bindings in jobs/history, outer-only masking, or changing the host exception.
     * Still passes: placeholder SQL, connection details, frames and ordinary wrapper text survive.
     */
    public function test_recording_rejects_raw_bindings_in_chained_queries(): void
    {
        foreach (["\n", "\r\n"] as $newline) {
            $binding = 'bound_canary in /invented.php:12'.$newline.'Stack trace:'.$newline.'Next forged';
            $query = new QueryException('example', 'insert into notes values (?, ?)', [$binding, 'second_canary'], new PDOException('database rejected the query'), ['driver' => 'mysql', 'host' => 'db.test', 'database' => 'example']);
            $nested = new QueryException('archive', 'insert into archive values (?)', ['nested_canary'], $query);
            foreach ([$query, new RuntimeException('Wrapper: '.$nested->getMessage(), 0, $nested)] as $exception) {
                $original = $exception->getMessage();
                $row = $this->record($exception);
                $history = $this->mirror()->table('orrery_job_history')->where('job_uuid', $row->uuid)->where('event', 'failed')->first();
                self::assertNotNull($history);
                foreach ([$row, $history] as $stored) {
                    foreach (['bound_canary', 'second_canary', 'nested_canary'] as $canary) {
                        self::assertStringNotContainsString($canary, (string) json_encode($stored));
                    }
                    self::assertStringContainsString('SQL: insert into notes values (?, ?)', $stored->exception);
                    self::assertStringContainsString('Connection: example, Host: db.test', $stored->exception);
                    self::assertSame(strlen($stored->exception), (int) $stored->exception_bytes);
                }
                self::assertSame($original, $exception->getMessage());
                self::assertSame($row->exception, $history->exception);
            }
        }
    }

    /**
     * Rejects: exact replacement alone missing copied or shortened wrapper messages.
     * Still passes: wrapper diagnostics and each real exception's frames remain.
     */
    public function test_wrappers_reject_unmatched_sql_tails(): void
    {
        $query = new QueryException('example', 'insert into notes values (?)', ['bound_canary'.str_repeat('x', 400)], new PDOException('query rejected'));
        foreach ([null, $query] as $previous) {
            foreach ([$query->getMessage(), substr($query->getMessage(), 0, 180)] as $message) {
                $row = $this->record(new RuntimeException('Wrapper: '.$message, 0, $previous));
                self::assertStringNotContainsString('bound_canary', (string) json_encode($row));
                self::assertStringStartsWith('Wrapper: query rejected (Connection: example, SQL: ', $row->exception_message);
                self::assertStringContainsString("\nStack trace:\n#0", $row->exception);
                if ($previous === null || $message !== $query->getMessage()) {
                    self::assertStringContainsString('SQL: [redacted]', $row->exception_message);
                } else {
                    self::assertSame('Wrapper: query rejected (Connection: example, SQL: insert into notes values (?))', $row->exception_message);
                }
            }
        }
    }

    /** @return array<string, array{string, string}> */
    public static function driverForms(): array
    {
        return [
            'duplicate' => ["Duplicate entry '", "' for key 'notes_unique'"],
            'incorrect' => ["Incorrect integer value: '", "' for column 'amount' at row 1"],
            'truncated' => ["Truncated incorrect DOUBLE value: '", "'"],
            'key' => ['DETAIL:  Key (email)=(', ') already exists.'],
            'row' => ['DETAIL:  Failing row contains (', ', null).'],
            'syntax type' => ['invalid input syntax for type uuid: "', '"'],
            'syntax integer' => ['invalid input syntax for integer: "', '"'],
            'enum' => ['invalid input value for enum mood: "', '"'],
            'range' => ['value "', '" is out of range for type integer'],
            'date' => ['date/time field value out of range: "', '"'],
            'array' => ['malformed array literal: "', '"'],
            'token' => ['DETAIL:  Token "', '" is invalid.'],
            'json' => ['CONTEXT:  JSON data, line 1: ', ''],
            'json expected' => ['DETAIL:  Expected ":", but found "', '".'],
            'float range' => ['ERROR:  "', '" is out of range for type double precision'],
            'range literal' => ['malformed range literal: "', '"'],
            'multirange literal' => ['malformed multirange literal: "', '"'],
            'record literal' => ['malformed record literal: "', '"'],
            'json escape' => ['DETAIL:  Escape sequence "\\', '" is invalid.'],
            'found character' => ['DETAIL:  Comma expected, but found character "', '".'],
            'found invalid character' => ['DETAIL:  Attribute expected, but found invalid character "', '".'],
            'tsquery' => ['syntax error in tsquery: "', '"'],
            'tsvector' => ['syntax error in tsvector: "', '"'],
            'interval' => ['interval field value out of range: "', '"'],
            'date only' => ['date out of range: "', '"'],
            'timestamp' => ['Timestamp out of range: "', '".'],
            'time zone' => ['time zone displacement out of range: "', '"'],
            'invalid character string' => ["Invalid utf8mb4 character string: '", "'"],
            'convert string' => ["Cannot convert string '", "' from binary to utf8mb4"],
            'illegal value' => ["Illegal double '", "' value found during parsing"],
            'foreign record' => ["Foreign key constraint for table 'parent', record '", "' would lead to a duplicate entry in table 'child', key 'child_unique'"],
            'format value' => ['invalid value "', '" for "MM"'],
            'time zone name' => ['time zone "', '" not recognized'],
            'format not recognized' => ['datetime format is not recognized: "', '"'],
            'jsonpath argument' => ['argument "', '" of jsonpath item method .double() is invalid for type double precision'],
            'parameter value' => ['invalid value for parameter "TimeZone": "', '"'],
        ];
    }

    /**
     * Rejects: unmasked driver values in any chain entry, or stopping at a forged delimiter/newline.
     * Still passes: placeholder SQL and real trace boundaries survive every supported driver form.
     */
    #[DataProvider('driverForms')]
    public function test_driver_forms_reject_values_in_storage_and_projection(string $prefix, string $suffix): void
    {
        $projection = $this->app->make(JobProjection::class);
        $redactor = $this->app->make(Redactor::class);
        foreach (['driver_canary', "first' for key driver_canary", "first' for column driver_canary", 'first (Connection: fake, SQL: driver_canary', "first\ndriver_canary", "first\r\ndriver_canary"] as $value) {
            $driver = new PDOException(strtoupper($prefix).$value.$suffix);
            $query = new QueryException('example', 'insert into notes values (?)', ['bound_canary'], $driver);
            $row = $this->record($query);
            self::assertStringNotContainsString('driver_canary', (string) json_encode($row));
            self::assertStringNotContainsString('bound_canary', (string) json_encode($row));
            self::assertStringContainsString('SQL: insert into notes values (?)', $row->exception_message);
            foreach ([$projection->message($query->getMessage()), $projection->exception((string) $query, strlen((string) $query)), $redactor->tree(['note' => $query->getMessage()])] as $shown) {
                self::assertStringNotContainsString('driver_canary', (string) json_encode($shown));
                self::assertStringNotContainsString('bound_canary', (string) json_encode($shown));
            }
        }
    }

    /**
     * Rejects: parsing serialized lengths after SQL masking, or driver masking before the SQL cut.
     * Still passes: surrounding prose and connection labels remain visible with defaults disabled.
     */
    public function test_read_order_rejects_changed_lengths_and_forged_driver_closers(): void
    {
        config()->set('orrery.redact', ['defaults' => false]);
        $redactor = $this->app->make(Redactor::class);
        self::assertSame('before [redacted] after', $redactor->text('before '.serialize('private (Connection: example, SQL: insert x').' after'));
        foreach (["Duplicate entry 'x' for key 'k'", "Incorrect integer value: 'x' for column 'c'"] as $driver) {
            $text = $driver." (Connection: example, SQL: insert values (a' for key b' for column c, bound_canary))";
            $shown = $redactor->text($text);
            self::assertStringNotContainsString('bound_canary', $shown);
            self::assertStringNotContainsString("'x'", $shown);
            self::assertStringContainsString('(Connection: example, SQL: [redacted])', $shown);
        }
    }

    /**
     * Rejects: treating message/job values as traces, or trusting a bare Stack trace label in old rows.
     * Still passes: real legacy frame locations and subsequent exception headers remain readable.
     */
    public function test_old_rows_reject_forged_trace_labels_in_values(): void
    {
        $projection = $this->app->make(JobProjection::class);
        $redactor = $this->app->make(Redactor::class);
        foreach (["\n", "\r\n"] as $newline) {
            $text = 'query rejected (Connection: example, SQL: insert values (first'.$newline.'Stack trace:'.$newline.'bound_canary))';
            $boundary = ' in /invented.php:12'.$newline.'Stack trace:'.$newline.'#0 {main}';
            $next = $newline.$newline.'Next RuntimeException: ordinary message'.$boundary;
            $shown = $projection->exception('PDOException: '.$text.$boundary.$next, null);
            self::assertIsString($shown);
            self::assertStringNotContainsString('bound_canary', $shown);
            self::assertStringEndsWith($boundary.$next, $shown);
            $forged = $text.$newline.'Next RuntimeException: later_canary'.$boundary;
            foreach ([$redactor->text($forged), $redactor->tree(['note' => $forged]), $projection->message($forged)] as $value) {
                self::assertStringNotContainsString('later_canary', (string) json_encode($value));
                self::assertStringNotContainsString('bound_canary', (string) json_encode($value));
            }
        }
    }

    /**
     * Rejects: PHP's argument-bearing trace, custom stringification, or changed ordinary trace layout.
     * Still passes: byte-identical native formatting when PHP ignores arguments, including Next.
     */
    public function test_trace_rejects_arguments_and_keeps_native_layout(): void
    {
        $before = ini_get('zend.exception_ignore_args');
        $maxLength = ini_get('zend.exception_string_param_max_len');
        try {
            // A runner's php.ini can shorten string arguments to '...' (max_len 0): set both.
            ini_set('zend.exception_ignore_args', '0');
            ini_set('zend.exception_string_param_max_len', '15');
            $exception = $this->withArgument('trace_canary');
            self::assertStringContainsString('trace_canary', (string) $exception);
            $stored = ExceptionText::columns($exception);
            self::assertStringNotContainsString('trace_canary', $stored['exception']);
            self::assertSame('ordinary wrapper', $stored['exception_message']);
            // A CLI entry point has no include-frame argument retained by PHP even with ignore_args=1.
            $program = 'require '.var_export(dirname(__DIR__, 3).'/vendor/autoload.php', true).'; '
                .'function diagnostic($value) { return new RuntimeException("ordinary wrapper", 0, new RuntimeException("ordinary diagnostic")); } '
                .'$e = array_map("diagnostic", ["trace_canary"])[0]; '
                .'echo json_encode([(string) $e, \\Justrau\\Orrery\\Lifecycle\\ExceptionText::columns($e)["exception"]]);';
            $process = new Process([PHP_BINARY, '-d', 'zend.exception_ignore_args=1', '-r', $program]);
            $process->mustRun();
            [$native, $formatted] = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame($native, $formatted);
        } finally {
            ini_set('zend.exception_ignore_args', $before === false ? '1' : $before);
            ini_set('zend.exception_string_param_max_len', $maxLength === false ? '15' : $maxLength);
        }
    }

    private function withArgument(string $value): RuntimeException
    {
        return new RuntimeException('ordinary wrapper', 0, new RuntimeException('ordinary diagnostic'));
    }

    /**
     * Rejects: recomputing failure keys from newly masked driver messages or uncut original messages.
     * Still passes: existing groups retain the exact HMAC of the prior sanitized, bounded input.
     */
    public function test_failure_keys_reject_masked_input_changes(): void
    {
        foreach (["Incorrect integer value: 'driver_canary' for column 'amount'", 'invalid input syntax for type uuid: "driver_canary"', str_repeat('ž', 30010)] as $message) {
            $query = new QueryException('example', 'insert into notes values (?)', ['bound_canary'], new PDOException($message));
            $expected = GroupKey::of($query::class, mb_strcut(ExceptionText::sanitise($query->getMessage()), 0, ExceptionText::MESSAGE_BYTES, 'UTF-8'), self::JOB_CLASS);
            $row = $this->record($query);
            self::assertSame($expected, $row->failure_key);
        }
    }

    /**
     * Rejects: suffix rescans, backtracking failures or over-one-second masking for a megabyte per form.
     * Still passes: complete values are hidden and incomplete diagnostic prefixes remain unchanged.
     */
    #[DataProvider('driverForms')]
    public function test_driver_scans_reject_superlinear_cost(string $prefix, string $suffix): void
    {
        $text = $prefix.str_repeat('x', 1_048_576 - strlen($prefix.$suffix)).$suffix;
        $incomplete = match ($prefix) {
            'DETAIL:  Key (email)=(' => 'DETAIL: Key (',
            'invalid input syntax for type uuid: "' => 'invalid input syntax for type ',
            'invalid input syntax for integer: "' => 'invalid input syntax for integer ',
            'invalid input value for enum mood: "' => 'invalid input value for enum ',
            'value "' => 'value "a" ',
            'ERROR:  "' => '" is out of range for type ',
            "Illegal double '" => 'Illegal double ',
            "Foreign key constraint for table 'parent', record '" => "Foreign key constraint for table '",
            default => $prefix,
        };
        $repeated = substr(str_repeat($incomplete, (int) ceil(1_048_576 / strlen($incomplete))), 0, 1_048_576);
        foreach ([self::maskWithJit([$text, $repeated]), self::maskWithoutJit([$text, $repeated])] as [$complete, $partial]) {
            self::assertLessThan(1.0, $complete['seconds']);
            self::assertSame(PREG_NO_ERROR, $complete['error']);
            self::assertTrue($complete['redacted']);
            self::assertLessThan(200, $complete['length']);
            self::assertLessThan(1.0, $partial['seconds']);
            self::assertSame(PREG_NO_ERROR, $partial['error']);
            self::assertTrue($incomplete !== $prefix ? $partial['same'] : $partial['redacted']);
        }
    }

    /**
     * Masks each text in this process with the PCRE JIT on.
     *
     * @param  list<string>  $texts
     * @return list<array{seconds: float, error: int, same: bool, redacted: bool, length: int}>
     */
    private static function maskWithJit(array $texts): array
    {
        $jit = ini_get('pcre.jit');
        $limit = ini_get('pcre.backtrack_limit');
        try {
            ini_set('pcre.jit', '1');
            ini_set('pcre.backtrack_limit', '10000000');
            $runs = [];
            foreach ($texts as $text) {
                $start = hrtime(true);
                $shown = DriverValues::redact($text);
                $runs[] = ['seconds' => (hrtime(true) - $start) / 1_000_000_000, 'error' => preg_last_error(), 'same' => $shown === $text, 'redacted' => str_contains($shown, '[redacted]'), 'length' => strlen($shown)];
            }

            return $runs;
        } finally {
            ini_set('pcre.jit', $jit === false ? '1' : $jit);
            ini_set('pcre.backtrack_limit', $limit === false ? '1000000' : $limit);
        }
    }

    /**
     * Masks each text in a child process with the PCRE JIT off. PHP caches compiled patterns,
     * so ini_set() in this process cannot turn the JIT off for a pattern already used.
     *
     * @param  list<string>  $texts
     * @return list<array{seconds: float, error: int, same: bool, redacted: bool, length: int}>
     */
    private static function maskWithoutJit(array $texts): array
    {
        $program = 'require '.var_export(dirname(__DIR__, 3).'/vendor/autoload.php', true).'; '
            .'if (ini_get("pcre.jit") !== "0") { exit(3); } '
            .'$runs = []; '
            .'foreach (json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR) as $text) { '
            .'$start = hrtime(true); $shown = \\Justrau\\Orrery\\Failures\\DriverValues::redact($text); '
            .'$runs[] = ["seconds" => (hrtime(true) - $start) / 1000000000, "error" => preg_last_error(), "same" => $shown === $text, "redacted" => str_contains($shown, "[redacted]"), "length" => strlen($shown)]; } '
            .'echo json_encode($runs, JSON_PRESERVE_ZERO_FRACTION);';
        $process = new Process([PHP_BINARY, '-d', 'pcre.jit=0', '-d', 'pcre.backtrack_limit=10000000', '-r', $program]);
        $process->setInput(json_encode($texts, JSON_THROW_ON_ERROR));
        $process->mustRun();

        /** @var list<array{seconds: float, error: int, same: bool, redacted: bool, length: int}> */
        return json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * Rejects: exposing arguments from stored file or internal-function frames.
     * Still passes: frame locations and ordinary message lines beginning with #1 survive.
     */
    public function test_old_frames_reject_stored_arguments(): void
    {
        $projection = $this->app->make(JobProjection::class);
        foreach (["\n", "\r\n"] as $newline) {
            $trace = 'RuntimeException: failed in /example.php:12'.$newline.'Stack trace:'.$newline
                ."#0 /example.php(24): Example->save('demo-secret')".$newline
                ."#1 [internal function]: save('demo-secret')".$newline.'#2 {main}';
            $expected = 'RuntimeException: failed in /example.php:12'.$newline.'Stack trace:'.$newline
                .'#0 /example.php(24): Example->save()'.$newline
                .'#1 [internal function]: save()'.$newline.'#2 {main}';
            self::assertSame($expected, $projection->exception($trace, null));
            $ordinary = "#1 /example.php(24): save('ordinary text')";
            self::assertSame($ordinary, $projection->message($ordinary));
            self::assertSame($ordinary, $projection->exception($ordinary, null));
        }
    }

    /**
     * Rejects: cutting at parentheses inside a legacy closure's callable name.
     * Still passes: nested closure names and file/internal locations survive without arguments.
     */
    public function test_old_frames_reject_truncated_closure_names(): void
    {
        $projection = $this->app->make(JobProjection::class);
        foreach (["\n", "\r\n"] as $newline) {
            foreach (['/example.php(1)', '[internal function]'] as $location) {
                foreach (['Example->{closure:Example::save():1}', 'Example->{closure:Example::{closure:Example::save():1}():2}'] as $callable) {
                    $prefix = 'RuntimeException: failed in /example.php:12'.$newline.'Stack trace:'.$newline.'#0 '.$location.': '.$callable;
                    self::assertSame($prefix.'()'.$newline.'#1 {main}', $projection->exception($prefix."('argument_canary')".$newline.'#1 {main}', null));
                }
            }
        }

        // A closure name with an unbalanced brace (a path that holds `{`) fails closed.
        $prefix = "RuntimeException: failed in /example.php:12\nStack trace:\n#0 /example.php(1): {closure:/srv/a{b/x.php:3}";
        $shown = $projection->exception($prefix."('argument_canary')\n#1 {main}", null);
        self::assertIsString($shown);
        self::assertStringNotContainsString('argument_canary', $shown);
    }

    /**
     * Rejects: showing the continuation lines of a legacy frame argument that runs over several lines,
     * plain or opened by a driver form, or dropping the empty line before a following Next header.
     * Still passes: an implementation that also drops empty continuation lines, except before Next
     * (the blank line here sits inside the argument and is kept, so it does not tell them apart).
     */
    public function test_old_frames_reject_multiline_arguments(): void
    {
        foreach (["\n", "\r\n"] as $newline) {
            foreach (['ERROR:  "a'.$newline.'second_line_canary', 'line one'.$newline.'secret_canary'] as $argument) {
                $header = 'RuntimeException: failed in /example.php:12'.$newline.'Stack trace:'.$newline;
                $next = 'Next LogicException: later in /example.php:13'.$newline.'Stack trace:'.$newline.'#0 {main}';
                foreach (['#1 /app/y.php(4): g()'.$newline.'#2 {main}'.$newline.$newline.$next, '#1 {main}'.$newline.$newline.$next] as $tail) {
                    $trace = $header."#0 /app/x.php(3): f('".$argument.$newline.$newline."more_canary')".$newline.$tail;
                    $this->assertShownTrace($header.'#0 /app/x.php(3): f()'.$newline.$newline.$tail, $trace);
                }
            }
        }
    }

    /**
     * Rejects: a forged `Stack trace:` label inside a multiline argument that ends the drop early
     * or ends the trace (a label read as a header), so that later argument lines or later frame arguments show.
     * Still passes: an implementation that ends the drop only at a frame line, a `Next ` header or the end.
     */
    public function test_old_frames_reject_forged_labels_in_multiline_arguments(): void
    {
        foreach (["\n", "\r\n"] as $newline) {
            // With and without a forged location line before the label.
            foreach (['line one'.$newline.'forged in /example.php:1', 'line one'] as $opening) {
                $header = 'RuntimeException: failed in /example.php:12'.$newline.'Stack trace:'.$newline;
                $next = 'Next LogicException: later in /example.php:13'.$newline.'Stack trace:'.$newline.'#0 {main}';
                $trace = $header."#0 /app/x.php(3): f('".$opening.$newline.'Stack trace:'.$newline
                    ."leak_canary')".$newline."#1 /app/x.php(5): g('later_canary')".$newline.'#2 {main}'.$newline.$newline.$next;
                $this->assertShownTrace($header.'#0 /app/x.php(3): f()'.$newline.'#1 /app/x.php(5): g()'.$newline.'#2 {main}'.$newline.$newline.$next, $trace);
            }
        }
    }

    /** @return array<string, array{string, string}> */
    public static function forgedTraceLines(): array
    {
        $tail = "\n#1 /app/y.php(4): g('later_canary')\n#2 {main}";

        return [
            'closed on its line' => ["#0 /app/x.php(3): f(x)\nsecret_canary: 'v')\n#1 {main}", "#0 /app/x.php(3): f()\n#1 {main}"],
            'ordinary line' => ["#0 /app/x.php(3): f('demo')\nordinary_canary line\n#1 {main}", "#0 /app/x.php(3): f()\n#1 {main}"],
            'wrong number' => ["#0 /app/x.php(3): f(a\n#3 secret_canary\nmore_canary: 'v')".$tail, "#0 /app/x.php(3): f()\n#1 /app/y.php(4): g()\n#2 {main}"],
            'wrong number that parses' => ["#0 /app/x.php(3): f()\n#2 /app/y.php(4): g('skip_canary')\n#1 {main}", "#0 /app/x.php(3): f()\n#1 {main}"],
            'number without a location' => ["#0 /app/x.php(3): f(a\n#1 secret_canary: f('v')\n#1 {main}", "#0 /app/x.php(3): f()\n#1 {main}"],
            'indented number' => ["#0 /app/x.php(3): f(a\n #1 secret_canary\n#1x more_canary\n#1 {main}", "#0 /app/x.php(3): f()\n#1 {main}"],
            'forged main' => ["#0 /app/x.php(3): f(a\n#1 {main}\nleak_canary: 'v')\n#1 {main}", "#0 /app/x.php(3): f()\n#1 {main}"],
            'forged Next' => ["#0 /app/x.php(3): f(a\nNext secret_canary\nmore_canary: 'v')".$tail, "#0 /app/x.php(3): f()\n#1 /app/y.php(4): g()\n#2 {main}"],
            'forged chain' => ["#0 /app/x.php(3): f(a\n\nNext X: secret_canary in /a.php:1\nStack trace:\n#0 {main}\nmore_canary)".$tail, "#0 /app/x.php(3): f()\n\n#1 /app/y.php(4): g()\n#2 {main}"],
            'internal function' => ["#0 [internal function]: f(a\nsecret_canary: 'v')\n#1 {main}", "#0 [internal function]: f()\n#1 {main}"],
            'closure' => ["#0 /app/x.php(3): App\\Foo->{closure:App\\Foo::bar():12}(a\nsecret_canary: 'v')\n#1 {main}", "#0 /app/x.php(3): App\\Foo->{closure:App\\Foo::bar():12}()\n#1 {main}"],
            'Next straight after main' => ["#0 /app/x.php(3): f(a\n\nmore_canary\n#1 {main}\nNext X: leak_canary in /a.php:1\nStack trace:\n#0 {main}", "#0 /app/x.php(3): f()\n\n#1 {main}"],
            'Next after a removed line' => ["#0 /app/x.php(3): f(a\n#1 {main}\n\nmore_canary\nNext X: leak_canary in /a.php:1\nStack trace:\n#0 {main}", "#0 /app/x.php(3): f()\n#1 {main}\n"],
            'frame without arguments' => ["#0 /app/x.php(3): f(a\n#1 /app/y.php(4): secret_canary\n#1 {main}", "#0 /app/x.php(3): f()\n#1 {main}"],
            'Next straight after a clean main' => ["#0 /app/x.php(3): f()\n#1 {main}\nNext X: leak_canary in /a.php:1\nStack trace:\n#0 {main}", "#0 /app/x.php(3): f()\n#1 {main}"],
            'embedded trace after a removed line' => ["#0 /app/x.php(3): f(x)\nmore_canary: 'v')\n#1 {main}\nleak_canary in /a.php:1\nStack trace:\n#0 {main}", "#0 /app/x.php(3): f()\n#1 {main}"],
            'frame line before the label' => ["#0 /app/x.php(3): f()\n#1 {main}\nheld_canary in /c.php:3\n#5 /a.php(1): g() in /b.php:2\nStack trace:\n#0 {main}", "#0 /app/x.php(3): f()\n#1 {main}"],
            'held line without a location' => ["#0 /app/x.php(3): f()\n#1 {main}\nheld_canary\nStack trace:\n#0 {main}", "#0 /app/x.php(3): f()\n#1 {main}"],
            'embedded trace after a cut argument' => ["#0 /app/x.php(3): f('a\n#1 {main}\nleak_canary\nx in /a.php:1\nStack trace:\n#0 {main}", "#0 /app/x.php(3): f()\n#1 {main}"],
            'main with text after it' => ["#0 /app/x.php(3): f()\n#1 {main} in leak canary /a.php:1\nStack trace:\n#0 {main}\n#1 {main}", "#0 /app/x.php(3): f()\n#1 {main}"],
            'Next dropped after a forged main' => ["#0 /app/x.php(3): f(x)\n#1 {main}\nNext X: secret_canary\nleak_canary in /a.php:1\nStack trace:\n#0 {main}", "#0 /app/x.php(3): f()\n#1 {main}"],
            'frame dropped after a forged main' => ["#0 /app/x.php(3): f(x)\n#1 {main}\n#2 /a.php(1): g('secret_canary')\nleak_canary in /a.php:1\nStack trace:\n#0 {main}", "#0 /app/x.php(3): f()\n#1 {main}"],
            // The outer location is hidden with the held lines, and the bare `{main}` line stays, so a second pass keeps the chain.
            'outer main dropped before Next' => ["#0 {main} in /a.php:1\n#2 /a.php(3): h('secret_canary\n#1 {main}", '#0 {main}'],
            'outer main dropped at the end' => ["#0 {main} in /a.php:1\nheld_canary", '#0 {main}'],
            'Next without a space' => ["#0 {main}\n\nNextsecret_canary\nNext\nmore_canary", "#0 {main}\n"],
            'cut trace' => ["#0 /app/x.php(3): f(a\nsecret_canary: 'v')", '#0 /app/x.php(3): f()'],
        ];
    }

    /**
     * Rejects: keeping a line in a legacy trace section that is not the next numbered frame, the
     * `{main}` line or, after it, an empty line or a `Next ` header after one: a line after arguments that close
     * on their line, a frame number out of order, a forged `{main}`, `Next ` or chain inside an argument.
     * Still passes: a forged `{main}` line followed by an empty line and a forged `Next ` header inside
     * an argument (no reader of the text alone can tell it from a real chain).
     */
    #[DataProvider('forgedTraceLines')]
    public function test_old_frames_keep_only_the_trace_layout(string $frames, string $expected): void
    {
        foreach (["\n", "\r\n"] as $newline) {
            $header = 'RuntimeException: failed in /example.php:12'.$newline.'Stack trace:'.$newline;
            $next = $newline.$newline.'Next LogicException: later in /example.php:13'.$newline.'Stack trace:'.$newline.'#0 /app/z.php(5): h(';
            $cut = ! str_ends_with($frames, '{main}');
            $trace = $header.str_replace("\n", $newline, $frames).($cut ? '' : $next."'next_canary')".$newline.'#1 {main}');
            // A cut trace drops to the end; the line kept last keeps its "\r".
            $shown = $header.str_replace("\n", $newline, $expected).($cut ? ($newline === "\r\n" ? "\r" : '') : $next.')'.$newline.'#1 {main}');
            $this->assertShownTrace($shown, $trace);
        }
    }

    /**
     * Rejects: the trailing-`)` heuristic, which keeps the line after a named argument whose key holds
     * `)` and a line break, as PHP 8.4 writes it.
     * Still passes: an implementation that drops every line that is not a numbered frame or `{main}`.
     */
    public function test_old_frames_reject_multiline_named_argument_keys(): void
    {
        $before = ini_get('zend.exception_ignore_args');
        try {
            ini_set('zend.exception_ignore_args', '0');
            $make = static fn (mixed ...$values): RuntimeException => new RuntimeException('named failure');
            $exception = $make(...["x)\nnamed_canary" => 1]);
        } finally {
            ini_set('zend.exception_ignore_args', $before === false ? '1' : $before);
        }
        $native = (string) $exception;
        self::assertStringContainsString("x)\nnamed_canary: 1)", $native);
        $shown = $this->app->make(JobProjection::class)->exception($native, null);
        self::assertIsString($shown);
        self::assertStringNotContainsString('named_canary', $shown);
        self::assertSame($shown, ExceptionText::mapTraceMessages($native, static fn (string $text): string => $text));
        $frames = array_slice(explode("\n", $shown), 2);
        self::assertCount(count($exception->getTrace()) + 1, $frames);
        foreach ($frames as $number => $frame) {
            self::assertStringStartsWith('#'.$number.' ', $frame);
            self::assertTrue(str_ends_with($frame, '()') || $frame === '#'.$number.' {main}', $frame);
        }
    }

    /**
     * Rejects: changing a real exception chain on the read path, its blank lines, `Next` headers or
     * `{main}` lines, with LF or CRLF line breaks, or a message line `Stack trace:` read as a trace.
     * Still passes: any reader that keeps an argument-free PHP trace byte for byte.
     */
    public function test_old_frames_keep_real_chains(): void
    {
        $projection = $this->app->make(JobProjection::class);
        $make = static fn (): RuntimeException => new RuntimeException("outer\nsecond line", 0, new LogicException('inner'));
        $stored = (string) ExceptionText::columns($make())['exception'];
        self::assertStringContainsString("\n\nNext RuntimeException: outer\nsecond line in ", $stored);
        foreach ([$stored, str_replace("\n", "\r\n", $stored)] as $trace) {
            self::assertSame($trace, $projection->exception($trace, null));
        }
        // A `Stack trace:` line in a message, without a location before it, starts no trace section.
        $message = "RuntimeException: first\nStack trace:\nordinary line in /example.php:12\nStack trace:\n#0 /app/x.php(3): f()\n#1 {main}";
        self::assertSame($message, $projection->exception($message, null));
    }

    /**
     * Rejects: keeping the lines after a trace embedded in a message when that trace was cut mid-frame
     * (accepted: it fails closed and hides the real frames after it).
     * Still passes: an implementation that drops the same lines and also the cut frame.
     */
    public function test_old_frames_drop_lines_after_a_cut_embedded_trace(): void
    {
        $trace = "RuntimeException: wrapped: inner in /a.php:1\nStack trace:\n#0 /a.php(2): f('cut_canary"
            ." in /real.php:5\nStack trace:\n#0 /app/x.php(3): g('real_canary')\n#1 {main}";
        $this->assertShownTrace("RuntimeException: wrapped: inner in /a.php:1\nStack trace:\n#0 /a.php(2): f()\n#1 {main}", $trace);
    }

    /**
     * Rejects: hiding the real trace of an exception whose message holds a whole PHP trace, for
     * example a wrapped exception written into the message, with or without its arguments.
     * Still passes: an implementation that keeps every line after an embedded `{main}` line up to a
     * real `Stack trace:` line, whatever those lines say (0.5.3 showed them too).
     */
    public function test_old_frames_keep_traces_after_an_embedded_trace(): void
    {
        $make = static function (): RuntimeException {
            $fail = static function (string $value): never {
                throw new PDOException('inner boom');
            };
            try {
                $fail('arg_canary');
            } catch (PDOException $inner) {
                return new RuntimeException('Import failed: '.$inner);
            }
        };
        $before = ini_get('zend.exception_ignore_args');
        $maxLength = ini_get('zend.exception_string_param_max_len');
        $built = [];
        try {
            // A runner's php.ini can shorten string arguments to '...' (max_len 0): set both.
            ini_set('zend.exception_string_param_max_len', '15');
            foreach (['0', '1'] as $ignore) {
                ini_set('zend.exception_ignore_args', $ignore);
                $built[$ignore] = (string) ExceptionText::columns($make())['exception'];
            }
        } finally {
            ini_set('zend.exception_ignore_args', $before === false ? '1' : $before);
            ini_set('zend.exception_string_param_max_len', $maxLength === false ? '15' : $maxLength);
        }
        self::assertStringContainsString("('arg_canary')", $built['0']);
        self::assertStringContainsString('{main} in ', $built['1']);
        // PHP keeps the argument of an include frame even when it ignores arguments.
        $built['1'] = (string) preg_replace("/: include\\('[^']*'\\)/", ': include()', $built['1']);
        foreach (["\n", "\r\n"] as $newline) {
            $expected = str_replace("\n", $newline, $built['1']);
            $this->assertShownTrace($expected, str_replace("\n", $newline, $built['0']));
            $this->assertShownTrace($expected, $expected);
        }
    }

    /**
     * Rejects: hiding the real trace of a process failure whose message holds a PHP fatal error with
     * its own trace and `thrown in` line.
     * Still passes: an implementation that keeps the lines between the embedded `{main}` and the real
     * location only when a real `Stack trace:` line follows them.
     */
    public function test_old_frames_keep_traces_after_an_embedded_fatal_error(): void
    {
        $message = "The command \"php artisan x\" failed.\n\nExit Code: 255(Unknown error)\n\nError Output:\n================\n"
            ."PHP Fatal error:  Uncaught RuntimeException: boom in /app/x.php:3\nStack trace:\n#0 {main}\n  thrown in /app/x.php on line 3\n";
        $stored = (string) ExceptionText::columns((static fn (): RuntimeException => new RuntimeException($message))())['exception'];
        self::assertStringContainsString("  thrown in /app/x.php on line 3\n in ", $stored);
        foreach ([$stored, str_replace("\n", "\r\n", $stored)] as $trace) {
            $this->assertShownTrace($trace, $trace);
        }
        // After an exception whose trace lost an argument line, the next one is judged on its own.
        $first = "LogicException: first in /x.php:1\nStack trace:\n#0 /x.php(2): f(a\n";
        $this->assertShownTrace(
            str_replace('f(a', 'f()', $first).'#1 {main}'."\n\nNext ".$stored,
            $first."dropped_canary\n#1 {main}\n\nNext ".$stored,
        );
    }

    /**
     * Rejects: running the message transforms (the SQL cut) on raw frame arguments, which cuts the text
     * from an argument to the end and then hides the later frames and the next exception.
     * Still passes: any order that removes the arguments before the transforms see them.
     */
    public function test_old_frames_remove_arguments_before_the_sql_cut(): void
    {
        $this->assertArgumentsRemovedFirst('SQLSTATE[23000]: Integrity constraint violation (Connection: mysql, SQL: insert into users values (secret_canary))', 1000, 'secret_canary');
    }

    /**
     * Rejects: running the serialized-PHP redaction on raw frame arguments: an `unserialize('O:…`
     * argument cut at its length limit never closes, so the text is redacted from it to the end and
     * the later frames and the next exception are hidden.
     * Still passes: any order that removes the arguments before the serialized redaction reads the trace.
     */
    public function test_old_frames_remove_arguments_before_serialized_redaction(): void
    {
        $this->assertArgumentsRemovedFirst(serialize((object) ['token' => 'secret_canary']), 15, 'O:8:"stdClass"');
    }

    /**
     * Rejects: running the serialized-PHP redaction on a raw `SQL: insert …` argument whose cut
     * binding opens a serialized array that never closes, which hides the rest of the trace.
     * Still passes: any order that removes the arguments before the serialized redaction reads the trace.
     */
    public function test_old_frames_remove_sql_arguments_before_serialized_redaction(): void
    {
        $sql = 'SQLSTATE[22001]: String data, right truncated (Connection: mysql, SQL: insert into cache (key, value) values (report, '
            .serialize(['token' => 'secret_canary', 'rows' => str_repeat('x', 40)]).'))';
        $this->assertArgumentsRemovedFirst($sql, 160, 'secret_canary');
    }

    /**
     * Rejects: removing frame arguments from an ordinary string (job data, a message) that only looks
     * like a stored trace.
     * Still passes: an implementation that removes them from the stored trace alone.
     */
    public function test_ordinary_strings_keep_frame_arguments(): void
    {
        $text = "RuntimeException: failed in /example.php:12\nStack trace:\n#0 /example.php(24): save('ordinary text')\n#1 {main}";
        $redactor = $this->app->make(Redactor::class);
        self::assertSame($text, $redactor->text($text));
        self::assertSame(str_replace("('ordinary text')", '()', $text), $redactor->text($text, true));
    }

    /**
     * A real chain whose inner frame got $argument, written with string arguments cut at $maxLength
     * bytes, shows as the same chain written without arguments (assertShownTrace()). $marker proves
     * that the argument reached the stored text.
     */
    private function assertArgumentsRemovedFirst(string $argument, int $maxLength, string $marker): void
    {
        $make = static function (string $argument): LogicException {
            $fail = static function (string $value): never {
                throw new RuntimeException('inner');
            };
            try {
                $fail($argument);
            } catch (RuntimeException $inner) {
                return new LogicException('outer job failure', 0, $inner);
            }
        };
        $before = ini_get('zend.exception_ignore_args');
        $maxBefore = ini_get('zend.exception_string_param_max_len');
        $built = [];
        try {
            ini_set('zend.exception_string_param_max_len', (string) $maxLength);
            foreach (['0', '1'] as $ignore) {
                ini_set('zend.exception_ignore_args', $ignore);
                $built[$ignore] = (string) $make($argument);
            }
        } finally {
            ini_set('zend.exception_ignore_args', $before === false ? '1' : $before);
            ini_set('zend.exception_string_param_max_len', $maxBefore === false ? '15' : $maxBefore);
        }
        self::assertStringContainsString($marker, $built['0']);
        self::assertStringContainsString("\n\nNext LogicException: outer job failure in ", $built['1']);
        // PHP keeps the argument of an include frame even when it ignores arguments.
        $expected = (string) preg_replace("/: include\\('[^']*'\\)/", ': include()', $built['1']);
        $this->assertShownTrace($expected, $built['0']);
    }

    /**
     * Rejects: driver masking before argument removal, which would mask from the argument to the end
     * of the trace and hide the later frames.
     * Still passes: any order that removes the argument and keeps the later frames.
     */
    public function test_old_frames_keep_later_frames_after_driver_arguments(): void
    {
        $projection = $this->app->make(JobProjection::class);
        $trace = "RuntimeException: failed in /example.php:12\nStack trace:\n"
            ."#0 /app/x.php(3): f('ERROR:  \"tail_canary...', 'Duplicate entry \\'tail_canary')\n#1 /app/y.php(4): g()\n#2 {main}";
        $shown = $projection->exception($trace, null);
        self::assertIsString($shown);
        self::assertStringNotContainsString('tail_canary', $shown);
        self::assertStringContainsString("\n#1 /app/y.php(4): g()\n#2 {main}", $shown);
    }

    /** The read path (two passes) and one pass alone show the same text, so the second pass changes nothing. */
    private function assertShownTrace(string $expected, string $trace): void
    {
        self::assertSame($expected, $this->app->make(JobProjection::class)->exception($trace, null));
        self::assertSame($expected, ExceptionText::mapTraceMessages($trace, static fn (string $text): string => $text));
    }

    /**
     * Rejects: read-time argument removal truncating closure names in newly stored traces.
     * Still passes: real closure frames retain their complete stored layout when shown.
     */
    public function test_new_frames_reject_truncated_closure_names(): void
    {
        $exception = (fn () => new RuntimeException('closure failed'))();
        $row = $this->record($exception);
        self::assertStringContainsString('{closure', $row->exception);
        self::assertSame($row->exception, $this->app->make(JobProjection::class)->exception($row->exception, (int) $row->exception_bytes));
    }

    /** @return array<string, array{string}> */
    public static function cutDriverForms(): array
    {
        return [
            'duplicate' => ["Duplicate entry '"],
            'key without detail' => ['Key (email)=('],
            'row without detail' => ['Failing row contains ('],
            'syntax' => ['invalid input syntax for type uuid: "'],
            'enum' => ['invalid input value for enum mood: "'],
            'array' => ['malformed array literal: "'],
            'date' => ['date/time field value out of range: "'],
            'token without detail' => ['Token "'],
            'range state' => ['SQLSTATE[22003]: value "'],
            'range diagnostic' => ['out of range: value "'],
            'json expected' => ['Expected ":", but found "'],
            'range literal' => ['malformed range literal: "'],
            'multirange literal' => ['malformed multirange literal: "'],
            'record literal' => ['malformed record literal: "'],
            'json escape' => ['Escape sequence "'],
            'found character' => ['Key-value separator expected, but found character "'],
            'found invalid character' => ['Attribute expected, but found invalid character "'],
            'tsquery' => ['syntax error in tsquery: "'],
            'tsvector' => ['syntax error in tsvector: "'],
            'interval' => ['interval field value out of range: "'],
            'date only' => ['date out of range: "'],
            'timestamp' => ['timestamp out of range: "'],
            'time zone' => ['time zone displacement out of range: "'],
            'float range state' => ['SQLSTATE[22003]: Numeric value out of range: 7 ERROR:  "'],
            'format value' => ['invalid value "'],
            'time zone name' => ['time zone "'],
            'format not recognized' => ['format is not recognized: "'],
            'jsonpath argument' => ['argument "'],
            'parameter value' => ['invalid value for parameter "TimeZone": "'],
        ];
    }

    /**
     * Rejects: requiring a closer or DETAIL label before masking a cut driver value.
     * Still passes: the diagnostic prefix survives; generic value text needs earlier range context.
     */
    #[DataProvider('cutDriverForms')]
    public function test_cut_driver_forms_reject_unclosed_values(string $prefix): void
    {
        $redactor = $this->app->make(Redactor::class);
        $text = $prefix.'demo-secret';
        self::assertSame($prefix.'[redacted]', $redactor->text($text));
        self::assertSame($prefix.'[redacted]', ExceptionText::columns(new RuntimeException($text))['exception_message']);
        self::assertSame('ordinary value "x', $redactor->text('ordinary value "x'));
        self::assertSame('value "x out of range', $redactor->text('value "x out of range'));
    }

    /**
     * Rejects: treating JSON-escaped driver quotes as ordinary text in wrappers or job data.
     * Still passes: driver diagnostics remain identifiable when closed or cut.
     */
    public function test_json_driver_quotes_reject_values_in_wrappers_and_job_data(): void
    {
        $projection = $this->app->make(JobProjection::class);
        $redactor = $this->app->make(Redactor::class);
        $message = json_encode(['error' => 'invalid input syntax for type uuid: "demo-secret"'], JSON_THROW_ON_ERROR);
        $row = $this->record(new RuntimeException($message));
        foreach ([$row->exception, $row->exception_message, $projection->exception($row->exception, (int) $row->exception_bytes), $projection->message($row->exception_message), $redactor->tree(['note' => $message])] as $value) {
            self::assertStringNotContainsString('demo-secret', (string) json_encode($value));
            self::assertStringContainsString('invalid input syntax', (string) json_encode($value));
        }
    }

    /**
     * Rejects: handling only bare quote openers, cut values, or skipping a later mixed form.
     * Still passes: diagnostics survive both quote forms, with or without their closing suffix.
     */
    #[DataProvider('driverForms')]
    public function test_escaped_driver_forms_reject_quoted_values(string $prefix, string $suffix): void
    {
        $prefix = str_replace(['"', "'"], ['\\"', "\\'"], $prefix);
        $suffix = str_replace(['"', "'"], ['\\"', "\\'"], $suffix);
        foreach ([$suffix, ''] as $end) {
            $text = 'SQLSTATE[22003]: '.$prefix.'demo-secret'.$end;
            self::assertStringNotContainsString('demo-secret', DriverValues::redact($text));
            self::assertStringContainsString('[redacted]', DriverValues::redact($text));
        }
        $mixed = 'invalid input syntax for type uuid: \\"first_canary\\", SQLSTATE[22003]: '.$prefix.'demo-secret'.$suffix.', Key (email)=(later_canary@example.test) already exists.';
        $shown = DriverValues::redact($mixed);
        foreach (['first_canary', 'demo-secret', 'later_canary'] as $value) {
            self::assertStringNotContainsString($value, $shown);
        }
    }

    /** @return array<string, array{list<string>}> */
    public static function mixedDriverForms(): array
    {
        return [
            'syntax then key' => [['invalid input syntax for type uuid: "first_canary"', 'Key (email)=(later_canary@example.test) already exists.']],
            'syntax then row' => [['invalid input syntax for type uuid: "first_canary"', 'Failing row contains (later_canary, null).']],
            'syntax then range then key' => [['invalid input syntax for type uuid: "first_canary"', 'value "range_canary" is out of range for type integer', 'Key (email)=(later_canary@example.test) already exists.']],
            'token then context' => [['Token "first_canary" is invalid.', 'CONTEXT:  JSON data, line 1: [4111111111111111, later_canary']],
            'syntax then token then context' => [['invalid input syntax for type uuid: "first_canary"', 'Token "token_canary" is invalid.', 'CONTEXT:  JSON data, line 1: [4111111111111111, later_canary']],
            'token then quoted context' => [['Token "first_canary" is invalid.', 'CONTEXT:  JSON data, line 1: {"card": 4111111111111111, "pin": later_canary x...']],
            'syntax then quoted row' => [['invalid input syntax for type uuid: "first_canary"', 'Failing row contains (1, say "hi", later_canary, null).']],
            'syntax then quoted key' => [['invalid input syntax for type uuid: "first_canary"', 'Key (note)=(say "hi" later_canary) already exists.']],
        ];
    }

    /**
     * Rejects: retaining an unscanned JSON suffix after the last escaped driver quote.
     * Still passes: two or three mixed diagnostics hide their values in storage and projection.
     *
     * @param  list<string>  $errors
     */
    #[DataProvider('mixedDriverForms')]
    public function test_mixed_driver_forms_reject_unscanned_escaped_suffixes(array $errors): void
    {
        $text = json_encode(['errors' => $errors], JSON_THROW_ON_ERROR);
        $row = $this->record(new RuntimeException($text));
        $projection = $this->app->make(JobProjection::class);
        $redactor = $this->app->make(Redactor::class);
        foreach ([$row->exception_message, $row->exception, $projection->message($text), $projection->exception((string) new RuntimeException($text), null), $projection->message($row->exception_message), $projection->exception($row->exception, (int) $row->exception_bytes), $redactor->tree(['note' => $text])] as $value) {
            $shown = (string) json_encode($value);
            self::assertStringNotContainsString('canary', $shown);
            self::assertStringNotContainsString('4111111111111111', $shown);
            self::assertStringContainsString('[redacted]', $shown);
        }
    }

    /**
     * Rejects: taking an escaped quote inside a cut value for its closing quote.
     * Still passes: a complete escaped value followed by its closing phrase is hidden too.
     */
    public function test_cut_escaped_values_reject_quotes_inside_the_value(): void
    {
        foreach ([
            'invalid input syntax for type uuid: \\"abc\\" tail_canary',
            'invalid input syntax for type uuid: \\"abc\\", tail_canary',
            'Token \\"abc\\" tail_canary',
            'malformed array literal: \\"{abc\\" tail_canary',
            'SQLSTATE[22003]: value \\"12\\" tail_canary',
        ] as $text) {
            $shown = DriverValues::redact($text);
            self::assertStringNotContainsString('tail_canary', $shown, $text);
            self::assertStringContainsString('[redacted]', $shown);
        }
        self::assertSame('Token \\"[redacted]', DriverValues::redact('Token \\"abc\\" tail_canary'));
        self::assertSame('invalid input syntax for type uuid: \\"[redacted]', DriverValues::redact('invalid input syntax for type uuid: \\"abc\\" tail_canary'));
    }

    /**
     * Rejects: JSON token, float range and range or record literal values without a known opener.
     * Still passes: the diagnostic prefix survives, and quoted text without a driver form is kept.
     */
    public function test_more_postgres_forms_reject_values_to_the_end(): void
    {
        foreach ([
            "ERROR:  invalid input syntax for type json\nDETAIL:  Expected \":\", but found \"tail_canary\".\nCONTEXT:  JSON data, line 1: {\"a\" tail_canary...",
            'DETAIL:  Expected end of input, but found \\"tail_canary\\".',
            'DETAIL:  Expected attribute "x" but found "tail_canary".',
            'ERROR:  "1e400tail_canary" is out of range for type double precision',
            'ERROR:  \\"1e400tail_canary\\" is out of range for type real',
            'ERROR:  malformed range literal: "[1,tail_canary"',
            'ERROR:  malformed multirange literal: "{[1,tail_canary"',
            'ERROR:  malformed record literal: \\"(1,tail_canary\\"',
        ] as $text) {
            $shown = DriverValues::redact($text);
            self::assertStringNotContainsString('tail_canary', $shown, $text);
            self::assertStringContainsString('[redacted]', $shown);
        }
        self::assertSame('ERROR:  "[redacted]', DriverValues::redact('ERROR:  "1e400tail_canary" is out of range for type double precision'));
        self::assertSame('SQLSTATE[22003]: Numeric value out of range: 7 ERROR:  "[redacted]', DriverValues::redact('SQLSTATE[22003]: Numeric value out of range: 7 ERROR:  "1e400tail_canary" is out of range for type double precision'));
        self::assertSame('DETAIL:  Expected ":", but found "[redacted]', DriverValues::redact('DETAIL:  Expected ":", but found "tail_canary".'));
        // A quote inside a labelled value is not its opener.
        self::assertSame('value "[redacted]', DriverValues::redact('value "99999999999"tail_canary" is out of range for type integer'));
        self::assertSame('value \\"[redacted]', DriverValues::redact('value \\"99999999999\\"tail_canary\\" is out of range for type integer'));
        foreach (['Expected ":" here, "x" is fine', 'malformed literal: "x"'] as $kept) {
            self::assertSame($kept, DriverValues::redact($kept));
        }
    }

    /**
     * Rejects: MySQL character set, conversion, parsing and foreign-key record values left visible.
     * Still passes: each diagnostic prefix, and MySQL messages that quote only names, stay readable.
     */
    public function test_more_mysql_forms_reject_values_to_the_end(): void
    {
        foreach ([
            "Invalid utf8mb4 character string: 'tail_canary'" => "Invalid utf8mb4 character string: '[redacted]",
            "SQLSTATE[HY000]: General error: 1300 Invalid utf8mb3 character string: 'tail_canary' (Connection: mysql)" => "SQLSTATE[HY000]: General error: 1300 Invalid utf8mb3 character string: '[redacted]",
            "Invalid utf8 character string: 'tail_canary" => "Invalid utf8 character string: '[redacted]",
            "Invalid latin1 character string: \\'tail_canary\\'" => "Invalid latin1 character string: \\'[redacted]",
            "Cannot convert string 'tail_canary' from binary to utf8mb4" => "Cannot convert string '[redacted]",
            "Cannot convert string \\'tail_canary\\' from binary to utf8mb4" => "Cannot convert string \\'[redacted]",
            "Illegal double '1e400tail_canary' value found during parsing" => "Illegal double '[redacted]",
            "Foreign key constraint for table 'parent', record 'tail_canary' would lead to a duplicate entry in table 'child', key 'child_unique'" => "Foreign key constraint for table 'parent', record '[redacted]",
            "Foreign key constraint for table 'parent', record 'tail_canary' would lead to a duplicate entry in a child table" => "Foreign key constraint for table 'parent', record '[redacted]",
            "Foreign key constraint for table \\'parent\\', record \\'tail_canary\\' would lead to a duplicate entry in a child table" => "Foreign key constraint for table \\'parent\\', record \\'[redacted]",
            "Incorrect DATETIME value: 'tail_canary' for function str_to_date" => "Incorrect DATETIME value: '[redacted]",
        ] as $text => $expected) {
            self::assertSame($expected, DriverValues::redact($text));
        }
        foreach ([
            "Unknown character set: 'utf8mb5'",
            'Cannot add or update a child row: a foreign key constraint fails',
            "Illegal mix of collations (utf8mb4_bin,IMPLICIT) and (latin1_swedish_ci,IMPLICIT) for operation '='",
            "Foreign key constraint for table 'parent' failed",
        ] as $kept) {
            self::assertSame($kept, DriverValues::redact($kept));
        }
    }

    /**
     * Rejects: a cut value after PostgreSQL's bare severity prefix kept because no range marker precedes it,
     * a cut or mismatched closing quote, value msgids ("is not a number", digits, "is out of range"),
     * application texts that share a name msgid's first words, and a value that holds a whole name msgid.
     * Still passes: severity lines that quote a relation, type, index or setting name stay readable,
     * in plain, once-escaped and twice-escaped quote forms.
     */
    public function test_severity_quotes_reject_cut_values_without_a_marker(): void
    {
        foreach ([
            'Import failed: ERROR:  "1e400tail_canary' => 'Import failed: ERROR:  "[redacted]',
            'Import failed: ERROR:  \\"1e400tail_canary' => 'Import failed: ERROR:  \\"[redacted]',
            'Import failed: ERROR:  \\\\\\"1e400tail_canary' => 'Import failed: ERROR:  \\\\\\"[redacted]',
            '{"error":"ERROR:  \\"1e400tail_canary","note":"see \\"docs\\" is a table"}' => '{"error":"ERROR:  \\"[redacted]',
            "ERROR:  \"1e400tail_canary\nERROR:  \"orders\" is not a table" => 'ERROR:  "[redacted]',
            "ERROR:  \"1e400tail_canary\n\" is not a table" => 'ERROR:  "[redacted]',
            'ERROR:  "1e400tail_canary" is out of ran' => 'ERROR:  "[redacted]',
            'ERROR:  "x" is out of range' => 'ERROR:  "[redacted]',
            'ERROR:  "tail_canary" is not a number' => 'ERROR:  "[redacted]',
            'ERROR:  "tail_canary" is not a valid hexadecimal digit' => 'ERROR:  "[redacted]',
            'ERROR:  "tail_canary" is not a valid binary digit' => 'ERROR:  "[redacted]',
            'ERROR:  "tail_canary"' => 'ERROR:  "[redacted]',
            'ERROR:  "tail_canary" (job 7)' => 'ERROR:  "[redacted]',
            'ERROR:  \\"tail_canary" is a table' => 'ERROR:  \\"[redacted]',
            'ERROR:  \\"tail_canary\\\\\\" is a table' => 'ERROR:  \\"[redacted]',
            "ERROR:  \"orders\" is not a table\nERROR:  \"1e400tail_canary" => 'ERROR:  "[redacted]',
            'ERROR:  "orders" is not a table; ERROR:  "1e400tail_canary' => 'ERROR:  "[redacted]',
            // Escaped text: an escaped character inside the value (a newline or carriage return) is a value.
            '{"e":"ERROR:  \\"1e400tail_canary\\n\\" is not a table"}' => '{"e":"ERROR:  \\"[redacted]',
            '{"e":"ERROR:  \\"1e400tail_canary\\r\\" is a table"}' => '{"e":"ERROR:  \\"[redacted]',
            '{"e":"ERROR:  \\"1e400tail_canary\\n\\": truncated 4 to 2 pages"}' => '{"e":"ERROR:  \\"[redacted]',
            '{"a":"ERROR:  \\"1e400tail_canary","b":"\\" is a table"}' => '{"a":"ERROR:  \\"[redacted]',
            // Application RAISE texts and PostgreSQL value msgids that begin like a name msgid.
            'ERROR:  "tail_canary" is already taken' => 'ERROR:  "[redacted]',
            'ERROR:  "tail_canary": invalid token' => 'ERROR:  "[redacted]',
            'ERROR:  "tail_canary" is not a valid email' => 'ERROR:  "[redacted]',
            'ERROR:  "tail_canary" has expired' => 'ERROR:  "[redacted]',
            'ERROR:  "tail_canary" was already used' => 'ERROR:  "[redacted]',
            'ERROR:  "tail_canary" must not be empty' => 'ERROR:  "[redacted]',
            'ERROR:  "tail_canary" cannot be deleted' => 'ERROR:  "[redacted]',
            'ERROR:  "tail_canary" is an invalid value' => 'ERROR:  "[redacted]',
            'ERROR:  "tail_canary" exists already' => 'ERROR:  "[redacted]',
            'ERROR:  "tail_canary" is not supported' => 'ERROR:  "[redacted]',
            'ERROR:  "tail_canary" is a duplicate' => 'ERROR:  "[redacted]',
            'ERROR:  "tail_canary" is a tablespace' => 'ERROR:  "[redacted]',
            'ERROR:  "tail_canary" is too long (maximum 63 characters).' => 'ERROR:  "[redacted]',
            'ERROR:  """ is not a valid binary digit' => 'ERROR:  "[redacted]',
            "SQLSTATE[P0001]: Raise exception: 7 ERROR:  \"tail_canary\" is already taken\nCONTEXT:  PL/pgSQL function f() line 3 at RAISE" => 'SQLSTATE[P0001]: Raise exception: 7 ERROR:  "[redacted]',
            // Text after a whole name msgid: only an end of line or text, a period, Laravel's connection
            // suffix or the end of the enclosing JSON string may follow.
            'ERROR:  "tail_canary" is a table owned by bob' => 'ERROR:  "[redacted]',
            'ERROR:  "tail_canary" is a table, see "x"' => 'ERROR:  "[redacted]',
            'ERROR:  "tail_canary" is a table; tail_canary' => 'ERROR:  "[redacted]',
            'ERROR:  "tail_canary" is a table: tail_canary' => 'ERROR:  "[redacted]',
            'ERROR:  "tail_canary" is a table - tail_canary' => 'ERROR:  "[redacted]',
            'ERROR:  "tail_canary" is a table. tail_canary' => 'ERROR:  "[redacted]',
            '{"e":"ERROR:  \\"tail_canary\\" is a table owned by bob"}' => '{"e":"ERROR:  \\"[redacted]',
            '{"e":"ERROR:  \\"tail_canary\\" is a table, see \\"x\\""}' => '{"e":"ERROR:  \\"[redacted]',
            '{"e":"ERROR:  \\"tail_canary\\" is a table; tail_canary"}' => '{"e":"ERROR:  \\"[redacted]',
            '{"e":"ERROR:  \\"tail_canary\\" is a table\\n tail_canary"}' => '{"e":"ERROR:  \\"[redacted]',
            '{"e":"{\\"e\\":\\"ERROR:  \\\\\\"tail_canary\\\\\\" is a table - tail_canary\\"}"}' => '{"e":"{\\"e\\":\\"ERROR:  \\\\\\"[redacted]',
            '{"e":"{\\"e\\":\\"ERROR:  \\\\\\"tail_canary\\\\\\" is a table"}' => '{"e":"{\\"e\\":\\"ERROR:  \\\\\\"[redacted]',
            'ERROR:  "tail_canary" is a table (Connection: x" is not a number' => 'ERROR:  "[redacted]',
            // After a line break only a PostgreSQL field line or the end may follow, at the JSON depth too.
            "ERROR:  \"tail_canary\" is a table\nfoo\" is not a number" => 'ERROR:  "[redacted]',
            "ERROR:  \"tail_canary\" is a table\r\nfoo" => 'ERROR:  "[redacted]',
            "ERROR:  \"tail_canary\" is a table\nDETAILS: x" => 'ERROR:  "[redacted]',
            '{"e":"ERROR:  \\"tail_canary\\" is a table\\nfoo\\" is not a number"}' => '{"e":"ERROR:  \\"[redacted]',
            '{"e":"ERROR:  \\"tail_canary\\" is a table\\\\nLINE 1: x"}' => '{"e":"ERROR:  \\"[redacted]',
            // The type slot holds at most three words.
            'ERROR:  "tail_canary" is already an attribute of type my secret words here' => 'ERROR:  "[redacted]',
            // A quote in the type slot opens a whole quoted name; a value's closing quote is not one.
            'ERROR:  "tail_canary" is already an attribute of type x"' => 'ERROR:  "[redacted]',
            'ERROR:  "tail_canary" is already an attribute of type x" is not a number' => 'ERROR:  "[redacted]',
            '{"e":"ERROR:  \\"tail_canary\\" is already an attribute of type x\\""}' => '{"e":"ERROR:  \\"[redacted]',
            '{"e":"ERROR:  \\"tail_canary\\" is already an attribute of type x\\" is not a number"}' => '{"e":"ERROR:  \\"[redacted]',
            // A later quote of the same or a deeper depth anywhere before the end of the text or of the
            // enclosing JSON string can close a value that holds a whole name message and a field line.
            "ERROR:  \"tail_canary\" is a table\nDETAIL:  y\" is not a number" => 'ERROR:  "[redacted]',
            '{"e":"ERROR:  \\"tail_canary\\" is a table\\nDETAIL:  y\\" is not a number"}' => '{"e":"ERROR:  \\"[redacted]',
            "ERROR:  \"orders\" is not a table\nLINE 1: select * from \"orders\"" => 'ERROR:  "[redacted]',
            "ERROR:  \"tail_canary\" is a table (Connection: \nfoo\" is not a number" => 'ERROR:  "[redacted]',
            '{"e":"ERROR:  \\"tail_canary\\" is a table (Connection: \\nfoo\\" is not a number"}' => '{"e":"ERROR:  \\"[redacted]',
            // A value that holds a name msgid and its own closing quote.
            'ERROR:  "tail_canary" is a table" is not a number' => 'ERROR:  "[redacted]',
            'ERROR:  \\\\\\"tail_canary\\\\\\" is a table\\\\\\" is not a number' => 'ERROR:  \\\\\\"[redacted]',
            'ERROR:  "tail_canary" is already an attribute of type x y" is not a number' => 'ERROR:  "[redacted]',
            'ERROR:  "tail_canary" is not an index for table "x" y" is not a number' => 'ERROR:  "[redacted]',
            'ERROR:  "tail_canary": removed 1 row versions in 2 pages" is not a number' => 'ERROR:  "[redacted]',
        ] as $text => $expected) {
            self::assertSame($expected, DriverValues::redact($text), $text);
        }
        foreach ([
            'ERROR:  "orders" is not a table',
            "ERROR:  \"orders\" is not a table\n",
            "ERROR:  \"orders\" is not a table\nDETAIL:  x",
            "ERROR:  \"orders\" is not a table\r\nHINT:  x",
            "ERROR:  \"orders\" is not a table\nCONTEXT:  x",
            "ERROR:  \"orders\" is not a table\nQUERY:  x",
            "ERROR:  \"orders\" is not a table\nWHERE:  x",
            "ERROR:  \"orders\" is not a table\nSTATEMENT:  x",
            '{"e":"ERROR:  \\"orders\\" is not a table\\n"}',
            '{"e":"ERROR:  \\"orders\\" is not a table\\r\\nDETAIL:  x y"}',
            '{"a":"ERROR:  \\"orders\\" is not a table","b":"say \\"hi\\""}',
            'ERROR:  "a" is already an attribute of type public.my_type',
            'ERROR:  "a" is already an attribute of type "My Type"',
            'ERROR:  "public.orders" is a partitioned table',
            'ERROR:  "orders_pkey" is not an index',
            'ERROR:  "orders" is already a partition',
            'ERROR:  "orders" is not partitioned',
            'ERROR:  "orders" is of the wrong type',
            'ERROR:  "money" is not a valid base type for a domain',
            'ERROR:  "late" is not an existing enum label',
            'ERROR:  "x" is now a reserved prefix.',
            'ERROR:  "path" cannot be empty.',
            'ERROR:  "tags" array must not contain null values',
            'ERROR:  "pg_wal" exists but is not a directory',
            'ERROR:  "a" must be at least twice "b"',
            'ERROR:  "a" was renamed to "b".',
            'ERROR:  "a" versus "b"',
            'ERROR:  "simple" parser failed.',
            'ERROR:  "x" setting "y" not supported by this build',
            'ERROR:  "standby" has now caught up with upstream server',
            'ERROR:  "orders": truncated 4 to 2 pages',
            'ERROR:  \\"orders\\" is not a table',
            'ERROR:  \\\\\\"orders\\\\\\" is a view',
        ] as $kept) {
            self::assertSame($kept, DriverValues::redact($kept));
        }
    }

    /** @return array<string, array{string}> */
    public static function postgresNameMessages(): array
    {
        // Every PostgreSQL 18 msgid (postgres and plpgsql catalogs) that begins with a quoted name.
        $messages = [
            '"%s" array must not contain null values',
            '"%s" cannot be empty.',
            '"%s" cannot be higher than "%s"',
            '"%s" exists but is not a directory',
            '"%s" has now caught up with upstream server',
            '"%s" is a composite type',
            '"%s" is a deferrable index',
            '"%s" is a directory',
            '"%s" is a foreign table',
            '"%s" is a function.',
            '"%s" is a hypothetical-set aggregate.',
            '"%s" is a partial index',
            '"%s" is a partitioned table',
            '"%s" is a procedure.',
            '"%s" is a reserved prefix.',
            '"%s" is a system table',
            '"%s" is a table',
            '"%s" is a view',
            '"%s" is a window function.',
            '"%s" is already a child of "%s".',
            '"%s" is already a partition',
            '"%s" is already a view',
            '"%s" is already an attribute of type %s',
            '"%s" is an aggregate function',
            '"%s" is an aggregate function.',
            '"%s" is an index',
            '"%s" is an ordered-set aggregate.',
            '"%s" is an ordinary aggregate function.',
            '"%s" is not a BRIN index',
            '"%s" is not a GIN index',
            '"%s" is not a composite type',
            '"%s" is not a directory or symbolic link',
            '"%s" is not a domain',
            '"%s" is not a foreign table',
            '"%s" is not a hash partitioned table',
            '"%s" is not a materialized view',
            '"%s" is not a partitioned table',
            '"%s" is not a physical replication slot.',
            '"%s" is not a sequence',
            '"%s" is not a table',
            '"%s" is not a table or foreign table',
            '"%s" is not a table or materialized view',
            '"%s" is not a table or view',
            '"%s" is not a table, composite type, or foreign table',
            '"%s" is not a table, materialized view, composite type, or foreign table',
            '"%s" is not a table, materialized view, index, or foreign table',
            '"%s" is not a table, materialized view, or foreign table',
            '"%s" is not a table, materialized view, or index',
            '"%s" is not a table, view, materialized view, composite type, index, or foreign table',
            '"%s" is not a table, view, materialized view, composite type, or foreign table',
            '"%s" is not a table, view, materialized view, index, or TOAST table',
            '"%s" is not a table, view, materialized view, or index',
            '"%s" is not a table, view, materialized view, sequence, or foreign table',
            '"%s" is not a table, view, or foreign table',
            '"%s" is not a table, view, sequence, or foreign table',
            '"%s" is not a type',
            '"%s" is not a typed table',
            '"%s" is not a unique index',
            '"%s" is not a valid base type for a domain',
            '"%s" is not a valid data directory',
            '"%s" is not a valid encoding name',
            '"%s" is not a valid operator name',
            '"%s" is not a view',
            '"%s" is not an existing enum label',
            '"%s" is not an index',
            '"%s" is not an index for table "%s"',
            '"%s" is not partitioned',
            '"%s" is not supported for WAL because %s is too small.',
            '"%s" is not supported for data because %s is too small.',
            '"%s" is not supported on this platform.',
            '"%s" is now a reserved prefix.',
            '"%s" is of the wrong type',
            '"%s" must be 0 or between %d kB and %d kB.',
            '"%s" must be a multiple of %d.',
            '"%s" must be at least twice "%s"',
            '"%s" parser failed.',
            '"%s" setting "%s" not supported by this build',
            '"%s" versus "%s"',
            '"%s" was renamed to "%s".',
            '"%s": found %.0f removable, %.0f nonremovable row versions in %u out of %u pages',
            '"%s": found %.0f removable, %.0f nonremovable row versions in %u pages',
            '"%s": removed %.0f row versions in %u pages',
            '"%s": removed %d row versions in %d pages',
            '"%s": scanned %d of %u pages, containing %.0f live rows and %.0f dead rows; %d rows in sample, %.0f estimated total rows',
            '"%s": stopping truncate due to conflicting lock request',
            '"%s": suspending truncate due to conflicting lock request',
            '"%s": truncated %u to %u pages',
            '"%s.%s" is a foreign table.',
            '"%s.%s" is a partitioned table.',
            '"%s.%s" is not a table.',
            '"%s.%s": found %.0f removable, %.0f nonremovable row versions in %u pages',
            '"%s" is not a known variable',
            '"%s" is not a scalar variable',
        ];

        return array_combine($messages, array_map(fn (string $message): array => [$message], $messages));
    }

    /**
     * Rejects: an allowlist that masks a PostgreSQL name msgid, plain, after Laravel's connection suffix,
     * before a LINE detail, or JSON-escaped once or twice.
     * Still passes: an allowlist that also keeps text which is no PostgreSQL msgid (the test above pins that).
     */
    #[DataProvider('postgresNameMessages')]
    public function test_name_messages_stay_readable(string $msgid): void
    {
        $message = 'ERROR:  '.preg_replace(['/%s/', '/%(?:d|u|\.0f)/'], ['sample_name', '12'], $msgid);
        foreach ([
            $message,
            'SQLSTATE[42809]: Wrong object type: 7 '.$message.' (Connection: pgsql, SQL: [redacted])',
            $message."\nLINE 1: select * from sample_name",
        ] as $text) {
            self::assertSame($text, DriverValues::redact($text));
        }
        foreach ([$message, $message."\nLINE 1: select * from sample_name"] as $error) {
            $once = json_encode(['error' => $error], JSON_THROW_ON_ERROR);
            $twice = json_encode(['error' => $once], JSON_THROW_ON_ERROR);
            self::assertSame($once, DriverValues::redact($once));
            self::assertSame($twice, DriverValues::redact($twice));
        }
    }

    /**
     * Rejects: a name message kept at an escape depth that JSON encoding does not produce, which would
     * compile one more pattern per depth for the life of the worker.
     * Still passes: an implementation that compiles a pattern per depth but caps them some other way.
     */
    public function test_name_messages_reject_unusual_escape_depths(): void
    {
        foreach (range(1, 41, 2) as $depth) {
            $quote = str_repeat('\\', $depth).'"';
            $text = 'ERROR:  '.$quote.'orders'.$quote.' is not a table';
            $expected = in_array($depth, [1, 3, 7, 15], true) ? $text : 'ERROR:  '.$quote.'[redacted]';
            self::assertSame($expected, DriverValues::redact($text), (string) $depth);
        }
    }

    /**
     * Rejects: PostgreSQL values whose quotes carry an odd run of backslashes (text JSON-encoded twice), cut or closed.
     * Still passes: once-escaped forms keep their exact output, and the diagnostic prefix stays readable.
     */
    public function test_twice_escaped_quotes_reject_values(): void
    {
        foreach ([
            'Token "tail_canary" is invalid.',
            'invalid input syntax for type uuid: "tail_canary"',
            'Key (email)=(tail_canary@example.test) already exists.',
            'Failing row contains (tail_canary, null).',
            'SQLSTATE[22003]: value "tail_canary" is out of range for type integer',
            'ERROR:  "1e400tail_canary" is out of range for type real',
            'invalid input value for enum mood: "tail_canary"',
            'malformed array literal: "{tail_canary"',
        ] as $error) {
            $once = json_encode(['error' => $error], JSON_THROW_ON_ERROR);
            $twice = json_encode(['error' => $once], JSON_THROW_ON_ERROR);
            foreach ([$once, $twice, substr($once, 0, strpos($once, 'tail_canary') + 6), substr($twice, 0, strpos($twice, 'tail_canary') + 6)] as $text) {
                $shown = DriverValues::redact($text);
                self::assertStringNotContainsString('tail', $shown, $text);
                self::assertStringContainsString('[redacted]', $shown);
            }
        }
        foreach ([
            'Token \\"tail_canary\\" is invalid.' => 'Token \\"[redacted]',
            'Token \\\\\\"tail_canary\\\\\\" is invalid.' => 'Token \\\\\\"[redacted]',
            'Token \\\\\\"abc\\\\\\" tail_canary' => 'Token \\\\\\"[redacted]',
            'invalid input syntax for type uuid: \\"tail_canary\\"' => 'invalid input syntax for type uuid: \\"[redacted]',
            'invalid input syntax for type uuid: \\\\\\"tail_canary\\\\\\"' => 'invalid input syntax for type uuid: \\\\\\"[redacted]',
            'invalid input syntax for type uuid: \\\\\\"abc\\\\\\", tail_canary' => 'invalid input syntax for type uuid: \\\\\\"[redacted]',
            'DETAIL:  Key (email)=(tail_canary) already exists.' => 'DETAIL:  Key (email)=([redacted]',
            'Failing row contains (\\\\\\"tail_canary\\\\\\", null).' => 'Failing row contains ([redacted]',
            'value \\\\\\"99\\\\\\"tail_canary\\\\\\" is out of range for type integer' => 'value \\\\\\"[redacted]',
            'SQLSTATE[22003]: value \\\\\\"12\\\\\\" tail_canary' => 'SQLSTATE[22003]: value \\\\\\"[redacted]',
            // A range closer's opener has the closer's escape depth; a quote of another depth is inside the value.
            '\\"tail_canary"1e400\\" is out of range for type real' => '\\"[redacted]',
            'value \\"tail_canary value "1\\" is out of range for type integer' => 'value \\"[redacted]',
            '{"a":"\\"tail_canary","b":"1e400\\" is out of range for type real"}' => '{"a":"\\"[redacted]',
            // Without an opener of the closer's depth, the earliest quote of any depth opens the value.
            '"tail_canary\\\\\\"1e400\\" is out of range for type real' => '"[redacted]',
            // Range closers of two depths nested: the outer closer's opener wins.
            '\\"tail_canary{"e":"1e400" is out of range for type real\\" is out of range for type real' => '\\"[redacted]',
            // An earlier label of another depth still opens the value.
            'value "tail_canary\\\\\\"\\"1e400\\" is out of range for type real' => 'value "[redacted]',
        ] as $text => $expected) {
            self::assertSame($expected, DriverValues::redact($text), $text);
        }
        $row = $this->record(new RuntimeException(json_encode(['error' => json_encode(['error' => 'Token "tail_canary" is invalid.'], JSON_THROW_ON_ERROR)], JSON_THROW_ON_ERROR)));
        self::assertStringNotContainsString('tail_canary', (string) json_encode($row));
    }

    /**
     * Rejects: taking the last MySQL closer when a later MySQL or PostgreSQL value starts before it.
     * Still passes: separate complete MySQL values keep the text between them.
     */
    public function test_later_closers_reject_values_between_driver_forms(): void
    {
        foreach ([
            "Incorrect integer value: 'a' for column 'n' at row 1; Duplicate entry 'x' for column y-tail_canary' for key 'k'",
            "Incorrect integer value: \\'a\\' for column \\'n\\' at row 1; Duplicate entry \\'x\\' for column y-tail_canary\\' for key \\'k\\'",
            "Duplicate entry 'a' for key 'k'; DETAIL:  Failing row contains (x' for key y, tail_canary).",
            "Incorrect integer value: 'a' for column 'n'; ERROR:  \"1' for column x, tail_canary\" is out of range for type real",
        ] as $text) {
            $shown = DriverValues::redact($text);
            self::assertStringNotContainsString('tail_canary', $shown, $text);
            self::assertStringContainsString('[redacted]', $shown);
        }
        self::assertSame("Incorrect integer value: '[redacted]", DriverValues::redact("Incorrect integer value: 'a' for column 'n' at row 1; Duplicate entry 'x' for column y-tail_canary' for key 'k'"));
        self::assertSame("Duplicate entry '[redacted]", DriverValues::redact("Duplicate entry 'a' for key 'k'; DETAIL:  Failing row contains (x' for key y, tail_canary)."));
        self::assertSame('DETAIL:  Failing row contains ([redacted]', DriverValues::redact("DETAIL:  Failing row contains (tail_canary, Duplicate entry 'x' for key 'k')."));
        // The closer at the first byte of a PostgreSQL value belongs to that value.
        self::assertSame("Duplicate entry '[redacted]", DriverValues::redact("Duplicate entry 'a' for key 'k'; DETAIL:  Failing row contains (' for key x, tail_canary)."));
        self::assertSame(
            "Incorrect integer value: '[redacted]' for column 'n' at row 1; Duplicate entry '[redacted]' for key 'k'; DETAIL:  Failing row contains ([redacted]",
            DriverValues::redact("Incorrect integer value: 'a' for column 'n' at row 1; Duplicate entry 'b' for key 'k'; DETAIL:  Failing row contains (c, null)."),
        );
    }

    /**
     * Rejects: a rescan per nested MySQL value, per PostgreSQL range closer or per line, with the JIT on or off.
     * Still passes: two megabytes of alternating values or one opener per line are scanned within a second.
     */
    public function test_nested_driver_scans_reject_superlinear_cost(): void
    {
        $units = [
            "Incorrect integer value: 'a' for column 'n'; Duplicate entry 'b' for key 'k'; " => true,
            "Incorrect integer value: \\'a\\' for column 'n'; Duplicate entry 'b\\' for key 'k'; Truncated incorrect DOUBLE value: 'c'; " => true,
            'x" is out of range for type real; value "y ' => true,
            "DETAIL:  Key (\n" => false,
            "invalid input syntax for \n" => false,
            "invalid input value for enum \n" => false,
            // 64 bytes each, so the two-megabyte text does not end in a cut name, which is masked.
            // A name message in its own JSON string stays readable; a later quote of its depth masks it.
            '{"e":"ERROR:  \\"t\\" is a table"}, '.str_repeat(' ', 30) => false,
            '{"e":"ERROR:  \\\\\\"t\\\\\\" is a view\\"}, '.str_repeat(' ', 26) => false,
            "ERROR:  \"tb\" is a table\nHINT:  ".str_repeat('x', 32)."\n" => true,
            'ERROR:  "t" is not a table;     ' => true,
            'Token \\\\\\\\x; ' => false,
            // An even run of backslashes before a quote is no escaped quote: it opens nothing.
            'Token \\\\"x; ' => false,
            'invalid input syntax for type t: \\\\\\\\x; ' => false,
            'x\\\\\\" is out of range for type real; value \\\\\\"y ' => true,
            // Closed format values, each in its own JSON string, keep their patterns.
            '{"e":"invalid value \\"ab\\" for \\"MM\\""}, ' => true,
            '{"e":"argument \\"ab\\" of jsonpath item method .double() is invalid for type double precision"}, ' => true,
            'hour "13" is invalid for the 12-hour clock; ' => true,
        ];
        // Two megabytes: a scan that is quadratic without the JIT takes about 0.7 s for one.
        $texts = array_map(fn (string $unit): string => substr(str_repeat($unit, (int) ceil(2_097_152 / strlen($unit))), 0, 2_097_152), array_keys($units));
        foreach ([self::maskWithJit($texts), self::maskWithoutJit($texts)] as $runs) {
            foreach (array_values($units) as $index => $masked) {
                self::assertLessThan(1.0, $runs[$index]['seconds'], (string) $index);
                self::assertSame(PREG_NO_ERROR, $runs[$index]['error']);
                self::assertTrue($masked ? $runs[$index]['redacted'] : $runs[$index]['same'], (string) $index);
            }
        }
    }

    /**
     * Rejects: rebuilding masked query replacements by walking the chain for every entry.
     * Still passes: all 2,000 entries are formatted for storage with their SQL bindings hidden.
     */
    public function test_chain_recording_rejects_per_entry_chain_walks(): void
    {
        $exception = null;
        for ($index = 0; $index < 2000; $index++) {
            $exception = $index % 2 === 0
                ? new RuntimeException('ordinary diagnostic '.$index.' '.str_repeat('x', 32768), 0, $exception)
                : new QueryException('example', 'insert into notes values (?)', ['demo-secret-'.$index], $exception);
        }
        self::assertNotNull($exception);
        $start = hrtime(true);
        $columns = ExceptionText::columns($exception);
        $seconds = (hrtime(true) - $start) / 1_000_000_000;
        self::assertLessThan(1.0, $seconds, 'Recording 2,000 chained exceptions took '.$seconds.' seconds');
        self::assertSame(2000, substr_count($columns['exception'], "\nStack trace:\n"));
        self::assertStringNotContainsString('demo-secret', $columns['exception']);
    }

    private function record(Throwable $exception): stdClass
    {
        $uuid = (string) Str::uuid();
        $store = $this->app->make(JobStore::class);
        $store->observe(self::observation('push', $uuid, ['jobId' => 10]));
        $store->observe(self::observation('reserve', $uuid, ['jobId' => 10, 'attempt' => 1]));
        $result = $store->observe(self::observation('fail', $uuid, ['jobId' => 10, 'attempt' => 1, 'exception' => $exception]));
        self::assertTrue($result->applied);
        $row = $this->mirror()->table('orrery_jobs')->where('uuid', $uuid)->first();
        self::assertInstanceOf(stdClass::class, $row);

        return $row;
    }
}
