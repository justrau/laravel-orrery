<?php

declare(strict_types=1);

namespace Justrau\Orrery\Tests\Feature\Lifecycle;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Justrau\Orrery\Failures\DriverValues;
use Justrau\Orrery\Http\Projection\Redactor;
use Justrau\Orrery\Lifecycle\JobStore;
use Justrau\Orrery\Tests\Support\Fixtures\Lifecycle\BuildsObservations;
use Justrau\Orrery\Tests\TestCase;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;

/**
 * PostgreSQL 18's date formatting functions (to_date, to_timestamp), the time zone inputs, the jsonpath
 * item methods and the parameter checks quote the input value in shapes that the other driver forms do
 * not cover.
 */
final class PostgresFormatValuesTest extends TestCase
{
    use BuildsObservations;

    /**
     * The real query, its bindings, the driver message PostgreSQL 18 gives, and the masked message.
     *
     * @return array<string, array{string, list<string>, string, string}>
     */
    public static function formatMessages(): array
    {
        return [
            'no allowed value' => [
                'select to_date(?, ?)', ['tail_canary', 'Mon'],
                "SQLSTATE[22007]: Invalid datetime format: 7 ERROR:  invalid value \"tail_canary\" for \"Mon\"\nDETAIL:  The given value did not match any of the allowed values for this field.",
                "SQLSTATE[22007]: Invalid datetime format: 7 ERROR:  invalid value \"[redacted]\" for \"Mon\"\nDETAIL:  The given value did not match any of the allowed values for this field.",
            ],
            'not an integer' => [
                'select to_date(?, ?)', ['zq', 'MM'],
                "SQLSTATE[22007]: Invalid datetime format: 7 ERROR:  invalid value \"zq\" for \"MM\"\nDETAIL:  Value must be an integer.",
                "SQLSTATE[22007]: Invalid datetime format: 7 ERROR:  invalid value \"[redacted]\" for \"MM\"\nDETAIL:  Value must be an integer.",
            ],
            'partly an integer' => [
                'select to_date(?, ?)', ['1q2020', 'MMYYYY'],
                "SQLSTATE[22007]: Invalid datetime format: 7 ERROR:  invalid value \"1q\" for \"MM\"\nDETAIL:  Field requires 2 characters, but only 1 could be parsed.\nHINT:  If your source string is not fixed-width, try using the \"FM\" modifier.",
                "SQLSTATE[22007]: Invalid datetime format: 7 ERROR:  invalid value \"[redacted]\" for \"MM\"\nDETAIL:  Field requires 2 characters, but only 1 could be parsed.\nHINT:  If your source string is not fixed-width, try using the \"FM\" modifier.",
            ],
            'time zone abbreviation' => [
                'select to_timestamp(?, ?)', ['2020 tail_canary', 'YYYY TZ'],
                "SQLSTATE[22007]: Invalid datetime format: 7 ERROR:  invalid value \"tail_canary\" for \"TZ\"\nDETAIL:  Time zone abbreviation is not recognized.",
                "SQLSTATE[22007]: Invalid datetime format: 7 ERROR:  invalid value \"[redacted]\" for \"TZ\"\nDETAIL:  Time zone abbreviation is not recognized.",
            ],
            // The value is the rest of the input: with a space in it, it can hold a closer, so it runs to the end.
            'time zone abbreviation with a space' => [
                'select to_timestamp(?, ?)', ['2020 tail_canary 1', 'YYYY TZ'],
                "SQLSTATE[22007]: Invalid datetime format: 7 ERROR:  invalid value \"tail_canary 1\" for \"TZ\"\nDETAIL:  Time zone abbreviation is not recognized.",
                'SQLSTATE[22007]: Invalid datetime format: 7 ERROR:  invalid value "[redacted]',
            ],
            'year with a comma' => [
                'select to_date(?, ?)', ['tail_canary', 'Y,YYY'],
                'SQLSTATE[22007]: Invalid datetime format: 7 ERROR:  invalid value "tail_canary" for "Y,YYY"',
                'SQLSTATE[22007]: Invalid datetime format: 7 ERROR:  invalid value "[redacted]" for "Y,YYY"',
            ],
            '12-hour clock' => [
                'select to_timestamp(?, ?)', ['13', 'HH12'],
                "SQLSTATE[22007]: Invalid datetime format: 7 ERROR:  hour \"13\" is invalid for the 12-hour clock\nHINT:  Use the 24-hour clock, or give an hour between 1 and 12.",
                "SQLSTATE[22007]: Invalid datetime format: 7 ERROR:  hour \"[redacted]\" is invalid for the 12-hour clock\nHINT:  Use the 24-hour clock, or give an hour between 1 and 12.",
            ],
            'time zone name' => [
                'select timezone(?, now())', ['tail_canary'],
                'SQLSTATE[22023]: Invalid parameter value: 7 ERROR:  time zone "tail_canary" not recognized',
                'SQLSTATE[22023]: Invalid parameter value: 7 ERROR:  time zone "[redacted]',
            ],
            'time zone in a timestamp' => [
                'select cast(? as timestamptz)', ['2020-01-01 10:00 Tail/Canary'],
                "SQLSTATE[22023]: Invalid parameter value: 7 ERROR:  time zone \"tail/canary\" not recognized\nCONTEXT:  unnamed portal parameter \$1 = '...'",
                'SQLSTATE[22023]: Invalid parameter value: 7 ERROR:  time zone "[redacted]',
            ],
            'numeric time zone' => [
                'select make_timestamptz(2020, 1, 1, 0, 0, 0, ?)', ['+99'],
                'SQLSTATE[22023]: Invalid parameter value: 7 ERROR:  numeric time zone "+99" out of range',
                'SQLSTATE[22023]: Invalid parameter value: 7 ERROR:  numeric time zone "[redacted]',
            ],
            'interval time zone' => [
                'select timezone(cast(? as interval), now())', ['7 mons 3 days'],
                'SQLSTATE[22023]: Invalid parameter value: 7 ERROR:  interval time zone "7 mons 3 days" must not include months or days',
                'SQLSTATE[22023]: Invalid parameter value: 7 ERROR:  interval time zone "[redacted]',
            ],
            'jsonpath datetime' => [
                "select jsonb_path_query(cast(? as jsonb), '\$.datetime()')", ['"tail_canary"'],
                "SQLSTATE[22031]: <<Unknown error>>: 7 ERROR:  datetime format is not recognized: \"tail_canary\"\nHINT:  Use a datetime template argument to specify the input data format.",
                'SQLSTATE[22031]: <<Unknown error>>: 7 ERROR:  datetime format is not recognized: "[redacted]',
            ],
            'jsonpath double' => [
                "select jsonb_path_query(cast(? as jsonb), '\$.p.double()')", ['{"p":"tail_canary"}'],
                'SQLSTATE[22036]: <<Unknown error>>: 7 ERROR:  argument "tail_canary" of jsonpath item method .double() is invalid for type double precision',
                'SQLSTATE[22036]: <<Unknown error>>: 7 ERROR:  argument "[redacted]" of jsonpath item method .double() is invalid for type double precision',
            ],
            // The value is the row's JSON string: with a space in it, it can hold a closer, so it runs to the end.
            'jsonpath double with a space' => [
                "select jsonb_path_query(cast(? as jsonb), '\$.p.double()')", ['{"p":"tail canary"}'],
                'SQLSTATE[22036]: <<Unknown error>>: 7 ERROR:  argument "tail canary" of jsonpath item method .double() is invalid for type double precision',
                'SQLSTATE[22036]: <<Unknown error>>: 7 ERROR:  argument "[redacted]',
            ],
            'jsonpath bigint' => [
                "select jsonb_path_query(cast(? as jsonb), '\$.p.bigint()')", ['{"p":"tail_canary"}'],
                'SQLSTATE[22036]: <<Unknown error>>: 7 ERROR:  argument "tail_canary" of jsonpath item method .bigint() is invalid for type bigint',
                'SQLSTATE[22036]: <<Unknown error>>: 7 ERROR:  argument "[redacted]" of jsonpath item method .bigint() is invalid for type bigint',
            ],
            'jsonpath bigint number' => [
                "select jsonb_path_query(cast(? as jsonb), '\$.p.bigint()')", ['{"p":98765432109876543210}'],
                'SQLSTATE[22036]: <<Unknown error>>: 7 ERROR:  argument "98765432109876543210" of jsonpath item method .bigint() is invalid for type bigint',
                'SQLSTATE[22036]: <<Unknown error>>: 7 ERROR:  argument "[redacted]" of jsonpath item method .bigint() is invalid for type bigint',
            ],
            'jsonpath boolean' => [
                "select jsonb_path_query(cast(? as jsonb), '\$.p.boolean()')", ['{"p":"tail_canary"}'],
                'SQLSTATE[22036]: <<Unknown error>>: 7 ERROR:  argument "tail_canary" of jsonpath item method .boolean() is invalid for type boolean',
                'SQLSTATE[22036]: <<Unknown error>>: 7 ERROR:  argument "[redacted]" of jsonpath item method .boolean() is invalid for type boolean',
            ],
            'jsonpath decimal' => [
                "select jsonb_path_query(cast(? as jsonb), '\$.p.decimal()')", ['{"p":"tail_canary"}'],
                'SQLSTATE[22036]: <<Unknown error>>: 7 ERROR:  argument "tail_canary" of jsonpath item method .decimal() is invalid for type numeric',
                'SQLSTATE[22036]: <<Unknown error>>: 7 ERROR:  argument "[redacted]" of jsonpath item method .decimal() is invalid for type numeric',
            ],
            'jsonpath number' => [
                "select jsonb_path_query(cast(? as jsonb), '\$.p.number()')", ['{"p":"tail_canary"}'],
                'SQLSTATE[22036]: <<Unknown error>>: 7 ERROR:  argument "tail_canary" of jsonpath item method .number() is invalid for type numeric',
                'SQLSTATE[22036]: <<Unknown error>>: 7 ERROR:  argument "[redacted]" of jsonpath item method .number() is invalid for type numeric',
            ],
            'jsonpath integer' => [
                "select jsonb_path_query(cast(? as jsonb), '\$.p.integer()')", ['{"p":"tail_canary"}'],
                'SQLSTATE[22036]: <<Unknown error>>: 7 ERROR:  argument "tail_canary" of jsonpath item method .integer() is invalid for type integer',
                'SQLSTATE[22036]: <<Unknown error>>: 7 ERROR:  argument "[redacted]" of jsonpath item method .integer() is invalid for type integer',
            ],
            // The parameter name stays readable; the value runs to the end.
            'parameter value' => [
                "select set_config('TimeZone', ?, false)", ['tail_canary'],
                'SQLSTATE[22023]: Invalid parameter value: 7 ERROR:  invalid value for parameter "TimeZone": "tail_canary"',
                'SQLSTATE[22023]: Invalid parameter value: 7 ERROR:  invalid value for parameter "TimeZone": "[redacted]',
            ],
        ];
    }

