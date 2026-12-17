<?php

namespace Justrau\Orrery\Http\Projection;

use Generator;
use Illuminate\Container\Container;
use Justrau\Orrery\Failures\DriverValues;
use Justrau\Orrery\Lifecycle\ExceptionText;
use Justrau\Orrery\Runtime\Watcher;
use RuntimeException;
use stdClass;
use Throwable;

/**
 * The redaction of job data.
 *
 * A singleton. Its compiled rules are instance state, cached by a hash of
 * the `orrery.redact` configuration, which it reads from the running
 * container at each use: an Octane request with another configuration
 * recompiles.
 *
 * The configuration: `keys` and `patterns` add to the
 * built-in lists; `defaults` set to false removes the built-in lists (a
 * missing `defaults` or a missing `redact` means true). No callback.
 *
 * - **Key rules.** A key is split into segments at `_`, `-`, `.`, spaces
 *   and camelCase boundaries, lower-cased. It matches an entry when its
 *   trailing segments equal the entry's segments (`stripe_api_key` and
 *   `apiKey` match `api_key`), or when any of its segments equals a strong
 *   entry (STRONG: `db_password`, `apiToken`, `aws_secret_access_key`
 *   match; `classname` and `tokens_count` do not). Before the split, a
 *   URL-encoded key is decoded (`api%5Fkey`), a letter and a digit are
 *   split, and trailing number segments are dropped (`password2`,
 *   `apiKey2`). They apply to array
 *   keys, logical property names, and header records (a record with `name`
 *   or `key` and `value` whose name matches redacts `value`). The value
 *   becomes REDACTED, whatever its type.
 * - **Stored frame arguments** (text() with $trace): a stored trace first
 *   loses the frame arguments that a trace stored before 0.5.1 can hold
 *   (ExceptionText::withoutStoredArguments()), so no later step reads them.
 * - **Serialized PHP** (text()), on every string of job data, first and
 *   whatever the configuration: each fragment of serialized PHP (an
 *   object, a custom-serialized object or an array) becomes REDACTED, from
 *   its start to its matching `}`; a string alone (`s:<n>:"…";`) through
 *   the `";` at its declared length. Its string lengths are followed, raw or
 *   JSON-escaped once, so a `}` inside a string never ends it. A fragment
 *   that cannot be measured fails closed (serialized()): an object or array
 *   that does not end where its lengths and braces say, or that is escaped
 *   two or more levels, is redacted to the end of the text; a string alone
 *   that is cut, has a wrong length, or is escaped two or more levels (a
 *   payload JSON-encoded twice) is redacted to the end of the string value
 *   that holds it when its quote is JSON-escaped (an odd run of
 *   backslashes before it) and no bare quote falls inside its declared
 *   length, else to the end of the text.
 * - **Pattern rules** (text()), on every string of job data, whole: the
 *   built-in bearer token, URL password (also without a user and with
 *   JSON-escaped slashes) and webhook URLs of known hosts (defaults only);
 *   pairs whose key matches the key rules (whenever a key entry exists):
 *   `key=value` (also `--key=value` and a URL query parameter),
 *   `key: value`, `"key": "value"` and its JSON-escaped form, PHP's
 *   `'key' => 'value'` and print_r's `[key] => value` (hiddenRanges()),
 *   also with line breaks between a quoted key and its value; var_dump()
 *   output (`["key"]=>` and Xdebug's `'key' =>` and `public $key =>`,
 *   the typed value on the next line); Symfony dumps (`b"…"` and
 *   multi-line `"""` strings, `array:<n> [` and `<class> {#<id>` blocks);
 *   then each configured pattern, a complete PCRE with delimiters and
 *   flags, whose whole match becomes REDACTED. Every built-in pattern runs
 *   in linear time: each run of labels is bounded and anchored, and the
 *   unbounded runs are possessive.
 * - **The 0.5.6 floor.** After the steps that 0.5.6 and this release
 *   share, text() runs 0.5.6's pairs, encoded pairs and the configured
 *   patterns (PairScanFloor) and this release's as two pipelines, and
 *   hides the union of their bytes (hiddenBytes()): no text is hidden less
 *   than in 0.5.6.
 * - **Failing closed.** A preg_* error or any Throwable on a value replaces
 *   that value with FAILED, and is reported through Watcher::report() with
 *   the step and the exception class only. An invalid configured rule
 *   makes text(), tree() and assertValid() throw RedactionConfigInvalid,
 *   which names only the rule's position; status() lists every invalid
 *   position for /api/health.
 *
 * Not final: the projection tests replace it with a throwing one.
 */
class Redactor
{
    public const REDACTED = '[redacted]';

    public const FAILED = '[redaction failed]';

    /**
     * The largest integer that a browser's JSON parser keeps exact (2^53 − 1). The tree sends an integer
     * beyond ±EXACT_INTEGER as {"integer": "<decimal digits>"}, a value and an array key alike.
     */
    public const EXACT_INTEGER = 9007199254740991;

    /** The single-segment entries that match any segment of a key. */
    public const STRONG = ['password', 'passwd', 'pwd', 'secret', 'token'];

    /** The other built-in entries, matched by the trailing segments of a key. */
    public const KEYS = [
        'password_confirmation', 'client_secret', 'access_token', 'refresh_token', 'api_key', 'apikey',
        'access_key', 'secret_key', 'private_key', 'authorization', 'proxy_authorization', 'x_api_key',
        'cookie', 'set_cookie', 'credit_card', 'card_number', 'cvv', 'cvc', 'ssn', 'signature', 'webhook_url',
    ];

    private const BEARER = '~Bearer\s+[A-Za-z0-9._\~+/=-]+~i';

    /**
     * The user and password of a URL; group 1 keeps the scheme's `://`, also JSON-escaped (`:\/\/`), and the
     * user may be empty. The password runs to the last `@` before a space, a slash or a backslash, so an
     * unencoded `@` in it (`root:P@ssw0rd@db`) is redacted whole; a part after an `@` holds no
     * quote and no comma, so the next value of a JSON or CSV text is never taken for a password. Every
     * part is possessive and stops at a slash, so the scan stays linear.
     */
    private const URL_PASSWORD = '~(:(?:\\\\?/){2})[^/\s:@\\\\]*+:[^@\s/\\\\]*+(?:@[^@\s/\\\\"\',]*+(?=@))*+@~u';

    /** Webhook URLs of known hosts; group 1 keeps the host and the fixed path, the rest is redacted. JSON-escaped slashes are allowed. */
    private const WEBHOOK = '~((?:https?:\\\\?/\\\\?/)?(?:hooks\.slack\.com\\\\?/(?:services|workflows|triggers)|(?:(?<![a-z0-9-])[a-z0-9-]{1,63}\.)?discord(?:app)?\.com\\\\?/api\\\\?/webhooks|outlook\.office\.com\\\\?/webhook|(?<![a-z0-9-])[a-z0-9-]{1,63}\.webhook\.office\.com))\\\\?/[^\s"\'<>]*+~i';

    /**
     * A key: after a non-key character or a JSON-escaped line break (`\n`,
     * `\r`, `\t`), an optional (escaped) quote, `[` or var_dump()'s `["`, up
     * to two dashes (`--key`), the key (URL-encoded allowed), and the quote,
     * `]` or var_dump()'s `"]` (also `":protected]` and
     * `":"<class>":private]`).
     */
    private const PAIR_KEY = '(?:(?<![A-Za-z0-9_.\-%\\\\])|(?<=\\\\[nrt]))(\[\\\\*+"|\\\\*["\']|\[)?-{0,2}([A-Za-z_%][A-Za-z0-9_.\-%]{0,127})(\\\\*+"(?::protected|:\\\\*+"[^"\r\n]{1,4096}+":private)?\]|\\\\*["\']|\])?';

    /** A key and its separator on the same line: `=>`, `=` or `:`. */
    private const PAIR = '/'.self::PAIR_KEY.'[ \t]*(=>|[=:])[ \t]*/';

    /** Whitespace with line breaks, real or escaped (`\n`, `\r` and `\t` as a letter after backslashes). Possessive, so linear. */
    private const GAP = '(?:[ \t\r\n]++|\\\\++[nrt])*+';

    /**
     * PAIR, where a line break (GAP) may also stand between a closing quote
     * and `=>` or `:`, but only when a quote, a bracket or a number follows
     * the separator: a quoted word at the end of a line never joins a next
     * line of plain text (`: see the log`, `=====`).
     */
    private const JOINED_PAIR = '/'.self::PAIR_KEY.'(?|[ \t]*+(=>|[=:])|(?<=["\'])'.self::GAP.'(=>|:)(?='.self::GAP.'(?:\\\\*+["\']|[\[{0-9-])))[ \t]*+/';

    /** A line break after a closing quote, or after a closing quote and a separator: without one, no pair is joined over a line. */
    private const JOINED = '/["\'][ \t]*+(?:(?:=>|[=:])[ \t]*+)?(?:[\r\n]|\\\\++[nrt])/';

    /**
     * A pair inside a percent-encoded value (`%3Fpassword%3Dsecret%26…`):
     * after `%3F`, `%26`, a JSON-escaped line break (`\n`, `\r`, `\t`) or a
     * character that is neither a key character nor a backslash (as
     * PAIR_KEY), the key, `%3D`, and the
     * value up to `%26` or a VALUE_END character. Possessive, so linear.
     */
    private const ENCODED_PAIR = '/(?:(?<![A-Za-z0-9_.\-%\\\\])|(?<=%3[Ff]|%26)|(?<=\\\\[nrt]))([A-Za-z_][A-Za-z0-9_.\-]{0,127})%3[Dd]((?:[^\s&,;"\'<>)}\]%]++|%(?!26))*+)/';

