<?php

declare(strict_types=1);

namespace Justrau\Orrery\Tests\Feature\Projection;

use Justrau\Orrery\Http\Projection\PairScanFloor;
use Justrau\Orrery\Http\Projection\ParsedEntry;
use Justrau\Orrery\Http\Projection\ParsedNode;
use Justrau\Orrery\Http\Projection\RedactedText;
use Justrau\Orrery\Http\Projection\RedactionConfigInvalid;
use Justrau\Orrery\Http\Projection\Redactor;
use Justrau\Orrery\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Random\Engine\Mt19937;
use Random\Randomizer;
use ReflectionMethod;
use stdClass;

/**
 * The redaction rules: built-in defaults
 * that always apply, segment key matching, header records, delimited and
 * validated patterns, webhook hosts and query parameters, and failing
 * closed.
 */
final class RedactorTest extends TestCase
{
    /** The tokens of the floor's fuzz: pieces of the text shapes that the pair scans read, and secrets after them. */
    private const FUZZ_TOKENS = [
        '"api_key": [', '"api_key": {', 'password: ', 'password=', 'token: x, ', 'token=', 'Authorization: Basic dXNlcjpw',
        'p4ss]w0rd', ']s3cret', '}YXNz', '["password"]=>', '["token":protected]=>', "'token' =>", 'public $token =>',
        '"""', '"password" => """', 'string(6) "canary"', 'int(4)', 'array(1) {', 'class Tok#2 (1) {', 'array:2 [',
        'Tok {#7', '}', ']', '[', '{', ')', "\n", "\n  ", '\\n', '\\"', '"', "'", ', ', ' more', "Array\n(", '  [0] => x',
    ];

    /** More tokens for the floor's fuzz of the whole pipeline: encoded pairs and the parts of a private key. */
    private const FUZZ_TOKENS_AFTER_PAIRS = [
        'password%3Ds3cret', '%26token%3DYXNz', '?next=%2Fa%3Fapi_key%3Dw0rd', 'secret%3D', '-----BEGIN PRIVATE KEY-----',
        '-----END PRIVATE KEY-----', "-----BEGIN RSA PRIVATE KEY-----\n", 'MIIEcanary', '["private_key"]=>',
    ];

    /**
     * Rejects: exact-key matching (misses db_password, apiToken), substring
     * matching (redacts classname, tokens_count), or matching without the
     * camelCase split.
     *
     * @return array<string, array{string, bool}>
     */
    public static function keys(): array
    {
        return [
            'password' => ['password', true],
            'db_password' => ['db_password', true],
            'DB_PASSWORD' => ['DB_PASSWORD', true],
            'stripe_secret' => ['stripe_secret', true],
            'webhook_secret' => ['webhook_secret', true],
            'aws_secret_access_key' => ['aws_secret_access_key', true],
            'apiToken' => ['apiToken', true],
            'auth_token' => ['auth_token', true],
            'secret_key' => ['secret_key', true],
            'stripe_api_key' => ['stripe_api_key', true],
            'apiKey' => ['apiKey', true],
            'X-Api-Key' => ['X-Api-Key', true],
            'Authorization' => ['Authorization', true],
            'proxy-authorization' => ['proxy-authorization', true],
            'Set-Cookie' => ['Set-Cookie', true],
            'session cookie' => ['session cookie', true],
            'db.password' => ['db.password', true],
            'passwd' => ['passwd', true],
            'card_number' => ['card_number', true],
            'webhookUrl' => ['webhookUrl', true],
            'APIKey' => ['APIKey', true],
            'a strong segment that is not trailing' => ['password_reset_url', true],
            'token_type' => ['token_type', true],
            'secret_name' => ['secret_name', true],
            'classname' => ['classname', false],
            'tokens_count' => ['tokens_count', false],
            'name' => ['name', false],
            'key' => ['key', false],
            'api' => ['api', false],
            'api_key_id' => ['api_key_id', false],
            'cookie_name' => ['cookie_name', false],
            'passwordless' => ['passwordless', false],
        ];
    }

    #[DataProvider('keys')]
    public function test_key_rules(string $key, bool $matches): void
    {
        self::assertSame($matches, $this->redactor()->matchesKey($key), $key);
    }

    /**
     * Rejects: an integer beyond ±(2^53 − 1) sent as a JSON number (the
     * browser rounds 1234567890123456789 to 1234567890123456800, in a value
     * and in an array key), the safe integers wrapped too, and a value of
     * the JSON envelope left as a number.
     */
    public function test_an_integer_beyond_the_exact_range_of_a_browser_is_sent_as_text(): void
    {
        $tree = ParsedNode::array([
            new ParsedEntry('big', 1234567890123456789),
            new ParsedEntry('negative', PHP_INT_MIN),
            new ParsedEntry('edge', 9007199254740991),
            new ParsedEntry('past', 9007199254740992),
            new ParsedEntry('small', -9007199254740991),
            new ParsedEntry(9007199254740993, 'by key'),
        ]);

        self::assertSame(['array' => [
            ['key' => 'big', 'value' => ['integer' => '1234567890123456789']],
            ['key' => 'negative', 'value' => ['integer' => '-9223372036854775808']],
            ['key' => 'edge', 'value' => 9007199254740991],
            ['key' => 'past', 'value' => ['integer' => '9007199254740992']],
            ['key' => 'small', 'value' => -9007199254740991],
            ['key' => ['integer' => '9007199254740993'], 'value' => 'by key'],
        ]], $this->redactor()->tree($tree));

        $natural = json_decode('{"id": 1234567890123456789, "ids": [-9007199254740992, 7]}', false, 64);

        self::assertSame(
            '{"id":{"integer":"1234567890123456789"},"ids":[{"integer":"-9007199254740992"},7]}',
            json_encode($this->redactor()->tree($natural)),
        );
    }

    /**
     * Rejects: key rules applied only to the top level, only to natural
     * arrays, or to the logical name of a property but not its array
     * entries.
     */
    public function test_key_rules_apply_to_keys_properties_and_header_records(): void
    {
        $tree = ParsedNode::object('App\\Jobs\\Sync', [
            new ParsedEntry('password', 'canary-public', ParsedEntry::PUBLIC),
            new ParsedEntry('apiKey', 'canary-protected', ParsedEntry::PROTECTED),
            new ParsedEntry('secret', 'canary-private', ParsedEntry::PRIVATE, 'App\\Jobs\\Base'),
            new ParsedEntry('user', 'kept', ParsedEntry::PUBLIC),
            new ParsedEntry('options', ParsedNode::array([
                new ParsedEntry('access_token', 'canary-array'),
                new ParsedEntry(0, ParsedNode::array([new ParsedEntry('name', 'Authorization'), new ParsedEntry('value', 'canary-header')])),
                new ParsedEntry(1, ParsedNode::object('App\\Header', [new ParsedEntry('key', 'X-Api-Key', 'public'), new ParsedEntry('value', 'canary-header-object', 'public')])),
            ]), ParsedEntry::PUBLIC),
        ]);
        $natural = (object) ['headers' => [['name' => 'Cookie', 'value' => 'canary-natural-header']], 'db_password' => ['nested' => 'canary-natural'], 'name' => 'kept'];

        $json = (string) json_encode([$this->redactor()->tree($tree), $this->redactor()->tree($natural)]);

        foreach (['canary-public', 'canary-protected', 'canary-private', 'canary-array', 'canary-header', 'canary-header-object', 'canary-natural-header', 'canary-natural'] as $canary) {
            self::assertStringNotContainsString($canary, $json);
        }

        self::assertStringContainsString('"kept"', $json);
        self::assertSame(
            ['class' => 'App\\Jobs\\Sync', 'properties' => [
                ['name' => 'password', 'visibility' => 'public', 'value' => '[redacted]'],
                ['name' => 'apiKey', 'visibility' => 'protected', 'value' => '[redacted]'],
                ['name' => 'secret', 'visibility' => 'private', 'declared_in' => 'App\\Jobs\\Base', 'value' => '[redacted]'],
                ['name' => 'user', 'visibility' => 'public', 'value' => 'kept'],
            ]],
            ['class' => 'App\\Jobs\\Sync', 'properties' => array_slice($this->plain($this->redactor()->tree($tree))['properties'], 0, 4)],
        );
    }