    /**
     * Rejects: a test that pins invented text instead of what PostgreSQL 18 reports, and unmasked
     * values in the recorded message.
     * Still passes: any masking that gives the pinned output for the real driver text.
     *
     * @param  list<string>  $bindings
     */
    #[DataProvider('formatMessages')]
    public function test_real_postgres_messages_hide_the_input_value(string $sql, array $bindings, string $driver, string $masked): void
    {
        if ($this->testEnvironment()->driver !== 'pgsql') {
            self::markTestSkipped('The real messages need PostgreSQL: run it through bin/test pgsql.');
        }
        try {
            DB::connection()->select($sql, $bindings);
            self::fail('The query did not fail.');
        } catch (QueryException $exception) {
            $previous = $exception->getPrevious();
            self::assertInstanceOf(PDOException::class, $previous);
            self::assertSame($driver, $previous->getMessage());
            $row = $this->record($exception);
            self::assertStringStartsWith($masked, $row->exception_message);
            // The first binding is the input value; a second one is the format pattern, which stays readable.
            // Only the message before the connection suffix: a database name or port can hold the same digits.
            $message = explode(' (Connection: ', $row->exception_message, 2)[0];
            self::assertStringNotContainsString($bindings[0], $message);
        }
    }

    /**
     * Rejects: the input value of a format message left visible in storage, projection or JSON text,
     * and a format pattern hidden although the value before it is closed.
     * Still passes: an implementation that keeps the pattern only before these exact field lines and
     * hides it before any other field line.
     *
     * @param  list<string>  $bindings
     */
    #[DataProvider('formatMessages')]
    public function test_format_messages_hide_the_input_value(string $sql, array $bindings, string $driver, string $masked): void
    {
        self::assertSame($masked, DriverValues::redact($driver));
        $query = new QueryException('example', $sql, $bindings, new PDOException($driver));
        $row = $this->record($query);
        self::assertSame($masked.' (Connection: example, SQL: '.$sql.')', $row->exception_message);
        $shown = $this->app->make(Redactor::class)->text($query->getMessage());
        self::assertStringStartsWith($masked, $shown);
        // Every JSON depth gives the same output; a value that runs to the end hides the rest of the text.
        $plain = $driver;
        $expected = $masked;
        foreach ([1, 2] as $depth) {
            $plain = json_encode(['error' => $plain], JSON_THROW_ON_ERROR);
            $expected = json_encode(['error' => $expected], JSON_THROW_ON_ERROR);
            $shown = str_ends_with($masked, '[redacted]') ? substr($expected, 0, (int) strrpos($expected, '[redacted]') + 10) : $expected;
            self::assertSame($shown, DriverValues::redact($plain), (string) $depth);
        }
    }