    /**
     * The start of a print_r block at the offset: `Array`, `<Class> Object`
     * or `<Enum> Enum` (`Enum:string`), trailing spaces, a line break, the
     * indentation of the `(` line (group 1), and `(`.
     */
    private const PRINT_R_BLOCK = '/(*NO_START_OPT)\G[ \t]*+(?:Array|[A-Za-z_\\\\][A-Za-z0-9_\\\\]*+ (?:Object|Enum(?::[a-z]++)?))[ \t]*+\r?\n([ \t]*+)\(/';

    /**
     * The start of serialized PHP in free text (an exception message that
     * quotes a job payload): an object `O:<n>:"`, a custom-serialized object
     * `C:<n>:"`, a string `s:<n>:"` (the quote also escaped: `O:<n>:\"`) or
     * an array `a:<n>:{`, after a non-name character or a JSON-escaped line
     * break. Group 1 holds the backslashes before the quote.
     */
    private const SERIALIZED = '/(?:(?<![A-Za-z0-9_])|(?<=\\\\[nrt]))(?:[OCs]:\d{1,10}:(\\\\*+)"|a:\d{1,10}:\{)/';

    /**
     * A serialized token with a byte length and a quoted value at the offset: group 1 its type, group 2 the length, group 3
     * the backslashes before the quote. Without PCRE's start optimizations: with them, each call searched the rest of the
     * text for the `"`, which made a fragment with a token at each byte cost quadratic time.
     */
    private const SERIALIZED_STRING = '/(*NO_START_OPT)\G([sOCE]):(\d{1,10}):(\\\\*+)"/';

    /**
     * The start of a var_dump() value at the offset: a string `string(<n>) "` (group 1 its byte length,
     * group 2 the backslashes before the quote), an array that opens a block (`array(<n>) {`) or the start
     * of an object (`object(`, also `lazy ghost` and `lazy proxy`, and Xdebug's `class `; group 3 holds
     * any of them), or a value on one line (`int(…)`, `float(…)`, `bool(…)`, `enum(…)`, `NULL`, a resource,
     * a recursion).
     */
    private const VAR_DUMP = '/(*NO_START_OPT)\G(?:string\((\d{1,10})\) (\\\\*+)"|(array\(\d{1,10}\) \{|(?:lazy (?:ghost|proxy) )?object\(|class (?=[^\s#]))|(?:int|float|bool|enum|uninitialized)\([^()\r\n]{0,255}+\)|NULL|\*RECURSION\*|resource\(\d{1,10}\) of type \([^()\r\n]{0,64}+\))/';

    /**
     * The header of a Symfony dump's array (`array:<n> [`, group 1 the `[`) or object (`<class> {#<id>`, a
     * class name of at most 255 bytes, so the check at each key stays cheap) at the offset, at the end of its
     * line: trailing spaces and the line break, real or escaped (group 2).
     */
    private const SYMFONY_BLOCK = '/(*NO_START_OPT)\G(?:array:\d{1,10} (\[)|[^\s{}\[\]]{1,255}+ \{#\d{1,10})[ \t]*+(\r?\n|\\\\++n)/';

    /** A key line of a var_dump() block after its indentation: `[…]=>`, Xdebug's `'…' =>`, `[0] =>` or `protected $name =>`. */
    private const DUMP_KEY_LINE = '/\A(?:\[.*\]|\'.*\'|(?:public|protected|private) \S.*) ?=>\z/s';

    /** The rest of a YAML key's line that opens a block scalar: `|` or `>`, an indicator, and an optional comment. */
    private const YAML_BLOCK = '/\A[|>][0-9+-]{0,2}[ \t]*(?:#.*)?\z/';

    /** An unquoted value that is one of these authorization schemes also covers the next token. */
    private const SCHEMES = ['basic', 'bearer', 'digest', 'token', 'negotiate', 'ntlm'];

    /** The characters that end an unquoted value after `=` or after a quoted key. */
    private const VALUE_END = " \t\r\n&,;\"'<>)}]";

    /** The characters of VALUE_END that do not end a value at its first byte (writtenValue()). */
    private const LEADING_END = '&,;<>)}]';

    private const MEMO = 4096;

    /** What skipString() returns at a quote that is not escaped inside a JSON-escaped string's declared length. */
    private const BARE_QUOTE = -1;

    private ?string $hash = null;

    /** @var array{defaults: bool, entries: list<list<string>>, patterns: list<string>, errors: list<string>}|null */
    private ?array $rules = null;

    /** @var array<string, bool> */
    private array $memo = [];

    /**
     * @throws RedactionConfigInvalid
     */
    public function assertValid(): void
    {
        $this->valid();
    }

    /**
     * The state of the configuration for /api/health: each invalid rule's
     * position, never its text.
     *
     * @return array{valid: bool, errors: list<array{field: string}>}
     */
    public function status(): array
    {
        $errors = $this->compiled()['errors'];

        return ['valid' => $errors === [], 'errors' => array_map(static fn (string $field): array => ['field' => $field], $errors)];
    }

    /**
     * Whether a key matches the key rules.
     *
     * @param  int|string|array<array-key, mixed>  $key
     *
     * @throws RedactionConfigInvalid
     */
    public function matchesKey(int|string|array $key): bool
    {
        if (! is_string($key) || $key === '') {
            return false;
        }

        $this->valid();

        return $this->keyMatches($key);
    }

    /**
     * The pattern rules over one string.
     *
     * @throws RedactionConfigInvalid
     */
    public function text(string $text, bool $trace = false): string
    {
        $rules = $this->valid();

        try {
            return $this->apply($text, $rules, $trace);
        } catch (Throwable $error) {
            $this->failed('text', $error);

            return self::FAILED;
        }
    }

    /**
     * A redacted copy of a tree as plain JSON data: strings through the
     * pattern rules, records and parsed nodes through the key rules.
     * stdClass stays an object, so `{}` stays `{}`. An integer beyond
     * ±EXACT_INTEGER becomes {"integer": "<digits>"} (exactInteger()).
     *
     * @throws RedactionConfigInvalid
     */
    public function tree(mixed $value): mixed
    {
        $rules = $this->valid();

        return $this->node($value, $rules);
    }

    /**
     * @return array{defaults: bool, entries: list<list<string>>, patterns: list<string>, errors: list<string>}
     *
     * @throws RedactionConfigInvalid
     */
    private function valid(): array
    {
        $rules = $this->compiled();

        if ($rules['errors'] !== []) {
            throw new RedactionConfigInvalid($rules['errors'][0]);
        }

        return $rules;
    }

    /**
     * @return array{defaults: bool, entries: list<list<string>>, patterns: list<string>, errors: list<string>}
     */
    private function compiled(): array
    {
        $config = Container::getInstance()->make('config')->get('orrery.redact');

        try {
            $hash = hash('sha256', serialize($config));
        } catch (Throwable) {
            $hash = null;
        }

        if ($hash === null || $hash !== $this->hash || $this->rules === null) {
            $this->rules = self::compile($config);
            $this->hash = $hash;
            $this->memo = [];
        }

        return $this->rules;
    }

    /**
     * @return array{defaults: bool, entries: list<list<string>>, patterns: list<string>, errors: list<string>}
     */
    private static function compile(mixed $config): array
    {
        $config ??= [];

        if (! is_array($config)) {
            return ['defaults' => true, 'entries' => [], 'patterns' => [], 'errors' => ['orrery.redact']];
        }

        $defaults = ($config['defaults'] ?? true) !== false;
        $errors = [];
        $entries = [];
        $patterns = [];
        $keys = $config['keys'] ?? [];

        if ($defaults) {
            foreach ([...self::STRONG, ...self::KEYS] as $key) {
                $entries[] = self::segments($key);
            }
        }

        if (! is_array($keys)) {
            $errors[] = 'orrery.redact.keys';
        } else {
            foreach ($keys as $index => $key) {
                $segments = is_string($key) ? self::segments($key) : [];

                if ($segments === []) {
                    $errors[] = "orrery.redact.keys.{$index}";
                } else {
                    $entries[] = $segments;
                }
            }
        }

        $configured = $config['patterns'] ?? [];

        if (! is_array($configured)) {
            $errors[] = 'orrery.redact.patterns';
        } else {
            foreach ($configured as $index => $pattern) {
                if (! is_string($pattern) || $pattern === '' || ! self::validPattern($pattern)) {
                    $errors[] = "orrery.redact.patterns.{$index}";
                } else {
                    $patterns[] = $pattern;
                }
            }
        }

        return ['defaults' => $defaults, 'entries' => $entries, 'patterns' => $patterns, 'errors' => $errors];
    }

    private static function validPattern(string $pattern): bool
    {
        set_error_handler(static fn (): bool => true);

        try {
            return preg_match($pattern, '') !== false;
        } catch (Throwable) {
            return false;
        } finally {
            restore_error_handler();
        }
    }

    /**
     * @return list<string>
     */
    private static function segments(string $key): array
    {
        // Fixed-width lookarounds, so a long run of capitals costs linear time; `([A-Z]+)([A-Z][a-z])` backtracked over it at every position.
        $spaced = preg_replace(['/(?<=[A-Z])(?=[A-Z][a-z])/', '/([a-z0-9])([A-Z])/', '/([A-Za-z])([0-9])/', '/([0-9])([A-Za-z])/'], [' ', '$1 $2', '$1 $2', '$1 $2'], $key) ?? $key;
        $segments = preg_split('/[_\-.\s]+/', strtolower($spaced), -1, PREG_SPLIT_NO_EMPTY);

        if ($segments === false) {
            return [];
        }

        // `password2`, `apiKey2`: a trailing number is not part of the name.
        while (count($segments) > 1 && ctype_digit((string) end($segments))) {
            array_pop($segments);
        }

        return $segments;
    }

