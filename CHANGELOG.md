# Changelog

All notable changes to **`eyika/atom-framework`** are recorded here. The format follows
[Keep a Changelog](https://keepachangelog.com/); the project is **pre-1.0**, distributed as the
moving `dev-main` (and `dev`) branch — no semver tags yet. Entries reference the fixing commit.

## [Unreleased]

### Fixed
- **A job created with `make:job` now actually runs.** The scaffold `use`d the `ShouldQueue` trait
  but did not `implements QueueInterface`, and the worker only executes a reserved payload that is
  `instanceof QueueInterface` — otherwise it logs *"reserved payload is not a QueueInterface job;
  skipping"* and discards it. So a job generated as-scaffolded dispatched without error but was never
  executed; only a job that had the interface added by hand ran. The stub now implements the
  interface (the trait already supplies every method except `handle()`), so generated jobs run with
  no change on your part. (`42254cc`)
- **A throwing queue job is now dead-lettered after a fixed number of attempts instead of retrying
  forever.** `JobRunner` buried a job that threw and relied entirely on the application to give up,
  so a job that threw on every run — including one whose own failure handler threw — was re-buried
  on every drain indefinitely: the `attempts` column (a `TINYINT UNSIGNED`) saturated at 255 and the
  job kept being retried. A paid, non-idempotent job — an API call that threw *after* the external
  call had already succeeded — was re-billed on every retry. Jobs now have a `tries()` limit
  (default **3**, via `ShouldQueue`; return `<= 0` to opt out and retry indefinitely) and an optional
  `failed(Throwable $e)` hook. Once a job reaches its `tries()`, the worker moves it to the
  failed-jobs table and removes it from the live pipeline rather than re-burying it — capping
  attempts at `tries()` and never re-running a non-idempotent job past its limit. The record-and-hook
  steps are best-effort, so a throwing `failed()` hook can no longer resurrect the job. A job
  scaffolded by `make:job` uses the `ShouldQueue` trait and so inherits the default `tries()`/
  `failed()` with no change required; only a job implementing `QueueInterface` *without* that trait
  must add a `tries()` method. (`31bf71d`)
- **`Session::has()` no longer fatals on a request where no session was started.** It called
  `array_key_exists($key, $_SESSION)`, but `$_SESSION` is null until `session_start()` runs and the
  `Session` constructor only registers the save handler — it never starts the session. So any
  sessionless request that reached `has()` (directly, or through `get()`/`unset()`/`forget()`, which
  all route through it) fataled with *"array_key_exists(): Argument #2 must be of type array, null
  given"*. The path that made it visible is error rendering itself: the exception handler calls
  `Response::back()` → `Url::previous()` → `Session::get('previous_url')` → `has()`, so an unrelated
  exception was replaced by a 500 *from the handler*. `has()` now null-guards the lookup, so
  `Url::previous()` returns null on a sessionless request and `back()` degrades to the app host
  instead of fataling. No application change is required. Relatedly, `FileSessionHandler::gc()`
  evaluated `filemtime()` (and a bare `unlink()`) before its `is_file()` check, so a session file
  that vanished mid-collection emitted *"filemtime(): stat failed"* / *"No such file or directory"*
  warnings; it now checks `is_file()` first with a suppressed `unlink()` and returns the number of
  files actually swept. (`31bf71d`)
- **`where()` filters on an encrypted column now resolve — so login works for a model that
  encrypts `email`.** A model listing a column in `const encrypted` keeps a keyed-HMAC
  `<col>_hash` replica so the column stays queryable by value, and the builder rewrites an equality
  filter onto that replica. But `where()` qualifies its column to `table.column` (for join
  disambiguation) while the rewrite matched only the *bare* column name, so a `where('email', …)`
  filter was never rewritten: it compared the ciphertext column against a plaintext value and
  matched nothing. This affected every `where()`-built read/update/delete on such a column, most
  visibly the Eloquent auth driver (`where('email', …)->first(false)`), so **every login failed**
  for a user who plainly existed. `findBy()`/`findByArray()` were unaffected — they assign the key
  directly, bypassing the qualifier. The rewrite now reduces each key to its bare column to match,
  and preserves the `table.` qualifier and any `__dupN` marker on the replica key. No application
  change is required, and a consuming app that added an auth-driver override to work around this can
  drop it. (`5685588`)

### Changed
- **The SES mail driver now runs on the SES v2 API, so it can send custom headers.** It was on
  SES v1, whose `SendEmail` action has no field for arbitrary headers — so it *refused* any send
  carrying `List-Unsubscribe`, the bulk-mail header Gmail and Yahoo have required since February
  2024. It now uses the v2 `SendEmail` API and carries custom headers in
  `Content.Simple.Message.Headers`, and honours an optional `configuration_set` key on the `ses`
  mailer config (→ `ConfigurationSetName`) for event publishing, dedicated IPs and suppression
  lists. No change for callers, and the `ses:SendEmail` IAM permission is the same on v2. (`a6fdfcb`)

### Security
- **Blade no longer leaks the compiled-file path on a view error outside `local`.** BladeOne's
  `showError()` defaults to not throwing: on an error it discards the half-rendered page and
  *echoes* `BladeOne Error [...]` straight into the response. For a compile-write failure — an
  unwritable compile directory — that text is an **absolute server path**, and because it is
  echoed it bypasses `app.debug`, the exception handler and any controller `try/catch`, disclosing
  the engine name and a filesystem path to the client. The Blade wrapper now sets `throwOnError`
  whenever `app.env` is not `local`, so such a failure throws a catchable exception that the handler
  renders generically (details hidden when `app.debug` is off); `local` keeps the inline error for
  debugging, and an unset env fails safe to throwing. No application change needed. (`11cb391`)
- **SVG is now served with a script-neutralising CSP.** `X-Content-Type-Options: nosniff` cannot help
  SVG — `image/svg+xml` is *honoured* rather than sniffed, so an SVG navigated to directly is a
  scriptable document on your origin. `svg` stays on the asset allowlist, because apps legitimately
  serve their own bundled icons, but it now carries
  `Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; sandbox`, which stops
  script execution while leaving the image to render. (`80b1548`)


- **BREAKING — trusted-proxy header flags are now real, and nothing upstream is trusted by
  default.** Four compounding defects in the same small API.

  `HEADER_X_FORWARDED_*` held `$_SERVER` key **strings** while carrying the names of Symfony's
  **bit flags**, so the usage those names advertise silently did the wrong thing:

  ```php
  Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_HOST   // "HTTP_X_FORWARDED_^__TO"
  ```

  a byte-wise OR over strings, and a `TypeError` the moment it reached
  `setTrustedProxies(array $proxies, int|null $headers = null)`. That exact expression shipped
  **pre-written in the skeleton's `TrustProxies`**, and stayed invisible only because the
  middleware then passed a hardcoded `1` and never read the property it had just computed.

  The `$headers` parameter was in fact dead end to end — stored and never read — so header
  selection did not exist: once a peer was trusted, **every** forwarded header was believed.

  Worse, the scaffold defaulted to `['127.0.0.1', 'localhost']`, and `Kernel` registers
  `TrustProxies::class` with no constructor arguments, so that fallback always won. Behind
  LiteSpeed and similar the PHP process commonly sees `REMOTE_ADDR=127.0.0.1` for ordinary
  traffic, which makes **every request** a trusted proxy — and `host()`, `scheme()` and
  `clientIp()` all gate on that. A client could pick the `Host` the app resolves tenants and
  generated URLs from, and `X-Forwarded-Proto: https` made a plaintext request report as secure.

  Finally `isFromTrustedProxy()` was a bare `in_array()`, so `TRUSTED_PROXIES=10.0.0.0/8` matched
  nothing — safe by accident, and impossible to debug.

  The flags are now real single-bit integers (Symfony's values, so knowledge carried from there
  works), each gating its own header, plus `HEADER_X_FORWARDED_ALL`. `isFromTrustedProxy()`
  understands CIDR for IPv4 and IPv6 and an explicit `'*'`. The skeleton defaults to **no trusted
  proxies**, reading `TRUSTED_PROXIES` via the new `app.trusted_proxies` config key.

  ```php
  // Trust a load balancer for the client IP and scheme, but NOT the Host.
  $request->setTrustedProxies(
      ['10.0.0.0/8'],
      Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO
  );
  ```

  **Upgrade:** if you copied the old scaffold it passes the literal `1`, which is no longer a
  recognised flag, so that app now trusts **no** forwarded headers. That is the fail-safe
  direction — `clientIp()` returns the proxy's address rather than a spoofable one — but if you
  are genuinely behind a proxy you must now declare it: set `TRUSTED_PROXIES` and pass the flags
  you actually want. Apps that were relying on the loopback default were trusting their callers.
  (`1db731d`)

- **Public assets are no longer content-sniffed, and can no longer be read from outside the public
  directory.** Two issues in `ServePublicAssets`:

  1. It set `Content-Type` and no other security header. `X-Content-Type-Options: nosniff` is now
     sent with every asset. This matters most for an app serving user-uploaded files from its own
     origin: a **polyglot** — bytes that are a valid image *and* parse as HTML, e.g.
     `GIF89a<script>…` — becomes same-origin stored XSS if a browser sniffs it. Refusing to store
     such files isn't workable (a real photograph can carry `<script>` in its EXIF), so declaring
     the type authoritatively is the defence. Note this does **not** make SVG safe: `image/svg+xml`
     is honoured rather than sniffed, and SVG is scriptable.

  2. **Path traversal.** The raw `REQUEST_URI` was concatenated onto `public_path()` with no
     normalisation, so `..` escaped the webroot and the file was read anyway. The extension
     allowlist does not prevent this — the traversal target only has to *end* in an allowed
     extension, and `.json`/`.pdf`/`.md` outside the webroot is where service-account keys and
     uploaded documents live. Anything outside the public directory answers 404. (`305e14b`)

     *(That confinement was originally `realpath()`-based, which turned out to refuse legitimate
     symlinks too — see the lexical-confinement entry under Fixed. The traversal defence is
     unchanged; only how containment is decided.)*

- **Database connections now honour their configured PDO `options`.** `Connection::getOptions()`
  built its option list from scratch and never merged
  `config('database.connections.<driver>.options')`. The scaffolded config ships that key already
  populated with `PDO::MYSQL_ATTR_SSL_CA => env('MYSQL_ATTR_SSL_CA')`, so **a deployment that set
  that variable believed it was reaching its database over TLS and was not.** The same gap made
  `PDO::MYSQL_ATTR_INIT_COMMAND` — the one-line way to pin a session timezone — unreachable.

  `null` values are dropped rather than passed through, because that scaffolded SSL key is null
  whenever its env var is unset and handing PDO a null `SSL_CA` would break every deployment that
  has simply never configured TLS. (`7ebd587`)

- **BREAKING — an unknown validation rule now throws instead of silently passing.** Any
  unrecognised rule name without a `:` returned "valid", so `'nullable|string'` looked like it
  worked while doing nothing, and a typo (`strng`, `requried`) disabled that rule with no signal.
  A rule that silently stops running is a hole no test will catch.

  Softened so this doesn't turn quiet holes into hard upgrade failures: `nullable` is now
  recognised as an explicit no-op (a null value already skips every rule but
  `required`/`sometimes`/`forbidden`, so nullability is the default), and **`alpha`, `alpha_num`
  and `date` are now implemented** rather than rejected — they were silent no-ops, so `date`
  validated nothing at all.

  **Upgrade:** check your rule strings. A typo, or a Laravel rule this framework doesn't
  implement, now fails loudly at that call site. (`7ebd587`)

- **`guarded` is now enforced on the JSON encode path.** It promises a column never leaves the
  application and `toArray()` honoured it — but nothing on the **encode** path called `toArray()`,
  so a model reaching `json_encode()` was serialized from its declared public properties with the
  guard bypassed. Two independent defects, either alone leaving the hole:

  1. `Model` implemented no serialization contract — not `JsonSerializable`, not
     `Contracts\Arrayable`.
  2. `Collection` dispatched on `Support\Arrayable` / `Support\Jsonable`, which are concrete
     **classes**, not the same-named **interfaces** under `Support\Contracts`. No model could ever
     be an instance of a class, so every model fell through and was encoded raw.

  `Model` now implements `JsonSerializable` and `Contracts\Arrayable`, serializing through the
  guarded `toArray()`. `JsonSerializable` is what makes this hold for **every** shape — a bare
  model, a plain array of models, a `Traversable`, a `Collection` — since `json_encode()` honours
  it natively.

  **Scope, for anyone auditing their own exposure:** the direct response path was already safe —
  `response()->json(['w' => $model])` goes through `convertObjectsToArray()`, which calls
  `toArray()`. The gap was every other route to `json_encode()`, above all a **Collection**, whose
  own `toArray()` returned its models untouched. And a column assigned through `__set` lives in
  `dynamicProperties`, which is not public, so it could not leak this way; what escaped from a
  plain model was internal plumbing (`table`, `primaryKey`, `softdeletes`). **A data column could
  only leak if your model declares it as a public property** — check that first when assessing
  whether anything actually left your application.

  `toArray(false)` still returns guarded columns for server-side callers that need them.
  (`d226e04`)

- **BREAKING — `Request::cookie()` returns the cookie's VALUE, not the `Cookie` object.** It used
  to hand back the wrapper while `query()` and `input()` return values, so the obvious line

  ```php
  $token = $request->cookie('cart_token') ?? $request->query('cart_token');
  ```

  was string-or-object depending on which branch hit, with nothing signalling it. Anything
  defensive then silently discarded the cookie path — a real app guarded this with
  `is_string($token)`, which is always false for an object, so the cookie never worked and only
  the query string did. Nothing threw and nothing logged.

  The framework was working around its own defect: `SessionGuard::recall()` carried an
  `is_object(…) ? ->getValue() : …` unwrap, now removed.

  Reading and writing are different jobs. A `Cookie` describes a `Set-Cookie` header — path,
  domain, `SameSite`, expiry — and none of those exist on an inbound cookie, where the browser
  sends only `name=value`. This now matches Laravel, where reading yields a string and the cookie
  object is write-side only.

  - `cookie('x')` → the value
  - `cookie()` → `name => value` (previously an array of `Cookie` objects, which made `$default`'s
    type incoherent)
  - `cookieObject('x')` → the wrapper, or `null`
  - `cookies()` → unchanged; it is the object collection and is honestly named

  A `__toString()` on `Cookie` was considered and rejected: it fixes interpolation while leaving
  `is_string()` false, `===` failing and `json_encode()` emitting `{}`. The type was the bug, not
  the formatting.

  **Upgrade:** `->cookie('x')->getValue()` now raises *call to a member function on string* — drop
  the `->getValue()`, or switch to `cookieObject('x')` if you genuinely want the wrapper. That
  failure is loud, unlike the one it replaces. (`81257b2`)

- **BREAKING — request attributes now outrank client-supplied input.** `$request->foo = $obj`
  writes to the attribute bag, but `__get` resolved that bag **last** — after input, route params
  and query — so anything trusted server-side code bound could be shadowed by a request parameter
  of the same name.

  The visible symptom was a route-param collision: a `{business}` route param shadowed a
  middleware-bound `$request->business`, so a handler received the raw URL segment where an object
  was expected. **The security consequence is that client input could shadow bound context too** —
  on an unauthenticated route, `$request->current_customer` returned whatever the caller posted
  under that key. Server-established context must not be overridable by the caller.

  Resolution order is now **attributes → route params → input → query**. Note that reorders a
  second pair as well: input used to beat route params, so a body field could shadow the matched
  path segment (`/users/{id}` with `id` in the body). Declared properties (`auth_user` etc.) never
  reached `__get` and are unaffected.

  **If any code depended on input overriding a bound attribute or a route param, it changes
  behaviour.** That dependency was the bug. Middleware that binds context should move to the
  explicit `setAttribute()`/`attribute()` API (see Added), which no parameter can shadow.
  (`2bafa5c`)

- **BREAKING — `Encrypter` application key.** `key:generate` writes `APP_KEY=base64:…`, but the
  `Encrypter` passed that string to `openssl_encrypt()` verbatim, which truncates it to the cipher's
  key length — so the effective AES-256 key literally began with the constant bytes `base64:`, and
  the remainder was base64 characters (~150 bits, not 256). The key is now decoded to raw bytes and
  its length asserted against the cipher, failing closed. `key:generate` now derives the key from
  `random_bytes(32)` instead of `Str::random(32)` (32 base64-alphabet characters, ~192 bits).
  (`434eef0`)

  There is **deliberately no fallback to the old key** — a fallback would keep the weak key alive
  and defeat the fix. Payloads written under the old behaviour are rejected with
  `The MAC is invalid.`

  **Passwords and JWTs are unaffected**: passwords are hashed (`password_verify`, never encrypted),
  and `JwtGuard` signs with `config('app.key')` directly rather than through the `Encrypter`.
  Remember-me cookies are invalidated but degrade safely — `recall()` catches the failure and the
  user simply logs in again. **If your app encrypts columns at rest you must re-encrypt them**, in
  this order: back up, upgrade the framework, *then* run a re-encryption pass using a self-contained
  legacy decrypt. Re-encrypting **before** upgrading is a silent no-op — `Encrypter::encrypt()`
  resolves to whatever is installed in `vendor/`, so it would re-encrypt with the same weak
  implementation and the upgrade would still break every value. See the key-rotation guide:
  <https://basttyydev.serv00.net/docs/beta/advanced/key-rotation>

### Added
- **`Support\Path`** — lexical path helpers: `normalizeUri()`, `normalize()` and `isWithin()`.
  String arithmetic only, and they work on paths that do not exist, which is what separates them
  from `realpath()`. Use them when you need to decide whether a path is contained *before* touching
  the filesystem. (`462a673`)

- **Query builder — `whereRaw()` on both builders.** For predicates the builder cannot express: a
  column compared to another column, a function call, a window over the row.

  ```php
  Stock::whereRaw('quantity < reorder_level')->get();
  DB::table('stock')->whereRaw('quantity > :floor', ['floor' => 10])->get();
  ```

  Successive calls accumulate with `AND`, and each fragment is parenthesised when emitted so its own
  `OR`s cannot rebind against the surrounding `AND`s. `$bind` is named and the names are rewritten
  to a unique prefix, so a raw `:quantity` cannot collide with the bind `where('quantity', …)`
  generates. The fragment itself is emitted verbatim — never build it from user input.

  It applies to **writes as well as reads**: `update()`/`delete()` take a different code path from
  reads, and a raw predicate that path ignored would have widened the write to every row the
  remaining conditions matched. (`94cd159`)

- **Query builder — `whereLike()` can escape user-typed wildcards.**

  ```php
  Product::whereLike('title', $request->query('q'), escape: true)->get();
  ```

  `%` and `_` are LIKE metacharacters, so without this `?q=%` means "every row" and `?q=t_e` matches
  "tee" and "the" alike. It is **opt-in** because the documented three-argument form
  `where('title', 'LIKE', "%$term%")` passes its own wildcards and must keep meaning what it says.

  Escaping at the call site is not portable, which is why it belongs here: **MySQL's LIKE has a
  default escape character and SQLite's has none**, so the same hand-escaped pattern means different
  things in production and in a test suite. The `ESCAPE` clause is emitted per grammar, and the
  behaviour is asserted against both drivers. (`6923674`)

- **HTTP — public assets now revalidate.** `ServePublicAssets` sends `ETag` and `Last-Modified`,
  honours `If-None-Match` (list-aware, `*`-aware, weak `W/` comparison) and `If-Modified-Since`, and
  answers `304 Not Modified` when the client's copy is current — so an unchanged asset costs a
  header exchange instead of a re-download.

  `Cache-Control` defaults to `public, max-age=0, must-revalidate`: always revalidate, never serve
  stale. This middleware serves *every* public asset and cannot tell which filenames are
  content-hashed, so a long default would land on mutable assets too — and a stale asset cannot be
  withdrawn once a client has cached it. If your assets **are** content-hashed, opt in with
  `app.asset_cache_max_age` (seconds).

  `If-None-Match` takes precedence over `If-Modified-Since` when both are present: an entity tag is
  exact, whereas a date has one-second resolution and cannot distinguish two edits within the same
  second. (`a7ee332`)

- **Config — `Config::snapshot()` / `Config::restore()`, and the testing base classes now use
  them.** `Config::$config` is process-wide static state, so a `Config::set()` in one test
  persisted for the rest of the run and was visible to every test after it — apps were restoring by
  hand. `clearCache()` was never the answer: it wipes the whole array *and* deletes the compiled
  cache artifact, which is a much bigger hammer than undoing one override.

  `Support\Testing\TestCase` and `Support\Testing\DatabaseTestCase` now snapshot in `setUp()` and
  restore in `tearDown()`, so a test can override a feature flag without cleaning up. The
  Configuration page also now documents `Config::set()`/`get()`/`clearCache()` — they existed and
  were simply unmentioned, so the page read as though there were no runtime override at all.
  (`52bb9aa`)

- **Schema — narrow integer columns.** `tinyInteger()`, `unsignedTinyInteger()`, `smallInteger()`,
  `unsignedSmallInteger()`, `mediumInteger()` and `unsignedMediumInteger()`. Previously the
  integer family stopped at `integer`/`bigInteger` while `tinyText`/`mediumText`/`longText` and the
  whole blob family existed, so the omission read as an oversight — and it only surfaced when a
  migration actually ran. Widths are per-grammar: MySQL gets `TINYINT`/`SMALLINT`/`MEDIUMINT`,
  Postgres has neither `TINYINT` nor `MEDIUMINT` so it takes `SMALLINT`/`INTEGER`, and SQLite has
  type affinity rather than widths. (`7ebd587`)

- **Query builder — `selectRaw()` on `DB::table()`.** It existed only on the model builder while
  `groupBy()`/`having()` existed on both, so a grouped aggregate over `DB::table()` was a fatal
  *undefined method* — an asymmetry that is easy to trip over precisely because its neighbours are
  symmetric. (`7ebd587`)

- **Validation — `Validator::passes()` / `Validator::fails()`.** `validate()` returns `array|false`,
  so the obvious guard `if (!$input = Validator::validate(…))` is wrong against an all-optional rule
  set: an empty body validates **successfully** and returns `[]`, which is falsy, so a request that
  passed is reported as a failure with an empty error bag. Use these when you only need the verdict,
  or compare `=== false` when you also need the validated data. (`7ebd587`)

- **HTTP — `BaseResponse::getStatusCode()`.** `status()` is a setter and `$statusCode` is
  protected, so middleware wrapping a handler had no way to ask whether that handler succeeded —
  the status was only observable after `send()`, via `sentStatus()`. (`969d4cc`)

- **HTTP — `Request::port()`**, resolving a trusted `X-Forwarded-Port` first (behind a
  terminating proxy `SERVER_PORT` is the internal one), then the port in `Host`, then
  `SERVER_PORT`, then the scheme default. There was previously no `port()` at all, which is why
  `HEADER_X_FORWARDED_PORT` had nothing to govern. Also `Request::trustedHeaderSet()`, returning
  the forwarded-header bitmask in effect. (`1db731d`)

- **HTTP — `429 Too Many Requests` and `503 Service Unavailable` responses.** There was no way to
  return a 429 at all: no status constant, no helper. Both now exist, and both take an optional
  `Retry-After` in seconds — a rate-limit response without it gives a client nothing to back off
  against.

  ```php
  return json_response()->tooManyRequests('Rate limit exceeded', retryAfter: 60);
  return json_response()->serviceUnavailable('Under maintenance', retryAfter: 300);
  ```

  The 503 constant had existed all along with no helper behind it. (`cf30cfa`)

- **Mail — custom message headers**, via `header(string $name, string $value)` and
  `headers(array)` on the `Mailer` and every driver. This is a deliverability requirement rather
  than a convenience: Gmail and Yahoo have required `List-Unsubscribe` plus
  `List-Unsubscribe-Post: List-Unsubscribe=One-Click` on bulk mail since **February 2024**, and an
  in-body unsubscribe link does not satisfy the automated check. The throttling that follows
  applies to the sending **domain**, so a non-compliant campaign degrades transactional mail too.

  ```php
  Mailer::to($subscriber)
      ->header('List-Unsubscribe', "<{$oneClickUrl}>, <mailto:unsub@example.com>")
      ->header('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click')
      ->send('Our July newsletter');
  ```

  Headers are cleared after each send, so one message's cannot leak onto the next in a
  `queue:work` run. CR/LF is rejected rather than sanitised (header injection), and re-setting a
  name replaces it, since a duplicate `List-Unsubscribe` is itself a compliance failure.

  **The SES driver cannot carry custom headers** — its v1 `SendEmail` API has no field for them —
  so it **fails the send** with an explanatory `MailerResponse` instead of delivering without.
  Use SMTP, Mailgun or Postmark for bulk mail. (`a0b5e69`)
- **Query builder — `groupBy()`, `having()`, and a chainable `select()`/`selectRaw()`.** Per-key
  aggregation previously had to be done in PHP over every matching row, or dropped to raw SQL:

  ```php
  Order::select(['customer_id'])
       ->selectRaw('SUM(total) AS lifetime')
       ->groupBy('customer_id')
       ->having('SUM(total)', '>', 100)
       ->get();
  ```

  `having()` whitelists its left-hand side — a plain column, or a known aggregate over one — and
  **throws** on anything else, because it is the one clause whose left side is naturally an
  expression; the compared value is always bound. `selectRaw()` is separate from `select()` on
  purpose: it is the only place the builder emits caller-supplied SQL verbatim, so **never pass
  user input to it**. The static `DB` builder gains `groupBy()`/`having()` too; it has no
  chainable `select()` because `DB::select()` is already a raw-SELECT executor — projection there
  stays on `get(['a', 'b'])`. (`ccf166d`)
- **HTTP** — an explicit request-attribute API: `setAttribute()`, `attribute()`, `hasAttribute()`
  and `attributes()`. These read and write only the attribute bag, so server-bound context cannot
  be shadowed by a request parameter regardless of how `__get` resolves. Prefer them in middleware
  over `$request->foo = $obj` when the value must be the one you set. (`2bafa5c`)
- **Hashing** — a first-party password hasher. The framework verified passwords but shipped no way
  to produce a hash, so each app called `password_hash()` itself and chose its own algorithm and
  cost. `Support\Hashing\Hasher` wraps PHP's password API behind `config('hashing')` — bcrypt
  (default), argon2i, argon2id — with a `Hash` facade and `hasher()` / `bcrypt()` helpers:

  ```php
  $user->password = Hash::make($plain);

  if (Hash::check($plain, $user->password) && Hash::needsRehash($user->password)) {
      $user->update(['password' => Hash::make($plain)]);   // cost raised since signup
  }
  ```

  Options you don't configure are left to PHP's defaults rather than pinned by the framework.
  `make()` fails closed instead of returning `false` (which would be stored as an empty password),
  and `check()` rejects an empty or null hash, so a row with no password can't be satisfied by
  empty input. Hashing is one-way and independent of `APP_KEY` — rotating the key never
  invalidates stored passwords. (`3b5330c`)
- **Route model binding** — `Model::getRouteKeyName()` selects the column a URL segment binds
  against. It defaults to the model's `primaryKey`, so `/users/{user}` still binds by id; override
  it to bind by a human-readable column instead:

  ```php
  public function getRouteKeyName(): string { return 'slug'; }
  ```
  (`ddd5345`)
- **Validation** — wildcard rule keys: `items.*.name` applies a rule to every element of a
  collection, so repeated line-item payloads can be validated declaratively instead of by hand in
  the controller. Wildcards are expanded against the payload before any rule runs (so every rule,
  built-in or custom, works inside one) and nest left to right (`orders.*.lines.*.sku`). Errors are
  keyed by the concrete path — `items.1.name` — identifying the offending element. A wildcard over
  a missing or empty array expands to nothing, so pair it with `'items' => 'required|array'` when
  the collection is mandatory. (`5b458ee`)

- **Scheduler** — `dailyAt('HH:MM')`, `at()`, `hourlyAt(int $minute)`, and `withoutOverlapping()`
  (flock-based, auto-released if the runner dies). (`00b204d`)
- **Queue** — `queue:work` flags: `--daemon` (stay resident, sleep when idle), `--once`,
  `--max-jobs`, `--max-time`, `--sleep`, `--pipeline`, `--no-overlap-guard`. Adds a per-pipeline
  flock overlap guard and isolates a throwing job (bury + continue) instead of aborting the batch.
  Periodic drain-and-exit remains the default. (`00b204d`)
- **Database** — pluggable SQL grammars via `GrammarFactory::extend()` and
  `config('database.grammars')`; SQLite support, including `PRAGMA foreign_keys` applied per
  connection (honours the connection's `foreign_key_constraints`). (`4b2a6cc`, `e063388`)
- **Auth** — provider drivers resolve the guard provider's own model
  (`config('auth.providers.<provider>.model')`, falling back to the global `auth.user.model`), so
  multiple guards/providers with different user classes work. (`ba98484`)
- **Testing** — `NamespaceHelper::getProjectNamespace()` resolves the application namespace
  independent of test-mode (tries `app/`, then `src/`, then the first psr-4 entry). (`e65d31a`)
- **Migrations** — `migrate --pretend` and `migrate:rollback --pretend` are now implemented: each
  prints the ordered list of migrations that would run / roll back and returns without any
  `up()`/`down()` or migrations-table write (previously the flag was a no-op and silently ran the
  real, destructive operation). (`2ae39bd`)

### Changed
- **Models — `guarded` no longer restricts what is read.** It is an *output* filter (its own
  docblock: "what database attributes of the model can be exposed outside the application"), but it
  was also subtracted from the SELECT column list. A guarded column was therefore never loaded and
  the model's own property was `null`, so application logic could not read its own data — a service
  reading `created_at` off a plain `get()` silently got `null` and computed the wrong result. This
  protected nothing extra: `toArray()` guards by default and is what the JSON response path calls.
  Exposure is unchanged; only hydration is fixed.

  Read paths also now drop `deleted_at` for models with `softdeletes = false`, since the default
  `fillable` lists it for the soft-delete case.

  **Compatibility:** if a model lists a column in `fillable` that does not exist in its table and
  relied on `guarded` to keep it out of the SELECT, reads will now fail with `Unknown column`.
  Correct the `fillable` list — that column was never actually being read. (`879f54e`)
- **Query builder** — a multi-result read that matches **nothing** now returns an empty
  `Collection` instead of `false`. `_all()` bailed on any falsy `fetch()` result, but `fetch()`
  already distinguishes `false` (the cursor failed) from `[]` (ran, matched nothing) — collapsing
  them made an empty read indistinguishable from an error and broke the documented "multi-result
  reads return a Collection" contract exactly when it mattered, so `count()`/`assertCount()` on an
  empty `get()` raised a `TypeError`. A genuine failure still returns `false`.
  **Audit `if (!$rows)` checks**: an empty `Collection` is an object and therefore truthy, so code
  using falsiness to mean "nothing found" must switch to `count($rows) === 0` or `$rows->isEmpty()`.
  `foreach` and `$rows ?: []` are unaffected. (`5b458ee`)
- **Scheduler** — cron matching now uses `config('app.timezone')` (default `UTC`) instead of the
  CLI's php.ini timezone, so `dailyAt('05:00')` fires at the intended app time. (`00b204d`)
- **Migrations** — removed the unimplemented `--force` flag from the `migrate` signature (there was
  no confirmation prompt for it to bypass). (`2ae39bd`)

### Removed
- **Phinx** — the abandoned Phinx integration is gone: the `make:migrations` and `make:seed`
  commands, the `phinxCommander` runner and the `atom_phinx` bin. `robmorgan/phinx` was already
  absent from the dependency list, so both commands were dead on arrival — they shelled out to a
  bin that loads a package that is not installed. Use the framework's own **`make:migration`** and
  **`make:seeder`**, which generate `Schema`/`Blueprint` migrations and `Seeder` classes for the
  built-in migration engine. (`5b458ee`)

### Added
- **`BaseResponse::getBody()`.** `statusCode` had `status()` and `getStatusCode()`; `body` had only a
  setter, so a middleware had to reflect into every response to post-process a payload. (`5753b82`)

- **`datetime` and `date` casts, applied on output.** A model can now declare a timestamp column and
  have it serialised as ISO-8601 with an offset (`date` emits a calendar day).

  Output only, deliberately: `fill()` runs casts on writes too, so a write-path cast would risk
  rewriting stored values rather than their presentation. The timezone is read from
  `database.timezone`, falling back to `app.timezone` then UTC — timestamps are written by the
  database's `NOW()`, so the framework cannot discover the stored zone and does not guess it.
  (`5753b82`)

- **`MailerResponse::successful()` / `failed()` / `throwIfFailed()`, and `Mailer::sendOrFail()`.**
  `send()` returns an object, so `if (Mailer::send($subject))` is **always true** — including for a
  message the server refused. (`5753b82`)

- **`Command::line()` and `Command::newLine()`.** There was no output method named for printing, only
  the level-named `info()`/`error()`/`warn()` — so printing a table of numbers meant reaching for a
  log-level method, or writing to `STDOUT` by hand.

  Console output was never actually decorated: `info()` formats as the message alone, with no
  timestamp, channel or level. `line()` prints the same thing and says what it is for. (`446b980`)

- **`Blueprint::date()` and `Blueprint::time()`.** A date-only or time-only column had no method at
  all, so `$table->date('started_on')` failed with *Call to undefined method* — at migration **run**
  time, in a file that lints clean.

  Prefer `date()` over `dateTime()` for a calendar day: a date stored as a datetime holds a midnight
  nobody meant, and midnight in a timezone east of UTC is the *previous day* in UTC. (`93499a1`)

- **`Blueprint::unique()` accepts an index name**, like `index()`, `fulltext()` and `spatialIndex()`
  already did. The generated name is `unique_<col>_…_<hash>`, which on four columns runs past
  MySQL's 64-character identifier limit and fails the migration with `1059`:

  ```php
  $table->unique(['cart_id', 'variant_id', 'bundle_id', 'personalisation_key'], 'cart_items_line_unique');
  ```

  Worth knowing that this one hides — SQLite has no identifier length limit, so a suite running on
  SQLite stays green, and a database that already has the table never re-runs the migration.
  (`93499a1`)

- **`skipLocked()` on both query builders.** `SELECT ... FOR UPDATE SKIP LOCKED` locks the rows a
  read returns while stepping over rows another transaction already holds — the primitive a work
  queue needs, because it lets N workers take N different rows instead of queueing for the same one.
  The grammar could only ever emit a plain `FOR UPDATE`, so no application could express it.

  ```php
  DB::table('jobs')->where('state', 'ready')->skipLocked()->first();
  Order::where('status', 'pending')->skipLocked()->get();
  ```

  Needs MySQL 8.0+, MariaDB 10.6+ or PostgreSQL, and **degrades to a plain `FOR UPDATE` where the
  server cannot do it**, so it is always safe to ask for. Support is asked of the server rather than
  parsed out of its version string. (`964bb61`)

- **`ShouldQueue::touch()`** extends a running job's reservation, for handlers that legitimately run
  longer than the lease. (`964bb61`)

### Fixed
- **A view variable is no longer shadowed by the renderer's own locals.** `extract()` ran in a scope
  holding `$file`, `$paths`, `$data`, `$get_output` and `$cached_file`, and `EXTR_SKIP` means the
  *caller* loses the collision — so `{{ $file }}` rendered the template's name and `{{ $data }}`
  rendered the framework's parameter array, with nothing raised. (`{{ $data }}` could then fail
  inside `e()` with a TypeError naming `helpers.php`, making an engine bug look like a template bug.)

  Templates now execute in an isolated scope with no borrowable names, and the three that remain are
  refused explicitly if you pass them. (`ffcaaa1`)

- **Setting a cookie no longer empties the response.** `sendHeaders()` passed its cookie callback
  the cookie's *name* instead of the cookie, which raised a `TypeError` inside `send()` — after any
  controller `try/catch` had returned, and before every other header. The throw took the remaining
  headers and the whole body with it, so what reached the browser was a plausible **200 with an
  empty body**. Any response calling `setCookie()` was affected. (`5753b82`)

- **`env()` can see real environment variables.** It read `$_ENV` only — and PHP populates `$_ENV`
  from the process environment just when `variables_order` contains `E`, which stock php.ini files
  do not. So configuration injected by systemd, `docker run -e` or an orchestrator was invisible and
  **every `env()` call returned its default**, with nothing to say so. It now reads `$_ENV`, then
  `$_SERVER`, then `getenv()` — in that order, so a `.env` entry still wins. (`5753b82`)

- **`whereRaw()` refuses a positional placeholder, by name.** It takes **named** bindings; a `?`
  substituted nothing and PDO then reported *column index out of range*, which reads as a schema
  problem rather than one character in a predicate.

  ```php
  ->whereRaw("REPLACE(slug,'-','') = :slug", ['slug' => $value])   // right
  ->whereRaw("REPLACE(slug,'-','') = ?", [$value])                 // now refused, immediately
  ```
  (`5753b82`)

- **A refused email leaves a trace.** `SmtpDriver` catches the provider's exception and reports it
  in the returned `MailerResponse` rather than throwing — so a `try/catch` around `send()` is dead
  code, and `if ($mail->send(...))` is true even for a rejected message. The driver now logs the
  failure, so the provider's reason survives a caller that ignores the result. (`5753b82`)

- **A compiled view that lands empty is no longer cached as valid for ever.** Compiled templates were
  written with `file_put_contents($path, $code, LOCK_EX)`. `LOCK_EX` keeps other *writers* out, but
  the reader is `require`, which takes no lock — and `file_put_contents` truncates before writing, so
  the file passed through a **zero-byte state on every recompile**. `isFresh()` then compared only
  existence and mtime, so a truncated artifact was newer than its source and counted as fresh
  permanently; `make()` returned `''` with nothing raised.

  In production that means a correctly-addressed, correctly-titled email with **no body**, because
  the subject is set separately from the template — and it stays broken until the cache is cleared
  by hand.

  Compiled templates are now written to a sibling temp file and `rename()`d over it, which is
  atomic, and a zero-byte artifact is treated as **stale**, so the cache heals instead of
  re-failing. (`1885728`)

- **A view edited in the same second as its last compile is no longer missed.** `filemtime()` has
  one-second resolution and the staleness check used a strict `>`, so an edit made inside that second
  was silently ignored — which is exactly how fast an edit-and-refresh is. (`1885728`)

- **`Command::option()` no longer rewrites your default.** It was typed `null|string`, so
  `option('workers', 32)` handed back the string `"32"` and `option('force', false)` handed back
  `""` — falsy by luck rather than by contract. A default now comes back as you wrote it, and a
  flag given without a value (`--daemon`) reads as boolean `true`. (`446b980`)

- **The queue claims jobs with a row lock, and no longer mistakes contention for an idle queue.**
  The claim was an optimistic compare-and-swap: every worker read the same head row and all but one
  lost the race and read again. Worse, a worker that lost *every* race reported the same empty
  result as a worker with nothing to do — so the runner slept **with jobs pending**, and the busier
  the queue the more often that happened.

  Where the server supports it the claim is now a single locked statement inside a transaction. The
  compare-and-swap path **remains** for MySQL below 8.0 and MariaDB below 10.6, which have no
  `SKIP LOCKED`. (`964bb61`)

- **The reservation lease is configurable and renewable.** It was hardcoded at 60 seconds and never
  renewed, so a `handle()` running longer became eligible to be claimed again *while it was still
  running* — "finish inside a minute" was a correctness requirement nobody had written down. It now
  comes from `config('queue.retry_after')`, and a long job can call `$this->touch()`. (`964bb61`)

- **Equal-priority jobs come out in the order they were queued.** `ORDER BY priority ASC` had no
  tiebreaker while every job defaults to `priority = 1024`, so the queue was not FIFO and had no
  defined order at all. Now `ORDER BY priority ASC, id ASC`. (`964bb61`)

- **The queue's index covers its own claim query.** The old index stopped before `priority`, so
  every poll filesorted every due row — twice per poll interval, forever, even on an idle queue.
  New installs get `(pipeline, is_buried, is_reserved, send_dt, priority, id)`; existing tables keep
  the index they have. (`964bb61`)

- **Delayed jobs are no longer offset by your application's timezone.** Every datetime the queue
  stored was built as `gmdate(…, strtotime('now +N seconds UTC'))`, which reads the clock *locally*
  and then relabels that reading as UTC rather than converting it. With `APP_TIMEZONE=Africa/Lagos`
  a 60-second delay became 3660; at `America/New_York` it became **-14340**, so a job fell due
  almost four hours before it was queued.

  The reservation guard was hit harder than the delay. Its cutoff is "now minus one minute", which
  east of Greenwich computed to nearly an hour in the **future** — so a job another worker had just
  reserved looked abandoned, and **the double-run protection added in the previous release did not
  hold for any deployment east of UTC**. West of it, reservations never expired and a crashed
  worker stranded its job for good. If you run outside UTC, update. (`06ae97d`)

- **The queue no longer mistakes a table in another database for its own.** `sqlTableExists()`
  queried `information_schema.tables` without a database qualifier, and that view spans every
  schema on the server — so a `jobs` table in a sibling database (a test database beside a
  development one) reported this one as present, table creation was skipped, and the next query
  failed against a table that did not exist. A regression from the previous release, which lost the
  scope while fixing that check's pattern matching. (`06ae97d`)

- **The queue now uses your configured database connection, and honours its port.** `dispatch()`
  assembled `"mysql:dbname=…;host=…"` by hand and never wrote a port, so a database on anything but
  3306 was silently not the one your application was using — and a second engine running beside an
  older one meant the new credentials reaching the old host, which answers *access denied*.

  Three places hand-rolled that DSN (`ShouldQueue::dispatch()`, `ShouldQueue::init()` and the
  worker's `JobRunner`), so the dispatcher and the worker could disagree about which database the
  queue lived in. All three also dropped the charset and every configured PDO option, including
  `ERRMODE_EXCEPTION` — so a queue write that failed did so in silence. `dispatch()` additionally
  read `env()` rather than `config()`, and `env()` sees `$_ENV` only: an app configuring its
  database in `config/database.php` with no `.env` got a DSN of empty strings. (`d341e45`)

- **The queue runs on any database the framework supports** — `mysql`, `sqlite`, `pgsql`, `sqlsrv`,
  following `config('database.default')`. `sqlite` was a declared queue type that could never have
  worked: the one `CREATE TABLE` was MySQL's, so the queue could not create the table it then
  queried. Schema is now per driver, and the SQL dialect is taken from the **connection** rather
  than a label, so a handle you pass to `onConnection()` is quoted correctly too. (`d341e45`)

- **A job can no longer run twice.** `getNextJobAndReserve()` selected a job and then claimed it
  with an unconditional `WHERE id = ?`, so two workers that selected the same row both succeeded
  and both ran it. Only the flock overlap guard kept that to one worker — a second worker, or
  `--no-overlap-guard`, double-executed silently. The claim is now conditional and checked, and a
  worker that loses the race moves to the next job instead of running one it does not hold.
  `getNextBuriedJob()`, which reserved nothing at all, got the same treatment. (`d341e45`)

- **`kickJob()` never worked.** It assigned its table name to `$table_name[0]` and then interpolated
  `{$table_name}` — an array — so every call raised *Array to string conversion* and ran
  `UPDATE Array SET …`. `failJob()` separately returned an undefined variable on one path, which its
  `: int` return type turned into a TypeError. The queue subsystem had no tests at all; it does now.
  (`d341e45`)

- **BREAKING — `increment()` / `decrement()` return the number of rows changed, and no longer
  report failure on success.** `DB::table(...)->increment($col)` read its result backwards, and the
  connection it was reading returned a `PDOStatement` — an object, so always truthy — while PDO
  raises on error rather than returning anything falsy. The `return true` was therefore
  unreachable: **a successful increment returned `false`, every time**.

  ```php
  // before: false, always — whether it worked or not
  // now:    1 (rows changed), or 0 if nothing matched
  DB::table('posts')->where('id', 1)->increment('views');
  ```

  The model builder had the same line without the inverted test, so the two builders disagreed
  about the same operation by a single `!` — and returned a bare `true` regardless, which is no
  signal either. Both now return rows changed, matching `update()`, which is what an increment
  compiles to. **If you were checking the result of a model `increment()`/`decrement()`, note it is
  now an `int`**: `0` where the row was already gone, so `if (...)` finally means something.

  A `$step` of `0` also emitted `SET col = col 0` — a SQL syntax error rather than the no-op it
  reads as — and is now a no-op reporting `0`. (`ae545ee`)

- **Range replies emit `206`, and redirects emit their own status.** A code passed to
  `Response::setHeader($key, $value, $code)` was replayed into PHP's `header($h, $replace, $code)`,
  whose third argument **forces** the response code — so it overwrote the status the response had
  already emitted. A `206` built as `setHeader('Content-Type', $mime, STATUS_OK)` then
  `status(206)` went out as **200** with a perfectly correct `Content-Range` beside it.

  That is not cosmetic: a range reply answered 200 is a *complete* representation as far as any
  cache is concerned, so a 500-byte "whole video" could be stored against that URL and served to
  everyone after it.

  A code given to `setHeader()` now sets the response status directly, and headers can no longer
  carry one. `redirect()`, `back()` and `download()`'s not-found branch set their status ONLY by
  baking it into a header, so this is also what fixes **`redirect()` emitting 200**. (`5c08006`)

- **Video and audio are served.** The asset allowlist had no video type at all, so a stored `.mp4`
  never entered the asset branch — it fell through to the router and came back as an error page.
  `mp4`, `webm`, `ogv`, `mov`, `mp3`, `m4a`, `wav` and `ogg` are now served, with **explicit** MIME
  types: `mime_content_type()` returns `application/octet-stream` for webm and mp3 on a stock build,
  and a browser handed octet-stream for a video downloads it instead of playing it.

  As with the symlink fix, this only ever broke local development — Apache and LiteSpeed serve
  `public/` themselves and never reach PHP. (`80b1548`)

- **Range requests (`206 Partial Content`) for served assets.** A `<video>` element will not let the
  user seek without `Accept-Ranges`, and without ranges every request read the whole file into
  memory. Single ranges, suffix ranges (`bytes=-500` is the **last** 500 bytes), clamping when a
  range overshoots, and `416` with the real size when it cannot be satisfied. A multi-range request
  gets the whole file. (`80b1548`)

- **The error page no longer reports HTTP 200.** `renderErrorPage()` used `response()->html($page)`,
  whose status defaults to `STATUS_OK` — so a missing route came back **200 `text/html`** with an
  error page in the body, and anything reading the status rather than the body (a health check, a
  link checker, a build step) saw success.

  The non-debug branch had a second defect in the same expression: `$exception->getCode() ?? 500`
  never fires the `??`, because `getCode()` returns an int and never null — so an exception carrying
  code `0` produced a response with status `0`. An exception's code is now used only when it is a
  plausible HTTP status, so `NotFoundHttpException` renders `404` and a `PDOException` carrying
  SQLSTATE `1054` does not become one. (`80b1548`)

- **Serving `public/storage` no longer 404s — the traversal guard was refusing the framework's own
  symlink.** `ServePublicAssets` confined requests with `realpath()`, which collapses `..` **and**
  resolves symlinks in the same step. `public/storage` is a symlink, created by this framework's own
  `storage:link`, so a legitimate upload resolved outside the webroot and was refused.

  It only showed under `artisan serve`: Apache and LiteSpeed serve `public/` from their own config
  with symlink-following on, so the request never reaches PHP and production was fine. And it failed
  quietly — the page renders around the gap and nothing is logged.

  **Traversal is a lexical property of the request** (`..` climbing out of a root); **following a
  symlink is a deployment decision** you made by running `storage:link` or pointing a directory at a
  media volume. `realpath()` conflates them, so defending against the first forbade the second.
  Containment is now decided lexically, before the filesystem is consulted, and the path is resolved
  only to open the file — which is also what the web servers in front of this code do, so
  development and production agree.

  `/../../secrets.json` is still refused, and refused *earlier* than before: before any link is
  resolved. (`462a673`)

- **`Response::download()` had the same blind spot.** With `filesystem.download_base` configured, a
  file behind a symlink *inside* that base was refused for the same reason — a media volume, or the
  `storage:link` target. Fixed the same way, so both paths now reason identically. (`462a673`)

- **`app($key)` now resolves that binding.** `app()` took **no arguments**, so `app('some.binding')`
  silently returned the Application — PHP discards extra arguments to a non-variadic function — and
  the next `->method()` failed with *Call to undefined method Application::x()*.

  That matters most where such a call is wrapped in a `try/catch`, which is exactly where a
  resolution usually sits: the throw becomes a **plausible empty result** rather than an error. One
  app had a broadcast-auth method return an empty grant this way, which would have refused every
  private-channel subscription the moment realtime was enabled — a browser treats a null auth as
  final, closes the socket and never retries.

  Resolving before an application is bound now throws, rather than returning something plausible.
  (`0a92d97`)

- **A model may declare `protected $table`.** The base declared it `public`, so the Laravel-default
  `protected $table` fatalled at class load with *Access level must be public* — a trap rather than
  a preference, since `fillable`/`guarded`/`casts` beside it are `protected const`. Relaxing the
  base is strictly more permissive: a subclass may still widen to `public`, so models already
  written that way are unaffected. (`0a92d97`)

- **A missing service provider no longer bricks the application.** Auto-discovery called
  `new $provider($this)` with no `class_exists()` check, so a `vendor/` directory out of step with
  `vendor/composer/installed.json` — a removed package, an interrupted `composer install`, a
  lockfile restored without reconciling — fatalled the app at boot, **web and `artisan` alike**.
  That takes down the very command you would use to repair it, and the message named the package
  rather than the mismatch.

  Missing providers are now skipped with a warning naming the manifest and telling you to run
  `composer install`. (`0a92d97`)

- **Query builder — a `join()` made ordinary queries fail with "ambiguous column name".** A model
  selects its own `fillable` columns **unqualified**, so joining any table that shares a column name
  — `id`, universally — broke the SELECT before a `WHERE` was even involved.

  Bare columns are now qualified with the base table in the select list, in `WHERE`, and in
  `ORDER BY`/`GROUP BY` — but **only when a join is present**, so unjoined queries emit unchanged
  SQL. Order/group qualification happens at emission, so it does not matter whether `join()` was
  called before or after `orderBy()`.

  Two adjacent defects in the dot-notation handling are fixed with it: a column naming the model's
  **own** table (`where('order_items.sku', …)`) emitted a nonsensical self-join, and a column naming
  an **already-joined** table joined it a second time — which made every column of that table
  ambiguous, so `join('orders', …)->where('orders.status', …)` failed *on the qualified column*.
  (`1a32f8a`)

- **Query builder — `DB::select()` ignored its bindings.**
  `DB::select('… WHERE business_id = ?', [1])` returned an **empty result** against a table with
  matching rows: the method took a single parameter, so PHP discarded the bindings silently. It
  looked parameterised and returned a plausible answer, which left string interpolation as the only
  thing that appeared to work — so the method actively pushed callers toward an injection hole.

  The cause was deeper than the signature: `Connection::exec()` turned an integer key into the
  *named* placeholder `":0"`, which matches nothing in a `?` query. Positional bindings now work on
  every raw path, named ones as before. (`7ebd587`)

- **Cache — the `array` store was unusable.** `save()` stores a plain array, but `hasItem()` called
  `getExpiration()` on it, so **every stored key** raised *Call to a member function getExpiration()
  on array* — while `getItem()` directly below read `expires_at` correctly, which is why the two
  disagreed. `getItem()` was separately broken on a miss: its `$value = null` assignments were dead
  code, so it indexed a key that wasn't there. (`7ebd587`)

- **HTTP — a `204 No Content` wrote two bytes of body.** `noContent()` produced:

  ```http
  HTTP/1.1 204 No Content
  Content-Type: application/json
                      ← headers end here; nothing may follow
  []                  ← but 2 bytes did
  ```

  `noContent()` passes no data, but `Arr::wrap(null)` yields `[]` and `json_encode([])` is the
  string `"[]"`. 204, 304 and 1xx promise that **nothing** follows the headers (RFC 9110 §15), so a
  client stops reading there and treats trailing bytes as the beginning of the next message.

  `curl` shrugs and reports a healthy 204. **Node's HTTP parser rejects the exchange** with
  *Parse Error: Data after 'Connection: close'* — so a Node proxy in front of the API turned a
  clean 204 into a 500, with the two tools disagreeing about the same response.

  Now enforced at the emission boundary rather than in the helper: `status(204)->body(…)` and a 304
  from conditional-request handling drop their body too, and `Content-Type`/`Content-Length` are
  omitted for those statuses — a `Content-Length` on a 204 tells the client to expect bytes that
  never arrive, which stalls or desyncs a keep-alive connection. (`7902bf1`)

- **Exceptions — uncaught throwables never reached the application log.** `handleException()`
  recorded them with `error_log($exception)`, which writes to **PHP's** error log — stderr under
  the dev server, wherever `php.ini` points under FPM — so `storage/logs` stayed empty for every
  500. That is a dead end exactly when you can least afford one.

  Uncaught throwables now go to the application logger first, always defensively: `logger()`
  resolves `config()`, and an error raised before config is loadable would otherwise fatal *inside*
  the error handler, so any failure there falls back to PHP's log with full detail. A one-line
  summary still goes to PHP's log so `php -S` and `docker logs` stay useful.

  Traces are capped at 20 frames and carry **no arguments** — arguments are what make a trace
  enormous (one entry of the old shape measured 185 KB) and can leak credentials passed to a
  `connect()` call straight into the log. The wrapped-cause chain is named too, since the
  interesting throwable is often the inner one. (`737d627`)

- **Mail — `FailoverDriver` could never report a successful send.** It read `$response['success']`,
  but `MailerResponse` is a plain object implementing no `ArrayAccess` (its `__toArray()` is an
  ordinary method PHP never calls implicitly), so **every** send — successful ones included —
  raised *Cannot use object of type MailerResponse as array*. Being an `Error`, it escaped the
  driver's `catch (Exception)` and killed the send outright instead of failing over. Fixed, and the
  catch widened to `Throwable` so a driver blowing up with an `Error` — a `TypeError` from bad
  config, a missing SDK class — now fails over as intended, which is the case failover exists for.
  (`737d627`)

- **HTTP — `StartSession` and the `Http\Client` retry callbacks caught `Exception` where an `Error`
  was possible.** Container resolution failures surface as `Error` as often as `Exception`;
  `createSession()` also now rethrows anything that isn't the known uninstantiable-class case
  rather than silently returning null. A retry/throw callback with a bad signature no longer leaves
  retry state inconsistent. (`737d627`)

- **Routing — middleware aliases were never resolved, so every `->middleware('auth')` route was a
  500.** `Pipeline::resolveMiddleware()` returned the pipe's first segment as the class name, so
  the pipeline reached `new 'auth'` and threw `Class "auth" not found` — reported from inside the
  `SubstituteBindings` frame, which points away from the cause. `Route::$middlewareAliases` was
  assigned in two places and read in none.

  This was total rather than an edge case: `auth`, `throttle:…` and every app-defined alias, which
  in a typical app is the entire authenticated API plus every rate-limited route. Parameter
  splitting was never affected — a fully-qualified class name with `:args` resolved and received
  its arguments correctly; only the lookup was missing.

  An unknown alias now also fails loudly with `Unknown middleware alias [auth]` rather than a
  missing-class error, since the latter sends you looking for a file that was never meant to
  exist. (`969d4cc`)

- **HTTP — `clientIp()` could be set by the client.** It took the left-most `X-Forwarded-For`
  entry unconditionally, which is correct only when every proxy **overwrites** the header. Proxies
  that append — the common case — leave the left-most entry as whatever the caller sent, so a
  client could simply state its own address. The chain is now walked from the right, discarding
  hops that are themselves trusted proxies, returning the first that is not.

  **Behaviour change:** with only your edge proxy declared, an undeclared internal hop is now
  returned instead of the address beyond it. That is the conservative answer — nothing to the left
  of an undeclared hop can be vouched for — so declare every hop in `TRUSTED_PROXIES` if you want
  the walk to reach the originating client. (`969d4cc`)

- **Schema — `Schema::hasTable()` reported `true` for every table once anything had been written,
  so guarded migrations silently skipped their own `CREATE`.** It read

  ```php
  return $statement->rowCount() > 0 || $statement->fetch() !== false;
  ```

  `rowCount()` is only defined for `INSERT`/`UPDATE`/`DELETE`. For a `SELECT` it is
  driver-dependent, and `pdo_sqlite` answers it from `sqlite3_changes()` — the affected-row count
  of the last **write** on that connection. So after any `INSERT`, the left operand was already
  true, PHP short-circuited, and the real lookup never ran.

  The damage is quiet by construction: `if (!Schema::hasTable($t)) { … }` was told the table
  already existed, so it skipped the create and **threw nothing**. The failure surfaced much later
  as *"no such table"* on the first request that used it. Any migration written in that shape was
  affected. The compiled SQL was always correct — only the truthiness test around it was wrong,
  and `columnExists()` was never affected. Now decided by whether a row came back.

  **If you ran migrations under an affected build, verify the tables actually exist** rather than
  trusting that the run reported success — a skipped create left no trace in the migration log.
  (`e8d7dab`)

- **HTTP — `response()->json()` rejected valid status codes.** It validated the requested status
  against an internal index of the codes that happen to have a named shorthand, so

  ```php
  response()->json($data, 409);   // threw "Invalid HTTP status code: 409"
  ```

  even though `409` is a framework constant **with a working `conflict()` helper**. The same
  applied to `502` (which has `badGateway()`), `503`, and every redirect code. Since `create()` is
  protected, an app needing any status without a shorthand had no public path to it. The check is
  now a plain `100..599` range test — strictly more permissive, so nothing that previously worked
  changes. The index itself was stale too, mapping `304` to a `notModified()` that exists only on
  the HTTP *client* response; it is now documented as an index rather than a whitelist, and a test
  asserts every entry names a real method. (`cf30cfa`)

- **HTTP — `JsonResponse` facade docblock had drifted** from the class, omitting `conflict()` and
  `badGateway()` (so IDEs flagged both as undefined) and declaring `unprocessableEntity()` as
  accepting `string|array $errors` when the parameter is `string`-only — passing an array raised a
  `TypeError` the signature said was fine. A test now fails if any `JsonResponse` helper is missing
  from the facade. (`cf30cfa`)

- **Query builder — aggregates were broken on `snake_case` columns.** `sum('campaign_id')` failed
  with *"no such column: campaign"*. Aggregates dispatch as `{function}_{column}`, and that name
  was split on **every** underscore with only the first two parts kept — so the column was
  truncated at its first underscore, making `sum`/`avg`/`min`/`max` unusable on nearly every column
  in a typical schema. **A second defect in the same expression** meant multi-word aggregates
  (`group_concat`, `var_pop`, `bit_and`, `bit_or`, `bit_xor`) never dispatched at all, since only
  the first segment was tested against the function list. Both replaced by a parser that matches
  the known functions longest-first. `count()` was unaffected — it takes no column — which is why
  it looked healthy. (`c2989b5`)
- **Mail — the Postmark driver sent its reply-to address as `bcc`.** `sendEmail()` was called
  positionally and the reply-to landed in the **tenth** argument, which is `$bcc`, not `$replyTo`.
  So replies were not routed **and** that address silently received a blind copy of every message
  sent through Postmark. Now passed with named arguments. (`a0b5e69`)
- **Query builder — aggregates ran on a *different connection*.** `Connection::__callStatic()`
  opened a new connection from config on every call, and every aggregate except `count()`
  dispatches through it (`sum_total`, `avg_total`, …). So an aggregate **inside a transaction
  could not see that transaction's own uncommitted writes** and silently returned a stale figure;
  a swapped test connection was ignored, so aggregates in tests hit the real configured database;
  and each call opened another connection. They now use the bound connection. (`6b494a8`)
- **Query builder — trailing clauses were emitted in call order, not SQL order.**
  `limit(2)->orderBy('n')` produced `LIMIT 2 ORDER BY n` — a syntax error — while the reverse call
  order worked. `GROUP BY`, `HAVING`, `ORDER BY`, `LIMIT` and `OFFSET` are now emitted in fixed SQL
  order however they were set. (`ccf166d`)
- **Query builder — a clause following `whereIn()` or `whereLike()` used the wrong operator.**
  The operator index stopped advancing after those two conditions, so the next clause re-read
  their operator.
  - After `whereIn()`/`whereNotIn()` this produced **invalid SQL** —
    `whereIn('sku', […])->where('locale', 'en')` emitted `` `locale` IN :locale `` and failed with
    a syntax error pointing at the placeholder. Reversing the order appeared to work only because
    the misalignment then fell off the end of the operator list.
  - After `whereLike()`/`whereNotLike()` it was **worse, because it failed silently**: a leaked
    `LIKE` is still valid SQL, so the following clause quietly became a substring match instead of
    the equality requested — `where('locale', 'en')` also matched `'en-GB'`. **If you have queries
    that chain a clause after a `whereLike()`, their results were wrong, not merely broken.**

  `whereNull()` is unaffected and deliberately unchanged — it consumes no operator slot.
  (`d66a2cf`)
- **Models — builder methods were not all callable statically.** `Model::orderBy('name')->get()`
  raised a raw PHP *"Non-static method … cannot be called statically"* rather than the framework's
  own message. Two causes: `DYNAMIC_STATIC_METHODS` had drifted from the builder's public API, and
  `orderBy`/`with`/`raw` were declared as plain public methods — PHP resolves those directly and
  refuses the static call *before* `__callStatic` runs, so listing them could not have helped.
  They are now `_orderBy`/`_with`/`_raw` (unchanged for instance callers, which go through
  `__call`), and `ModelInterface` declares them accordingly. Also added the missing `firstOrNew`,
  `whereGreaterThan`, `orWhereIn`, `orWhereNotIn` and `orWhereLessThanOrEqual`, removed two
  duplicated entries, and declared four builder methods the contract had omitted (`_orWhereIn`,
  `_orWhereNotIn`, `_firstOr`, `_lockForUpdate`). Tests now enforce that the whitelist and the
  contract both match the builder, so the lists cannot drift again. (`587709c`)
- **Helpers — `encrypt()`/`decrypt()` fataled when no application was bound.** Their documented
  `new Encrypter()` fallback was unreachable: `app()` is nullable by design, so `app()->make(...)`
  died on null before the fallback could run. Because `ModelHelpers` uses these helpers, a model
  declaring `const encrypted` was unusable without a booted container. They now resolve through the
  `Encrypter` facade — swapped instance, then container binding, then a fresh `Encrypter` — which
  also means `Encrypter::swap()` reaches model-level encryption in a test with no container.
  (`587709c`)
- **Foundation — facades are now bound lazily.** `Server` and `ConsoleKernel` constructed *every*
  registered facade on each boot, so an app paid for facades it never used, and any constructor
  that legitimately refuses to build failed the whole boot. With the `Encrypter` now failing closed
  on an unset `APP_KEY`, a freshly created project printed *"The application key must be 32
  bytes…"* on **every** artisan command — including `key:generate`, the command that fixes it.
  Facades are now constructed on first resolution and still shared per application. (`4e3c95e`)
- **Routing — string route targets never worked.** A route registered with a plain file path
  (rather than a closure or controller) was rendered with `include_once __DIR__ . "/$callback"`,
  where `__DIR__` is the **framework's own** `src/Http` directory — so the file was looked up
  inside `vendor/`, where an application's file can never live. It now resolves against the
  application base. `include_once` also meant that hitting the same target twice in one process
  returned `true` instead of re-rendering: invisible under PHP-FPM, but under a persistent worker
  the page rendered once and then silently stopped. It is now `include`, and the resolved path is
  confined to the application directory with `realpath()`, so `../` cannot escape it. (`185a377`)
- **Routing** — removed an always-true guard in `Server::handle()`
  (`preg_match('/^.*$/i', $request->requestUri())`, which matches every string) and the unreachable
  `else` branch behind it. It implied some requests fell through to PHP's built-in server; none
  ever did. (`185a377`)
- **Migrations — package migration directories were only half-honoured.** `migrate` ran migrations
  from directories registered with `ServiceProvider::loadMigrationsFrom()`, but its siblings did
  not: `migrate:rollback` resolved each migration as
  `base_path("database/migrations/{$class}.php")`, so a package migration that `migrate` had itself
  applied could never be rolled back — it failed with *"Migration file not found"* — and
  `migrate:status` globbed only the app directory, so package migrations never appeared at all.
  Discovery now lives in one place (`Console\Concerns\ResolvesMigrationPaths`) shared by `migrate`,
  `rollback` and `migrate:status`; `migrate:reset`/`migrate:refresh` inherit it via `rollback`. The
  app's directory is still searched first, so ordering is unchanged. (`93ff152`)
- **Query builder / `orderBy()`** — two silent ordering defects, in both the model builder and the
  static `DB` builder. Successive calls **replaced** each other rather than accumulating, so
  `orderBy('is_default', 'DESC')->orderBy('currency')` sorted by `currency` alone; and a comma list
  appended one direction after the whole list, so `orderBy('a,b', 'DESC')` emitted
  `ORDER BY a, b DESC` — i.e. `a` ascending. Terms now accumulate and each column carries its own
  direction. Neither case errored, so a multi-key sort just came back in the wrong order.
  (`aaae9d6`)
- **Schema / indexes** — `dropUnique(['col'])` and `dropIndex(['col'])` could not work on any
  driver but MySQL, for two independent reasons:
  - Index-name resolution ran a hard-coded `INFORMATION_SCHEMA.STATISTICS` query. It is now
    delegated to the grammar — `Grammar::indexNameForColumns()`, with SQLite overriding it to use
    `PRAGMA index_list`/`index_info`.
  - Column-level `->unique()` compiled to an **inline** `UNIQUE` for every grammar. On SQLite that
    creates an implicit `sqlite_autoindex_*`, which SQLite refuses to drop — so the constraint was
    unremovable by any later migration. Where indexes are emitted separately (sqlite/pgsql) a
    column-level unique is now promoted to a named `CREATE UNIQUE INDEX`.

  **MySQL output is unchanged** (it still inlines). On SQLite, `CREATE TABLE` now emits an extra
  `CREATE UNIQUE INDEX "unique_<column>"` statement per column-level unique; uniqueness is
  enforced exactly as before. (`dc7817f`)
- **Route model binding** — four defects on one path, which together meant binding worked only for
  an existing numeric id and failed silently otherwise:
  - Only values passing `is_numeric()` were bound, so a slug or UUID segment reached the controller
    as a raw string — including a model whose **primary key** is a UUID. Every parameter naming a
    model is now resolved against its **route key** (see `getRouteKeyName()` under Added).
  - A genuinely missing row was **silently skipped instead of raising**. `find()`/`first()` return
    `null` on a miss, and `resolveModel()` also used `null` for "this parameter names no model", so
    the not-found branch never ran. The two cases are now distinct.
  - `ModelNotFoundException::__construct()` declared a **required** `array $errors` after an
    optional `$message`, so the middleware's one-argument throw raised `ArgumentCountError` rather
    than the exception (and PHP deprecated the signature). `$errors` now defaults to `[]`.
  - `SubstituteBindings` threw `UnexpectedValueException` when `app/Models` did not exist, so an
    app without that directory **500'd on any route with a parameter**. It now yields an empty map.
  (`ddd5345`)
- **Console** — `artisan test` (and `serve`) built their subprocess command without quoting, so a
  project path containing a space — `C:\Users\Some Name\…` — was split by the shell and PHP reported
  `Could not open input file: C:\Users\Some`. The interpreter, script path and every argument are
  now quoted, and the interpreter is `PHP_BINARY` so the child cannot pick up a different `php`
  from `PATH`. `serve`'s router script was also concatenated onto the option list with no
  separator. (`5b458ee`)
- **Models / casts** — a column cast to `'object'` could not be written. `fill()` runs
  `castAttribute()` on writes as well as reads, so the payload is decoded back into PHP before
  reaching the DB writer and `serializeCastedValues()` re-encodes it just in time — but it only
  handled `is_array()` values, and the `'object'` cast decodes to a `stdClass`. Both `create()` and
  `update()` therefore failed with *"Object of class stdClass could not be converted to string"*.
  Arrays and objects are now both re-encoded. (`6fe90c0`)
- **Error handling** — `ErrorHandler::handleError()` carried four leftover
  `logger()->info('got here now …')` debug calls, the first of them *before* the
  `error_reporting()` check. As PHP's registered error handler this ran on every notice, warning
  and deprecation — and on every `@`-suppressed operation — building a Monolog logger, reading
  config and writing to `storage/logs` each time. Because `logger()` calls `config()`, an error
  raised before config was loadable also fataled inside the handler itself. All four removed.
  (`426aaa9`)
- **Testing** — `Support\Testing\TestCase` (and the internal `IntegrationTestCase`) pointed the
  global facade application at their own booted container and never restored it, so a test running
  after one had `App::make()`/facades — and thus `$this->app->instance($fake)` overrides — resolving
  from the wrong container (order-dependent; passed in isolation). The base now restores the prior
  facade app on teardown; `Facade::setFacadeApplication()` accepts `null` so a "none set" prior
  state restores exactly. (`6f68c86`)
- **Migrations / Schema** — MySQL `CREATE TABLE` emitted no table options, so on a latin1-default
  server (e.g. MariaDB) tables inherited latin1 and rejected multi-byte UTF-8 (`1366 Incorrect
  string value`). A new `tableOptions()` grammar hook now appends
  `ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci` on MySQL (overridable via
  `database.connections.mysql.{engine,charset,collation}`); sqlite/pgsql emit nothing. (`2ae39bd`)
- **Migrations** — `migrate:status` showed every migration as not-migrated: it compared a name
  string against migration *rows* (`['migration' => name]`). The row set is now flattened to a
  name list before the membership check. (`2ae39bd`)
- **Migrations** — the bootstrap `CreateMigrationsTable` emitted invalid MySQL 8 DDL (a leftover
  debug column chain), making the very first `php artisan migrate` fatal on a fresh database.
  (`c0f2a41`)
- **Testing** — `DatabaseTestCase` / the test-mode `Application` resolved the project namespace
  against `src/` and threw for standard apps whose code lives in `app/`. (`e65d31a`)
- **Auth** — `EloquentDriver`/`DatabaseDriver` discarded the guard's provider and hardcoded the
  global user model, silently authenticating a second provider against the wrong model. (`ba98484`)
- **Query builder** — SELECT column-list identifiers were not quoted, so a column named with a SQL
  reserved word (e.g. `values`) produced invalid SQL / a broken `SELECT  FROM`. `*`, expressions
  (`count(*)`) and aliases still pass through; an empty list falls back to `*`. (`dfcd2c6`)
- **Query builder** — instance `update()`/`delete()` on a model hydrated from a multi-row `get()`
  reused the source query's `WHERE` instead of the row's primary key, silently writing **every**
  matching row. Instance writes are now scoped to the primary key; bulk `Model::where(...)->update/
  delete()` still affects all matching rows. (`2baa046`)

---

*Older history predates this changelog; see the git log.*
