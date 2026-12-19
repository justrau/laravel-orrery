# Security

- **Access.** When the view check fails, the answer is 401 `unauthenticated` while `orrery.guard` has no user (the page asks you to sign in again), else 403 `forbidden`. A write without `operateOrrery` gets 403 `forbidden_action`, and the reads go on. A guard name that is not a key of `auth.guards` is never asked: every refusal is then 403, and `/orrery/api/health` warns `guard_invalid`. In `local`, a guest can view and operate.
- **Stored payloads.** The mirror stores the raw job payloads for the retention period, as `failed_jobs` does.
- **Database exceptions.** Orrery masks SQL bound values and recognized MySQL and PostgreSQL driver-echoed values in the exception text it stores and shows; new traces omit function arguments. Rows recorded before the upgrade are masked on a best-effort basis when shown, without rewriting them; new rows are masked when stored. Laravel's own `failed_jobs` table still holds Laravel's exception text: on Laravel 13 only, enable `mask_bindings_in_exception_messages` on each database connection to mask its SQL bindings. Laravel 12 has no such setting. That Laravel setting does not mask driver-echoed values or trace arguments.
- **Redaction.** Every dashboard response with job data goes through one projection that redacts it. The browser never receives raw serialized PHP (the server reads it with a data-only parser that loads no class), and Laravel's hidden Context is never shown. Read-time redaction never changes stored data, so a retry publishes the stored payload.
  - A value whose key matches is replaced by `[redacted]`. A key matches an entry by its last words (`stripe_api_key` and `apiKey` match `api_key`), or when any word is `password`, `passwd`, `pwd`, `secret` or `token`. The built-in entries also cover `authorization`, `cookie`, `client_secret`, `private_key`, `credit_card`, `ssn`, `webhook_url` and more.
  - Every string is also searched for bearer tokens, passwords in URLs, `key=value` and `key: value` pairs, JSON and PHP pairs whose key matches, `print_r()`, `var_dump()` (also Xdebug's) and Symfony dump output whose key matches, and Slack, Discord and Microsoft webhook URLs. In a `var_dump()` or Symfony dump, the value after a matching key is hidden to its end: a string by its declared length or to its closing quote or `"""` line (also a binary `b"…"` string), an array or object by its lines. A value whose type or lines cannot be read hides the next line, or the rest of the text when it opens a block. In a dump escaped twice or more (a JSON string inside a JSON string), a `var_dump()` string and a value whose type cannot be read are hidden to the end of the text.
  - A password in a URL is found only when it holds no unencoded `/`, space or backslash: the rule cannot tell such a password from a port and a path (`host:8080/path?mail=a@b`) or from the text after the URL. A URL needs these characters percent-encoded (`%2F`, `%20`, `%5C`) anyway; for another form, add a pattern.
  - Serialized PHP inside free text (for example a job payload in the message of a failed insert, or a serialized string in a failed cache write) is replaced by `[redacted]` as a whole, whatever `redact.defaults` says. Serialized PHP that cannot be measured (cut, with a wrong length, or escaped two or more levels, as in a payload JSON-encoded twice) fails closed: a serialized string alone is redacted from its start to the end of the JSON string value that holds it when its quote is JSON-escaped and no unescaped quote falls inside its declared length, else to the end of the text; an object or an array is redacted to the end of the text. On Laravel 13 you can also keep the bindings out of every query exception's message: set `mask_bindings_in_exception_messages` to `true` on the database connection.
  - `redact.keys` and `redact.patterns` add to the built-in lists; `redact.defaults` `false` removes them. A pattern is a complete PCRE with delimiters and flags, for example `'~ACME-\d{4}~i'`. A pattern that matches nearly every byte of a large text (such as `'/./'`) costs about 100 MB of memory and several seconds per MiB of text: match only the secret.
  - A value whose redaction fails shows `[redaction failed]`. An invalid pattern makes every job-data read answer 500 `redaction_config_invalid`; `/orrery/api/health` names its index, never its text.
  - Job, queue and connection names, tags and uuids are not redacted. Free text (an exception message, a batch name, a log line in a payload) can hold a secret that no rule matches: add a pattern, and do not grant `viewOrrery` to people who must not see job data. There is no payload search.
  - Write responses carry no job text.
- **Failure-group keys** are an HMAC of the group's text under `app.key`, so a key in a URL cannot be guessed back to a message. Rotating `app.key` splits each group until the old failures age out. With an empty `app.key`, no bulk forget starts (`app_key_missing`).
- **The actor of a control.** A pause, continue or terminate from the dashboard stores who did it, and every user with `viewOrrery` can see it ("Paused by admin@example.com"). The default is the email, else name, else key of the user of the dashboard's guard (`orrery.guard`); the commands store `cli`. To show an alias, set a resolver in the `boot()` method of your provider. It returns a string or null; the package keeps at most 191 characters of valid text, and a resolver that throws is reported and stores no actor.

  ```php
  use Illuminate\Http\Request;
  use Justrau\Orrery\Orrery;

  Orrery::actorUsing(fn (?Request $request): ?string => $request?->user()?->nickname);
  ```

- **Error reports carry no job value.** The package reports its own failures through `report()`, at most once per operation per 60 seconds, as `Justrau\Orrery\Exceptions\WatchedOperationFailed`: no previous exception, an empty trace, and a message from an allowlist (the operation, the exception class, the SQLSTATE, the driver code and the SQL with `?` placeholders, never the bindings; URLs keep only their scheme and host). Match on its fields `operation`, `causeClass`, `sqlState` and `driverCode`, not on the message. Out of the package's control: the SQL breadcrumbs of your error tracker, and the first line of your own exception that passes through a package operation (for example from your `actorUsing()` resolver).
- **Serialized cache values.** The package's own cache entries are arrays of scalars, so it works with `cache.serializable_classes => false`.

## The monitoring ping

`GET /orrery/ping` (see [Monitoring](operations.md#monitoring)) is the one route without the dashboard login: an uptime monitor cannot sign in. A token protects it instead.

- **Off by default.** Without `ORRERY_PING_TOKEN`, or with a token shorter than 32 characters, the route answers 404, as an unknown route. `/orrery/api/health` (`ping.token`: `too_short`) and `orrery:install` name a token that is too short.
- **The token.** Generate a long random value, for example `php -r 'echo bin2hex(random_bytes(32)), PHP_EOL;'`, and set `ORRERY_PING_TOKEN` in your `.env` (then `php artisan config:cache`). A request sends it as `Authorization: Bearer <token>`, as the header `X-Orrery-Token`, or as `?token=` for a monitor that takes only a URL. The comparison takes constant time (`hash_equals`). A missing or wrong token gets 403 with an empty body.
- **Prefer a header.** A token in the query string reaches web server and proxy access logs, and the browser history. Use HTTPS always, send the token in a header where your monitor allows it, and rotate the token when it may have leaked.
- **The rate limit.** Only failed token checks count: 60 per minute and client. A client is its IPv4 address, or the /64 network of its IPv6 address (one client usually holds a whole /64 and could rotate through it). Past the limit, every request of that client gets 429 (with `Retry-After`) before the token is compared, also one with the right token. A monitor that sends the right token never reaches the limit, and a request while the route is off does not touch the cache. The limit uses Laravel's rate limiter store: `cache.limiter` when it is set, else the default cache store. The limit is on only when that store keeps its values between requests. `/orrery/api/health` says `ping.rate_limit`: `on` or `off`, with the reason in `ping.rate_limit_off`, and `orrery:install` warns:
  - `host_sqlite`: the store writes your application's SQLite file (a `database` store on SQLite), which Orrery does not write automatically, so the limit is skipped;
  - `store_missing`: the store is not in `cache.stores`, so the limit is skipped;
  - `store_not_persistent`: an `array` or `null` store keeps nothing between requests, so the limit works only inside one process (Octane).
  Set `cache.limiter` to a shared store (Redis, Memcached, or a database store off your SQLite file) to turn the limit on.
- **Behind a proxy or a load balancer**, configure Laravel's `TrustProxies` middleware for it. Without it, every request has the proxy's address, so all clients share one limit, and failed checks of one client lock out your monitor. Trust only your proxy's address ranges, never every address (`trustProxies(at: '*')`): a client that reaches your server directly could then send any `X-Forwarded-For`, rotate it to dodge the limit, or send your monitor's address to lock the monitor out.
- **The middleware.** The route uses the `orrery` middleware group (`orrery.middleware`, by default `web`), so middleware that you add to that group, such as an IP allow-list, also covers it. It removes the session, cookie and CSRF middleware of that group (`StartSession`, `AuthenticateSession` and every other class that implements `AuthenticatesSessions`, `EncryptCookies`, `AddQueuedCookiesToResponse`, `ShareErrorsFromSession` and the CSRF check, and their subclasses): a ping writes no session and sets no cookie. It does not use the `viewOrrery` and `operateOrrery` gates.
- **A middleware that needs the session** (one of yours in `web` that calls `$request->session()`) fails without it. The ping then answers an empty 503, and so does every redirect of the middleware before it: an error page with `app.debug` on would show the request and the token, and a monitor that follows a redirect to a login page would read its 200 as up. Give the ping its own stack with `orrery.ping.middleware`, a list of middleware (for example your IP allow-list only, or `[]`). Never put `auth` in it: a guest would get the redirect, so the ping would always answer 503.
- **What the answer shows.** The status of each check, versions, ages, counts and the names of queues over their limit. Never a job value, a payload, an exception message, a process identity or a configuration value. Every answer, also the 403, 404 and 429, has `Cache-Control: no-store`.

## Content Security Policy

The dashboard runs under a strict policy: no `unsafe-inline`, no `unsafe-eval`. Its CSS and JavaScript are inlined into the page, and each inlined element carries the nonce of Laravel's `Vite::cspNonce()` when your middleware sets one. The dashboard uses the system font, and the page loads no font and no external script. The package sets no policy itself: add a middleware to `orrery.middleware`, for example:

```php
namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

final class OrreryContentSecurityPolicy
{
    private const POLICY = "default-src 'none'; script-src 'nonce-{nonce}'; style-src 'nonce-{nonce}'; img-src 'self' data:; connect-src 'self'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'";

    public function handle(Request $request, Closure $next): Response
    {
        $nonce = Vite::useCspNonce();
        $response = $next($request);
        $response->headers->set('Content-Security-Policy', str_replace('{nonce}', $nonce, self::POLICY));

        return $response;
    }
}
```

```php
// config/orrery.php
'middleware' => ['web', \App\Http\Middleware\OrreryContentSecurityPolicy::class],
```

If your application already sets a policy for every route, give the dashboard routes this one, or add the dashboard's needs to yours.