    /**
     * Rejects: a pattern rule that is missing, or keeps the secret part.
     *
     * @return array<string, array{string, string, string}>
     */
    public static function patterns(): array
    {
        return [
            'bearer' => ['Sent Authorization header Bearer abc.DEF-123_canary~+/= to the API', 'abc.DEF-123_canary', 'Bearer [redacted]'],
            'URL password' => ['Could not connect to mysql://root:canary-url-pass@db:3306/app', 'canary-url-pass', '://[redacted]@db'],
            // An unencoded `@` in the password, and a value that starts with a character that would end it.
            'URL password with an @' => ['Could not connect to mysql://root:P@ss-canary-at@db:3306/app', 'ss-canary-at', '://[redacted]@db:3306'],
            'URL password before a JSON value with an @' => ['{"dsn":"mysql://root:canary-json-dsn@db","mail":"a@b.test"}', 'canary-json-dsn', '"mail":"a@b.test"'],
            // A `/` or a space in a URL password must be percent-encoded (docs/security.md, "Redaction").
            'URL password with an encoded slash' => ['Could not connect to mysql://root:pa%2Fss-canary-slash@db/app', 'ss-canary-slash', '://[redacted]@db/app'],
            'URL password with an encoded space' => ['Could not connect to mysql://root:pa%20ss-canary-space@db', 'ss-canary-space', '://[redacted]@db'],
            'value that starts with &' => ['Login failed password=&canary-amp now', 'canary-amp', 'password=[redacted] now'],
            'key=value' => ['Login failed for user=bob password=canary-kv now', 'canary-kv', 'password=[redacted] now'],
            'query parameter' => ['GET https://api.example.com/v1?access_token=canary-query&page=2 failed', 'canary-query', 'access_token=[redacted]&page=2'],
            'JSON pair' => ['Body: {"user":"bob","client_secret":"canary-json","n":1}', 'canary-json', '"client_secret":"[redacted]"'],
            'JSON pair with spaces' => ['{"api_key" : "canary-json-space"}', 'canary-json-space', '"api_key" : "[redacted]"'],
            'escaped JSON pair' => ['payload {\"password\":\"canary-escaped\",\"x\":1}', 'canary-escaped', '\"password\":\"[redacted]\"'],
            'JSON pair with an escaped quote' => ['{"password":"canary-a\"canary-b","n":1}', 'canary-b', '"password":"[redacted]","n":1'],
            'header line' => ["Request failed\nX-Api-Key: canary-header-line\nAccept: json", 'canary-header-line', "X-Api-Key: [redacted]\nAccept: json"],
            'unquoted JSON value' => ['{"pin_password":123456,"n":1}', '123456', '"pin_password":[redacted],"n":1'],
            'Slack webhook' => ['POST https://hooks.slack.com/services/T000/B000/canarySlack failed', 'canarySlack', 'https://hooks.slack.com/services/[redacted] failed'],
            'escaped Slack webhook' => ['"https:\/\/hooks.slack.com\/services\/T0\/B0\/canaryEscaped"', 'canaryEscaped', 'hooks.slack.com\/services/[redacted]'],
            'Discord webhook' => ['https://discord.com/api/webhooks/123/canaryDiscord', 'canaryDiscord', 'discord.com/api/webhooks/[redacted]'],
            'Discordapp webhook' => ['https://discordapp.com/api/webhooks/123/canaryDiscordApp', 'canaryDiscordApp', 'discordapp.com/api/webhooks/[redacted]'],
            'Outlook webhook' => ['https://outlook.office.com/webhook/abc/canaryOutlook', 'canaryOutlook', 'outlook.office.com/webhook/[redacted]'],
            'Office webhook' => ['https://contoso.webhook.office.com/webhookb2/canaryOffice', 'canaryOffice', 'contoso.webhook.office.com/[redacted]'],
            'Slack workflow webhook' => ['https://hooks.slack.com/workflows/T0/A0/canaryWorkflow', 'canaryWorkflow', 'hooks.slack.com/workflows/[redacted]'],
            'Slack trigger webhook' => ['https://hooks.slack.com/triggers/T0/1/canaryTrigger', 'canaryTrigger', 'hooks.slack.com/triggers/[redacted]'],
            'CLI option' => ['mysqldump --user=root --password=canary-cli app failed', 'canary-cli', '--password=[redacted] app'],
            'JSON-escaped line break' => ['"APP_ENV=prod\\nDB_PASSWORD=canary-escaped-env\\nX=1"', 'canary-escaped-env', 'DB_PASSWORD=[redacted]'],
            'JSON list value' => ['Request {"X-Api-Key":["canary-json-list"],"n":1}', 'canary-json-list', '"X-Api-Key":[redacted],"n":1'],
            'JSON object value' => ['{"password":{"old":"canary-obj-a","new":"canary-obj-b"},"n":1}', 'canary-obj-b', '"password":[redacted],"n":1'],
            'scheme-split credential' => ['curl -H authorization=Basic canaryBasicdXNlcjpwYXNz -X POST', 'canaryBasic', 'authorization=[redacted] -X POST'],
            'scheme-split credential with Digest' => ['proxy_authorization=Digest canaryDigest next', 'canaryDigest', 'proxy_authorization=[redacted] next'],
            'PHP array syntax' => ["['user' => 'bob', 'password' => 'canary-php-array']", 'canary-php-array', "'password' => '[redacted]'"],
            'print_r syntax' => ["Array\n(\n    [password] => canary print-r-tail\n    [user] => bob\n)", 'print-r-tail', "[password] => [redacted]\n    [user] => bob"],
            'scheme value inside braces' => ['headers={authorization=Bearer canary.braces, accept=json}', 'canary.braces', 'headers={authorization=[redacted], accept=json}'],
            'single-quoted bracket in a list' => ["{'token': ['a]', 'canary-repr'], 'n': 1}", 'canary-repr', "{'token': [redacted], 'n': 1}"],
            'var_export array' => ["array (\n  'password' => \n  array (\n    0 => 'canary-var-export',\n    1 => 'b)',\n  ),\n  'user' => 'bob',\n)", 'canary-var-export', "'password' => \n  [redacted],\n  'user' => 'bob'"],
            'var_export array on one line' => ["['password' => array ( 0 => 'canary-var-inline', ), 'n' => 1]", 'canary-var-inline', "'password' => [redacted], 'n' => 1"],
            'percent-encoded pair' => ['GET /auth?redirect=%2Flogin%3Fpassword%3Dcanary-encoded-pair%26next%3D1&x=1', 'canary-encoded-pair', 'password%3D[redacted]%26next%3D1&x=1'],
            // A mismatched closer never ends a bracketed value.
            'mismatched closer in JSON' => ['{"token": ["a", "b") canary-mismatch-json], "n": 1}', 'canary-mismatch-json', '{"token": [redacted], "n": 1}'],
            'mismatched closer after =' => ['token=[x) canary-mismatch-eq] tail', 'canary-mismatch-eq', 'token=[redacted] tail'],
            'unclosed bracket' => ['{"token": [x) canary-unclosed', 'canary-unclosed', '{"token": [redacted]'],
            // A line-scoped value runs to the end of its line, whatever its brackets.
            'array after a plain colon' => ["password: array (x) canary-line-colon\nnext: 1", 'canary-line-colon', "password: [redacted]\nnext: 1"],
            'array after print_r' => ["Array\n(\n    [password] => array (x) canary-line-print\n    [user] => bob\n)", 'canary-line-print', "[password] => [redacted]\n    [user] => bob"],
            'bracket after a plain colon' => ["X-Api-Key: [x] canary-after-bracket\nAccept: json", 'canary-after-bracket', "X-Api-Key: [redacted]\nAccept: json"],
            // A line-scoped value that starts on the next line.
            'print_r nested array' => ["Array\n(\n    [password] => Array\n        (\n            [0] => canary-print-nested\n        )\n\n    [next] => 1\n)", 'canary-print-nested', "[password] => [redacted]\n\n    [next] => 1\n)"],
            'array on the line after a colon' => ["password:\narray ( 0 => 'canary-next-colon', )\nnext: 1", 'canary-next-colon', "password:\n[redacted]\nnext: 1"],
            'array on the line after print_r' => ["[password] =>\n  array (\n    0 => 'canary-next-print',\n  )\n[next] => 1", 'canary-next-print', "[password] =>\n  [redacted]\n[next] => 1"],
            'bracket on the line after a colon' => ["password:\n  ['canary-next-bracket',\n   'b']\nnext: 1", 'canary-next-bracket', "password:\n  [redacted]\nnext: 1"],
            'text after the closer on the next line' => ["password:\n(a) canary-after-closer\nnext: 1", 'canary-after-closer', "password:\n[redacted]\nnext: 1"],
            // A print_r block ends at its own `)` line, whatever its values hold.
            'print_r block with a parenthesis in a value' => ["Array\n(\n    [password] => Array\n        (\n            [0] => smile :)\n            [1] => canary-print-paren\n        )\n\n    [user] => bob\n)", 'canary-print-paren', "[password] => [redacted]\n\n    [user] => bob\n)"],
            'print_r block after =' => ["password=Array\n(\n    [0] => smile :)\n    [1] => canary-eq-paren\n)\nafter=1", 'canary-eq-paren', "password=[redacted]\nafter=1"],
            'print_r object block' => ["[token] => stdClass Object\n        (\n            [a] => :)\n            [b] => canary-print-object\n        )\n", 'canary-print-object', "[token] => [redacted]\n"],
            'print_r block with CRLF' => ["Array\r\n(\r\n    [password] => Array\r\n        (\r\n            [0] => smile :)\r\n            [1] => canary-print-crlf\r\n        )\r\n\r\n    [user] => bob\r\n)", 'canary-print-crlf', "[password] => [redacted]\r\n\r\n    [user] => bob\r\n)"],
            'print_r block after = with CRLF' => ["password=Array\r\n(\r\n    [0] => smile :)\r\n    [1] => canary-eq-crlf\r\n)\r\nafter=1", 'canary-eq-crlf', "password=[redacted]\r\nafter=1"],
            'print_r block on the line after the key' => ["[password] =>\n    Array\n    (\n        [0] => :)\n        [1] => canary-next-block\n    )\n[next] => 1", 'canary-next-block', "[password] =>\n    [redacted]\n[next] => 1"],
            'print_r value line that starts with a parenthesis' => ["password=Array\n(\n    [0] => a\n)b canary-close-text\n    [1] => x\n)\nafter=1", 'canary-close-text', "password=[redacted]\nafter=1"],
            'unclosed print_r block' => ["password=Array\n(\n    [0] => :)\n    [1] => canary-unclosed-block", 'canary-unclosed-block', 'password=[redacted]'],
            // Print_r blocks with trailing spaces, and enums.
            'print_r block with trailing spaces' => ["[password] => Array   \n        (\n            [0] => :)\n            [1] => canary-trailing-space\n        )\n\n    [n] => 1", 'canary-trailing-space', "[password] => [redacted]\n\n    [n] => 1"],
            'print_r enum block' => ["[password] => Suit Enum:string\n        (\n            [name] => canary-enum\n            [value] => x\n        )\n\n    [n] => 1", 'canary-enum', "[password] => [redacted]\n\n    [n] => 1"],
            // Var_export objects.
            'var_export object cast' => ["'password' => \n  (object) array(\n     'v' => 'canary-object-cast',\n  ),\n  'n' => 1", 'canary-object-cast', "'password' => \n  [redacted],\n  'n' => 1"],
            'var_export __set_state' => ["'password' => \\App\\Key::__set_state(array(\n 'v' => 'canary-set-state',\n)),\n'n' => 1", 'canary-set-state', "'password' => [redacted],\n'n' => 1"],
            'not an array keyword' => ['password=arrayx (y) z', 'arrayx', 'password=[redacted] (y) z'],
            // YAML-style values on the following lines.
            'YAML value on the next line' => ["password:\n  canary-yaml-next\nnext: 1", 'canary-yaml-next', "password:\n  [redacted]\nnext: 1"],
            'nested YAML value' => ["db:\n  password:\n    canary-yaml-nested\n  host: x", 'canary-yaml-nested', "  password:\n    [redacted]\n  host: x"],
            'YAML literal block' => ["private_key: |\n  canary-yaml-block\n\n  more-canary-yaml\nnext: 1", 'more-canary-yaml', "private_key: [redacted]\nnext: 1"],
            'YAML folded block' => ["password: >-\n  canary-yaml-folded", 'canary-yaml-folded', 'password: [redacted]'],
            'YAML value before a blank line' => ["password:\n  canary-yaml-blank\n\nnext: 1", 'canary-yaml-blank', "password:\n  [redacted]\n\nnext: 1"],
            // A sequence at the key's indentation, and a block indicator with a comment.
            'YAML sequence at the key indentation' => ["api_key:\n- canary-seq\n- more-canary-seq\nnext: 1", 'more-canary-seq', "api_key:\n[redacted]\nnext: 1"],
            'nested YAML sequence at the key indentation' => ["db:\n  password:\n  - canary-nested-seq\n  host: x", 'canary-nested-seq', "  password:\n  [redacted]\n  host: x"],
            'YAML block with a comment' => ["private_key: | # pem\n  canary-yaml-comment\nnext: 1", 'canary-yaml-comment', "private_key: [redacted]\nnext: 1"],
            'YAML block with a long comment' => ["private_key: |- # the PEM key of the payment API\n  canary-yaml-long-comment\nnext: 1", 'canary-yaml-long-comment', "private_key: [redacted]\nnext: 1"],
            'text after a block indicator is not a block' => ["token: | not a block\n  visible-deeper\nnext: 1", 'not a block', "token: [redacted]\n  visible-deeper\nnext: 1"],
            'YAML list' => ["api_key:\n  - canary-yaml-list\nnext: 1", 'canary-yaml-list', "api_key:\n  [redacted]\nnext: 1"],
            'array after =' => ['password=array (canary-eq-array) next=1', 'canary-eq-array', 'password=[redacted] next=1'],
            'bracket over lines after a plain colon' => ["password: [a,\nb] canary-after-lines\nnext: 1", 'canary-after-lines', "password: [redacted]\nnext: 1"],
            'URL password without a user' => ['Redis failed at redis://:canary-redis@cache:6379', 'canary-redis', 'redis://[redacted]@cache'],
            'URL password with escaped slashes' => ['{"dsn":"mysql:\\/\\/root:canary-escaped-dsn@db\\/app"}', 'canary-escaped-dsn', 'mysql:\\/\\/[redacted]@db'],
            'a key with a trailing digit' => ['password2=canary-digit next', 'canary-digit', 'password2=[redacted] next'],
            'a camelCase key with a trailing digit' => ['{"apiKey2":"canary-camel-digit"}', 'canary-camel-digit', '"apiKey2":"[redacted]"'],
            'a URL-encoded key' => ['GET /v1?api%5Fkey=canary-encoded&page=2', 'canary-encoded', 'api%5Fkey=[redacted]&page=2'],
        ];
    }

    #[DataProvider('patterns')]
    public function test_pattern_rules(string $text, string $secret, string $expected): void
    {
        $redacted = $this->redactor()->text($text);

        self::assertStringNotContainsString($secret, $redacted);
        self::assertStringContainsString($expected, $redacted);
    }