    private function keyMatches(string $key): bool
    {
        if (array_key_exists($key, $this->memo)) {
            return $this->memo[$key];
        }

        $rules = $this->rules ?? $this->compiled();
        $segments = self::segments(str_contains($key, '%') ? rawurldecode($key) : $key);
        $matches = false;

        if ($rules['defaults'] && array_intersect($segments, self::STRONG) !== []) {
            $matches = true;
        } else {
            foreach ($rules['entries'] as $entry) {
                if (count($segments) >= count($entry) && array_slice($segments, -count($entry)) === $entry) {
                    $matches = true;
                    break;
                }
            }
        }

        if (strlen($key) <= 256) {
            if (count($this->memo) >= self::MEMO) {
                $this->memo = [];
            }

            $this->memo[$key] = $matches;
        }

        return $matches;
    }

    /**
     * @param  array{defaults: bool, entries: list<list<string>>, patterns: list<string>, errors: list<string>}  $rules
     */
    private function apply(string $text, array $rules, bool $trace = false): string
    {
        $text = $this->shared($text, $rules, $trace);

        if ($rules['entries'] === [] && $rules['patterns'] === []) {
            return $text;
        }

        return RedactedText::render($text, $this->hiddenBytes($text, $rules));
    }

    /**
     * The steps that 0.5.6 and this release share, whose code is the same:
     * stored frame arguments, serialized PHP, SQL tails, driver values and,
     * with the defaults, the bearer, URL password and webhook patterns.
     *
     * @param  array{defaults: bool, entries: list<list<string>>, patterns: list<string>, errors: list<string>}  $rules
     */
    private function shared(string $text, array $rules, bool $trace): string
    {
        if ($trace) {
            // A trace stored before 0.5.1 can hold frame arguments. Remove them before any transform reads
            // the text: an argument cut at its length limit can open a serialized fragment that never
            // closes, and that fragment would be redacted over the later frames and exceptions.
            $text = ExceptionText::withoutStoredArguments($text);
        }
        $text = self::serialized($text);
        // Preserve serialized lengths first; bindings may contain driver closing phrases.
        $text = $trace ? ExceptionText::mapTraceMessages($text, ExceptionText::queryTail(...)) : ExceptionText::queryTail($text);
        $text = $trace ? ExceptionText::mapTraceMessages($text, DriverValues::redact(...)) : DriverValues::redact($text);

        if ($rules['defaults']) {
            $text = self::replace(self::BEARER, 'Bearer '.self::REDACTED, $text);
            $text = self::replace(self::URL_PASSWORD, '$1'.self::REDACTED.'@', $text);
            $text = self::replace(self::WEBHOOK, '$1/'.self::REDACTED, $text);
        }

        return $text;
    }

    /**
     * The bytes of $text (after shared()) that the rest of the steps hide:
     * the union of what 0.5.6's steps hide and what this release's steps
     * hide, each run as its own pipeline (pipeline()), sorted and merged. So
     * no text is ever hidden less than in 0.5.6, also where a range that only
     * this release hides would cut off the start of a later encoded pair or
     * configured pattern. Each range is one int (RedactedText::range()).
     * Without patterns and without `%3d` in $text, no step after the pairs
     * can read their text, so the pair ranges of both are the hidden bytes.
     *
     * @param  array{defaults: bool, entries: list<list<string>>, patterns: list<string>, errors: list<string>}  $rules
     * @return list<int>
     */
    private function hiddenBytes(string $text, array $rules): array
    {
        if ($rules['patterns'] === [] && stripos($text, '%3d') === false) {
            // No later step can read the text the pairs print (their markers hold no `%3d`): the pair ranges are the
            // hidden bytes, with no map. apply() never calls this without key entries and without patterns.
            return RedactedText::union($this->floorRanges($text), $this->hiddenRanges($text));
        }

        $floor = RedactedText::merged($this->pipeline($text, $rules, true)->hidden());

        return RedactedText::union($floor, RedactedText::merged($this->pipeline($text, $rules, false)->hidden()));
    }

    /**
     * The steps after shared(), in their order: the pairs, the encoded pairs
     * and each configured pattern, each on the text the step before printed.
     * With $floor, 0.5.6's code (PairScanFloor's scan and encoded pair
     * pattern), else this release's (pairRanges(), ENCODED_PAIR): its text,
     * as the steps printed it, and the bytes of $text that its markers stand
     * for (RedactedText).
     *
     * @param  array{defaults: bool, entries: list<list<string>>, patterns: list<string>, errors: list<string>}  $rules
     */
    private function pipeline(string $text, array $rules, bool $floor): RedactedText
    {
        $redacted = new RedactedText($text);

        if ($rules['entries'] !== []) {
            $redacted->replace(RedactedText::packed($floor ? $this->floorRanges($text) : $this->hiddenRanges($text)));
            $redacted->replace($this->encodedSpans($redacted->text(), $floor ? PairScanFloor::ENCODED_PAIR : self::ENCODED_PAIR), '%3D');
        }

        foreach ($rules['patterns'] as $pattern) {
            $redacted->replace(self::patternSpans($pattern, $redacted->text()));
        }

        return $redacted;
    }

    /**
     * The spans (RedactedText::range(), packed: RedactedText::packed()) of the
     * matches of $pattern, as preg_replace() replaces them:
     * preg_replace_callback() finds them the same way, also the empty ones,
     * and keeps no list of matches.
     */
    private static function patternSpans(string $pattern, string $text): string
    {
        $spans = '';
        $replaced = preg_replace_callback($pattern, static function (array $match) use (&$spans): string {
            $spans .= pack('q', RedactedText::range((int) $match[0][1], (int) $match[0][1] + strlen($match[0][0])));

            return '';
        }, $text, -1, $count, PREG_OFFSET_CAPTURE);

        if ($replaced === null || preg_last_error() !== PREG_NO_ERROR) {
            throw new RuntimeException('A redaction pattern failed.');
        }

        return $spans;
    }

    /**
     * Each fragment of serialized PHP (SERIALIZED) becomes REDACTED, from
     * its start to its end (serializedEnd()), or to the end of the text when
     * it has none. A string alone (`s:<n>:"…";`) ends after the `";` at its
     * declared length (serializedStringEnd()); when it does not (cut, a wrong
     * length, or escaped two or more levels), it is redacted to the end of
     * the string value that holds it when its quote is JSON-escaped (an odd
     * run of backslashes; enclosingStringEnd()), else to the end of the
     * text. A job
     * payload inside an exception text (Laravel writes a failed insert's
     * bindings into the message) never reaches the browser.
     */
    private static function serialized(string $text): string
    {
        $length = strlen($text);
        $redacted = '';
        $cursor = 0;
        $offset = 0;

        while ($offset < $length) {
            $found = preg_match(self::SERIALIZED, $text, $match, PREG_OFFSET_CAPTURE, $offset);

            if ($found === false) {
                throw new RuntimeException('The serialized pattern failed.');
            }

            if ($found === 0) {
                break;
            }

            $start = $match[0][1];

            if ($text[$start] === 's') {
                // A string alone (a cache value in a failed upsert) ends after the `";` at its declared length.
                // Escaped two or more levels, cut, or of a wrong length (null), it cannot be measured, so it fails
                // closed: to the end of the string value that holds it when its quote is JSON-escaped (an odd run
                // of backslashes before it), else to the end of the text. An even run (raw, or var_export() of a
                // JSON line, whose quotes stay unescaped) has no string value that a secret's quote cannot end.
                // A bare quote inside its declared length: the string value that holds it may end there while the
                // secret goes on, so it is redacted to the end of the text too.
                $end = self::serializedStringEnd($text, $start, $length)
                    ?? (strlen($match[1][0] ?? '') % 2 === 0 ? $length : self::enclosingStringEnd($text, $start + strlen($match[0][0]), $length));
                $end = $end === self::BARE_QUOTE ? $length : $end;
            } else {
                $end = self::serializedEnd($text, $start, $length) ?? $length;
            }

            $redacted .= substr($text, $cursor, $start - $cursor).self::REDACTED;
            $cursor = $offset = $end;
        }

        return $redacted === '' ? $text : $redacted.substr($text, $cursor);
    }

    /**
     * The offset of the quote that ends the outermost string value around
     * $from: the first quote after it with an even run of backslashes before
     * it (none, or escaped backslashes), which no quote of a deeper escaping
     * level has. The end of the text when there is none. The escaped
     * backslashes before that quote are part of the string and are redacted
     * with it. Each backslash is counted once: linear.
     */
    private static function enclosingStringEnd(string $text, int $from, int $length): int
    {
        $search = $from;

        while (($position = strpos($text, '"', $search)) !== false) {
            $run = 0;

            while ($position - $run - 1 >= $from && $text[$position - $run - 1] === '\\') {
                $run++;
            }

            if ($run % 2 === 0) {
                return $position;
            }

            $search = $position + 1;
        }

        return $length;
    }