    /**
     * Rejects: keeping text after a format value that can still be part of the value: a closer inside
     * the rest of a TZ or Y,YYY input, a name that is no format pattern, text after the pattern, a later
     * quote of the value's depth, a quote of another depth, a value with whitespace, a cut value; a
     * jsonpath method or type that PostgreSQL does not name; a parameter value, or a name that is no
     * identifier.
     * Still passes: keeping the pattern when a cut TZ value holds a false closer and then only a field
     * line without quotes (the real closer was cut off): no text check can tell that from a real message.
     */
    public function test_format_values_reject_closers_that_can_be_inside_the_value(): void
    {
        foreach ([
            'ERROR:  invalid value "tail_canary' => 'ERROR:  invalid value "[redacted]',
            'ERROR:  invalid value "tail_canary for "MM"' => 'ERROR:  invalid value "[redacted]',
            'ERROR:  invalid value "x tail_canary" for "MM"' => 'ERROR:  invalid value "[redacted]',
            'ERROR:  invalid value "tail_canary" for "secret"' => 'ERROR:  invalid value "[redacted]',
            'ERROR:  invalid value "tail_canary" for "MM" and more' => 'ERROR:  invalid value "[redacted]',
            'ERROR:  invalid value "tail_canary" for "MM"; x' => 'ERROR:  invalid value "[redacted]',
            'ERROR:  invalid value "tail_canary" for "MM". x' => 'ERROR:  invalid value "[redacted]',
            "ERROR:  invalid value \"x\" for \"MM\"\ntail_canary\" for \"TZ\"" => 'ERROR:  invalid value "[redacted]',
            "ERROR:  invalid value \"x\" for \"MM\"\nDETAIL:  tail_canary\" for \"TZ\"" => 'ERROR:  invalid value "[redacted]',
            "ERROR:  invalid value \"x\" for \"MM\"\nHINT:  If your source string is not fixed-width, try using the \"FM\" modifier.\nDETAIL:  tail_canary\" for \"TZ\"" => 'ERROR:  invalid value "[redacted]',
            'ERROR:  invalid value "x" for "MM" (Connection: tail_canary" for "TZ"' => 'ERROR:  invalid value "[redacted]',
            'ERROR:  invalid value \\"tail_canary" for \\"MM\\"' => 'ERROR:  invalid value \\"[redacted]',
            'ERROR:  invalid value \\"tail_canary\\\\\\" for \\"MM\\"' => 'ERROR:  invalid value \\"[redacted]',
            'ERROR:  invalid value "tail_canary\\" for "MM"' => 'ERROR:  invalid value "[redacted]',
            'ERROR:  invalid value \\"x\\" for "MM"' => 'ERROR:  invalid value \\"[redacted]',
            "ERROR:  invalid value \"tail_canary\tx\" for \"MM\"" => 'ERROR:  invalid value "[redacted]',
            // A depth that JSON encoding does not give compiles no pattern.
            'ERROR:  invalid value \\\\\\\\\\"x\\\\\\\\\\" for \\\\\\\\\\"MM\\\\\\\\\\"' => 'ERROR:  invalid value \\\\\\\\\\"[redacted]',
            // A quote in a later field line can close a TZ value that holds the message and the field line.
            "ERROR:  invalid value \"tail_canary\" for \"MM\"\nCONTEXT:  SQL function \"f\" statement 1" => 'ERROR:  invalid value "[redacted]',
            'ERROR:  argument "tail_canary' => 'ERROR:  argument "[redacted]',
            'ERROR:  argument "x tail_canary" of jsonpath item method .double() is invalid for type double precision' => 'ERROR:  argument "[redacted]',
            'ERROR:  argument "tail_canary" of jsonpath item method .secret() is invalid for type double precision' => 'ERROR:  argument "[redacted]',
            'ERROR:  argument "tail_canary" of jsonpath item method .double() is invalid for type secret' => 'ERROR:  argument "[redacted]',
            'ERROR:  argument "tail_canary" of jsonpath item method .double() is invalid for type double precision and more' => 'ERROR:  argument "[redacted]',
            "ERROR:  argument \"x\" of jsonpath item method .double() is invalid for type double precision\nDETAIL:  tail_canary\" of jsonpath item method .double() is invalid for type double precision" => 'ERROR:  argument "[redacted]',
            'ERROR:  argument \\"tail_canary" of jsonpath item method .double() is invalid for type double precision' => 'ERROR:  argument \\"[redacted]',
            // Other argument msgids quote a name: they are hidden too, as the value form cannot be told apart when cut.
            'ERROR:  argument "seed" must be a finite value' => 'ERROR:  argument "[redacted]',
            'ERROR:  invalid value for parameter "TimeZone": "tail_canary"' => 'ERROR:  invalid value for parameter "TimeZone": "[redacted]',
            "ERROR:  invalid value for parameter \"TimeZone\": \"tail_canary\"\nHINT:  x" => 'ERROR:  invalid value for parameter "TimeZone": "[redacted]',
            'ERROR:  invalid value for parameter "my.setting": 12345' => 'ERROR:  invalid value for parameter "my.setting": [redacted]',
            'ERROR:  invalid value for parameter \\"TimeZone\\": \\"tail_canary\\"' => 'ERROR:  invalid value for parameter \\"TimeZone\\": \\"[redacted]',
            // A parameter name that is no identifier, or a quote of another depth, hides the name too.
            'ERROR:  invalid value for parameter "tail canary": "x"' => 'ERROR:  invalid value for parameter "[redacted]',
            'ERROR:  invalid value for parameter "TimeZone"tail_canary' => 'ERROR:  invalid value for parameter "[redacted]',
            'ERROR:  invalid value for parameter \\"TimeZone": "tail_canary' => 'ERROR:  invalid value for parameter \\"[redacted]',
            'ERROR:  hour "13tail_canary' => 'ERROR:  hour "[redacted]',
            'ERROR:  hour "13" tail_canary' => 'ERROR:  hour "[redacted]',
            'ERROR:  hour \\"13" is invalid for the 12-hour clock' => 'ERROR:  hour \\"[redacted]',
            'ERROR:  time zone "tail_canary" appears to use leap seconds' => 'ERROR:  time zone "[redacted]',
            'ERROR:  date format is not recognized: \\"tail_canary\\"' => 'ERROR:  date format is not recognized: \\"[redacted]',
        ] as $text => $expected) {
            self::assertSame($expected, DriverValues::redact($text), $text);
        }
    }