    /**
     * Serialized PHP inside free text: the exception of a failed
     * insert of a job payload, raw and JSON-escaped once, with strings that
     * hold a brace, a quote, a line break, a multibyte letter and a
     * surrogate pair before the secret.
     *
     * Rejects: no serialized rule (the pair rules find only `s`, `O` and
     * `data`); a fragment that ends at the first `}` inside a string (the
     * secret after it stays); a fragment that ends at the first quote; and a
     * JSON-escaped string skipped by its escaped length instead of its
     * decoded bytes.
     *
     * @return array<string, array{string, string, string}>
     */
    public static function serializedTexts(): array
    {
        $object = new stdClass;
        $object->note = "a}b\"c\n\u{00FC}\u{1F600}{";
        $object->apiToken = 'sk_live_canary_object';
        $command = serialize($object);
        $array = serialize(['note' => 'x}y', 'n' => 1, 'customer' => 'canary-array']);
        $payload = json_encode(['uuid' => 'u1', 'data' => ['command' => $command]], JSON_UNESCAPED_SLASHES);
        $ascii = json_encode(['data' => ['command' => $command]], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        // serialize() of `class SyncJob { protected $url = 'https://…'; public $queue = null; }`, and the payload as
        // Queue::createPayload() encodes it (JSON_UNESCAPED_UNICODE only): `\u0000`, `\/` and `\\` appear.
        $class = 'App\\Jobs\\SyncJob';
        $property = "\0*\0url";
        $job = 'O:'.strlen($class).':"'.$class.'":2:{s:'.strlen($property).':"'.$property.'";'
            .serialize('https://hooks.example.test/v1/sync?token=canary-url-token').'s:5:"queue";N;}';
        $laravel = json_encode(['uuid' => 'u2', 'displayName' => $class, 'data' => ['commandName' => $class, 'command' => $job]], JSON_UNESCAPED_UNICODE);
        $insert = "SQLSTATE[HY000]: General error: 5 database is locked (Connection: sqlite, SQL: insert into \"jobs\" (\"queue\", \"payload\", \"attempts\") values (default, {$laravel}, 0))";
        $insertTail = '(Connection: sqlite, SQL: [redacted])';

        return [
            'raw object' => ["insert failed: {$command} (Connection: x)", 'sk_live_canary_object', 'insert failed: [redacted] (Connection: x)'],
            'raw array' => ["values ({$array}, 2)", 'canary-array', 'values ([redacted], 2)'],
            'JSON-escaped object' => ["insert into \"jobs\" values ({$payload}, 0)", 'sk_live_canary_object', 'values ({"uuid":"u1","data":{"command":"[redacted]"}}, 0)'],
            'JSON-escaped object with unescaped unicode' => ["values ({$ascii})", 'sk_live_canary_object', 'values ({"data":{"command":"[redacted]"}})'],
            'after an escaped line break' => ['"line\\n'.substr((string) json_encode($command), 1), 'sk_live_canary_object', '"line\\n[redacted]'],
            'cut fragment' => ['failed: '.substr($command, 0, -12), 'sk_live_cana', 'failed: [redacted]'],
            'doubly escaped' => ['values '.json_encode(json_encode(['command' => $command])).' tail-canary', 'sk_live_canary_object', 'values "{\\"command\\":\\"[redacted]'],
            'two fragments' => ["a {$array} b {$command} c", 'canary', 'a [redacted] b [redacted] c'],
            'string of a failed cache upsert' => ['values (laravel_cache_stripe, '.serialize('sk_live_canary_cache_x').', 1790000000)', 'sk_live_canary_cache', 'values (laravel_cache_stripe, [redacted], 1790000000)'],
            'string with a quote and a semicolon' => ['value '.serialize('a";b canary-string-quote').' tail', 'canary-string-quote', 'value [redacted] tail'],
            'JSON-escaped string' => ['{"v":'.json_encode(serialize('canary-escaped-string')).'}', 'canary-escaped-string', '{"v":"[redacted]"}'],
            'Laravel payload of a class with a protected property' => [$insert, 'canary-url-token', $insertTail],
        ];
    }

    /**
     * Rejects: serialized fragments or SQL bindings surviving free-text projection.
     * Still passes: prose outside serialized fragments and query tails remains readable.
     */
    #[DataProvider('serializedTexts')]
    public function test_serialized_php_in_free_text_is_redacted(string $text, string $secret, string $expected): void
    {
        $redacted = $this->redactor()->text($text);

        self::assertStringNotContainsString($secret, $redacted);
        self::assertStringContainsString($expected, $redacted);
    }

    /**
     * Rejects: a serialized rule that belongs to the built-in lists, so
     * `defaults: false` shows the serialized payload again.
     */
    public function test_serialized_php_is_redacted_without_the_defaults(): void
    {
        $this->app['config']->set('orrery.redact', ['defaults' => false]);

        self::assertSame('x [redacted] y', $this->redactor()->text('x '.serialize(['k' => 'canary-off']).' y'));
    }

    /**
     * Serialized PHP escaped two or more levels (a payload JSON-encoded
     * twice: an exception message that holds a JSON log line that holds a
     * serialized value). Its lengths cannot be followed, so it is redacted
     * from its opener to the end of the string value that holds it (the
     * first quote with an even run of backslashes before it), or to the end
     * of the text.
     *
     * Rejects: a string alone at two or three levels that stays because its
     * `";` is not found at its declared length (whole or cut); an end at the
     * first quote of any escaping (the secret after the opener's quote
     * stays); an end only at a quote with no backslash before it (the
     * closing quote after an escaped backslash is missed, so the rest of the
     * text goes); an end at a quote after an even run of two backslashes
     * only (the run of four is missed); an opener after an even run that
     * ends at a string value (it cannot come from JSON escaping).
     * Still passes: a rule that takes a quote after six or more backslashes
     * for an escaped one (no case has such a run).
     *
     * @return array<string, array{string, string}>
     */
    public static function deeplyEscapedTexts(): array
    {
        $string = serialize('Zq9X7wPkLm3VbN2c8RtY');
        $twice = (string) json_encode(['log' => json_encode(['k' => $string])]);
        $thrice = (string) json_encode(['outer' => json_encode(['log' => json_encode(['k' => $string])])]);
        $object = new stdClass;
        $object->note = 'Zq9X7wPkLm3VbN2c8RtY';
        $objectTwice = (string) json_encode(['log' => json_encode(['k' => serialize($object)])]);

        return [
            'a whole string, two levels' => [$twice.' end', '{"log":"{\\"k\\":\\"[redacted]"} end'],
            'a whole string, three levels' => [$thrice.' end', '{"outer":"{\\"log\\":\\"{\\\\\\"k\\\\\\":\\\\\\"[redacted]"} end'],
            'a cut string, two levels' => [substr($twice, 0, (int) strpos($twice, 'Lm3') + 3), '{"log":"{\\"k\\":\\"[redacted]'],
            'a string, two levels, without a closing quote' => ['note s:20:\\\\\\"Zq9X7wPkLm3VbN2c8RtY\\\\\\"; tail', 'note [redacted]'],
            'a string, two levels, closed after an escaped backslash' => ['{"k":"s:20:\\\\\\"Zq9X7wPkLm3VbN2c8RtY\\\\\\"; c:\\\\"} end', '{"k":"[redacted]"} end'],
            'a string with two backslashes before its quote (to the end of the text)' => ['{"k":"s:20:\\\\"Zq9X7wPkLm3VbN2c8RtY" end', '{"k":"[redacted]'],
            'a string, two levels, closed after four backslashes' => ['{"k":"s:20:\\\\\\"Zq9X7wPkLm3VbN2c8RtY\\\\\\"; c:\\\\\\\\"} end', '{"k":"[redacted]"} end'],
            'a whole object, two levels (to the end of the text)' => [$objectTwice.' end', '{"log":"{\\"k\\":\\"[redacted]'],
            'a cut object, two levels' => [substr($objectTwice, 0, (int) strpos($objectTwice, 'Lm3') + 3), '{"log":"{\\"k\\":\\"[redacted]'],
        ];
    }

    /**
     * A serialized string alone, raw or escaped once, whose `";` is not at
     * its declared length (cut, or a wrong length): it cannot be measured,
     * so it is redacted from its opener to the end of the string value that
     * holds it when escaped, or to the end of the text when raw. Text with
     * `s:` but no opener stays.
     *
     * Rejects: such a string shown because its end was not found; a raw one
     * redacted only to its first quote (the text after it may still hold the
     * rest of the secret); an escaped one redacted to the end of the text
     * (the rest of the JSON goes); a rule that takes `s:` or `s:5` without a
     * quote for an opener; an escaped one whose length runs past a bare quote
     * redacted only to that quote (the rest of its content stays).
     * Still passes: a rule that ends a raw one at the end of its line.
     *
     * @return array<string, array{string, string}>
     */
    public static function unmeasuredStrings(): array
    {
        return [
            'raw, cut in its content' => ['note s:20:"Zq9X7wPkLm', 'note [redacted]'],
            'raw, cut in its closing' => ['note s:20:"Zq9X7wPkLm3VbN2c8RtY"', 'note [redacted]'],
            'raw, a length that overshoots' => ['note s:22:"Zq9X7wPkLm3VbN2c8RtY"; end tail', 'note [redacted]'],
            'raw, a length that falls short' => ['note s:18:"Zq9X7wPkLm3VbN2c8RtY"; end', 'note [redacted]'],
            'escaped once, cut in its content' => ['{"k":"s:20:\\"Zq9X7wPkLm', '{"k":"[redacted]'],
            'escaped once, cut in its closing' => ['{"k":"s:20:\\"Zq9X7wPkLm3VbN2c8RtY\\', '{"k":"[redacted]'],
            'escaped once, a length that overshoots' => ['{"k":"s:22:\\"Zq9X7wPkLm3VbN2c8RtY\\";","n":1} end', '{"k":"[redacted]","n":1} end'],
            'escaped once, a length that falls short' => ['{"k":"s:18:\\"Zq9X7wPkLm3VbN2c8RtY\\";"} end', '{"k":"[redacted]"} end'],
            'escaped once, a bare quote inside its length (to the end of the text)' => ['{"k":"s:21:\\"Zq9X7wPk"Lm3VbN2c8RtY\\";"} end', '{"k":"[redacted]'],
            'text with s: but no opener stays' => ['plain s: text and s:5 here', 'plain s: text and s:5 here'],
            's:5 with no quote stays' => ['retry in s:5;"later"', 'retry in s:5;"later"'],
            'a name before the opener stays' => ['class:5:"Abcde" x', 'class:5:"Abcde" x'],
        ];
    }

    /**
     * var_export() of a JSON line that holds a serialized string whose
     * secret holds a `"`: the opener's quote, and the secret's, have two
     * backslashes before them, a run that JSON escaping never makes. It is
     * redacted to the end of the text, whole and cut at each point.
     *
     * Rejects: an end at the next quote with an even run of backslashes (the
     * secret's own quote, so its rest stays).
     * Still passes: a rule that redacts such an opener only when its quote
     * has exactly two backslashes before it.
     */
    public function test_an_opener_after_an_even_run_of_backslashes_is_redacted_to_the_end(): void
    {
        $text = 'v='.var_export((string) json_encode(['k' => serialize('Zq9X"7wPkLm3VbN2c8RtY')]), true).' tail';

        self::assertStringContainsString('s:21:\\\\"Zq9X\\\\"7wPk', $text, 'Two backslashes before each quote.');

        foreach ([strlen($text), (int) strpos($text, '7wPk') + 2, (int) strpos($text, '7wPk'), (int) strpos($text, 'Zq9X') + 2] as $cut) {
            $redacted = $this->redactor()->text(substr($text, 0, $cut));

            self::assertSame('v=\'{"k":"[redacted]', $redacted, "Cut at {$cut}.");
        }
    }

    #[DataProvider('unmeasuredStrings')]
    public function test_a_serialized_string_that_does_not_end_at_its_length_is_redacted(string $text, string $expected): void
    {
        self::assertSame($expected, $this->redactor()->text($text));
    }

    #[DataProvider('deeplyEscapedTexts')]
    public function test_serialized_php_escaped_two_or_more_levels_is_redacted(string $text, string $expected): void
    {
        self::assertStringContainsString('\\\\"', $text, 'At least two backslashes before a quote.');
        self::assertSame($expected, $this->redactor()->text($text));
    }

    /**
     * A quoted key whose value stands after a line break, real or escaped
     * (`\n` as two characters): JSON allows any whitespace around the colon.
     *
     * Rejects: a value range that starts at the line break (the value stays in clear text); one that
     * skips only real line breaks, only `\n` and not `\r\n`, or only after the separator; and one that
     * reads the text after the break only as a value, or only as the next key, so that a secret which the
     * other reading hides stays in clear text; one that joins a separator on the next line only to a quoted
     * value; one that reads the closing quote of a hidden value as the opening quote of a new one, and so
     * hides the text after it; and one that reads no value right at the end of a hidden word, and so shows the
     * quoted value of a hidden key.
     * Still passes: a rule that skips other whitespace too (a form feed, a no-break space).
     *
     * @return array<string, array{string, string}>
     */
    public static function valuesOnTheNextLine(): array
    {
        return [
            'string' => ["{\"password\":\n\"canary one\", \"n\": 1}", "{\"password\":\n\"[redacted]\", \"n\": 1}"],
            'string after a space and an indentation' => ["{\"api_key\" :\n    \"canary one\"}", "{\"api_key\" :\n    \"[redacted]\"}"],
            'string after blank lines and a tab' => ["{\"api_key\": \n \n\t\"canary\"}", "{\"api_key\": \n \n\t\"[redacted]\"}"],
            'CRLF' => ["{\"password\":\r\n  \"canary\",\r\n  \"n\": 1}", "{\"password\":\r\n  \"[redacted]\",\r\n  \"n\": 1}"],
            'number' => ["{\"cvv\":\n  4821,\n  \"n\": 1}", "{\"cvv\":\n  [redacted],\n  \"n\": 1}"],
            'word' => ["\"password\":\n  canary\nnext", "\"password\":\n  [redacted]\nnext"],
            'list' => ["{\"token\":\n[\n \"canary\",\n \"b]\"\n], \"n\": 1}", "{\"token\":\n[redacted], \"n\": 1}"],
            'object' => ["{\"password\":\n  {\n    \"old\": \"canary\", \"new\": {\"a\": \"b\"}\n  },\n \"n\": 1}", "{\"password\":\n  [redacted],\n \"n\": 1}"],
            'key in a nested object' => ["{\"db\":\n{\"user\":\n\"bob\",\n\"password\":\n\"canary\"}, \"n\": 1}", "{\"db\":\n{\"user\":\n\"bob\",\n\"password\":\n\"[redacted]\"}, \"n\": 1}"],
            'PHP pair' => ["['password' =>\n    'canary', 'n' => 1]", "['password' =>\n    '[redacted]', 'n' => 1]"],
            'key with a space' => ["{\"user password\":\n\"canary\", \"n\": 1}", "{\"user password\":\n\"[redacted]\", \"n\": 1}"],
            'key with a space before deeper lines' => ["\"user password\":\n  - canary\n  - canary-b\nnext: 1", "\"user password\":\n  [redacted]\nnext: 1"],
            'line break before the separator' => ["{\"password\"\n  : \"canary\", \"n\": 1}", "{\"password\"\n  : \"[redacted]\", \"n\": 1}"],
            'line breaks around the separator' => ["{\"password\"\r\n:\r\n\"canary\"}", "{\"password\"\r\n:\r\n\"[redacted]\"}"],
            'escaped string' => ['{\"password\":\n  \"canary one\",\n  \"n\": 1}', '{\"password\":\n  \"[redacted]\",\n  \"n\": 1}'],
            'escaped CRLF' => ['{\"password\":\r\n\"canary\",\"n\":1}', '{\"password\":\r\n\"[redacted]\",\"n\":1}'],
            'escaped line break before the separator' => ['{\"password\"\n: \"canary\",\"n\":1}', '{\"password\"\n: \"[redacted]\",\"n\":1}'],
            'escaped number' => ['{\"cvv\":\n4821,\"n\":1}', '{\"cvv\":\n[redacted],\"n\":1}'],
            'escaped twice' => ['{\\\\\"password\\\\\":\\\\n  \\\\\"canary\\\\\",\\\\\"n\\\\\":1}', '{\\\\\"password\\\\\":\\\\n  \\\\\"[redacted]\\\\\",\\\\\"n\\\\\":1}'],
            'escaped line breaks with bare quotes' => ['{"password":\n"canary", \'token\' =>\n\'canary\'}', '{"password":\n"[redacted]", \'token\' =>\n\'[redacted]\'}'],
            'escaped line break after a key with a space' => ['[\'user password\' =>\n\'canary\', \'n\' => 1]', '[\'user password\' =>\n\'[redacted]\', \'n\' => 1]'],
            'escaped var_export array' => ['\'password\' => \n  array (\n    0 => \'canary\',\n  ),\n  \'n\' => 1', '\'password\' => \n  [redacted],\n  \'n\' => 1'],
            'escaped var_export array after a key with a space' => ['\'user password\' => \n  array (\n    0 => \'canary\',\n  ),\n  \'n\' => 1', '\'user password\' => \n  [redacted],\n  \'n\' => 1'],
            'static call on the next line' => ["'password' =>\nToken::__set_state(array(\n 'v' => 'canary',\n)),\n'n' => 1", "'password' =>\n[redacted],\n'n' => 1"],
            'value that looks like a pair of another key' => ["\"token\":\nY2FuYXJ5==\nnext", "\"token\":\n[redacted]\nnext"],
            // The text on the next line is a key with a value of its own: both are hidden.
            'quoted secret key on the next line' => ["\"password\":\n\"api_key\": \"canary\"", "\"password\":\n\"[redacted]\": \"[redacted]\""],
            'secret key with a space on the next line' => ["\"password\":\n\"user token\": \"canary\"", "\"password\":\n\"[redacted]\": \"[redacted]\""],
            'secret key with the other quote on the next line' => ["\"password\":\n\"user's token\": \"canary\"", "\"password\":\n\"[redacted]\": \"[redacted]\""],
            'secret key before a crossed separator on the next line' => ["\"password\":\n\"api_key\"\n: \"canary\"", "\"password\":\n\"[redacted]\"\n: \"[redacted]\""],
            'print_r secret key on the next line' => ["'password' =>\n[token] => canary one", "'password' =>\n[redacted] => [redacted]"],
            'plain secret key on the next line' => ["\"password\":\napi_key: canary one", "\"password\":\n[redacted] [redacted]"],
            'escaped plain secret key on the next line' => ['\"password\":\napi_key: canary one', '\"password\":\n[redacted] [redacted]'],
            'variable on the next line' => ["\"password\":\n\$token = canary", "\"password\":\n[redacted] = [redacted]"],
            'pair in parentheses on the next line' => ["\"password\":\n(token: canary one)", "\"password\":\n[redacted] [redacted]"],
            'secret key after another key on the next line' => ["\"password\":\nurl:token: canary one", "\"password\":\n[redacted] [redacted]"],
            'secret key after a crossed separator' => ["\"password\"\n: \"api_key\": \"canary\"", "\"password\"\n: \"[redacted]\": \"[redacted]\""],
            'two crossed separators' => ["\"password\"\n: \"api_key\"\n: \"canary\"", "\"password\"\n: \"[redacted]\"\n: \"[redacted]\""],
            'a crossed separator, then a value on the next line' => ["\"password\"\n: \"api_key\":\n\"canary\"", "\"password\"\n: \"[redacted]\":\n\"[redacted]\""],
            'a secret key on the same line, then a value on the next line' => ["\"password\": \"api_key\":\n\"canary\"", "\"password\": \"[redacted]\":\n\"[redacted]\""],
            'escaped, two crossed separators' => ['\"password\"\n: \"api_key\"\n: \"canary\"', '\"password\"\n: \"[redacted]\"\n: \"[redacted]\"'],
            'string that holds a header line' => ["{\"password\":\n\"my token: canary\", \"canary two\"}\nnext", "{\"password\":\n\"[redacted]\nnext"],
            'number after a line break before the separator' => ["{\"cvv\"\n: 4821}", "{\"cvv\"\n: [redacted]}"],
            'object after a line break before the separator' => ["{\"password\"\n: {\"old\": \"canary\"}}", "{\"password\"\n: [redacted]}"],
            'line break before the arrow' => ["['password'\n  => 'canary']", "['password'\n  => '[redacted]']"],
            'escaped tab after an escaped line break' => ['{\"password\":\n\t\"canary\"}', '{\"password\":\n\t\"[redacted]\"}'],
            'line break after an equals sign' => ["\"password\" =\n'canary one'", "\"password\" =\n'[redacted]'"],
            'escaped quoted word before more text' => ['\"user token\":\n\"a\" canary', '\"user token\":\n[redacted]'],
            'quoted value of a plain key after an escaped line break' => ['"password":\napi_key:"canary one"', '"password":\n[redacted]"[redacted]"'],
            'the same with an equals sign and single quotes' => ['"password":\nDB_PASSWORD=\'canary one\'', '"password":\n[redacted]\'[redacted]\''],
            'hidden value that ends like a key, before a trace' => [
                "{\n    \"id\": \"7\"\n}\nBody: {\"password\": \"token=\"}\n#0 /app/Foo.php(12): bar()\n#1 {main}",
                "{\n    \"id\": \"7\"\n}\nBody: {\"password\": \"[redacted]\"}\n#0 /app/Foo.php(12): bar()\n#1 {main}",
            ],
            'header line that ends like a key, before more lines' => [
                "Field \"a\"\nAuthorization failed, token: invalid token:\n    at Foo.bar (a.js:1)\nnext",
                "Field \"a\"\nAuthorization failed, token: [redacted]\n    at Foo.bar (a.js:1)\nnext",
            ],
            'string that starts like a secret pair' => ["{\"password\":\n\"token: canary one\"}", "{\"password\":\n\"[redacted]\"}"],
        ];
    }

    #[DataProvider('valuesOnTheNextLine')]
    public function test_a_value_on_the_line_after_its_quoted_key_is_redacted(string $text, string $expected): void
    {
        self::assertSame($expected, $this->redactor()->text($text));
    }

    /**
     * A pair inside a hidden value whose own value ends after it: the hidden value runs to the end of its
     * line (`key: value`), and the pair's list or string goes on over the next lines.
     *
     * Rejects: a scan that skips over a hidden value, or that reads no value which starts inside one, so the
     * rest of the list or string after the line break stays in clear text; with and without a quote before
     * a line break elsewhere in the text; and a key whose opening quote starts inside a hidden word read as
     * quoted (`\"token:` after `password==`), so only the first word of its line is hidden (0.5.6's reading,
     * which the floor keeps).
     * Still passes: a rule that reads a value inside a hidden word or line only when it starts with a quote
     * or a bracket (a word or a line value inside a hidden one ends at the same line break).
     *
     * @return array<string, array{string, string}>
     */
    public static function valuesThatEndAfterAHiddenOne(): array
    {
        return [
            'list after a key with a space' => ["{\"user token\": null, \"api_key\": [\n\"canary one\"]}", '{"user token": [redacted]}'],
            'list, a quote before a line break' => ["{\"user token\": null, \"api_key\": [\n  \"canary\"\n]}", '{"user token": [redacted]}'],
            'object after a header line' => ["Invalid token: response {\"api_key\": {\n    \"value\": \"canary\"\n}}", 'Invalid token: [redacted]}'],
            'string over two lines' => ["token: x, 'api_key' => 'canary\none', 'n' => 1", "token: [redacted]', 'n' => 1"],
            'key whose opening quote starts inside a hidden word' => ['password==\"token: canary one', 'password=[redacted]"token: [redacted]'],
        ];
    }

    /**
     * Texts where the scans of this release alone show a secret that 0.5.6 hid: a list, an object, a
     * var_dump() value or a Symfony string read inside a hidden value blocks the line or word reading of a
     * later secret key. The floor (PairScanFloor) hides them again.
     *
     * Rejects: a redactor without the floor, without the floor's scan over line breaks (the last two rows
     * before the Symfony one), or one that drops the floor's ranges when it merges.
     * Still passes: a redactor that hides more of these texts.
     *
     * @return array<string, array{string, string}>
     */
    public static function valuesThat056Hid(): array
    {
        return [
            'line value inside a list' => ["token: x, \"api_key\": [\npassword: p4ss]w0rd", 'w0rd'],
            'scheme inside an object' => ["token: x, \"api_key\": {\nAuthorization: Basic dXNlcjpw}YXNz", 'YXNz'],
            'word inside a list' => ["token: x, \"api_key\": [\npassword=]s3cret more", 's3cret'],
            'list inside a line value' => ['password: "api_key": [a, token: x]s3cret', 's3cret'],
            'object after a dump key' => ["[\"password\"]=>\"api_key\": {token: x, \n)\n{]s3cret more", 's3cret'],
            'over a line break, after a dump key' => ["[\"password\"]=>p4ss]w0rdpassword: )]Array\n()'token' =>Authorization: Basic dXNlcjpwarray(1) {password=array(1) {\"\"\"\\n]s3cret", 's3cret'],
            'quoted key before a line break' => ["'}[\"password\"]=>'token' =>\n  {password=[\"password\"]=>int(4)Array\n(p4ss]w0rdtoken: x, ", 'w0rd'],
            'after a Symfony string' => ["public \$token =>string(6) \"canary\"\"\"\"password=\"api_key\": {\n  password: }]s3cret[\"password\"]=>'token' =>})\"", 's3cret'],
        ];
    }

    #[DataProvider('valuesThat056Hid')]
    public function test_a_value_that_0_5_6_hid_stays_hidden(string $text, string $secret): void
    {
        self::assertStringNotContainsString($secret, $this->redactor()->text($text));
    }

    /**
     * Texts where a range that only this release hides cut off the start of a later encoded pair or
     * configured pattern, so its rest showed, where 0.5.6 hid it.
     *
     * Rejects: a floor that covers only the pair step, and not the encoded pairs and the configured patterns
     * that run after it.
     * Still passes: a redactor that hides more of these texts.
     *
     * @return array<string, array{string, string, list<string>}>
     */
    public static function valuesThat056HidAfterThePairs(): array
    {
        $pem = '~-----BEGIN [A-Z ]*PRIVATE KEY-----[\s\S]*?-----END [A-Z ]*PRIVATE KEY-----~';

        return [
            'configured pattern after a dump key' => ["Invalid key [\"private_key\"]=>\n-----BEGIN PRIVATE KEY-----\nMIIEvQIBADANcanary\n-----END PRIVATE KEY-----", 'MIIEvQIBADANcanary', [$pem]],
            'encoded pair after a dump key' => ['["password"]=>\n'."\n".'token%3Dabc\npassword%3Ds3cret', 's3cret', []],
            'encoded pair after an escaped ampersand' => ['\\u0026password%3Ds3cret', 's3cret', []],
            'encoded pair after a path' => ['C:\\Users\\a\\password%3Ds3cret', 's3cret', []],
            'empty match before a marker pattern' => ['x s3cret y', 's3cret', ['/(?=s3cret)/', '/acted\]\w*/']],
            'encoded pair inside an unknown value' => ['\'password\' =>\n  weird(1) secret%3Dabc\nmore-of-the-secret', 'more-of-the-secret', []],
        ];
    }

    /**
     * Rejects: an encoded pair whose key follows an escaped line break (`\npassword%3D`) not read, because the
     * `n` before the key reads as part of a word; 0.5.6 showed its value too.
     * Still passes: a rule that also reads a key after other escapes (`\u`).
     */
    public function test_an_encoded_pair_after_an_escaped_line_break_is_redacted(): void
    {
        self::assertSame('{"m":"line\\npassword%3D[redacted]"}', $this->redactor()->text('{"m":"line\\npassword%3Ds3cret"}'));
    }

    /**
     * @param  list<string>  $patterns
     */
    #[DataProvider('valuesThat056HidAfterThePairs')]
    public function test_a_value_that_0_5_6_hid_after_the_pairs_stays_hidden(string $text, string $secret, array $patterns): void
    {
        $this->app['config']->set('orrery.redact.patterns', $patterns);

        self::assertStringNotContainsString($secret, $this->redactor()->text($text));
    }

    /**
     * Rejects: an empty match whose marker is printed but left out of the source map, so the later pattern's
     * span maps without the marker's shift and shows the start of the secret (`x s3cr[redacted]`); a pipeline
     * that fails (`[redaction failed]`).
     * Still passes: a pattern step that prints no marker for the empty match and hides the same bytes.
     */
    public function test_an_empty_match_before_a_marker_pattern_hides_the_whole_value(): void
    {
        $this->app['config']->set('orrery.redact.patterns', ['/(?=s3cret)/', '/acted\]\w*/']);

        self::assertSame('x [redacted] y', $this->redactor()->text('x s3cret y'));
    }

    /**
     * The floor, on 30,000 seeded texts of 4 to 18 tokens (FUZZ_TOKENS and FUZZ_TOKENS_AFTER_PAIRS) with a
     * configured multi-line pattern: every byte that 0.5.6's steps after the shared ones hide (pipeline() with
     * the floor: PairScanFloor's scan and encoded pair, then the patterns) is in the bytes that text() hides
     * (hiddenBytes()). The local run of 120,000 texts of the same generator found 274 texts where the steps of
     * this release alone hid less.
     *
     * Rejects: a text() without the floor's pipeline, a floor pipeline without its encoded pairs or patterns,
     * or a merge that drops or cuts a range.
     * Still passes: a floor that is not 0.5.6's code (PairScanFloor's header names the copy).
     */
    public function test_no_byte_that_0_5_6_hid_is_shown(): void
    {
        $this->app['config']->set('orrery.redact.patterns', ['~-----BEGIN [A-Z ]*PRIVATE KEY-----[\s\S]*?-----END [A-Z ]*PRIVATE KEY-----~']);
        $redactor = $this->redactor();
        $rules = (new ReflectionMethod($redactor, 'valid'))->invoke($redactor);
        $shared = new ReflectionMethod($redactor, 'shared');
        $pipeline = new ReflectionMethod($redactor, 'pipeline');
        $hidden = new ReflectionMethod($redactor, 'hiddenBytes');
        $tokens = [...self::FUZZ_TOKENS, ...self::FUZZ_TOKENS_AFTER_PAIRS];
        $random = new Randomizer(new Mt19937(2026));

        for ($round = 0; $round < 30_000; $round++) {
            $text = '';

            for ($count = $random->getInt(4, 18); $count > 0; $count--) {
                $text .= $tokens[$random->getInt(0, count($tokens) - 1)];
            }

            /** @var string $prepared */
            $prepared = $shared->invoke($redactor, $text, $rules, false);
            $mask = str_repeat('.', strlen($prepared));

            /** @var list<int> $ranges */
            $ranges = $hidden->invoke($redactor, $prepared, $rules);

            foreach ($ranges as $range) {
                [$from, $to] = RedactedText::bounds($range);
                $mask = substr_replace($mask, str_repeat('#', $to - $from), $from, $to - $from);
            }

            /** @var RedactedText $floor */
            $floor = $pipeline->invoke($redactor, $prepared, $rules, true);

            foreach ($floor->hidden() as $range) {
                [$from, $to] = RedactedText::bounds($range);
                self::assertSame($to - $from, strspn($mask, '#', $from, $to - $from), json_encode($text, JSON_INVALID_UTF8_SUBSTITUTE) ?: '');
            }
        }
    }

    #[DataProvider('valuesThatEndAfterAHiddenOne')]
    public function test_a_value_that_starts_inside_a_hidden_one_and_ends_later_is_redacted(string $text, string $expected): void
    {
        self::assertSame($expected, $this->redactor()->text($text));
    }

    /**
     * A secret key as the unquoted value of another key, on one line, before its own quoted value: the
     * hidden word of the first key ends at the quote, and its backslash is part of that word.
     *
     * Rejects: a scan that skips over the hidden word, or that reads no value that starts inside it, so the
     * quoted value of the second key stays in clear text; also with an escaped quote and inside a JSON string.
     * Still passes: a rule that also hides the backslash and the quotes around the second value.
     *
     * @return array<string, array{string, string}>
     */
    public static function secretKeysAsValues(): array
    {
        return [
            'escaped quote' => ['password=api_key:\"canary one\"', 'password=[redacted]"[redacted]\"'],
            'inside a JSON string' => ['{"msg":"password=api_key:\"canary one\""}', '{"msg":"password=[redacted]"[redacted]\""}'],
            'quote' => ['password=api_key:"canary one"', 'password=[redacted]"[redacted]"'],
            'equals sign, escaped twice' => ['password=api_key=\\\\\"canary one\\\\\"', 'password=[redacted]"[redacted]\\\\\"'],
        ];
    }

    #[DataProvider('secretKeysAsValues')]
    public function test_the_quoted_value_of_a_secret_key_that_is_a_value_is_redacted(string $text, string $expected): void
    {
        self::assertSame($expected, $this->redactor()->text($text));
    }

    /**
     * A PHP list escaped once (inside a JSON string): an escaped apostrophe in one of its strings is `\\'`,
     * which a raw reading takes for an escaped backslash and the end of the string. A list ends where the
     * later of the two readings (raw and escaped once) ends.
     *
     * Rejects: a list that ends at a bracket inside such a string (only the raw reading), so the rest of the
     * list stays in clear text; and a list read only as escaped once, which ends a raw PHP list at a bracket
     * inside a string with an escaped apostrophe (`'it\'s] x'`), also one that only this release reads (inside
     * a hidden line, over a line break).
     * Still passes: a rule that hides more of a raw PHP list with a string that ends in a backslash
     * (`['a\\', 'b']`): the two readings cannot be told apart, so the text to the end is hidden.
     *
     * @return array<string, array{string, string}>
     */
    public static function escapedLists(): array
    {
        return [
            'minimal' => ["token=['\\\\']canary']", 'token=[redacted]'],
            'inside a JSON string' => [
                "{\"line\":\"'token' => ['it\\\\'s] canary', 'b'], 'n' => 1\"}",
                "{\"line\":\"'token' => [redacted], 'n' => 1\"}",
            ],
            'in braces' => ["{'token' => ['it\\\\'s] canary'], 'n' => 1}", "{'token' => [redacted], 'n' => 1}"],
            'raw list over a line break, inside a hidden line' => ["token: x, 'api_key' => ['it\\'s] x',\n'canary'] next", 'token: [redacted] next'],
            'raw list with an escaped apostrophe' => ["'token' => ['it\\'s] x', 'canary'], 'n' => 1", "'token' => [redacted], 'n' => 1"],
        ];
    }

    /**
     * var_dump() output: the key is `["key"]=>` (`["key":protected]=>`, `["key":"Class":private]=>`), and
     * the value stands on the next line with its type (`string(6) "…"`, `int(4821)`, `array(1) {`).
     *
     * Rejects: a key rule that does not read `["key"]=>`, or not its visibility; a value read as a word on
     * the key's line (empty) or the next line (`string(10)` only); a string value that ends at its first
     * quote or line break rather than at its declared length; a block that ends at the first `}` rather
     * than at the `}` line of its own indentation; a string that does not fit its length that is not hidden
     * to the end of the text; and the escaped form (`[\"password\"]=>\n`) left out. Also: text on the line of
     * `["key"]=>` read as a word, a typed value on that line that hides only itself and not the rest of
     * the line, or an unknown value on the next line left visible, or only its first line hidden when it
     * opens a print_r block, a list or a var_export array; `":protected]` read as a
     * var_dump() key before `:`; a typed value after print_r's `[key] =>` that hides only the type rather
     * than the rest of the line; a block that ends at a `}` line inside one of its keys, or that is not
     * hidden to the end of the text when its lines are not var_dump() lines; and a lazy object, or a class
     * name with parentheses or longer than 255 characters, not read as a block, or as the class of a private
     * property's key.
     * Still passes: a block that ends early where a key holds a line break and whole var_dump() lines: such
     * a key cannot be told apart from the lines around it.
     *
     * @return array<string, array{string, string}>
     */
    public static function varDumps(): array
    {
        return [
            'string' => [
                "array(2) {\n  [\"user\"]=>\n  string(3) \"bob\"\n  [\"password\"]=>\n  string(10) \"canary one\"\n}",
                "array(2) {\n  [\"user\"]=>\n  string(3) \"bob\"\n  [\"password\"]=>\n  [redacted]\n}",
            ],
            'string with a quote and a line break' => [
                "array(2) {\n  [\"api_key\"]=>\n  string(12) \"ab\"\n}canary\"\"\n  [\"n\"]=>\n  int(1)\n}",
                "array(2) {\n  [\"api_key\"]=>\n  [redacted]\n  [\"n\"]=>\n  int(1)\n}",
            ],
            'integer' => ["array(1) {\n  [\"cvv\"]=>\n  int(4821)\n}", "array(1) {\n  [\"cvv\"]=>\n  [redacted]\n}"],
            'nested array' => [
                "array(2) {\n  [\"token\"]=>\n  array(1) {\n    [0]=>\n    string(5) \"}\n  }\"\n  }\n  [\"n\"]=>\n  int(1)\n}",
                "array(2) {\n  [\"token\"]=>\n  [redacted]\n  [\"n\"]=>\n  int(1)\n}",
            ],
            'protected property' => [
                "object(App\\Mailer)#1 (1) {\n  [\"token\":protected]=>\n  string(6) \"canary\"\n}",
                // 0.5.6 read `:` as the separator and `protected` as the value; the floor keeps that reading.
                "object(App\\Mailer)#1 (1) {\n  [\"token\":[redacted]]=>\n  [redacted]\n}",
            ],
            'private property' => [
                "object(App\\Mailer)#1 (1) {\n  [\"secret\":\"App\\Mailer\":private]=>\n  string(6) \"canary\"\n}",
                "object(App\\Mailer)#1 (1) {\n  [\"secret\":\"[redacted]\":private]=>\n  [redacted]\n}",
            ],
            'object' => [
                "array(1) {\n  [\"password\"]=>\n  object(App\\Secret)#2 (1) {\n    [\"v\"]=>\n    string(6) \"canary\"\n  }\n}",
                "array(1) {\n  [\"password\"]=>\n  [redacted]\n}",
            ],
            'Xdebug key' => ["array(1) {\n  'password' =>\n  string(6) \"canary\"\n}", "array(1) {\n  'password' =>\n  [redacted]\n}"],
            'escaped' => [
                'array(2) {\n  [\"password\"]=>\n  string(10) \"canary one\"\n  [\"n\"]=>\n  int(1)\n}',
                'array(2) {\n  [\"password\"]=>\n  [redacted]\n  [\"n\"]=>\n  int(1)\n}',
            ],
            'escaped block' => [
                'array(2) {\n  [\"token\"]=>\n  array(1) {\n    [0]=>\n    string(6) \"canary\"\n  }\n  [\"n\"]=>\n  int(1)\n}',
                'array(2) {\n  [\"token\"]=>\n  [redacted]\n  [\"n\"]=>\n  int(1)\n}',
            ],
            'string and more text on the line of the key' => ["[\"password\"]=> string(3) \"abc\" canary one\nnext", "[\"password\"]=> [redacted]\nnext"],
            'integer and more text on the line of the key' => ["[\"password\"]=> int(4) canary one\nnext", "[\"password\"]=> [redacted]\nnext"],
            'text on the line of the key' => ["[\"token\"]=> canary one\nnext\nmore", "[\"token\"]=> [redacted]\nmore"],
            'key that holds the closing line of its block' => [
                "array(2) {\n  [\"password\"]=>\n  array(1) {\n    [\"a\n  }\n  b\"]=>\n    string(6) \"canary\"\n  }\n  [\"n\"]=>\n  int(1)\n}",
                "array(2) {\n  [\"password\"]=>\n  [redacted]",
            ],
            'key that holds a value line and the closing line of its block' => [
                "array(2) {\n  [\"password\"]=>\n  array(1) {\n    [\"a\n    int(1)\n  }\n  b\"]=>\n    string(6) \"canary\"\n  }\n  [\"n\"]=>\n  int(1)\n}",
                "array(2) {\n  [\"password\"]=>\n  [redacted]",
            ],
            'lazy object' => [
                "array(2) {\n  [\"password\"]=>\n  lazy ghost object(App\\Secret)#2 (1) {\n    [\"v\"]=>\n    string(6) \"canary\"\n  }\n  [\"n\"]=>\n  int(1)\n}",
                "array(2) {\n  [\"password\"]=>\n  [redacted]\n  [\"n\"]=>\n  int(1)\n}",
            ],
            'class name with parentheses' => [
                "array(2) {\n  [\"password\"]=>\n  object(class@anonymous(x)/in/a.php:3$0)#2 (1) {\n    [\"v\"]=>\n    string(6) \"canary\"\n  }\n  [\"n\"]=>\n  int(1)\n}",
                "array(2) {\n  [\"password\"]=>\n  [redacted]\n  [\"n\"]=>\n  int(1)\n}",
            ],
            'private property of a class with a long name' => [
                'object(App\\'.str_repeat('A', 300).")#1 (2) {\n  [\"secret\":\"App\\".str_repeat('A', 300)."\":private]=>\n  string(6) \"canary\"\n  [\"n\"]=>\n  int(1)\n}",
                'object(App\\'.str_repeat('A', 300).")#1 (2) {\n  [\"secret\":\"[redacted]\":private]=>\n  [redacted]\n  [\"n\"]=>\n  int(1)\n}",
            ],
            'long class name' => [
                "array(2) {\n  [\"password\"]=>\n  object(App\\".str_repeat('A', 300).')#2 (1) {'."\n    [\"v\"]=>\n    string(6) \"canary\"\n  }\n  [\"n\"]=>\n  int(1)\n}",
                "array(2) {\n  [\"password\"]=>\n  [redacted]\n  [\"n\"]=>\n  int(1)\n}",
            ],
            'unknown value on the next line' => [
                "array(2) {\n  [\"token\"]=>\n  weird value canary\n  [\"n\"]=>\n  int(1)\n}",
                "array(2) {\n  [\"token\"]=>\n  [redacted]\n  [\"n\"]=>\n  int(1)\n}",
            ],
            'print_r block on the next line' => [
                "array(2) {\n  [\"token\"]=>\n  Array\n  (\n      [0] => canary\n  )\n\n  [\"n\"]=>\n  int(1)\n}",
                "array(2) {\n  [\"token\"]=>\n  [redacted]\n\n  [\"n\"]=>\n  int(1)\n}",
            ],
            'list on the next line' => [
                "array(2) {\n  [\"token\"]=>\n  [\n    \"canary\"\n  ]\n  [\"n\"]=>\n  int(1)\n}",
                "array(2) {\n  [\"token\"]=>\n  [redacted]\n  [\"n\"]=>\n  int(1)\n}",
            ],
            'var_export array on the next line' => [
                "array(2) {\n  [\"token\"]=>\n  array (\n    0 => 'canary',\n  )\n  [\"n\"]=>\n  int(1)\n}",
                "array(2) {\n  [\"token\"]=>\n  [redacted]\n  [\"n\"]=>\n  int(1)\n}",
            ],
            'unknown block on the next line' => [
                "array(2) {\n  [\"token\"]=>\n  weird(1) {\n    canary\n  }\n  [\"n\"]=>\n  int(1)\n}",
                "array(2) {\n  [\"token\"]=>\n  [redacted]",
            ],
            'visibility before a colon' => ['token":protected]: canary one', 'token":[redacted]'],
            'typed value after a print_r key' => ["[token] => int(4) canary one\nnext", "[token] => [redacted]\nnext"],
            'string cut before its length' => ["array(1) {\n  [\"password\"]=>\n  string(50) \"canary\n}\nnext", "array(1) {\n  [\"password\"]=>\n  [redacted]"],
        ];
    }

    /**
     * A multi-line string in a Symfony dump (`dump()`, `dd()`): `"""`, a line break, the lines of the string,
     * and `"""` on a line of its own.
     *
     * Rejects: a value read as the empty string `""` before the third quote, so the lines stay in clear
     * text; a value that ends at a `"""` inside a line; a value without a closing line that is not hidden to
     * the end of the text; and the escaped form, an object property (`#password: """`) or a binary string
     * (`b"…"`, `b"""`) left out.
     * Still passes: a value that ends early at a line of the string that holds only `"""`.
     *
     * @return array<string, array{string, string}>
     */
    public static function symfonyMultiLineStrings(): array
    {
        return [
            'array' => [
                "array:2 [\n  \"password\" => \"\"\"\n    canary one\n    canary two\n    \"\"\"\n  \"n\" => 1\n]",
                "array:2 [\n  \"password\" => \"\"\"[redacted]\"\"\"\n  \"n\" => 1\n]",
            ],
            'object property' => [
                "App\\Mailer {#12\n  #password: \"\"\"\n    canary\n    two\n    \"\"\"\n  +n: 1\n}",
                "App\\Mailer {#12\n  #password: \"\"\"[redacted]\"\"\"\n  +n: 1\n}",
            ],
            'triple quote inside a line' => [
                "array:2 [\n  \"token\" => \"\"\"\n    say \"\"\" and canary\n    two\n    \"\"\"\n  \"n\" => 1\n]",
                "array:2 [\n  \"token\" => \"\"\"[redacted]\"\"\"\n  \"n\" => 1\n]",
            ],
            'escaped' => [
                'array:2 [\n  \"password\" => \"\"\"\n    canary\n    two\n    \"\"\"\n  \"n\" => 1\n]',
                'array:2 [\n  \"password\" => \"\"\"[redacted]\"\"\"\n  \"n\" => 1\n]',
            ],
            'without a closing line' => ["array:1 [\n  \"password\" => \"\"\"\n    canary\n    two", "array:1 [\n  \"password\" => \"\"\"[redacted]"],
            'binary string' => ["array:2 [\n  \"token\" => b\"canary\"\n  \"n\" => 1\n]", "array:2 [\n  \"token\" => [redacted]\"[redacted]\"\n  \"n\" => 1\n]"],
            'binary multi-line string' => [
                "array:2 [\n  \"password\" => b\"\"\"\n    canary\n    two\n    \"\"\"\n  \"n\" => 1\n]",
                // 0.5.6 hid the `b` as a word; the floor keeps that.
                "array:2 [\n  \"password\" => [redacted]\"\"\"[redacted]\"\"\"\n  \"n\" => 1\n]",
            ],
        ];
    }

    /**
     * A Symfony dump's array (`array:2 [`) or object (`App\\Tok {#7`) after a secret key: its lines are
     * indented deeper than the key's line, and it closes with `]` or `}` at the key's indentation.
     *
     * Rejects: such a value read only as the word or the line of its header, so its lines show; a block
     * that ends at a closer deeper inside it (a nested block, a line of a multi-line string); and one whose
     * lines are not so indented that is not hidden to the end of the text.
     * Still passes: a rule that hides more after a header that is not on a line of its own.
     *
     * @return array<string, array{string, string}>
     */
    public static function symfonyBlocks(): array
    {
        return [
            'object' => [
                "array:2 [\n  \"token\" => Tok {#7\n    +value: \"canary two\"\n  }\n  \"n\" => 1\n]",
                "array:2 [\n  \"token\" => [redacted]\n  \"n\" => 1\n]",
            ],
            'array' => [
                "array:2 [\n  \"api_key\" => array:2 [\n    0 => \"canary\"\n    1 => \"two\"\n  ]\n  \"n\" => 1\n]",
                "array:2 [\n  \"api_key\" => [redacted]\n  \"n\" => 1\n]",
            ],
            'closer inside a multi-line string' => [
                "array:2 [\n  \"api_key\" => array:1 [\n    0 => \"\"\"\n      canary\n      ]\n      \"\"\"\n  ]\n  \"n\" => 1\n]",
                "array:2 [\n  \"api_key\" => [redacted]\n  \"n\" => 1\n]",
            ],
            'nested block' => [
                "array:2 [\n  \"api_key\" => array:1 [\n    \"a\" => array:1 [\n      0 => \"canary\"\n    ]\n    \"b\" => \"two\"\n  ]\n  \"n\" => 1\n]",
                "array:2 [\n  \"api_key\" => [redacted]\n  \"n\" => 1\n]",
            ],
            'property of an object' => [
                "App\\Mailer {#12\n  #password: App\\Secret {#8\n    +v: \"canary\"\n  }\n  +n: 1\n}",
                "App\\Mailer {#12\n  #password: [redacted]\n  +n: 1\n}",
            ],
            'a line that does not belong' => [
                "array:2 [\n  \"api_key\" => array:1 [\n    0 => \"canary\"\n  x two\n  ]\n]",
                "array:2 [\n  \"api_key\" => [redacted]",
            ],
            'escaped' => [
                'array:2 [\n  \"api_key\" => array:1 [\n    0 => \"canary\"\n  ]\n  \"n\" => 1\n]',
                'array:2 [\n  \"api_key\" => [redacted]\n  \"n\" => 1\n]',
            ],
        ];
    }

    #[DataProvider('symfonyBlocks')]
    public function test_a_block_of_a_symfony_dump_is_redacted(string $text, string $expected): void
    {
        self::assertSame($expected, $this->redactor()->text($text));
    }

    /**
     * Escaped dumps (inside a JSON string), where a line break is `\n` and an escaped backslash before an `n`
     * is `\\n`; and a key's line longer than the 4,096 bytes that a block looks back for its start.
     *
     * Rejects: an escaped backslash and `n` taken for a line break, forwards (a line of a block or of a
     * multi-line string that then looks like the closer) or backwards (the indentation of the key's line);
     * a literal `\n` taken for a line break in raw text; and a key's line whose start is not found taken to
     * start 4,096 bytes back, so its indentation comes from the middle of the line.
     * Still passes: a block that hides the rest of the text in these cases.
     *
     * @return array<string, array{string, string}>
     */
    public static function falseLineBreaks(): array
    {
        return [
            'escaped backslash and n in a Symfony block' => [
                'array:2 [\n  \"api_key\" => array:1 [\n    0 => \"\"\"\n      a\\\\n  ]\n      canary\n      \"\"\"\n  ]\n  \"n\" => 1\n]',
                'array:2 [\n  \"api_key\" => [redacted]\n  \"n\" => 1\n]',
            ],
            'escaped backslash and n on the key line of a Symfony block' => [
                'array:1 [\n  \"a\\\\n    \" => 1, \"api_key\" => array:1 [\n    ]\n    canary\n  ]\n]',
                // The match on the key's line is not a line break, so the indentation counts as 0: the block ends at the outer `]`.
                'array:1 [\n  \"a\\\\n    \" => 1, \"api_key\" => [redacted]',
            ],
            'escaped backslash and n in a multi-line string' => [
                '\"password\" => \"\"\"\n    a\\\\n    \"\"\" canary\n    \"\"\"\n  \"n\" => 1',
                '\"password\" => \"\"\"[redacted]\"\"\"\n  \"n\" => 1',
            ],
            'literal backslash and n in a raw multi-line string' => [
                "\"password\" => \"\"\"\n    C:\\n  \"\"\" canary\n    \"\"\"\n  \"n\" => 1",
                "\"password\" => \"\"\"[redacted]\"\"\"\n  \"n\" => 1",
            ],
            'literal backslash and n on the line of a dump key' => [
                "[\"password\"]=> C:\\new\\note\n  weird(canary)\n  [\"n\"]=>\n  int(1)",
                "[\"password\"]=> [redacted]\n  [\"n\"]=>\n  int(1)",
            ],
            'key line longer than the look back' => [
                'x'.str_repeat(' ', 5000)."\"api_key\" => array:1 [\n".str_repeat(' ', 4083)."]\n  canary\n]\nnext",
                'x'.str_repeat(' ', 5000)."\"api_key\" => [redacted]\nnext",
            ],
        ];
    }

    /**
     * Dumps escaped twice (a JSON string inside a JSON string), where a quote is `\\\"` and a line break `\\n`;
     * and lines that only look like a line break at a level (`\\\\n` is an escaped backslash and `n` once
     * escaped; five backslashes and `n` fit no level).
     *
     * Rejects: the line break of a multi-line string taken from its quote's backslashes (`\\\n` rather than
     * `\\n`), or an escaped `"""` whose line break cannot be read that falls back to a narrower reading; a
     * line break test with the wrong modulus, which takes five backslashes and `n` for a line break escaped
     * twice; and the fail-closed reading of an unknown value that ends at a literal backslash and `n` in a
     * text with real line breaks.
     * Where a row names text after the value, it must stay visible: the value ends where it should.
     * Still passes: a rule that hides the rest of the text in the other rows.
     *
     * @return array<string, array{string, string, string}>
     */
    public static function doublyEscapedDumps(): array
    {
        $twice = static fn (string $raw): string => substr((string) json_encode(substr((string) json_encode($raw, JSON_UNESCAPED_SLASHES), 1, -1), JSON_UNESCAPED_SLASHES), 1, -1);

        return [
            'Symfony multi-line string' => [$twice("\"password\" => \"\"\"\n    canary\n    two\n    \"\"\"\n  \"n\" => 1"), 'canary', $twice('  "n" => 1')],
            'Symfony multi-line string, a line break that fits no level' => [$twice('"password" => """').'\\n'.$twice("    canary two\n    \"\"\"\n  \"n\" => 1"), 'canary', ''],
            'Symfony block' => [$twice("array:2 [\n  \"api_key\" => array:1 [\n    0 => \"canary\"\n  ]\n  \"n\" => 1\n]"), 'canary', $twice('  "n" => 1')],
            'Symfony block, five backslashes and n before a closer' => [
                $twice("array:2 [\n  \"api_key\" => array:1 [\n    0 => \"\"\"\n      a").'\\\\\\\\\\n  ]'.$twice("\n      canary\n      \"\"\"\n  ]\n  \"n\" => 1\n]"),
                'canary',
                '',
            ],
            'var_dump string' => [$twice("array(2) {\n  [\"password\"]=>\n  string(6) \"canary\"\n  [\"n\"]=>\n  int(1)\n}"), 'canary', ''],
            'unknown value with a literal backslash and n' => ["array(2) {\n  [\"token\"]=>\n  weird(a\\nb canary)\n  [\"n\"]=>\n  int(1)\n}", 'canary', "\n  [\"n\"]=>"],
        ];
    }

    #[DataProvider('doublyEscapedDumps')]
    public function test_a_dump_escaped_twice_is_redacted(string $text, string $secret, string $kept): void
    {
        $redacted = $this->redactor()->text($text);

        self::assertStringNotContainsString($secret, $redacted);
        self::assertStringContainsString($kept === '' ? Redactor::REDACTED : $kept, $redacted);
    }

    #[DataProvider('falseLineBreaks')]
    public function test_a_false_line_break_never_ends_a_block_early(string $text, string $expected): void
    {
        self::assertSame($expected, $this->redactor()->text($text));
    }

    #[DataProvider('symfonyMultiLineStrings')]
    public function test_a_multi_line_string_of_a_symfony_dump_is_redacted(string $text, string $expected): void
    {
        self::assertSame($expected, $this->redactor()->text($text));
    }

    /**
     * Xdebug's var_dump(): keys `'key' =>`, `[0] =>` and `public $name =>` (also `protected`, `private`), objects
     * opened by `class <Name>#<id> (<n>) {`, the value on the next line.
     *
     * Rejects: a `class` header not read as a block, so the object's lines show; and an unknown typed value or
     * block after such a key left visible, rather than its line hidden, or the rest of the text when it
     * opens a block.
     * Still passes: a rule that hides more after an Xdebug key whose next line is not a typed value.
     *
     * @return array<string, array{string, string}>
     */
    public static function xdebugDumps(): array
    {
        return [
            'object under a property, cut' => [
                "public \$token =>\n  class Tok#2 (1) {\n    public \$value =>\n    string(10) \"canary two\"",
                "public \$token =>\n  [redacted]",
            ],
            'object under a quoted key' => [
                "array(2) {\n  'token' =>\n  class Tok#2 (1) {\n    public \$value =>\n    string(10) \"canary two\"\n  }\n  'n' =>\n  int(1)\n}",
                "array(2) {\n  'token' =>\n  [redacted]\n  'n' =>\n  int(1)\n}",
            ],
            'unknown block under a quoted key' => [
                "array(2) {\n  'token' =>\n  weird(1) {\n    canary\n  }\n  'n' =>\n  int(1)\n}",
                "array(2) {\n  'token' =>\n  [redacted]",
            ],
            'unknown typed value under a property' => [
                "class A#1 (2) {\n  public \$token =>\n  weird value(canary)\n  public \$n =>\n  int(1)\n}",
                "class A#1 (2) {\n  public \$token =>\n  [redacted]\n  public \$n =>\n  int(1)\n}",
            ],
            'block of an unknown form under a property' => [
                "public \$token =>\n  Secret Thing {\n    canary\n  }\n  public \$n =>\n  int(1)",
                "public \$token =>\n  [redacted]",
            ],
            'quoted value on the line of the key, unchanged' => ["['token' => 'canary',\n  'n' => weird(1)]", "['token' => '[redacted]',\n  'n' => weird(1)]"],
        ];
    }

    #[DataProvider('xdebugDumps')]
    public function test_an_xdebug_var_dump_value_is_redacted(string $text, string $expected): void
    {
        self::assertSame($expected, $this->redactor()->text($text));
    }

    #[DataProvider('varDumps')]
    public function test_a_var_dump_value_is_redacted(string $text, string $expected): void
    {
        self::assertSame($expected, $this->redactor()->text($text));
    }

    #[DataProvider('escapedLists')]
    public function test_an_escaped_list_with_an_apostrophe_in_a_string_is_redacted_to_its_end(string $text, string $expected): void
    {
        self::assertSame($expected, $this->redactor()->text($text));
    }

    /**
     * Rejects: a pair pattern that reads a PCRE error as "no match", so the value stays in clear text.
     * Still passes: a pattern that fails at another limit.
     */
    public function test_a_pair_pattern_that_fails_redacts_the_whole_text(): void
    {
        $jit = (string) ini_set('pcre.jit', '0');
        $limit = (string) ini_set('pcre.backtrack_limit', '1000');

        try {
            $text = '"user"'.str_repeat('\n', 1000).":\"x\"\n\"password\":\n\"canary\"";

            self::assertSame('[redaction failed]', $this->redactor()->text($text));
        } finally {
            ini_set('pcre.jit', $jit);
            ini_set('pcre.backtrack_limit', $limit);
        }
    }

    /**
     * Rejects: a line break skipped after an unquoted key (an empty `password:` or `PASSWORD=` would take
     * the next line's key for its value), after a key that only opens a quoted text, or after a key that
     * names no secret; and a line break before the separator that joins a quoted word to a next line that
     * only starts with `:` or `=`.
     * Still passes: a rule that redacts a word after a quoted key and a line break (the YAML key
     * `"password":` with no value, then `next: 1`), which is the stated choice: a quoted key fails closed.
     */
    public function test_a_line_break_joins_only_a_quoted_secret_key_and_its_value(): void
    {
        foreach ([
            "{\"name\":\n\"Bob\",\n\"tokens_count\"\n:\n3}",
            '{\"name\":\n\"Bob\",\"tokens_count\":\n3}',
            "password:\nuser: bob",
            "{\"name\":\n\"Bob\"}\npassword:\nuser: bob",
            "{\"name\":\n\"Bob\"}\nMissing password\n: \"user\"",
            "password:\n\"user\": \"bob\"",
            "password:\r\nuser: bob",
            "PASSWORD=\nUSER=bob",
            "[password] =>\n[user] => bob",
            "\"password:\nuser: bob\"",
            "Missing \"password\"\n=====\nuser: bob",
            "Missing \"password\"\n: see the log",
            "Missing \"password\"\n\nuser: bob",
            "Missing password\n: \"user\"",
        ] as $text) {
            self::assertSame($text, $this->redactor()->text($text));
        }
    }

    /**
     * The limit that docs/security.md states: the URL rule cannot tell a password
     * with an unencoded `/` or space from a port and a path
     * (`host:8080/path?mail=a@b`) or from the text after a URL, so it leaves
     * such a password as it is.
     *
     * Rejects: a URL rule that takes the password up to the last `@` across
     * a `/` or a space, and so eats the path or the text before an e-mail
     * address; and a silent change of the stated limit (this test and
     * docs/security.md change together).
     * Still passes: a rule that redacts such a password by a pattern that
     * only this text matches.
     */
    public function test_a_url_password_with_an_unencoded_slash_or_space_is_the_stated_limit(): void
    {
        foreach ([
            'Could not connect to mysql://root:pa/ss@db/app',
            'Could not connect to mysql://root:pa ss@db',
            'GET http://example.com:8080/path?mail=a@b.test failed',
            'See http://example.com:8080 and write to ops@example.test',
            'GET http://[::1]:8080/a@b failed',
        ] as $text) {
            self::assertSame($text, $this->redactor()->text($text));
        }

        self::assertStringContainsString('holds no unencoded `/`, space or backslash', (string) file_get_contents(dirname(__DIR__, 3).'/docs/security.md'));
    }

    /**
     * Rejects: a rule that redacts text without a secret.
     */
    public function test_text_without_secrets_is_unchanged(): void
    {
        foreach ([
            'Call to undefined method App\\Jobs\\Sync::handle()',
            'SQLSTATE[23000]: Integrity constraint violation at 12:30',
            'Visit https://example.com/path?page=2&sort=name',
            'classname=Foo tokens_count=3 name: Bob',
            'C:\\temp\\file.txt',
            "password:\nnext: 1",
            "token:\nnext: visible",
            "items:\n- a\n- b",
            "password:\n-x: 1",
            "token:\n\nnext: visible",
            "[token] =>\n    [user] => bob",
            'GET http://example.com:8080/a@b failed',
            'header x-api-key missing; classname=Foo tokens_count=3',
            'payload {\\"api_key_id\\":5}',
            'Retry a:1 at O:2 with s:9 and s:3;',
            'PROTO:12:"x" and LOGIC:3:"abc"',
        ] as $text) {
            self::assertSame($text, $this->redactor()->text($text));
        }
    }

    /**
     * Each built-in pattern on 64 KB rows that make a backtracking pattern
     * rescan.
     *
     * Rejects: an unbounded label run in the webhook pattern (quadratic: a
     * 64 KB row took 1.6 to 2.2 s), or any other built-in pattern with
     * super-linear time.
     */
    public function test_built_in_patterns_run_in_linear_time(): void
    {
        $redactor = $this->redactor();
        $rows = [
            'a run before a slash' => str_repeat('a', 65_535).'/',
            'hex before a slash' => bin2hex(random_bytes(32_767)).'/',
            'labels before a slash' => str_repeat('a-', 32_767).'/',
            'pairs' => str_repeat('a=', 32_768),
            'colons after a scheme' => '://'.str_repeat('a:', 32_766),
            'bearer words' => str_repeat('Bearer ', 9_362),
            'dots before a host' => str_repeat('a.', 32_767).'/',
            'secret pairs' => str_repeat('token=', 10_922),
            'quotes' => str_repeat('"password":"', 5_461),
            'brackets' => 'password=['.str_repeat('[', 65_000),
            'encoded pairs' => str_repeat('a%3D', 16_384),
            'encoded separators' => str_repeat('%3Fa', 16_384),
            'encoded secret pairs' => str_repeat('token%3D', 8_192),
            'open arrays' => 'password => '.str_repeat('array (', 9_000),
            'single quotes in brackets' => 'password=['.str_repeat("'", 65_000),
            'mismatched closers' => 'token=['.str_repeat(')', 65_000),
            'deep mismatched pairs' => 'token=['.str_repeat('[)', 32_000),
            'line-scoped brackets' => 'password: '.str_repeat('[', 65_000),
            'line-scoped arrays' => '[password] => '.str_repeat('array (', 9_000),
            'empty line-scoped values' => str_repeat("password:\n", 6_553),
            'print_r arrays on each line' => str_repeat("[password] => Array\n", 3_276),
            'print_r parentheses in values' => '[password] => Array'."\n(\n".str_repeat("  [0] => :)\n", 5_000),
            'print_r objects with trailing spaces' => '[password] => '.str_repeat("X Object   \n", 6_000),
            'YAML keys with values' => str_repeat("password:\n  canary\n", 6_000),
            'YAML keys at one depth' => "a:\n".str_repeat("  password:\n", 6_000),
            'YAML sequence lines' => "api_key:\n".str_repeat("- x\n", 16_000),
            'YAML keys with sequences' => str_repeat("api_key:\n- x\n", 6_000),
            'deeper YAML lines' => "password:\n".str_repeat("   x\n", 16_000),
            'open parentheses on the next line' => "password:\n".str_repeat('(', 65_000),
            'deep string openers' => str_repeat('s:1:\\\\"', 9_000),
            'escaped quotes after a deep string opener' => 's:1:\\\\\\"'.str_repeat('\\\\\\"', 16_000),
            'escaped-once string openers with long lengths' => str_repeat('s:9999999:\\"x"', 4_400),
            'quoted keys before line breaks' => str_repeat('"token":'.str_repeat("\n", 120), 512),
            'quoted keys before escaped line breaks' => str_repeat('\\"token\\":'.str_repeat('\\n', 120), 260),
            'a quoted key before one run of line breaks' => '"token"'.str_repeat("\n", 32_000).':'.str_repeat("\n", 32_000),
            'quoted keys on each line' => str_repeat("\"token\":\n", 7_000),
            'quoted words before line breaks' => str_repeat('"token"'.str_repeat("\n", 120), 512),
            'quoted keys before open brackets' => str_repeat("\"token\":\n[", 6_500),
            'nested lists after quoted keys' => str_repeat("\"token\":\n[", 5_500).str_repeat(']', 5_500).' end',
            'quoted keys before backslashes' => str_repeat("\"token\":\n".str_repeat('\\', 120), 500),
            'Symfony array headers' => str_repeat("\"token\" => array:2 [\n", 2_900),
            'Symfony object headers' => str_repeat("\"token\" => Tok {#7\n", 3_400),
            'Symfony multi-line string openers' => str_repeat("\"password\" => \"\"\"\n", 3_400),
            'typed next lines' => str_repeat("'token' =>\n  weird(x)\n", 2_700),
            'var_dump keys' => str_repeat("  [\"password\"]=>\n  string(6) \"canary\"\n", 1_700),
            'var_dump keys without values' => str_repeat("[\"password\"]=>\n", 4_300),
            'var_dump blocks that never close' => str_repeat("  [\"password\"]=>\n  array(1) {\n", 2_000),
            'encoded pairs after escaped line breaks' => str_repeat('\\npassword%3Dx', 4_600),
        ];

        foreach ($rows as $name => $row) {
            $started = hrtime(true);
            $redactor->text($row);
            self::assertLessThan(0.5, (hrtime(true) - $started) / 1e9, $name);
        }
    }

    /**
     * A serialized fragment that never closes, with a token start at every byte. The row is as large as a
     * stored trace (512 KiB): at 64 KiB the quadratic cost stays under the bound.
     *
     * Rejects: a token pattern that lets PCRE search the rest of the text for the `"` it needs at each
     * token (1.9 to 2.5 s for this row).
     * Still passes: a step that is a few times slower but linear.
     */
    public function test_serialized_fragments_cost_linear_time(): void
    {
        $redactor = $this->redactor();
        $row = 'a:1:{'.str_repeat('s', 524_288);
        $started = hrtime(true);

        self::assertSame(Redactor::REDACTED, $redactor->text($row));
        self::assertLessThan(0.5, (hrtime(true) - $started) / 1e9);
    }

    /**
     * The rows of the memory test: a dense text of secret pairs, with the defaults, with a broad configured
     * pattern, with a pattern that matches an empty string, as a stored trace, with encoded pairs, and with a
     * pattern that matches nearly every byte; the bound in MiB, and the size. 0.5.6 peaked at 4.3, 4.3, 23, 2.1
     * and 4 MiB on the first five; this release at about 11, 17, 51, 6, 10 and 17.
     *
     * @return array<string, array{string, list<string>, bool, int, int}>
     */
    public static function denseTexts(): array
    {
        return [
            '1 MiB of secret pairs' => ['token=x ', [], false, 24, 1_048_576],
            '1 MiB with a broad pattern' => ['token=x 12 ', ['/\d+/'], false, 32, 1_048_576],
            '512 KiB with a pattern that matches empty' => ['token=1 ', ['/\d*/'], false, 80, 524_288],
            '512 KiB trace' => ['token=x ', [], true, 16, 524_288],
            '1 MiB with encoded pairs' => ['token=x password%3Dy ', [], false, 24, 1_048_576],
            '512 KiB with a pattern that matches nearly every byte' => ['abcdefgh ', ['/\w/'], false, 24, 524_288],
        ];
    }

    /**
     * Peak memory of one text() call on 1 MiB (or 512 KiB) of dense pairs, under a bound well below PHP's
     * default memory limit (128M): a fatal error there is not a Throwable, so the request would answer a raw
     * 500.
     *
     * Rejects: hidden ranges and map segments held as PHP arrays of arrays (150 to 860 MB on these rows),
     * pattern spans collected from a full preg_match_all() result or as a list of ints (80 MB for the empty
     * matches), and one hidden range per match where the matches touch (29 MB for the last row).
     * Still passes: a step that uses a few times the memory of 0.5.6.
     *
     * @param  list<string>  $patterns
     */
    #[DataProvider('denseTexts')]
    public function test_a_dense_text_stays_within_a_small_memory_bound(string $unit, array $patterns, bool $trace, int $bound, int $size): void
    {
        $this->app['config']->set('orrery.redact.patterns', $patterns);
        $redactor = $this->redactor();
        $redactor->text('warm up');
        $text = substr(str_repeat($unit, intdiv($size, strlen($unit)) + 1), 0, $size);
        memory_reset_peak_usage();
        $before = memory_get_peak_usage();

        $redacted = $redactor->text($text, $trace);

        self::assertNotSame(Redactor::FAILED, $redacted);
        self::assertLessThan($bound * 1_048_576, memory_get_peak_usage() - $before);
    }

    /**
     * The floor against 0.5.6's own outputs: tests/Fixtures/redactor-0.5.6/outputs.json holds 600 invented
     * texts (plain and escaped once or twice) and what 0.5.6's text() printed for them, with the defaults and
     * with a private key pattern, generated once from 0401832. The floor pipeline must print each one byte for
     * byte.
     *
     * Rejects: a floor pipeline with this release's encoded pair pattern or pair scan, or any other step that
     * prints otherwise than 0.5.6.
     * Still passes: a floor that differs from 0.5.6 only on texts that the fixture does not hold.
     */
    public function test_the_floor_prints_what_0_5_6_printed(): void
    {
        /** @var array{cases: list<array{patterns: list<string>, text: string, redacted: string}>} $fixture */
        $fixture = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/Fixtures/redactor-0.5.6/outputs.json'), true, 512, JSON_THROW_ON_ERROR);
        $redactor = $this->redactor();
        $valid = new ReflectionMethod($redactor, 'valid');
        $shared = new ReflectionMethod($redactor, 'shared');
        $pipeline = new ReflectionMethod($redactor, 'pipeline');

        foreach ($fixture['cases'] as $index => $case) {
            $this->app['config']->set('orrery.redact.patterns', $case['patterns']);
            $rules = $valid->invoke($redactor);

            /** @var RedactedText $floor */
            $floor = $pipeline->invoke($redactor, $shared->invoke($redactor, $case['text'], $rules, false), $rules, true);

            self::assertSame($case['redacted'], $floor->text(), "case {$index}");
        }
    }

    /**
     * Rejects: the line after a key and `=>` read without a bound when the check looks for a `{` at its end: in
     * a text whose line breaks are escaped, each key reads the rest of the text (1.7 s for this row).
     * Still passes: a bound other than 4,096 bytes.
     */
    public function test_a_typed_next_line_is_read_in_bounded_time(): void
    {
        $row = str_repeat("'token' =>\\n", 21_845);
        $started = hrtime(true);
        $this->redactor()->text($row);

        self::assertLessThan(1.0, (hrtime(true) - $started) / 1e9);
    }

    /**
     * Rejects: two redactor steps that are quadratic on hostile keys: many keys that redact alike
     * (`token=1`, `token=2`, …) each counted their suffix up from 2, and a long run of capitals in a key
     * backtracked at every position of the camel-case split. Both finish well within the bound, and the
     * names stay distinct.
     * Still passes: a linear rule whose suffixes are not consecutive (only distinct names are asserted).
     */
    public function test_hostile_keys_cost_linear_time(): void
    {
        $record = [];

        for ($n = 1; $n <= 30_000; $n++) {
            $record['token='.$n] = $n;
        }

        $record[str_repeat('A', 60_000).'Password'] = 'canary-caps';
        $started = microtime(true);
        $tree = $this->plain($this->redactor()->tree((object) $record));
        $seconds = microtime(true) - $started;

        self::assertIsArray($tree);
        self::assertCount(30_001, $tree);
        self::assertArrayHasKey('token=[redacted] #30000', $tree);
        self::assertStringNotContainsString('canary-caps', (string) json_encode($tree));
        self::assertLessThan(10.0, $seconds);
    }

    /**
     * A 64 KB string whose match needs its end.
     *
     * Rejects: patterns applied to a truncated prefix.
     */
    public function test_patterns_match_the_whole_bounded_value(): void
    {
        $text = str_repeat('a', 65_000).' mysql://root:canary-at-the-end@db';

        self::assertStringNotContainsString('canary-at-the-end', $this->redactor()->text($text));
    }

    /**
     * Rejects: configuration that replaces the built-in lists (the
     * top-level merge of mergeConfigFrom()).
     */
    public function test_configured_rules_add_to_the_defaults(): void
    {
        $this->app['config']->set('orrery.redact', ['keys' => ['customer_pin'], 'patterns' => ['~ACME-\d{4}~']]);
        $redactor = $this->redactor();

        self::assertTrue($redactor->matchesKey('customer_pin'));
        self::assertTrue($redactor->matchesKey('order_customer_pin'));
        self::assertTrue($redactor->matchesKey('password'), 'The built-in keys still apply.');
        self::assertTrue($redactor->matchesKey('stripe_api_key'), 'The built-in trailing entries still apply.');
        self::assertTrue($redactor->matchesKey('Authorization'));
        self::assertSame('code [redacted] Bearer [redacted]', $redactor->text('code ACME-1234 Bearer abc'));
    }

    /**
     * Rejects: an opt-out that is ignored, or one that also drops the
     * configured rules.
     */
    public function test_defaults_false_removes_only_the_built_in_lists(): void
    {
        $this->app['config']->set('orrery.redact', ['defaults' => false, 'keys' => ['customer_pin'], 'patterns' => ['~ACME-\d{4}~']]);
        $redactor = $this->redactor();

        self::assertFalse($redactor->matchesKey('password'));
        self::assertFalse($redactor->matchesKey('db_password'));
        self::assertTrue($redactor->matchesKey('customer_pin'));
        self::assertSame('code [redacted] Bearer abc', $redactor->text('code ACME-1234 Bearer abc'));
    }

    /**
     * A published configuration without the new nested keys:
     * a missing `defaults` means true, a missing `redact` means the
     * package's defaults.
     *
     * Rejects: a reader without its default constant (a missing
     * redact.defaults read as false).
     */
    public function test_missing_keys_take_their_defaults(): void
    {
        $this->app['config']->set('orrery.redact', ['keys' => ['customer_pin']]);
        self::assertTrue($this->redactor()->matchesKey('password'));

        $this->app['config']->set('orrery.redact', null);
        self::assertTrue($this->redactor()->matchesKey('password'));
        self::assertSame(['valid' => true, 'errors' => []], $this->redactor()->status());
    }

    /**
     * Rejects: an invalid pattern ignored (fail open), or an error that
     * names the pattern text.
     */
    public function test_an_invalid_pattern_fails_closed(): void
    {
        $this->app['config']->set('orrery.redact', ['patterns' => ['~valid~', 'canary-not-delimited(', '~ok~', ['not a string']]]);
        $redactor = $this->redactor();

        try {
            $redactor->text('anything');
            self::fail('An invalid pattern must refuse.');
        } catch (RedactionConfigInvalid $error) {
            self::assertSame('orrery.redact.patterns.1', $error->field);
            self::assertStringNotContainsString('canary', $error->getMessage());
        }

        $status = $redactor->status();
        self::assertSame(['valid' => false, 'errors' => [['field' => 'orrery.redact.patterns.1'], ['field' => 'orrery.redact.patterns.3']]], $status);
        self::assertStringNotContainsString('canary', (string) json_encode($status));

        $this->expectException(RedactionConfigInvalid::class);
        $redactor->tree(['a' => 'b']);
    }

    /**
     * Rejects: invalid key entries ignored.
     */
    public function test_invalid_configured_keys_fail_closed(): void
    {
        $this->app['config']->set('orrery.redact', ['keys' => ['ok', '', 12], 'patterns' => 'not a list']);

        self::assertSame(['valid' => false, 'errors' => [['field' => 'orrery.redact.keys.1'], ['field' => 'orrery.redact.keys.2'], ['field' => 'orrery.redact.patterns']]], $this->redactor()->status());
    }

    /**
     * An Octane request with another configuration recompiles (the rules
     * are cached by a hash of orrery.redact).
     *
     * Rejects: rules compiled once per process.
     */
    public function test_a_changed_configuration_recompiles(): void
    {
        $redactor = $this->redactor();
        self::assertFalse($redactor->matchesKey('customer_pin'));

        $this->app['config']->set('orrery.redact.keys', ['customer_pin']);
        self::assertTrue($redactor->matchesKey('customer_pin'));
        self::assertSame($redactor, $this->app->make(Redactor::class), 'The redactor is a singleton.');
    }

    /**
     * A pattern that exhausts PCRE's backtracking limit.
     *
     * Rejects: the original string returned after a preg_* error.
     */
    public function test_a_preg_error_fails_closed(): void
    {
        $this->app['config']->set('orrery.redact.patterns', ['~(?:\D+|<\d+>)*[!?]~']);

        self::assertSame('[redaction failed]', $this->redactor()->text('canary-backtrack '.str_repeat('foobar foobar foobar ', 50)));
        self::assertSame(['array' => [['key' => 'k', 'value' => '[redaction failed]']]], $this->plain($this->redactor()->tree(ParsedNode::array([new ParsedEntry('k', 'canary '.str_repeat('foobar foobar foobar ', 50))]))));
    }

    /**
     * Rejects: a secret in a key that is never redacted, and markers or
     * stdClass objects turned into other shapes.
     */
    public function test_tree_shapes(): void
    {
        $tree = (object) ['empty' => new stdClass, 'list' => [1, 'Bearer abc'], 'marker' => ['omitted' => 'too_large', 'bytes' => 3], 'Bearer canary-key' => 1];

        self::assertSame('{"empty":{},"list":[1,"Bearer [redacted]"],"marker":{"omitted":"too_large","bytes":3},"Bearer [redacted]":1}', json_encode($this->redactor()->tree($tree)));
    }

    private function redactor(): Redactor
    {
        return $this->app->make(Redactor::class);
    }

    private function plain(mixed $tree): mixed
    {
        return json_decode((string) json_encode($tree), true, 512, JSON_THROW_ON_ERROR);
    }
}