    /**
     * The offset after the serialized string that starts at $start (`s:<n>:"`,
     * raw or JSON-escaped once), through its closing quote and `;`. Null when
     * the quote and `;` are not at its declared byte length; BARE_QUOTE when
     * a quote that is not escaped comes first (skipString()).
     */
    private static function serializedStringEnd(string $text, int $start, int $length): ?int
    {
        if (preg_match(self::SERIALIZED_STRING, $text, $token, 0, $start) !== 1) {
            return null;
        }

        $level = $token[3];
        $after = self::skipString($text, $start + strlen($token[0]), (int) $token[2], strlen($level), $length);

        if ($after === self::BARE_QUOTE) {
            return self::BARE_QUOTE;
        }

        if ($after === null || substr($text, $after, strlen($level) + 2) !== $level.'";') {
            return null;
        }

        return $after + strlen($level) + 2;
    }

    /**
     * The offset after the serialized value that starts at $start: after
     * the `}` that closes its first `{` (or, for a custom-serialized object
     * at the top, after its data). Strings are skipped by their byte length
     * (skipString()), so their content never counts as a brace. Null when
     * the value does not end so: a length that does not fit, an escaping
     * deeper than one JSON level, or a text that ends first.
     */
    private static function serializedEnd(string $text, int $start, int $length): ?int
    {
        $depth = 0;
        $at = $start;

        while ($at < $length) {
            $char = $text[$at];

            if ($char === '{' || $char === '}') {
                $depth += $char === '{' ? 1 : -1;
                $at++;

                if ($depth <= 0) {
                    return $depth === 0 ? $at : null;
                }

                continue;
            }

            if (! str_contains('sOCE', $char) || preg_match(self::SERIALIZED_STRING, $text, $token, 0, $at) !== 1) {
                $at++;

                continue;
            }

            $level = $token[3];
            $after = self::skipString($text, $at + strlen($token[0]), (int) $token[2], strlen($level), $length);

            if ($after === null || $after === self::BARE_QUOTE || substr($text, $after, strlen($level) + 1) !== $level.'"') {
                return null;
            }

            $at = $after + strlen($level) + 1;

            // A custom-serialized object: its data is `:<n>:{` and n bytes of any text, then `}`.
            if ($token[1] === 'C' && preg_match('/\G:(\d{1,10}):\{/', $text, $data, 0, $at) === 1) {
                $inner = self::skipString($text, $at + strlen($data[0]), (int) $data[1], strlen($level), $length);

                if ($inner === null || $inner === self::BARE_QUOTE || ($text[$inner] ?? '') !== '}') {
                    return null;
                }

                $at = $inner + 1;

                if ($depth === 0) {
                    return $at;
                }
            }
        }

        return null;
    }

    /**
     * The offset after $bytes bytes of string content from $from: raw
     * ($level 0), or JSON-escaped once ($level 1: `\x` is one byte, `\uXXXX`
     * the bytes of its UTF-8 form, a surrogate pair four). Null for a deeper
     * escaping, a text that ends first, or a length that ends inside an
     * escape. BARE_QUOTE at level 1 when a quote that is not escaped comes
     * before the length is used up: the JSON string that holds the content
     * may end there, or the secret may hold that quote, so the caller
     * redacts to the end of the text. That stop keeps each skip inside its
     * string, so many openers with long lengths cost linear time.
     */
    private static function skipString(string $text, int $from, int $bytes, int $level, int $length): ?int
    {
        if ($level === 0) {
            return $from + $bytes <= $length ? $from + $bytes : null;
        }

        if ($level !== 1) {
            return null;
        }

        $at = $from;
        $count = 0;

        while ($count < $bytes) {
            if ($at >= $length) {
                return null;
            }

            if ($text[$at] === '"') {
                return self::BARE_QUOTE;
            }

            if ($text[$at] !== '\\') {
                $at++;
                $count++;

                continue;
            }

            if (preg_match('/\G\\\\u([0-9A-Fa-f]{4})/', $text, $escape, 0, $at) === 1) {
                $code = (int) hexdec($escape[1]);

                if ($code >= 0xD800 && $code <= 0xDBFF && preg_match('/\G\\\\u[Dd][C-Fc-f][0-9A-Fa-f]{2}/', $text, $low, 0, $at + 6) === 1) {
                    $count += 4;
                    $at += 12;
                } else {
                    $count += $code < 0x80 ? 1 : ($code < 0x800 ? 2 : 3);
                    $at += 6;
                }

                continue;
            }

            if ($at + 1 >= $length) {
                return null;
            }

            $at += 2;
            $count++;
        }

        return $count === $bytes ? $at : null;
    }

    private static function replace(string $pattern, string $with, string $text): string
    {
        $replaced = preg_replace($pattern, $with, $text);

        if ($replaced === null || preg_last_error() !== PREG_NO_ERROR) {
            throw new RuntimeException('A redaction pattern failed.');
        }

        return $replaced;
    }

    /**
     * The values of the pairs whose key matches the key rules, sorted and
     * merged: the union of two scans (pairRanges()). The first
     * scan reads each pair on its line; the second also joins a quoted key
     * to a value after a line break. A text after a break can
     * be a value or the next key (`"password":`, then `"api_key": "x"`), and
     * no rule tells them apart in every format. The union hides both
     * readings. Only the characters of an escaped line break before a value
     * stay readable (pairRanges()).
     *
     * - A quoted value ends at the next quote with exactly as many
     *   backslashes before it as its opening quote had; without one, the
     *   rest of the string is redacted.
     * - A value that starts with `[` or `{` ends at its matching bracket
     *   (quoted strings inside are skipped); without one, the rest of the
     *   string is redacted.
     * - An unquoted value after an unquoted key and `:` (a header line), or
     *   after `[key] =>` (print_r), runs to the end of the line; otherwise
     *   it ends at VALUE_END, and an authorization scheme (SCHEMES) also
     *   covers the next token (`authorization=Basic dXNl…`).
     * - After a key with a closing quote, the value may stand after line
     *   breaks, real or escaped (GAP), and is read as if it stood on the
     *   key's line. A key without one (a header line, YAML, `.env`, print_r)
     *   keeps its line: an empty `password:` never takes the next line's key.
     * - A list is read raw and as escaped once, and ends at the later end
     *   (bracketEnd()).
     * - After `=>`, a var_dump() value (varDumpValue()); after var_dump()'s
     *   `["key"]=>`, or a key whose next line looks typed, one that cannot
     *   be read fails closed (unknownDumpValue()). A Symfony `"""` string
     *   (multiLineString()) or block (symfonyBlock()) is read to its closing
     *   line.
     *
     * Ranges that touch or overlap become one. Each scan is linear, and the
     * sort is O(r log r) in the number of ranges, each one int
     * (RedactedText::range()).
     *
     * @return list<int>
     */
    private function hiddenRanges(string $text): array
    {
        return self::mergedRanges([$this->pairRanges($text, false), $this->pairRanges($text, true)]);
    }

    /**
     * The ranges that 0.5.6's pair step hid (PairScanFloor's two scans),
     * sorted and merged as its pairs() merged them.
     *
     * @return list<int>
     */
    private function floorRanges(string $text): array
    {
        $floor = new PairScanFloor($this->keyMatches(...));

        return self::mergedRanges([$floor->ranges($text, false), $floor->ranges($text, true)]);
    }

    /**
     * The ranges of the scans, each one int (RedactedText::range()), sorted
     * and merged.
     *
     * @param  list<Generator<int, array{int, int}>>  $scans
     * @return list<int>
     */
    private static function mergedRanges(array $scans): array
    {
        $ranges = [];

        foreach ($scans as $scan) {
            foreach ($scan as [$from, $to]) {
                $ranges[] = RedactedText::range($from, $to);
            }
        }

        return RedactedText::merged($ranges);
    }

    /**
     * The ranges (start, end) to redact of one scan, in order. It reads one
     * match at a time from an offset, so it keeps no list of matches.
     *
     * - $joined false: each pair on its line (PAIR), its value at the
     *   separator.
     * - $joined true: each pair, also over line breaks (JOINED_PAIR), its
     *   value after the line breaks.
     *
     * Neither scan skips ahead: the next match starts after the separator,
     * so a value that is itself a key counts as both, and its own value is
     * redacted too. Each value has a kind (valueKind()): `line` (it runs to
     * the end of its line), `word` (it ends at VALUE_END on its line) or
     * `exact` (a quoted string or a bracket, which can go on over the next
     * lines). A value is read only when it starts after the hidden values
     * of its own kind and of the exact kind; a word or a line value inside a
     * hidden one ends where that one ends, but an exact value inside a hidden
     * word or line can end later (`token: x, "api_key": [` and the list on
     * the next lines). So the values of one kind do not overlap: linear.
     * Right at the end of a hidden value, only a quote after an unquoted
     * value is read as the start of a value (`api_key:"x"` as a value). It
     * can also close a string around both (`"password=token="`): then the
     * rest of the text is hidden, never less.
     *
     * An escaped line break after a quoted key is text for the first scan,
     * so it would redact it as a word; that scan then leaves the break out.
     *
     * @return Generator<int, array{int, int}>
     */
    private function pairRanges(string $text, bool $joined): Generator
    {
        $length = strlen($text);
        $offset = 0;
        $covered = ['line' => 0, 'word' => 0, 'exact' => 0];
        // Whether the text has a real line break: then only real ones end a line of an unknown value (unknownDumpValue()).
        $raw = strcspn($text, "\r\n") < $length;
        // The end of the last hidden quoted value: the quote there closes that value.
        $quotedEnd = -1;

        if ($joined && self::matches(self::JOINED, $text, $match, 0) === 0) {
            return;
        }

        while ($offset < $length) {
            if (self::matches($joined ? self::JOINED_PAIR : self::PAIR, $text, $match, $offset) === 0) {
                return;
            }

            $start = $match[0][1];
            $end = $start + strlen($match[0][0]);
            $offset = max($end, $start + 1);

            if (! $this->keyMatches($match[2][0])) {
                continue;
            }

            $opening = $match[1][1] >= 0 ? $match[1][0] : '';

            // var_dump()'s `["key"]=>` (`"]`, `":protected]`): its value stands on the next line.
            $form = strlen($match[3][0]) > 1 && str_ends_with($match[3][0], ']')
                ? 'dump'
                : ($opening === '[' ? 'bracket' : ($opening === '' ? 'plain' : 'quoted'));
            $separator = $match[4][0];
            $next = $end;

            if ($form !== 'bracket' && in_array(substr($match[3][0], -1), ['"', "'"], true)) {
                self::matches('/'.self::GAP.'/A', $text, $gap, $end);
                $next += strlen($gap[0][0]);
            }

            $at = $joined ? $next : $end;
            $kind = self::valueKind($text, $at, $separator, $form);
            $limit = max($covered[$kind], $covered['exact']);
            // At the end of a hidden word only a quote starts a value; at the end of a hidden string it closes that string.
            $read = $at > $limit || ($at === $limit && $at !== $quotedEnd && in_array($text[$at] ?? '', ['"', "'"], true));

            if (! $read) {
                continue;
            }

            [$from, $to] = self::valueRange($text, $at, $length, $separator, $form, $raw);

            if ($to <= $from) {
                continue;
            }

            $covered[$kind] = max($covered[$kind], $to);

            if ($kind === 'exact' && $from > $at) {
                $quotedEnd = $to;
            }

            if (! $joined && $next > $end && $from === $end) {
                // Only the escaped break, and the backslashes before a quote after it, are left out: the second scan
                // redacts the value behind them.
                $from = $next;

                if ($to <= $from + strspn($text, '\\', $from)) {
                    continue;
                }
            }

            yield [$from, $to];
        }
    }