    /**
     * Rejects: a closed value that hides its format pattern, or a pattern kept for only the first
     * of several messages, or only the first closed value of each form masked, or a format value
     * next to a MySQL value left visible.
     * Still passes: an implementation that hides the pattern when an escaped CRLF (\r\n written in
     * JSON) follows it.
     */
    public function test_closed_format_values_keep_the_pattern(): void
    {
        foreach ([
            'invalid value "tail_canary" for "MM"' => 'invalid value "[redacted]" for "MM"',
            'INVALID VALUE "TAIL_CANARY" FOR "MONTH"' => 'INVALID VALUE "[redacted]" FOR "MONTH"',
            'invalid value "" for "Y,YYY"' => 'invalid value "[redacted]" for "Y,YYY"',
            'invalid value "tail"canary" for "a.m."' => 'invalid value "[redacted]" for "a.m."',
            'hour "-7" is invalid for the 12-hour clock' => 'hour "[redacted]" is invalid for the 12-hour clock',
            'ARGUMENT "TAIL_CANARY" OF JSONPATH ITEM METHOD .INTEGER() IS INVALID FOR TYPE INTEGER' => 'ARGUMENT "[redacted]" OF JSONPATH ITEM METHOD .INTEGER() IS INVALID FOR TYPE INTEGER',
            '{"a":"argument \\"tail_canary\\" of jsonpath item method .number() is invalid for type numeric","b":"invalid value \\"tail_canary\\" for \\"MM\\""}' => '{"a":"argument \\"[redacted]\\" of jsonpath item method .number() is invalid for type numeric","b":"invalid value \\"[redacted]\\" for \\"MM\\""}',
            "ERROR:  invalid value \"tail_canary\" for \"MM\"\r\nDETAIL:  Value must be an integer.\r\n" => "ERROR:  invalid value \"[redacted]\" for \"MM\"\r\nDETAIL:  Value must be an integer.\r\n",
            '{"a":"invalid value \\"tail_canary\\" for \\"MM\\"","b":"hour \\"13\\" is invalid for the 12-hour clock"}' => '{"a":"invalid value \\"[redacted]\\" for \\"MM\\"","b":"hour \\"[redacted]\\" is invalid for the 12-hour clock"}',
            "Duplicate entry 'tail_canary' for key 'k'; invalid value \"tail_canary\" for \"DD\"" => "Duplicate entry '[redacted]' for key 'k'; invalid value \"[redacted]\" for \"DD\"",
            "invalid value \"tail_canary\" for \"DD\" (Connection: x); Duplicate entry 'tail_canary' for key 'k'" => "invalid value \"[redacted]\" for \"DD\" (Connection: x); Duplicate entry '[redacted]' for key 'k'",
            '{"a":"invalid value \\"a\\" for \\"MM\\"","b":"Token \\"tail_canary\\" is invalid."}' => '{"a":"invalid value \\"[redacted]\\" for \\"MM\\"","b":"Token \\"[redacted]',
            // A second message of the same form is scanned too, not only the first.
            '{"a":"invalid value \\"a\\" for \\"MM\\"","b":"invalid value \\"tail_canary\\" for \\"DD\\""}' => '{"a":"invalid value \\"[redacted]\\" for \\"MM\\"","b":"invalid value \\"[redacted]\\" for \\"DD\\""}',
            '{"a":"argument \\"a\\" of jsonpath item method .double() is invalid for type double precision","b":"argument \\"tail_canary\\" of jsonpath item method .bigint() is invalid for type bigint"}' => '{"a":"argument \\"[redacted]\\" of jsonpath item method .double() is invalid for type double precision","b":"argument \\"[redacted]\\" of jsonpath item method .bigint() is invalid for type bigint"}',
        ] as $text => $expected) {
            self::assertSame($expected, DriverValues::redact($text), $text);
        }
    }

    private function record(\Throwable $exception): stdClass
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