    /**
     * The kind of the value at $at (pairRanges()): `exact` for a quoted
     * string, or a list or an object that is not line-scoped, `line` for a
     * line-scoped value (lineScoped()), else `word`.
     *
     * @param  'plain'|'quoted'|'bracket'|'dump'  $form
     * @return 'line'|'word'|'exact'
     */
    private static function valueKind(string $text, int $at, string $separator, string $form): string
    {
        $at += self::binaryPrefix($text, $at);
        $run = strspn($text, '\\', $at);
        $first = $text[$at + $run] ?? '';

        if ($first === '"' || $first === "'") {
            return 'exact';
        }

        if (self::lineScoped($separator, $form)) {
            return 'line';
        }

        return $run === 0 && ($first === '[' || $first === '{') ? 'exact' : 'word';
    }

    /**
     * preg_match() with offsets, from an offset; an error throws.
     *
     * @param  array<array-key, array{string, int}>|null  $match
     *
     * @param-out array<array-key, array{string, int}>  $match
     */
    private static function matches(string $pattern, string $text, ?array &$match, int $offset): int
    {
        $found = preg_match($pattern, $text, $match, PREG_OFFSET_CAPTURE, $offset);

        if ($found === false) {
            throw new RuntimeException('The pair pattern failed.');
        }

        return $found;
    }

    /**
     * The values of the pairs inside percent-encoded values ($pattern:
     * ENCODED_PAIR, or 0.5.6's) whose key matches the key rules:
     * `redirect=%2Flogin%3Fpassword%3Ds` keeps `password%3D` and redacts the
     * encoded value. Each span (RedactedText::range()) starts at the `%3D`;
     * the pipeline's text writes it in capitals there (pipeline()), as 0.5.6
     * printed it, so a later pattern reads what it read in 0.5.6. The
     * matches are read one at a time (preg_replace_callback()); the spans
     * are packed (RedactedText::packed()).
     */
    private function encodedSpans(string $text, string $pattern): string
    {
        if (stripos($text, '%3d') === false) {
            return '';
        }

        $spans = '';
        $replaced = preg_replace_callback($pattern, function (array $match) use (&$spans): string {
            // The value runs from after `%3D` to its end; an empty one is kept, as 0.5.6 kept it.
            $separator = (int) $match[1][1] + strlen($match[1][0]);
            $end = (int) $match[2][1] + strlen($match[2][0]);

            if ($end > $separator + 3 && $this->keyMatches($match[1][0])) {
                $spans .= pack('q', RedactedText::range($separator, $end));
            }

            return '';
        }, $text, -1, $count, PREG_OFFSET_CAPTURE);

        if ($replaced === null || preg_last_error() !== PREG_NO_ERROR) {
            throw new RuntimeException('The encoded pair pattern failed.');
        }

        return $spans;
    }

    /**
     * 1 when the value at $at is a binary string of a Symfony dump (`b"…"`,
     * `b"""`, also escaped): its `b` stands before the opening quote. Else 0.
     */
    private static function binaryPrefix(string $text, int $at): int
    {
        return ($text[$at] ?? '') === 'b' && ($text[$at + 1 + strspn($text, '\\', $at + 1)] ?? '') === '"' ? 1 : 0;
    }

    /**
     * Whether a value runs to the end of its line: after a header line's
     * `key:`, print_r's `[key] =>`, and var_dump()'s `["key"]=>` (whose
     * value stands on the next line; text on the key's line is not
     * var_dump() output, so the rest of that line is hidden).
     *
     * @param  'plain'|'quoted'|'bracket'|'dump'  $form
     */
    private static function lineScoped(string $separator, string $form): bool
    {
        return ($separator === ':' && $form === 'plain') || ($separator === '=>' && ($form === 'bracket' || $form === 'dump'));
    }

    /**
     * The value at $at (writtenValue()); after `=>`, also a var_dump()
     * value (varDumpValue()). After var_dump()'s `["key"]=>`, the var_dump()
     * value alone when it stands after a line break, or the wider of
     * unknownDumpValue() and the line-scoped value when none follows; after
     * any other key, and after `["key"]=>` with the var_dump() value on its
     * line, the range from the start of the one to the end of the other, so
     * it hides both readings.
     *
     * @param  'plain'|'quoted'|'bracket'|'dump'  $form  how the key was written
     * @return array{0: int, 1: int}
     */
    private static function valueRange(string $text, int $at, int $length, string $separator, string $form, bool $raw): array
    {
        $block = self::symfonyBlock($text, $at, $length);

        if ($block !== null) {
            $range = self::writtenValue($text, $at, $length, $separator, $form);

            return $range[1] > $range[0] ? [min($range[0], $block[0]), max($range[1], $block[1])] : $block;
        }

        $dumped = $separator === '=>' ? self::varDumpValue($text, $at, $length) : null;

        // var_dump() writes the value on the next line; one on the key's line joins the line-scoped reading below.
        if ($form === 'dump' && $separator === '=>' && $dumped !== null
            && preg_match('/[\r\n]|\\\\[nr]/', substr($text, $at, $dumped[0] - $at)) === 1) {
            return $dumped;
        }

        $range = self::writtenValue($text, $at, $length, $separator, $form);

        if ($dumped === null && $separator === '=>' && ($form === 'dump' || self::typedNextLine($text, $at))) {
            // No var_dump() value after a var_dump() key, or after another key whose next line holds a typed value
            // or opens a block (Xdebug's `'key' =>` and `public $name =>`): the wider of the fail-closed reading and the line-scoped one, which also
            // reads a print_r block, a list or a var_export array on the next line.
            $dumped = self::unknownDumpValue($text, $at, $length, $raw);
        }

        if ($dumped === null) {
            return $range;
        }

        return $range[1] > $range[0] ? [min($range[0], $dumped[0]), max($range[1], $dumped[1])] : $dumped;
    }

    /**
     * @param  'plain'|'quoted'|'bracket'|'dump'  $form  how the key was written
     * @return array{0: int, 1: int}
     */
    private static function writtenValue(string $text, int $at, int $length, string $separator, string $form): array
    {
        $at += self::binaryPrefix($text, $at);
        $run = strspn($text, '\\', $at);
        $quote = $text[$at + $run] ?? '';

        if ($quote === '"') {
            $lines = self::multiLineString($text, $at, $run, $length);

            if ($lines !== null) {
                return $lines;
            }
        }

        if ($quote === '"' || $quote === "'") {
            $open = $at + $run + 1;
            $search = $open;

            while (($position = strpos($text, $quote, $search)) !== false) {
                $backslashes = 0;

                while ($position - $backslashes - 1 >= $open && $text[$position - $backslashes - 1] === '\\') {
                    $backslashes++;
                }

                if ($backslashes === $run) {
                    return [$open, $position - $run];
                }

                $search = $position + 1;
            }

            return [$open, $length];
        }

        // print_r's values are not quoted, so its block ends at its own `)` line, never at a `)` inside a value.
        $block = self::printRBlockEnd($text, $at, $length);

        if ($block !== null) {
            return [$at, $block];
        }

        // A header line (`key: value`) and print_r's `[key] => value` run to the end of the line.
        $lineScoped = self::lineScoped($separator, $form);

        if ($run === 0 && ($quote === '[' || $quote === '{')) {
            $end = self::bracketEnd($text, $at, $length);

            // A line-scoped value also covers the rest of the line where its bracket closes.
            return [$at, $lineScoped ? $end + strcspn($text, "\r\n", $end) : $end];
        }

        if ($lineScoped) {
            return self::lineValue($text, $at, $length, $form === 'bracket');
        }

        // var_export's `'key' => array (…)`, `(object) array(…)` and `\Class::__set_state(…)`, also on the
        // next line after `=>`; and any other value that is not line-scoped and starts so, to its matching `)`.
        $space = strspn($text, " \t\r\n", $at);
        $exported = preg_match(
            '/\A(?:\(object\)\s{0,8}array\s{0,8}(\()|\\\\?[A-Za-z_][A-Za-z0-9_\\\\]{0,255}::__set_state(\()|array\s{0,8}(\())/i',
            substr($text, $at + $space, 300),
            $array,
            PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL,
        );

        if ($exported === 1) {
            // The one group that matched holds the `(`; the others are at -1.
            $open = max($array[1][1], $array[2][1], $array[3][1]);

            return [$at + $space, self::bracketEnd($text, $at + $space + $open, $length)];
        }

        $to = $at + strcspn($text, self::VALUE_END, $at);

        if ($to === $at && strspn($text, self::LEADING_END, $at) > 0) {
            // A value that starts with a character that would end it (`password=&k3y`) runs to the
            // next space or quote: a key that names a secret loses more text rather than keep its value.
            $to = $at + strcspn($text, " \t\r\n\"'", $at);
        }

        if (in_array(strtolower(substr($text, $at, $to - $at)), self::SCHEMES, true)) {
            $next = $to + strspn($text, " \t", $to);
            // A token that the bearer pattern already redacted ends with its `]`.
            $tokenEnd = substr($text, $next, strlen(self::REDACTED)) === self::REDACTED
                ? $next + strlen(self::REDACTED)
                : $next + strcspn($text, self::VALUE_END, $next);

            if ($tokenEnd > $next) {
                $to = $tokenEnd;
            }
        }

        return [$at, $to];
    }

    /**
     * A multi-line string of a Symfony dump at $at: `"""` (each quote after
     * $run backslashes, as the value's first quote), a line break, the
     * lines of the string, and the same `"""` on a line of its own (after a
     * line break and spaces). A line break is a real one, or in an escaped
     * string the escaped one of its level (isLineBreak()): an escaped
     * backslash and `n` is not one. The range runs from after the
     * opening `"""` to the closing one, the line break before it included.
     * Without a closing line, to the end of the text. Null when the value
     * does not start so. Each `"""` is read once, and each run of spaces
     * before it: linear.
     *
     * @return array{0: int, 1: int}|null
     */
    private static function multiLineString(string $text, int $at, int $run, int $length): ?array
    {
        $triple = str_repeat(str_repeat('\\', $run).'"', 3);
        $from = $at + strlen($triple);

        if (substr($text, $at, strlen($triple)) !== $triple) {
            return null;
        }

        // A line break: a real one, or in an escaped string the escaped one of its level. A quote escaped L times has
        // 2^L - 1 backslashes and a line break 2^(L-1): `\n` after `\"`, `\\n` after `\\\"`.
        $escaped = $run > 0 && (($run + 1) & $run) === 0 ? str_repeat('\\', intdiv($run + 1, 2)).'n' : null;

        if (preg_match('/(*NO_START_OPT)\G\r?\n/', $text, $break, 0, $from) !== 1
            && ($escaped === null || substr($text, $from, strlen($escaped)) !== $escaped || ! self::isLineBreak($text, $from, $escaped))) {
            // An escaped `"""` whose line break cannot be read fails closed; a raw `""` is the empty string.
            return $run > 0 ? [$from, $length] : null;
        }

        $search = $from + strlen($break[0] ?? (string) $escaped);

        while (($position = strpos($text, $triple, $search)) !== false) {
            $line = $position;

            while ($line > $search && ($text[$line - 1] === ' ' || $text[$line - 1] === "\t")) {
                $line--;
            }

            $before = $text[$line - 1] ?? '';

            if ($before === "\n" || ($escaped !== null && $line - strlen($escaped) >= 0 && substr($text, $line - strlen($escaped), strlen($escaped)) === $escaped
                && self::isLineBreak($text, $line - strlen($escaped), $escaped))) {
                return [$from, $position];
            }

            $search = $position + 1;
        }

        return [$from, $length];
    }

    /**
     * A Symfony dump's array or object whose header (SYMFONY_BLOCK) ends the
     * line at $at (after spaces): from the header to its closer, the `]` or
     * `}` line at the indentation of the key's line. Its other lines are
     * blank or indented deeper (Symfony indents the lines of a multi-line
     * string too), so a closer inside it never ends it. Any other line at
     * the key's indentation or less, or a text that ends first, hides the
     * rest of the text. The key's line start is looked for at most 4,096
     * bytes back; past that the indentation counts as 0. Each line is read
     * once: linear. Null when no such header is there.
     *
     * @return array{0: int, 1: int}|null
     */
    private static function symfonyBlock(string $text, int $at, int $length): ?array
    {
        $start = $at + strspn($text, " \t", $at);

        if (preg_match(self::SYMFONY_BLOCK, $text, $header, 0, $start) !== 1) {
            return null;
        }

        $closer = $header[1] === '[' ? ']' : '}';
        $break = $header[2];
        $position = $start + strlen($header[0]);

        if (! self::isLineBreak($text, $position - strlen($break), $break)) {
            return [$start, $length];
        }

        // The indentation of the key's line: after the line break before it. Without one within 4,096 bytes, or
        // when the last match there is not a line break (`\\n`, an escaped backslash and `n`), it counts as 0.
        $from = max(0, $start - 4096);
        $before = strrpos(substr($text, $from, $start - $from), $break);
        $indent = 0;

        if ($before !== false && self::isLineBreak($text, $from + $before, $break)) {
            $lineStart = $from + $before + strlen($break);
            $indent = strspn($text, " \t", $lineStart, $start - $lineStart);
        } elseif ($before === false && $from === 0) {
            $indent = strspn($text, " \t", 0, $start);
        }

        while (true) {
            $lineEnd = self::nextLineBreak($text, $break, $position);
            $end = $lineEnd === false ? $length : $lineEnd;
            $spaces = strspn($text, " \t", $position, $end - $position);

            if ($position + $spaces < $end && $spaces <= $indent) {
                $line = rtrim(substr($text, $position + $spaces, $end - $position - $spaces));

                return [$start, $spaces === $indent && $line === $closer ? $position + $spaces + 1 : $length];
            }

            if ($lineEnd === false) {
                return [$start, $length];
            }

            $position = $lineEnd + strlen($break);
        }
    }

    /**
     * A var_dump() value after `=>` (dumpToken()), on the key's line or after
     * line breaks, real or escaped: from its type to its end. Null when no
     * such value starts there.
     *
     * - A string ends after the quote at its declared byte length, raw or
     *   JSON-escaped once (dumpedStringEnd()), so a quote or a line break
     *   inside it never ends it. One that does not fit is hidden to the end
     *   of the text.
     * - An array or an object is read line by line (dumpBlockEnd()). On the
     *   key's line it is hidden to the end of the text.
     * - Any other value ends with its token (`int(4821)`).
     *
     * @return array{0: int, 1: int}|null
     */
    private static function varDumpValue(string $text, int $at, int $length): ?array
    {
        self::matches('/'.self::GAP.'/A', $text, $gap, $at);
        $start = $at + strlen($gap[0][0]);
        $token = self::dumpToken($text, $start);

        if ($token === null) {
            return null;
        }

        [$kind, $after, $bytes, $level] = $token;

        if ($kind === 'string') {
            return [$start, self::dumpedStringEnd($text, $after, $bytes, $level, $length) ?? $length];
        }

        if ($kind === 'scalar') {
            return [$start, $after];
        }

        // The line break before the type, and the indentation of its line; read backwards, because the scan
        // over line breaks reads the value after them.
        $line = $start;

        while ($line > 0 && ($text[$line - 1] === ' ' || $text[$line - 1] === "\t")) {
            $line--;
        }

        $indent = substr($text, $line, $start - $line);

        if ($line > 0 && $text[$line - 1] === "\n") {
            $break = $line > 1 && $text[$line - 2] === "\r" ? "\r\n" : "\n";
        } elseif ($line > 1 && $text[$line - 1] === 'n' && $text[$line - 2] === '\\') {
            $run = 1;

            while ($line - 2 - $run >= 0 && $text[$line - 2 - $run] === '\\') {
                $run++;
            }

            $break = str_repeat('\\', $run).'n';
        } else {
            return [$start, $length];
        }

        return [$start, self::dumpBlockEnd($text, $after, $break, $indent, $length)];
    }

    /**
     * The var_dump() value that starts at $at (VAR_DUMP): its kind, the
     * offset after its token, and for a string its byte length and the
     * backslashes before its quote. An object's class is read up to the
     * first `)#<id> (<n>) {` on its line, within 4,096 bytes, so a class
     * name may hold parentheses. Null when no value starts there.
     *
     * @return array{0: 'string'|'block'|'scalar', 1: int, 2: int, 3: string}|null
     */
    private static function dumpToken(string $text, int $at): ?array
    {
        if (preg_match(self::VAR_DUMP, $text, $token, 0, $at) !== 1) {
            return null;
        }

        $after = $at + strlen($token[0]);

        if (($token[1] ?? '') !== '') {
            return ['string', $after, (int) $token[1], $token[2]];
        }

        if (($token[3] ?? '') === '') {
            return ['scalar', $after, 0, ''];
        }

        if (str_ends_with($token[0], '{')) {
            return ['block', $after, 0, ''];
        }

        // object(<class>)#<id> (<n>) {, or Xdebug's class <class>#<id> (<n>) {.
        $close = str_starts_with($token[3], 'class ') ? '' : '\)';

        if (preg_match('/\A[^\r\n]{1,4096}?'.$close.'#\d{1,10} \(\d{1,10}\) \{/', substr($text, $after, 4200), $tail) !== 1) {
            return null;
        }

        return ['block', $after + strlen($tail[0]), 0, ''];
    }

    /**
     * The end (exclusive) of the var_dump() block whose `{` ends at $at, on a
     * line indented by $indent; its lines end with $break (a real or an
     * escaped line break). It is read line by line: a `}` line with the
     * indentation of an open block closes it; any other line must be a key
     * (DUMP_KEY_LINE) two spaces deeper, followed by a value on the next line
     * at that depth: a string skipped by its length, a block that opens, or
     * a value on one line. Any other line, a string that does not fit, or a
     * text that ends first hides the rest of the text: so a key or a string
     * that holds a `}` line never ends the block early. Each line is read
     * once: linear.
     */
    private static function dumpBlockEnd(string $text, int $at, string $break, string $indent, int $length): int
    {
        $open = [$indent];
        $step = strlen($break);
        $position = $at;

        while ($open !== []) {
            if (substr($text, $position, $step) !== $break) {
                return $length;
            }

            $position += $step;
            $outer = $open[count($open) - 1];

            if (substr($text, $position, strlen($outer) + 1) === $outer.'}') {
                $position += strlen($outer) + 1;
                array_pop($open);

                continue;
            }

            $inner = $outer.'  ';
            $lineEnd = strpos($text, $break, $position);

            if (substr($text, $position, strlen($inner)) !== $inner || $lineEnd === false
                || preg_match(self::DUMP_KEY_LINE, substr($text, $position + strlen($inner), $lineEnd - $position - strlen($inner))) !== 1) {
                return $length;
            }

            $position = $lineEnd + $step;
            $token = substr($text, $position, strlen($inner)) === $inner ? self::dumpToken($text, $position + strlen($inner)) : null;

            if ($token === null) {
                return $length;
            }

            [$kind, $after, $bytes, $level] = $token;
            $position = $after;

            if ($kind === 'string') {
                $position = self::dumpedStringEnd($text, $after, $bytes, $level, $length) ?? $length;

                if ($position === $length) {
                    return $length;
                }
            } elseif ($kind === 'block') {
                $open[] = $inner;
            }
        }

        return $position;
    }

    /**
     * Whether the rest of the line at $at is blank and the next line, after
     * line breaks (real or escaped) and its indentation, starts like a typed
     * value (`weird(`, `lazy thing(`, `class `) or ends with `{` within
     * 4,096 bytes: the shape of a var_dump() value that dumpToken() cannot
     * read. One bounded scan of that line.
     */
    private static function typedNextLine(string $text, int $at): bool
    {
        self::matches('/'.self::GAP.'/A', $text, $gap, $at);

        if (preg_match('/[\r\n]|\\\\[nr]/', $gap[0][0]) !== 1) {
            return false;
        }

        // A line that ends with `{` is read lazily, up to 4,096 bytes, so the `{` is never taken by the line before it.
        return preg_match('/(*NO_START_OPT)\G(?:[a-z][a-z ]{0,31}\(|class \S|[^\r\n]{0,4096}?\{[ \t]*+(?:\r?\n|\\\\++n|\z))/', $text, $line, 0, $at + strlen($gap[0][0])) === 1;
    }

    /**
     * After var_dump()'s `["key"]=>` when no var_dump() value follows: the
     * value cannot be read, so it fails closed. The rest of the key's line
     * when it holds text, and the next non-blank line; the rest of the text
     * when that line opens a block (it ends with `{`) or there is none. In a
     * text with a real line break ($raw) only a real one ends a line, so a
     * literal `\n` never does; in a text without one, a line break escaped
     * once (an odd run of backslashes and `n`); a text escaped twice or more
     * has none, so it is hidden to its end. A text with real line breaks
     * that also holds escaped lines is read by its real line breaks, which
     * hides more.
     *
     * @return array{0: int, 1: int}
     */
    private static function unknownDumpValue(string $text, int $at, int $length, bool $raw): array
    {
        $break = $raw ? '/\r?\n/' : '/(?<!\\\\)(?:\\\\\\\\)*+\\\\n/';

        if (self::matches($break, $text, $match, $at) === 0) {
            return [$at, $length];
        }

        $keyLineEnd = $raw ? $match[0][1] : $match[0][1] + strlen($match[0][0]) - 2;
        self::matches($raw ? '/[ \t\r\n]*+/A' : '/(?:[ \t]++|\\\\n)*+/A', $text, $gap, $keyLineEnd);
        $next = $keyLineEnd + strlen($gap[0][0]);
        $from = trim(substr($text, $at, $keyLineEnd - $at)) === '' ? $next : $at;

        if ($next >= $length) {
            return [$from, $length];
        }

        if ($raw) {
            $lineEnd = $next + strcspn($text, "\r\n", $next);
        } else {
            $lineEnd = self::matches($break, $text, $match, $next) === 1 ? $match[0][1] + strlen($match[0][0]) - 2 : $length;
        }

        return [$from, str_ends_with(rtrim(substr($text, $next, $lineEnd - $next)), '{') ? $length : $lineEnd];
    }

    /**
     * Whether $break (a real line break, or an escaped one: backslashes and
     * `n`) at $position is a line break. A real one always is. Escaping
     * doubles each backslash, so a line break escaped L times has k = 2^(L-1)
     * backslashes, and the whole run R of backslashes before its `n` is one
     * when R % 2k is k: once escaped `\n` and `\\\n` (a backslash, then a
     * line break), never `\\n` (an escaped backslash, then `n`).
     */
    private static function isLineBreak(string $text, int $position, string $break): bool
    {
        if ($break[0] !== '\\') {
            return true;
        }

        $level = strlen($break) - 1;
        $run = $level;

        while ($position - 1 - ($run - $level) >= 0 && $text[$position - 1 - ($run - $level)] === '\\') {
            $run++;
        }

        return $run % (2 * $level) === $level;
    }

    /**
     * The offset of the next $break at or after $from that is a line break
     * (isLineBreak()), or false. Each match is read once: linear.
     */
    private static function nextLineBreak(string $text, string $break, int $from): int|false
    {
        while (($position = strpos($text, $break, $from)) !== false) {
            if (self::isLineBreak($text, $position, $break)) {
                return $position;
            }

            $from = $position + 1;
        }

        return false;
    }

    /**
     * The offset after the closing quote of a var_dump() string whose content
     * starts at $from: $bytes bytes, raw or JSON-escaped once (skipString()),
     * then $level and the quote. Null when it does not end so.
     */
    private static function dumpedStringEnd(string $text, int $from, int $bytes, string $level, int $length): ?int
    {
        $after = self::skipString($text, $from, $bytes, strlen($level), $length);

        if ($after === null || $after === self::BARE_QUOTE || substr($text, $after, strlen($level) + 1) !== $level.'"') {
            return null;
        }

        return $after + strlen($level) + 1;
    }

    /**
     * A line-scoped value (`key: value`, print_r's `[key] => value`): to the
     * end of its line. When the rest of the line is empty or only print_r's
     * `Array`, and the next non-blank text is `array (`, `(`, `[` or `{`,
     * the value starts there (print_r's nested array, var_export on the
     * next line) and runs through its matching closer (bracketEnd()) to the
     * end of that line. After print_r's `[key] =>`, a `[` on the next line
     * is a sibling key (`[next] => 1`), never a value: print_r opens a
     * nested value with `(`. A `Array` on the key's line is redacted with it;
     * an empty rest keeps its line break. Every scan is bounded by the
     * value it reads, so the pair scan stays linear.
     *
     * @return array{0: int, 1: int}
     */
    private static function lineValue(string $text, int $at, int $length, bool $printRKey): array
    {
        $lineEnd = $at + strcspn($text, "\r\n", $at);
        $word = $at + strspn($text, " \t", $at, $lineEnd - $at);
        $printR = $lineEnd - $word >= 5 && strncasecmp(substr($text, $word, 5), 'array', 5) === 0
            && $word + 5 + strspn($text, " \t", $word + 5, $lineEnd - $word - 5) === $lineEnd;

        if ($word === $lineEnd || $printR) {
            $next = $lineEnd + strspn($text, " \t\r\n", $lineEnd);
            // A print_r block on the next line; one on the key's line is found by writtenValue().
            $block = $printR ? null : self::printRBlockEnd($text, $next, $length);

            if ($block !== null) {
                return [$next, $block];
            }

            $openings = $printRKey ? '/\A(?:array\s{0,8}\(|[({])/i' : '/\A(?:array\s{0,8}\(|[(\[{])/i';

            if (preg_match($openings, substr($text, $next, 16), $opening) === 1) {
                $end = self::bracketEnd($text, $next + strlen($opening[0]) - 1, $length);

                return [$printR ? $at : $next, $end + strcspn($text, "\r\n", $end)];
            }
        }

        // A YAML-style value on the following lines (an empty rest, or a `|` or `>` block scalar):
        // the lines that are blank or indented deeper than the key's line. Never after print_r's
        // `[key] =>`, whose deeper next line is a sibling key.
        $blockScalar = $word < $lineEnd && ($text[$word] === '|' || $text[$word] === '>')
            && preg_match(self::YAML_BLOCK, substr($text, $word, $lineEnd - $word)) === 1;

        if (! $printRKey && ($word === $lineEnd || $blockScalar)) {
            $end = self::deeperLinesEnd($text, $at, $lineEnd, $length);

            if ($end > $lineEnd) {
                return [$word === $lineEnd ? $lineEnd + strspn($text, " \t\r\n", $lineEnd) : $at, $end];
            }
        }

        return [$at, $lineEnd];
    }

    /**
     * The end of the last non-blank line after $lineEnd that is indented
     * deeper than the line that holds $at, or at the same indentation and a
     * YAML sequence item (`- x`, valid YAML under a key); blank lines between
     * them are included. $lineEnd when the next non-blank line is neither. Each
     * line is read once: linear. The key's line start is looked for at most
     * 4,096 bytes back; past that the indentation counts as 0, which only
     * redacts more.
     */
    private static function deeperLinesEnd(string $text, int $at, int $lineEnd, int $length): int
    {
        $before = strrpos(substr($text, max(0, $at - 4096), min($at, 4096)), "\n");
        $lineStart = $before === false ? max(0, $at - 4096) : max(0, $at - 4096) + $before + 1;
        $indent = strspn($text, " \t", $lineStart, $at - $lineStart);
        $end = $lineEnd;
        $position = $lineEnd;

        while ($position < $length) {
            $position += substr($text, $position, 2) === "\r\n" ? 2 : 1;
            $stop = $position + strcspn($text, "\r\n", $position);
            $spaces = strspn($text, " \t", $position, $stop - $position);

            if ($position + $spaces < $stop) {
                $item = $text[$position + $spaces] === '-' && in_array($text[$position + $spaces + 1] ?? "\n", [' ', "\t", "\r", "\n"], true);

                if ($spaces < $indent || ($spaces === $indent && ! $item)) {
                    break;
                }

                $end = $stop;
            }

            $position = $stop;
        }

        return $end;
    }

    /**
     * The end (exclusive) of the print_r block that starts at $at
     * (PRINT_R_BLOCK), or null when none starts there. print_r quotes no
     * value, so a `)` inside a value (`[0] => smile :)`) never closes the
     * block: it ends at the first `)` line with the indentation of its `(`
     * line, followed by a line break or the end of the text; the end of the
     * text when there is none. One forward search: linear.
     */
    private static function printRBlockEnd(string $text, int $at, int $length): ?int
    {
        if (preg_match(self::PRINT_R_BLOCK, $text, $match, 0, $at) !== 1) {
            return null;
        }

        $closing = "\n".$match[1].')';
        $search = $at + strlen($match[0]);

        while (($position = strpos($text, $closing, $search)) !== false) {
            $end = $position + strlen($closing);
            $after = $text[$end] ?? '';

            if ($after === '' || $after === "\n" || $after === "\r") {
                return $end;
            }

            $search = $position + 1;
        }

        return $length;
    }

    /**
     * The end (exclusive) of the bracketed value whose opening `[`, `{` or
     * `(` is at $at: the closer that empties a stack of expected closers.
     * Each opener pushes its own closer; a closer pops only when it is the
     * one expected, and any other closer is ignored, so a mismatched closer
     * never ends the value early. Single- and double-quoted strings and
     * their escapes are skipped (JSON, a Python or PHP repr, var_export).
     * The end of the text when the stack never empties.
     *
     * The value is read twice, raw and as escaped once (a list inside a JSON
     * string, where the escaped apostrophe of `'it\'s'` is `\\'`), and the
     * later end counts: the two readings of `\\'` cannot be told apart, and
     * the earlier end would show the rest of the value. Two passes: linear.
     */
    private static function bracketEnd(string $text, int $at, int $length): int
    {
        return max(self::bracketEndAt($text, $at, $length, 0), self::bracketEndAt($text, $at, $length, 1));
    }

    /**
     * bracketEnd() for one reading: $level 0 raw, 1 escaped once. Inside a
     * string, its quote closes it unless the run of backslashes before it,
     * halved $level times, is odd: raw `\'`, escaped once `\\'` (the JSON
     * form of `\'`). Outside a string, a backslash is text.
     */
    private static function bracketEndAt(string $text, int $at, int $length, int $level): int
    {
        $closers = ['[' => ']', '{' => '}', '(' => ')'];
        $expected = [];
        $quote = null;
        $run = 0;

        for ($index = $at; $index < $length; $index++) {
            $character = $text[$index];
            $before = $run;
            $run = $character === '\\' ? $run + 1 : 0;

            if ($quote !== null) {
                if ($character === $quote && ($before >> $level) % 2 === 0) {
                    $quote = null;
                }
            } elseif ($character === '"' || $character === "'") {
                $quote = $character;
            } elseif (isset($closers[$character])) {
                $expected[] = $closers[$character];
            } elseif ($expected !== [] && $character === $expected[count($expected) - 1]) {
                array_pop($expected);

                if ($expected === []) {
                    return $index + 1;
                }
            }
        }

        return $length;
    }

    /**
     * @param  array{defaults: bool, entries: list<list<string>>, patterns: list<string>, errors: list<string>}  $rules
     */
    private function node(mixed $value, array $rules): mixed
    {
        try {
            if (is_string($value)) {
                return $this->apply($value, $rules);
            }

            if ($value instanceof ParsedNode) {
                return $this->parsed($value, $rules);
            }

            if ($value instanceof stdClass) {
                return (object) $this->record(get_object_vars($value), $rules);
            }

            if (is_array($value)) {
                return array_is_list($value)
                    ? array_map(fn (mixed $item): mixed => $this->node($item, $rules), $value)
                    : $this->record($value, $rules);
            }

            if (is_int($value)) {
                return self::exactInteger($value);
            }

            if ($value === null || is_bool($value) || (is_float($value) && is_finite($value))) {
                return $value;
            }

            throw new RuntimeException('The tree holds a value of an unexpected type.');
        } catch (Throwable $error) {
            $this->failed('tree', $error);

            return self::FAILED;
        }
    }

    /**
     * A natural record (a JSON object, an associative array, a marker).
     *
     * @param  array<array-key, mixed>  $fields
     * @param  array{defaults: bool, entries: list<list<string>>, patterns: list<string>, errors: list<string>}  $rules
     * @return array<array-key, mixed>
     */
    private function record(array $fields, array $rules): array
    {
        $header = $this->isHeaderRecord($fields['name'] ?? null, $fields['key'] ?? null);
        $out = [];
        $suffixes = [];

        foreach ($fields as $key => $value) {
            $redact = (is_string($key) && $this->keyMatches($key)) || ($header && $key === 'value');
            $out[$this->outputKey($key, $out, $rules, $suffixes)] = $redact ? self::REDACTED : $this->node($value, $rules);
        }

        return $out;
    }

    /**
     * @param  array{defaults: bool, entries: list<list<string>>, patterns: list<string>, errors: list<string>}  $rules
     * @return array<string, mixed>
     */
    private function parsed(ParsedNode $node, array $rules): array
    {
        if ($node->kind === ParsedNode::SERIALIZED) {
            return ['serialized' => $this->node($node->value, $rules)];
        }

        // The first `name` and `key` entries, found without a map keyed by job-chosen keys.
        $name = null;
        $key = null;

        foreach ($node->entries as $entry) {
            if ($entry->key === 'name' && $name === null) {
                $name = $entry->value;
            } elseif ($entry->key === 'key' && $key === null) {
                $key = $entry->value;
            }
        }

        $header = $this->isHeaderRecord($name, $key);
        $entries = [];

        foreach ($node->entries as $entry) {
            $redact = (is_string($entry->key) && $this->keyMatches($entry->key)) || ($header && $entry->key === 'value');
            $key = match (true) {
                is_string($entry->key) => $this->apply($entry->key, $rules),
                is_int($entry->key) => self::exactInteger($entry->key),
                default => $entry->key,
            };
            $entries[] = $entry->with($key, $redact ? self::REDACTED : $this->node($entry->value, $rules))->toArray($node->kind === ParsedNode::OBJECT);
        }

        return $node->kind === ParsedNode::OBJECT
            ? ['class' => $node->class, 'properties' => $entries]
            : ['array' => $entries];
    }

    /**
     * An integer as the browser can read it exactly: as it is within
     * ±EXACT_INTEGER, else {"integer": "<decimal digits>"}.
     *
     * @return int|array{integer: string}
     */
    private static function exactInteger(int $value): int|array
    {
        return $value > self::EXACT_INTEGER || $value < -self::EXACT_INTEGER ? ['integer' => (string) $value] : $value;
    }

    private function isHeaderRecord(mixed $name, mixed $key): bool
    {
        return (is_string($name) && $name !== '' && $this->keyMatches($name))
            || (is_string($key) && $key !== '' && $this->keyMatches($key));
    }

    /**
     * A record key through the pattern rules; a changed key that collides
     * gets a suffix.
     *
     * @param  array<array-key, mixed>  $out
     * @param  array{defaults: bool, entries: list<list<string>>, patterns: list<string>, errors: list<string>}  $rules
     * @param  array<string, int>  $suffixes  the next suffix of each redacted text of this record
     */
    private function outputKey(int|string $key, array $out, array $rules, array &$suffixes): int|string
    {
        if (! is_string($key)) {
            return $key;
        }

        $redacted = $this->apply($key, $rules);

        if ($redacted === $key) {
            return $key;
        }

        $candidate = $redacted;

        // The next suffix of each redacted text is kept: many keys that redact alike (`token=1`,
        // `token=2`, …) would else each count up from 2, quadratic in their number.
        for ($suffix = $suffixes[$redacted] ?? 2; array_key_exists($candidate, $out); $suffix++) {
            $candidate = $redacted.' #'.$suffix;
        }

        $suffixes[$redacted] = $suffix;

        return $candidate;
    }

    private function failed(string $step, Throwable $error): void
    {
        try {
            // The step and the class only: the message or trace can carry job values (4.6, S-3).
            Watcher::instance()->report('projection:redact', "The redaction step {$step} threw ".$error::class.'.');
        } catch (Throwable) {
            // Nothing is left to report to.
        }
    }
}
