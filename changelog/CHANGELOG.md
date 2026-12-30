# Changelog

All notable changes to the Razy framework are documented here.  
Each version has its own detailed changelog file in the [`changelog/`](changelog/) directory.

The format is based on [Keep a Changelog](https://keepachangelog.com/) and this project adheres to [Semantic Versioning](https://semver.org/).

---

## [Unreleased]

- **RZ-MAIL-TOKEN** — **Added:** `Mailer::useToken()` signs in to a mail server with an OAuth 2.0 access token (`AUTH XOAUTH2`) instead of a password, and `Security\OAuth\TokenEndpoint::clientCredentials()` gets such a token for a program without a person. Microsoft 365 switches the sign-in with a password off step by step from the end of January 2027 on. When the server does not take the token, `send()` throws a `MailerException` with its answer. **Fixed:** a mail only counts as sent when the server took it, also when its answers come late, stack traces no longer show passwords, tokens and secrets, and `sendAsync()` no longer loses mails that are not UTF-8. **Behaviour change:** `OAuthConfig(basicAuth: true)` sends the client ID and the secret URL-encoded, as RFC 6749 wants. [unreleased/RZ-MAIL-TOKEN.md](unreleased/RZ-MAIL-TOKEN.md)

- **RZ-THREAD-JOBS** — **Fixed, behaviour change, check before you upgrade if you call `await()` or `joinAll()` with a timeout:** a job of `ThreadManager` no longer goes on after its timeout. On Debian, Ubuntu and Alpine only the shell around it got the signal; now the job gets it itself, and is killed if it is still there a second later. That holds for a job that is one program: when a command line needs the shell, and on Windows, only the shell is stopped, and programs that the job has started get no signal. **If you used a short timeout to start a job and leave it alone, call `status()` instead: it never stops a job.** Waiting jobs no longer get lost: each call of `status()`, `await()`, `joinAll()` or `setMaxConcurrency()` and each new process gives the free places to the jobs that have waited longest, also after a timeout, and `await()` of a waiting job waits for its place. `await()` no longer throws away the results of other threads, which made `joinAll()` fail with `Thread not found`; await every thread in a program that runs for a long time. See [changelog/unreleased/RZ-THREAD-JOBS.md](unreleased/RZ-THREAD-JOBS.md).

- **RZ-THREAD-STATUS** — **Fixed:** `ThreadManager::status()` took every process that was still running for timed out, so a job in the background, such as a mail of `Mailer::sendAsync()`, was lost as soon as its status was asked for. It now looks at the process once and neither waits for it nor stops it. A look, and each round of `await()`, no longer causes a PHP notice about the input pipe, and an output of just `0` no longer gets lost. `await()` with a timeout stops the process as before, also with 0. See [changelog/unreleased/RZ-THREAD-STATUS.md](unreleased/RZ-THREAD-STATUS.md).

- **RZ-MAIL-TLS** — **Security, behaviour change, check before you upgrade:** `Mailer::send()` sends nothing without the encryption that was asked for (`SECURE_TLSv12` by default). **A mail server that refuses STARTTLS or whose certificate does not pass the check stops working, and so does an unknown protocol such as `'tls1.3'`:** `send()` throws a `MailerException` before the sign-in. Until now the account, its password and the mail went out in cleartext. Repair the certificate, use one of the `SECURE_` constants, or for a trusted local server write `setProtocol(Mailer::SECURE_NONE, 1025)`; the port is a new optional argument. BCC recipients no longer appear in a header, and `sendAsync()` removes the file with the password after an error too. **Fixed:** a wait of two response timeouts in each mail, an endless loop when the server hangs up, and deprecations for recipients without a name. A server that expects encryption from the first byte (port 465) still does not work. [unreleased/RZ-MAIL-TLS.md](unreleased/RZ-MAIL-TLS.md).

- **RZ-MAIL-TEXT** — **Fixed:** `Mailer` encodes subjects, names and the names of attached files that are not ASCII (RFC 2047 and 2231). Until now they went out as they were, and a mail server could change them to question marks or refuse the mail. ASCII headers do not change. `from()` and `setCharset()` no longer let a line break into the headers, and a file can be attached where PHP has no `fileinfo`. See [`unreleased/RZ-MAIL-TEXT.md`](unreleased/RZ-MAIL-TEXT.md).

- **RZ-AUTHZ-IDENTITY-503** — **Fixed, behaviour change:** An identity resolver exception on an ability-protected route now produces HTTP 503, previously 401 or a login redirect. Return `null` for signed-out, invalid, or expired credentials and throw only for outages. The built-in renderer sends a generic response with HTTP 503, `Cache-Control: no-store`, and `Retry-After: 5`. A custom renderer registered via `Agent::onAuthzDenied()` owns the HTTP response and must set 503 and both headers when `$refusal->unavailable` is `true`. A legacy renderer that branches only on `$refusal->unauthenticated` and defaults to 403 will send 403 without those headers. Resolver logs record the owner, exception class, file basename and line. `Identity::isUnavailable()`, `Refusal::$unavailable` and the `authz.failed` event flag expose the outage for the current request. `Controller::principal()` returns `null` on resolver failure.

- **RZ-MIGRATE-LOCK** — **Added:** Concurrent `migrate()`, `rollback()`, and `reset()` runners that share the same `(database, tracking table, scope)` key run serially. PostgreSQL and MySQL/MariaDB use session locks. SQLite uses a sibling file lock for on-disk databases and an in-process lock for in-memory databases. The runner rejects caller-owned transactions and reports a failed release after a successful migration. Set the wait with `--lock-timeout=<seconds>` or `MigrationManager::setLockTimeout()` (default 30 seconds). The CLI's `--status` skips the runner lock and may initialize or upgrade migration metadata. [unreleased/RZ-MIGRATE-LOCK.md](unreleased/RZ-MIGRATE-LOCK.md).

- **RZ-COMPILED-BOOT-AUTOLOAD** — **Fixed, behaviour change:** a compiled boot (`'compiled_boot' => true` or compiled standalone) now registers every module shell before building controllers and transitions each module into `Processing` (in dependency `queue_order`), so module `library/` classes, interfaces and traits autoload during controller construction just as in an uncompiled boot; `ModuleScanner::autoload()` now also returns `true` for loaded interfaces; `BootCompiler::dump()` and `RouteDispatcher::loadCompiledScripts()` now capture and replay CLI script routes (`addScript()`), verified by `compile`'s replay self-proof (schema bumped to `compiled-boot-5`, older artifacts fall back to full boot until recompiled). `php Razy.phar run` (and the CLI dispatcher in `src/main.php`) now exits non-zero (`1`) on unmatched routes (404), unknown/invalid commands, and uncaught exceptions or class-loading errors, and HTTP `onNotFound()` handlers no longer mask CLI 404 misses. [unreleased/RZ-COMPILED-BOOT-AUTOLOAD.md](unreleased/RZ-COMPILED-BOOT-AUTOLOAD.md).

- **RZ-DB-RETRY** — **Data integrity, behaviour change:** `Database::execute()` no longer reconnects and retries inside a transaction, and it recognises a lost connection by the driver's error code, not by `2006` or `2013` anywhere in the message. Before, on MySQL, a duplicate key with the value 2013 or a lost link inside a transaction dropped the earlier writes, committed the retried statement on its own and reported no error. On SQLite such a message moved the instance to an empty in-memory database. PostgreSQL did not replay. **A custom driver that relied on the retry must override `Driver::isConnectionLoss()`.** [unreleased/RZ-DB-RETRY.md](unreleased/RZ-DB-RETRY.md).

- **RZ-DB-SESSION** — **Security, behaviour change, check before you upgrade:** MySQL and PostgreSQL connections are no longer persistent by default, so each `Database` instance has its own server session. Before, all instances with the same DSN and credentials in a PHP process shared one: one component's `COMMIT`, `ROLLBACK`, `SET` or advisory lock landed in another's transaction, and settings and locks reached the next request. **Components that join one transaction through different names or separate `fromUrl()` / `new Database()` calls must share one instance, or opt in with `'persistent' => true` / `Database::fromUrl($url, $name, persistent: true)`.** Every instance now costs a connect. [unreleased/RZ-DB-SESSION.md](unreleased/RZ-DB-SESSION.md).

- **RZ-COMPILED-MIDDLEWARE** — **Security, behaviour change, check before you upgrade if you use `compiled_boot`:** module middleware that a compiled boot cannot rebuild (a closure, a class with constructor arguments or later configuration) was silently missing or weaker when `__onInit` registered it, so a gate in it did not run; `identity()`, `resolveRequest()`, `addAuthzAbility()`, `onAuthzDenied()` and `addHealthCheck()` in `__onInit` were missing too. **`php Razy.phar compile` now refuses such an app, also one that compiled before: move the registration to `__onLoad`.** Existing artifacts are ignored until you recompile. [unreleased/RZ-COMPILED-MIDDLEWARE.md](unreleased/RZ-COMPILED-MIDDLEWARE.md).

- **RZ-WORKER-BOOT** — **Fixed:** a multi-site worker answered 500 "Core not initialized" to every request after the one that built its cached distributor had ended by an XHR answer, a redirect or a 404. The boot is now marked done when the lifecycle finishes, however the route ends; a boot that failed is never cached. XHR-only workers no longer boot again on every request, so `__onInit` / `__onReady` run less often there. **Behaviour change: a standalone XHR-only worker that keeps its login in the native `$_SESSION` must now open the session itself on each request** (the repeated boot used to do it; without it every user looks signed out). [unreleased/RZ-WORKER-BOOT.md](unreleased/RZ-WORKER-BOOT.md).

- **RZ-SSE-HTTPS** — **Security, behaviour change, check before you upgrade:** without the insecure-transport opt-in the SSE stream proxy (`StreamProxy::relay()`, `SSE::proxy()`) connects over HTTPS only. **An `http://` or scheme-less upstream stops working, internal and `localhost` ones included:** write `https://`, or for a trusted local server use the new `StreamProxy::allowInsecureTransport()` (`SSE::proxy()` has no per-call opt-in) or `RAZY_ALLOW_INSECURE_TRANSPORT=1` (process-wide). Nothing is sent over plain HTTP on refusal and the warning names the host only. The dependency healthcheck is unchanged. [unreleased/RZ-SSE-HTTPS.md](unreleased/RZ-SSE-HTTPS.md).

- **RZ-HTTPS-START** — **Security, behaviour change, check before you upgrade:** without the insecure-transport opt-in no `HttpClient` request starts on plain HTTP. **A scheme-less `baseUrl('host')` stops working: write `https://host`** (it was sent in cleartext). An `http:///host` URL and a `beforeSending()` callback that sets a plain URL now fail too. `ArchiveSafety::isSecureUrl()` no longer takes an unparseable URL for a local path; a value without a scheme still passes, as a local path. The dependency healthcheck still accepts a plain start URL; for `SSE\StreamProxy` see RZ-SSE-HTTPS. [unreleased/RZ-HTTPS-START.md](unreleased/RZ-HTTPS-START.md).

- **RZ-HTTPS-REDIRECT** — **Security, behaviour change:** a request that starts on `https://` is no longer redirected to plain `http://` without an opt-in. `HttpClient` (OAuth calls, repository lookups, archive and package downloads included) fails with `HttpTransportException`, naming the host only; the SSE stream proxy fails and logs it; the dependency healthcheck and the curl-less `install` fetch follow no redirect. `PackageManager::$allowInsecureTransport` alone does not allow it for `HttpClient`: use `RAZY_ALLOW_INSECURE_TRANSPORT=1` (or `allowInsecureTransport(true)` on that client). With the opt-in nothing changes. [unreleased/RZ-HTTPS-REDIRECT.md](unreleased/RZ-HTTPS-REDIRECT.md).

- **RZ-ENV-LOOKUP** — **Security, check before you upgrade:** `RAZY_ALLOW_INSECURE_TRANSPORT` now takes effect in every `HttpClient` request and package check, and only as `1` or `true`; an operator who set it and saw no effect will now get plain HTTP. A global `env()` declared by an application is no longer consulted: if it supplied `RAZY_BRIDGE_SECRET`, bridge signature enforcement turns off until the variable is in the environment. **Fixed:** `RepoInstaller` threw on every default archive download. [unreleased/RZ-ENV-LOOKUP.md](unreleased/RZ-ENV-LOOKUP.md).

- **RZ-HTTP-ERROR-REDACT** — **Security, message text changed:** HTTP client errors (transport failure, plain-HTTP refusal, sink open failure), the SSE stream proxy warning, the artifact URL refusal, the WebSocket URL error, the OAuth endpoint HTTPS warnings and the repository error notifications name a URL by its **host only**: no userinfo, path or query. libcurl's `curl_error()` text, which can quote the URL, is replaced by `curl_strerror()`; the sink is no longer named; URL and request parameters on these paths are `#[SensitiveParameter]`. Exception classes and codes are unchanged. [unreleased/RZ-HTTP-ERROR-REDACT.md](unreleased/RZ-HTTP-ERROR-REDACT.md).

- **RZ-HTTP-NOREDIRECT** — **Added (opt-in; the default is unchanged):** `HttpClient::withoutRedirects()` returns a 3xx as the response and sends nothing to its target; `HttpClient::maxResponseBytes()` aborts the transfer of a larger body with `Razy\Http\HttpResponseTooLargeException` (extends `HttpTransportException`). Both are applied after `withCurlOption()` and `beforeSending()`, so an option set there does not undo them; a caller's cURL callback that calls `curl_setopt()` during the transfer still can. The limit does not count headers or the bodies of followed redirects. [unreleased/RZ-HTTP-NOREDIRECT.md](unreleased/RZ-HTTP-NOREDIRECT.md).

- **RZ-ID-TOKEN** — **Added:** id_token signature and claim verification: `Razy\Security\OAuth\IdTokenVerifier` (`verify(string $idToken, IdTokenExpectation $expected): array`) over ext-openssl, **RS256 only**, with `JwksCache` (injected fetcher, TTL in any `Cache\CacheInterface`, one refetch for an unknown `kid` after a cool-down, fail closed) and one typed refusal, `IdTokenException` (extends `OAuthException`) with the `IdTokenRefusal` enum. `OAuth2::verifyIdTokenClaims()` is unchanged and still verifies no signature. Known limits: no back-off while the provider is down, and a JSON integer beyond the int range is read as its digit string. [unreleased/RZ-ID-TOKEN.md](unreleased/RZ-ID-TOKEN.md).

- **RZ-BRIDGE-HTTP-FOLLOWUP** (R1b) — **Added:** a handler refuses with a typed, non-leaky outcome by throwing `Razy\Bridge\BridgeRefusal` (closed kinds: `not_found` 404, `invalid_input` 422, `forbidden` 403, `conflict` 409, `too_large` 413, `unavailable` 503; the answer is `{"ok":false,"error":"refused","kind":…}` and nothing else); every 503 carries `Retry-After` (`retryAfterSeconds`, default 2); answers are capped (`maxResponseBytes`, default 1 MiB and **on by default for existing mounts** of this unreleased endpoint, widen to `HttpEndpoint::MAX_RESPONSE_LIMIT` (16 MiB), no "no cap" value; over it: 500 `result_too_large`, never cut, and a command that wrote has run) and carry `Content-Length`; a built-in signed `{"module":"razy","command":"ping"}` answers the protocol and the server clock to any valid key. The error codes are a closed, additive-only list (`HttpEndpoint::ERROR_CODES`, the table in `docs/bridge-http.md`, now with `unencodable_result`). A refusal answer carries no `X-Error-Id`. Existing requests answer as before, except an answer over the cap. [unreleased/RZ-BRIDGE-HTTP-FOLLOWUP.md](unreleased/RZ-BRIDGE-HTTP-FOLLOWUP.md).

- **RZ-BRIDGE-HTTP** (v3-R1) — **Added:** an HTTP transport for bridge commands: `$agent->serveBridgeHttp(new Razy\Bridge\HttpEndpoint($verifier))` answers signed `POST /_razy/bridge` calls through the same bridge registry and `__onBridgeCall()` gate as the MCP bridge (mount it in `__onLoad`). Each request signs its method, path, body hash, key id, timestamp and nonce (HMAC-SHA256, `hash_equals`); a nonce is accepted once and kept until `timestamp + 2 * skew + 1` (file, Redis or in-memory store, fail closed); bridge requests start no PHP session (`RequestResolver::addSessionless()`); keys rotate (several active), carry the caller's `source` and a per-key command allow-list. Protocol, Python reference and test vectors: `docs/bridge-http.md`. `Module::executeBridgeChecked()` says `ok | denied | unknown | failed`; `executeBridgeCommand()` is unchanged. [unreleased/RZ-BRIDGE-HTTP.md](unreleased/RZ-BRIDGE-HTTP.md).

- **RZ-EVENT-ISOLATE** (v3-R2) — **Added (opt-in; the default is unchanged):** `$this->trigger('event')->isolate()->resolve(...)` runs each listener on its own. A listener that throws (any `Throwable`; `exit()` and engine fatals are not Throwables and still end the request) no longer calls its controller's `__onError()` (whose default replaces the caller's buffered response with an error page) and no longer stops the listeners after it: its slot in `getAllResponse()` is `null`, the per-listener callback still runs with `null`, and the failure goes through `ErrorReporter` with the listener's module code, the source module and the event (one `warning` line and the exception record share an error id). `EventEmitter::getFailures()` lists `source`, `event`, `listener`, `slot` (the index in `getAllResponse()`), `error` and `error_id` for the last `resolve()`; `isolate(false)` restores the default. Each isolated listener runs in its own output buffer: its output passes through to the caller's buffer when it returns and is dropped (and the buffer level restored) when it throws, so a `flush()` inside such a listener is held until it returns, and all of its output is held in memory until then (not for streaming listeners). Only buffers the listener opens are managed: one it marks non-removable stays open, and closing more buffers than it opened is not undone. **Known limits:** a nested `trigger()` inside an isolated listener that does not opt in still goes to `__onError()` and its error page is appended to the caller's body (isolate the inner emitter too; changing the error renderer is a separate follow-up); `slot` is valid only when `resolve()` returns (a throwing per-listener callback makes `resolve()` exit before the response is appended). Order and return values of successful listeners are unchanged, and a throw from the callback itself still propagates. Also `Module::fireEventIsolated()` and `Module\EventDispatcher::fireEventIsolated()` (return `['value', 'error']`). **Why opt-in:** a consumer may override `__onError()` to rethrow and fail closed (an audit listener inside a transaction); flipping the default would turn that fail-closed path into a silent skip. Existing code needs no change and there is no deprecation. Observers (`observe()`) are not isolated by this change.
- **RZ-TPL-PAIRED-FOLLOWUPS** (1249) — Paired WRAPPER markup reads the same block defaults as the matching START bodies in either declaration order. Continued else comments can end before a matching `{/if}` on the same line. A comment that consumes the only closer still reports the comment's opening line.

- **RZ-TPL-PAIRED-POLISH** (1233) — A START child and the same-named inner START of a WRAPPER can share entities across paired arms. Multiline bare else dividers accept template comments, and interrupt errors identify the block name or include path.

- **RZ-TPL-PAIRED-EDGES** (1230) — Paired blocks reject a shared child name that mixes a declaration with a RECURSION reference, or START with WRAPPER. Template comments no longer hide a multiline bare else divider in a child block. A block or INCLUDE directive that interrupts its opener raises a parse error.
- **RZ-TPL-PAIRED-BLOCK-DEPTH** (1229) — Nested START blocks in paired if arms share child lookup. A descendant defined only in one arm can be assigned before the condition is evaluated and renders only in the arm that defines it.
- **RZ-IF-SAME-BLOCK** (1183) — The two immediate branches of one if can define the same START block name, including through separate includes. Assign the entities once. Each render uses the selected branch's block definition.
- **RZ-TPL-ELSE-NEAREST** (1224) — An argument-bearing else uses the nearest enclosing function tag in the current block. Templates that previously errored on literal else text inside a loop or a branch's child block now render that text.
- **RZ-TPL-TOKENIZER-PERF / EDGES** (1216, 1217) — Function-tag rendering advances through the source by byte offset, reducing work on long lines. An out-of-context else opener stays literal. Quoted arguments retain escaped quotes before prose and preserve trailing backslashes at argument boundaries. The manual shows the quote and brace cases.
- **RZ-IF-CROSS-CLOSE** (1182) — **Behaviour change:** a closing function tag that crosses an open inner tag now raises a parse error, including around plain text or when the inner tag has no closer. Close tags innermost-first. The diagnostic names the closer and both opening locations. Other load errors include an unterminated quoted argument, an unquoted opening brace inside a known tag, a structural directive interrupting an unfinished tag, and an enclosing tag whose only apparent closer is quoted. Finish quoted arguments and function tags before block or INCLUDE directives. Quoted values keep their backslashes. A backslash immediately before a closing quote remains part of the value.
- **RZ-IF-INCLUDE** (1148) — **Changed:** an `INCLUDE BLOCK` may sit inside `{@if}` (and any other enclosing tag): its text joins the enclosed text, so the included markup renders only when the branch is taken. A block (`START`, `WRAPPER`, `TEMPLATE`, `RECURSION`, `USE`) may sit inside `{@if}`, directly or in an included file, and prints only in the chosen branch. The cases that cannot work keep a parse error that names both lines: a block inside `{@each}` / `{@repeat}` / `{@push}`, a block that cuts an outer `{@if}` or `{@else}`, `END BLOCK` inside an open tag, an unclosed tag around an include or a block. Templates that parsed before render the same. [unreleased/RZ-IF-INCLUDE.md](unreleased/RZ-IF-INCLUDE.md).
- **RZ-60** — **Fixed:** Lazy routes now enforce methods declared through `Route::method()`, including methods applied by `RouteGroup::method()`. An explicit method on the object takes precedence over a route key prefix. A GET-declared lazy route no longer accepts HEAD or OPTIONS (including CORS preflight). Method mismatches get the existing 404 when no other route matches. For previously wildcard-keyed routes, the route key changes from `*:` to `METHOD:` in `getRoutes()` and in the mappings returned by `getNamedRoutes()`. Lazy routes on the same path with different declared methods can now coexist. Compiled boot uses schema `compiled-boot-3`. Older artifacts are ignored and the framework uses full boot until `compile` runs again.

- **RZ-53b** — **Added:** `Module::executeChecked()` / `executeInternalChecked()` return `['status' => 'ok|denied|unknown|failed', 'value' => mixed, 'error' => ?Throwable]`, so a throwing command, a gate denial, an unknown command and a returned `null` are four different answers. **Changed:** in CLI mode `Error::showException()` writes to stderr, never stdout (a stdio protocol stays parseable); `addAPICommand()` and `addBridgeCommand()` throw for a name that is a `Controller` method (it used to run that method instead of the closure). **Deprecated:** `Module::executeInternalCommand()` (behaviour unchanged). [unreleased/RZ-53b.md](unreleased/RZ-53b.md).
- **RZ-52b** — **Added:** `Razy\Embed::boot($root, $dist)`, the documented entry to boot a distributor from your own PHP script (phar or composer), `Application::getDistributor($code)` and `SiteConfig::parseIdentifier()` (one parse of `code@tag`). **Fixed:** `php Razy.phar bridge` works and answers `ok` / `unknown` / `failed` (local shell trust: no `__onAPICall`, `__onBridgeCall` or `RAZY_BRIDGE_SECRET`); a tagged `code@tag` loads the tag's module set (it ran the `*` set with tag `tag@`); a Distributor built without a Domain (`runapp`, `Embed::boot()`) registers its own module `library/` autoloader once; `build` from a folder without `sites/` that is not the phar's folder exits 1 and writes nothing instead of installing next to the phar. [unreleased/RZ-52b.md](unreleased/RZ-52b.md).
- **RZ-56** — **Added:** `Route::exact()` makes a route match only its own path (routes stay prefixes without it), and `Agent::onNotFound()` answers a route miss with the dist's own Response, sent as 404 (no handler keeps `Error::show404()`). A host not in `sites.inc.php` is a plain 404 instead of a 500 page. Compiled-boot schema `compiled-boot-2`. [unreleased/RZ-56.md](unreleased/RZ-56.md).
- **RZ-54** — **Fixed:** Template `{@if}` applies an operator that sits next to a parenthesised group. `(0),(1)` is false and `!(0)` is true; a comparison between groups (`(2)>(1)`) uses the operands, and a `,` or `|` followed by `!` short-circuits on that operator. An operator glued to a bare operand is the same operator: `(0)|1` is true, `(1),0` is false, and `(1)=0` is false. [unreleased/RZ-54.md](unreleased/RZ-54.md).
- **RZ-53** — **Fixed:** `VersionUtil::vc()` applies `,` and `|` after a bare version or a parenthesised group. `0|>=1.0` and `1.2|>=2.0` match either side, and `(>=1.0),(<2.0)` is that range. A combinator used to be read only after a constraint, so those requirements were always false. [unreleased/RZ-53.md](unreleased/RZ-53.md).
- **RZ-55** — **Fixed:** `Cache\RedisAdapter::clear()` follows the SCAN cursor until it is 0. An empty page is a falsy array, so the old `while ($keys = scan())` stopped mid-scan and left prefixed keys. The shared client's `OPT_SCAN` is not changed. [unreleased/RZ-55.md](unreleased/RZ-55.md).
- **RZ-52** — **Fixed:** a `"0"` token or a `0` key no longer ends a parse: `ArrayUtil::refactor()` of a list returned `[]`, a `Collection` selector segment `0` returned the whole collection, and the version requirement `0` matched nothing (`while ($x = array_shift(...))` / truthiness checks, the same idiom RZ-47 removed from the query builder). [unreleased/RZ-52.md](unreleased/RZ-52.md).
- **RZ-47** — **Security:** unbalanced parentheses in any Simple Syntax throw (`SyntaxException`, a `QueryException` in the query builder) instead of silently dropping or rewriting a clause (`order('>id)--')` dropped ORDER BY); `bulkUpdate()` SET values get their own placeholders (a same-named `where()` parameter replaced them); NUL refused in JSON paths; `:rzpN` counted only outside quoted literals; Model keys / columns spliced into syntax must be identifiers. **Changed:** `Crypt` refuses an empty key. [unreleased/RZ-47.md](unreleased/RZ-47.md).
- **RZ-48** — **Fixed:** `razymod/apps` and `razymod/permissions` boot on a real distributor: the controller files return an anonymous subclass (`buildController()` accepts only that), the hyphenated commands are camelCase (`assignIds`, `canAny`, `defineAbility`, `rolesOf`, `assignRole`, `revokeRole`, `auditActor`; the Agent refused the old names), and permissions loads its `Service`. A boot test on a real Module + Agent pins all three; RZ-018 now fails a command name the Agent would refuse. apps 0.2.0, permissions 0.3.0. [unreleased/RZ-48.md](unreleased/RZ-48.md).
- **RZ-42** — **Added:** `docs/STYLE.md`, led by the founding rule (one owner per module; its API doc is the contract; changes go through the owner), with one naming rule, one operator table, values only through `:name`, the plugin contract, version folders, typed errors and size caps. Golden Rules **RZ-018** (module `'owner'` + `API.md` documenting every command and event; all 33 in-tree modules now have both) and **RZ-019** (no value glued into a query-builder syntax string), and `tools/lint-style.php` (naming, size caps, strict_types against a shrink-only baseline) in `composer quality` and CI. **Changed:** PHPStan stops ignoring undefined methods / properties wholesale; 7 call sites are baselined one by one. [unreleased/RZ-42.md](unreleased/RZ-42.md).
- **RZ-41** — **Security:** `Crypt` writes a versioned encrypt-then-MAC format (HMAC over version + IV + ciphertext, verified with `hash_equals` before decrypting, separate HKDF-derived AES and HMAC keys); an unrecognised Where syntax operand throws `InvalidOperandException` instead of going into the SQL raw, and a stray `)` no longer drops the whole WHERE (it ran `DELETE FROM t`) (numbers, bare identifiers and allow-listed zero-argument functions such as `NOW()` still work). **Fixed:** two `whereIn` / `whereBetween` (and siblings) calls on one column no longer overwrite each other's values. Also closed: JSON path suffix re-quoted by the driver (a `\'` closed it on SQLite/Postgres), ModelQuery helper columns and reserved `_mq_` bindings, raw Update Simple Syntax tokens and `bulkUpdate()` keys, `JOIN ... USING` columns. **Changed:** `Crypt::decrypt()` returns `null` on failure and refuses the legacy format unless `allowLegacy: true`. **Deprecated:** the pre-RZ-41 Crypt format (migration opt-in only; a legacy MAC does not cover the first block, so re-encryption does not prove integrity), removed in v2.0.0. [unreleased/RZ-41.md](unreleased/RZ-41.md).
- **RZ-39** — **Fixed:** the bootstrap no longer calls `setlocale()` on every request. Under a threaded SAPI (FrankenPHP / ZTS) PHP's request-end locale reset showed other threads `LC_CTYPE=C`. LC_CTYPE is changed only when it is not already the target (PHP 8.2+ starts in `C.UTF-8`, so the defaults never call it), once per process. **Added:** `Razy\Util\Locale`, `RAZY_LOCALE_CTYPE` / config `'locale_ctype'` (candidates or `off`), and a FrankenPHP race check in CI. [unreleased/RZ-39.md](unreleased/RZ-39.md).
- **RZA-A** — **Added:** `razymod/apps` 0.1.0, the first Razy Apps module: app definitions as data (schema v1: entities, fields, relations, views, workflows, permissions, i18n), a validator with caps that refuses with JSON Pointer paths, canonical JSON + `sha256:` content hash, stable ULID element ids, an Excel-like expression language (own parser, typed AST, closed function list, evaluator with a step budget, typed errors, fuzz-tested), a deterministic compiler plan and the weight function. API: `validate`, `compile`, `hash`, `assign-ids`, `weight`. [unreleased/RZA-A.md](unreleased/RZA-A.md).
- **RZ-35** — **Added:** dist.php `modules` pins pick the version folder per distributor (`'*'` set plus tag overrides; folder name, `'*'` or a semver range); `default/` stays the fallback when nothing is pinned. **Changed:** a pin with no matching folder, or an unmet package.php `'require'` constraint, stops the boot with `ModuleVersionException`; one PHP process loads one version of a module; `getVersion()` is the semver number (`getVersionFolder()` is the folder); `VersionUtil` caret/tilde follow Composer. Deprecation: pins used to be ignored, so check existing `modules` entries. [unreleased/RZ-35.md](unreleased/RZ-35.md).
- **RZ-28d** — **Added:** `Fixture::component()`: `ui render` fixtures for `.rzx` components (states are props; `namespaces()`, `vocabulary()`, `rzxFunction()`, `fill()`); `ui list --json` gains `component`. [unreleased/RZ-28d.md](unreleased/RZ-28d.md).
- **RZ-25** — **Security:** `/data` no longer renders active uploads inline. Every extension Apache or Caddy/Go maps to HTML, XHTML, SVG, any XML type, or JavaScript (including `shtml`, `xht`, `xsl`, `xslt`, `rdf`, `mathml`, `mml`, `cjs` and `xbl`) is `Content-Disposition: attachment` plus `Content-Security-Policy: sandbox`. On `php -S`, libmagic does the same for `text/html`, a `/xml` or `+xml` type, or a JavaScript type. A `.php` / `.phtml` / `.phar` under the data mapping, including `/data/note.php/extra`, is bytes or 404, not PATH_INFO into the PHP handler. A directory URL under that mapping (`/data/`, `/data/sub/`) does not serve `index.html`. [unreleased/RZ-25.md](unreleased/RZ-25.md).
- **RZ-28c** — **Added:** `.rzx` in Razy: package.php `'rzx'` namespaces and vocabularies, `.rzx` screens and layouts in `Controller::render()` (optional `$layout` props), `{@rzx}` for `.tpl` pages, Razy functions (asset, importmap, nonce, url, modifiers except raw), dist.php `'rzx'` modes, `compile --rzx`, data-driven vocabulary/profile checks. [unreleased/RZ-28c.md](unreleased/RZ-28c.md).
- **RZ-28b** — **Added:** the `.rzx` compiler, runtime and build cache: compile-time props, slot and markup-safety checks, context escaping by default (`SafeHtml` is the only raw path), components calling components, checksum cache with dev recompile and a never-compile production mode, render errors mapped to `.rzx` lines. [unreleased/RZ-28b.md](unreleased/RZ-28b.md).
- **RZ-31** — **Fixed:** `{@each}` renders every item. The enclosure flag was misspelled, so the body ran once as the last item. A value containing `{$…}` stays text. [unreleased/RZ-31.md](unreleased/RZ-31.md).
- **RZ-28a** — **Added:** `Razy\Rzx\Parser`, the `.rzx` component lexer/parser (JSX-subset markup, control-flow tags, slots, pushes, fixed expression grammar) to an AST with `RZX0nn` line:col errors; parse only, nothing renders yet. [unreleased/RZ-28a.md](unreleased/RZ-28a.md).
- **RZ-29** — **Added:** UI fixtures (`*.fixture.php`, `Razy\View\Fixture`) and `php Razy.phar ui list | ui render`, which render one piece of UI per state and theme to standalone HTML (no network) for pixel goldens. [unreleased/RZ-29.md](unreleased/RZ-29.md).
- **RZ-27** — **Added:** one layout per site (`dist.php 'layout'`, `Controller::render()`), named anchors (`{@anchor}`) and `{@push}` with dedupe, order and the CSP nonce; `{@importmap}` once per response. **Changed (breaking):** a block or `INCLUDE BLOCK` comment inside an open `{@if}` (or other enclosing tag) is a parse error instead of silently ignoring the condition (RZ-26). [unreleased/RZ-27.md](unreleased/RZ-27.md).
- **RZ-30** — **Security:** `{@if}` no longer parses a substituted value as template. `{@if $x}{$x}{/if}` prints `{$secret}` when `$x` is that text. [unreleased/RZ-30.md](unreleased/RZ-30.md).
- **RZ-32** — **Security:** a dist config that omits `auto_escape` now HTML-escapes `{$tag}` output. Sites that relied on the implicit off must set `auto_escape => false` explicitly. [unreleased/RZ-32.md](unreleased/RZ-32.md).
- **RZ-24** — **Changed (breaking, security):** the document root is not a public file tree (`favicon.ico`, `robots.txt`, `sitemap.xml`, and other docroot files now hit the front controller on Apache, `php -S`, and generated Caddy). [unreleased/RZ-24.md](unreleased/RZ-24.md).

## [v1.2.1](changelog/v1.2.1.md) — 2026-09-19

**The Release That Armed a Real Site, and the Two Machine Doors** — the armed session's token-blindness fixed at the root (lazy start; the 419 loop found live on a production-shaped dist and closed with receipts), the MCP server (`php Razy.phar mcp <dist>` — the bridge surface served to AI clients, no new door), and the fail-closed route-ability rail (`Route::can` + `Agent::addAuthzAbility`, inert until declared). Includes two documented retractions: Model casts already shipped complete; `Razy\Auth`'s Gate has no boot wiring (now documented and bridged). Suite 5,565 → **5,605**. Full narrative: [v1.2.1](changelog/v1.2.1.md).

## [v1.2.0](changelog/v1.2.0.md) — 2026-09-18

**The Security Release · Compile-on-Deploy · MODULE-LIFECYCLE L0–L5 · CSRF-RAIL L0–L4 · FORMREQUEST-RAIL · Worker Integrity** — the release the manual had already been advertising as "v1.2+": the armed CSRF door (`'csrf' => 'on'`), deploy-time boot snapshots, derived module readiness with the wizard door, validation's first real consumer, and the worker status/reconnect integrity fixes under everything. Suite 5,441 → **5,565** (+124). Full narrative: [v1.2.0](changelog/v1.2.0.md).

## [v1.1.0-beta.2](changelog/v1.1.0-beta.2.md) — 2026-09-17

**OAuth 2.0 Core (PKCE S256 + Signed Single-Use State) · One HTTP Door · RZ-015 Zero-Dependency Law · Queue Fail-Loud** — the full OAuth dossier line (11 commits, 5,441 tests), details in [v1.1.0-beta.2](changelog/v1.1.0-beta.2.md).

- **Added** `Razy\Security\OAuth\*` — authorization-code flow core: PKCE S256 always-on (`plain` never offered or accepted), signed single-use `state` (Q2 option C; PKCE verifier custodied in `Cache`, NEVER through the browser), state verified BEFORE any network, RFC 6749 §5.2 error mapping only after verification, exact-match `redirect_uri`, RFC 8707 refresh; provider pack `GithubProvider` / `GoogleProvider` (identity is **`sub`, not email**) / `MicrosoftProvider` (Entra, Graph object id); `OAuth2::verifyIdTokenClaims` enforces the G11 honest label — claims checked, signature NEVER verified. 47 zero-socket tests, RFC 7636 Appendix B vector pinned
- **Added** `razymod/oauth` 0.1.0 — `/authorize`/`/callback` routes (302, never the 301 `Controller::goto`), per-dist config carrying env var NAMES only (Q5), implemented `__onAPICall` allow-list with one read-only command, Q1 enforced as schema (`package.php` without any migration key — no users table, test-pinned); `manual/09-social-login.md`; module-discipline lint 0/0
- **Changed** every outbound framework HTTP call now runs through ONE hardened door — HTTPS-only default (+ `RAZY_ALLOW_INSECURE_TRANSPORT` operator escape), mandatory timeouts floored at 1 s, redirect cap 3 judged at the final response, `raw_body`/`sink`/`progress` options; new `ClientInterface` injectable seam + `HttpTransportException` named causes; `publish.inc.php` ×10, `RepoInstaller` ×7, `RepositoryManager` (unreachable repos now NOTIFY instead of silent null), `PackageManager\HttpTransport`, and the `install`/`pkg`/`sync` downloads all migrated and source-pinned — framework-wide `curl_init` survives only in `HttpClient`, the excluded `SSE` streamer, and one environment probe; legacy `OAuth2`/`Office365SSO` heart-swapped (Q3: names kept), GitHub-shaped urlencoded token answers fixed
- **Added** RZ-015 as law — framework core carries zero third-party runtime dependencies forever (ADR-1 in `PORTING-VALUE.md`, rule table rows); the ~700-line OAuth core shipped with `require: 0` unchanged — the law's first real test, passed
- **Fixed** queue CLI silent-zero — all five subcommands now name the missing-database gap explicitly and `exit(1)`; a worker "succeeding" forever against nothing is structurally impossible (5 source-pinned tests)
- **Fixed** `tests/Razy-Feature-TestCases.md` §48 phantom constructor and phantom array-parameter calls corrected to the real signatures

## [v1.1.0-beta.1](changelog/v1.1.0-beta.1.md) — 2026-09-17

**Migration Governance M0–M4 · razymod/permissions S1–S5 · Phantom Repairs** — the full 2026-09 line (14 commits, 5,365 tests), details in [v1.1.0-beta.1](changelog/v1.1.0-beta.1.md).

- **Added** migration governance end to end (dossier MIGRATION-GOVERNANCE.md, all questions maintainer-decided): module-scoped + sha256-checksummed tracking with fail-loud drift (M0+M1), the deploy-time `php Razy.phar migrate <dist>` CLI (`--status` as deploy gate, explicit-code rollback, operator-only `--force`) (M2), `package.php` `migration => 'deploy'` declarations — bulk pass runs declared modules only, web requests never migrate (M3), and an O(1) manifest fast path (M4)
- **Added** first-party `razymod/permissions` — the complete dossier line S1–S5, published to the official registry at 0.2.0: `SessionGuard` / `Gate::addBefore/addAfter` / `GateFactory` auth seam (framework owns the seam, never the user row, Q1); four RBAC tables via end-to-end-tested driver-branched migrations + two-tier `__onAPICall` allow-list (governor-only mutations, Q4) + config-connect DB resolver; never-throw check surface (`can`/`can-any`/`abilities`/`define-ability` + governor mutations, `permission.denied` gate event); self-registering `{@can}` Template plugin (deny never ships); opt-in cross-request cache with mandated invalidation-on-write + opt-in audit trail with governor-only `audit-actor`; `manual/11-permissions.md`, `golden/policy` fail-closed demo, razit→permissions migration table
- **Fixed** two doc-phantoms, each caught the moment code believed the docs: `Database::getSharedInstance()` (6 callers, ZERO definitions — defined framework-side, retroactively repairing published `razymod/queue-admin`) and `Configuration->get()` (never existed — ArrayAccess only; manual/04 corrected at source, ledger P8)

## [v1.1.0-beta](changelog/v1.1.0-beta.md) — 2026-09-12

**Signed Official Registry · Scheduler · ORM Contracts · Route Coexistence · Ops Pack** — the full 2026-07/09 line (24 commits, 5,238 tests), details in [v1.1.0-beta](changelog/v1.1.0-beta.md).

- **Added** live official registry with zero-config resolution, fail-closed SHA-256 on all four fetch paths (`PackageVerifier`), and **Ed25519-signed index** verified before `json_decode` (`PackageSignature`, pinned phar-asset key, `[SIGNED]/[UNVERIFIED]/[SIGNATURE INVALID]` banners, `sign` CLI, auto-sign on `pkg publish --push`) — dossier G4/S5 closed
- **Added** Scheduler: POSIX `CronExpression`, fluent jobs, File/Redis overlap locks, `schedule` CLI (48 tests); `GET /_razy/health` + `/_razy/metrics` Prometheus endpoints answered pre-dispatch (APCu-shared counter, K8s HPA wired)
- **Added** declarative ORM `Contract` + compiler (create-generate, snapshot-drift) and visibility packs (named serialisation views); **fixed** `with()` honoured by `first()`/`find()`; deprecated never-executable `getMaxStatement`
- **Added** same-host route coexistence Phases 0–3: declared `exclude_paths`, Caddy claim scoping + FM-5 health handle, functional FM-2 route audit in `validate`, host claim summary in `rewrite`
- **Fixed** zip-slip across all extraction paths (`ArchiveSafety`, HTTPS-only transport); **added** bridge HMAC envelope (`BridgeSignature` + `RAZY_BRIDGE_SECRET`) and the first gate-hook security tests
- **Added** `WorkerPool` (persistent workers) + `RedisQueueStore`; **deprecated** `ThreadManager::spawnPHPCode()` (eval child) in favour of `spawnPHPFile()`/`WorkerPool`
- **Added** i18n backbone (`Translation`: Translator zh-Hant-first, FileLoader, Pluralizer) and Redis session driver (native TTL, SCAN GC)
- **Fixed** template modifier arguments never reached plugin code; +5 modifiers, `paginate`, plugin ecosystem round
- **Added** first-party `modules/` home + `razymod/queue-admin` published to the registry (core + self-contained HTML shell with guarded POST actions); packager now resolves first-party modules by declared `module_code`
- **Added** non-root container + `deploy/` pack (worker Dockerfile, K8s manifests incl. HPA, benchmark), Golden-Rules discipline lint scanner, CI `redis-integration` job, code-verified manual + AI rules pack
- **Fixed** `matchDomain()` case-insensitivity, host-only session cookies, `search` module-code display


## [v1.0.3-beta](changelog/v1.0.3-beta.md) — 2026-05-29

**Subdirectory Sessions & Module Routes** — Cookie scoping, site URL tidy, and `/library/*` rewrite fix.

- `RELATIVE_COOKIE_PATH` constant; session cookies scoped to `RELATIVE_ROOT` in Distributor and Standalone
- `Distributor::getSiteURL()` returns `PathUtil::tidy()`-normalized URLs
- `htaccess.tpl` skip-list no longer blocks `library` module routes
- `Application::updateSites()` registers secondary/wildcard domain keys in `multisite[]`
- `Application::matchDomain()` wildcard match uses hostname without port suffix
- `Agent::bind()` restores internal-only closure bridge for `$this->method()` (`Controller::__call()` registry)

## [v1.0.2-beta](changelog/v1.0.2-beta.md) — 2026-02-28

**Security Hardening & Package System** — Full security audit (44 fixes) and standalone package infrastructure.

- Full codebase security audit: 4 critical, 10 high, 13 medium, 7 low — all resolved
- SQL injection protection on dynamic table/view names (`Database.php`, `Statement.php`)
- Unsafe deserialization blocked in `FileAdapter.php` (`allowed_classes => false`)
- SSRF prevention: `CURLOPT_PROTOCOLS` restricted to HTTP/HTTPS in `HttpClient.php`
- Secret exfiltration removed from `Authenticator.php` (Google Charts QR API → local `otpauth://` URI)
- Dashboard token authentication, path traversal protection, CLI proxy hardening
- Null byte rejection in `FileReader.php`, anchored CORS regex in `XHR.php`, OAuth2 state verification
- New `PackageManifest`, `PackageRegistry`, `PackageRunner` classes for `.phar`-based standalone packages
- `pkg` CLI command with `list`, `info`, `stop`, `install`, `publish`, `run` sub-commands
- Dashboard package: 6-tab web UI, 15+ API endpoints, real-time monitoring
- Standalone `publish` command removed — consolidated into `pkg publish`
- Subdirectory URL prefix: `RELATIVE_ROOT` / `RAZY_URL_ROOT` use strict `DOCUMENT_ROOT` prefixing with `dirname(SCRIPT_NAME)` fallback so asset URLs (e.g. `getAssetPath()`) stay under paths like `https://localhost/abc/webassets/…`
- 4,823 tests, 8,615 assertions, 0 failures, 87 skipped

## [v1.0.1-beta](changelog/v1.0.1-beta.md) — 2026-02-27

**Worker Optimization & Tenant Isolation** — Performance and multi-vendor safety.

- 37x throughput improvement in FrankenPHP worker mode via boot-once architecture
- 5x faster than Laravel Octane (Swoole) on static route, template render, and DB read
- Multisite worker mode with distributor caching and config fingerprint hot-reload
- Cross-vendor module namespace isolation: 5 collision vectors fixed (config path, asset URL, API registration, closure prefix, rewrite dedup)
- DI container security hardening with `@throws SecurityException` on `make()`
- Git pre-commit hook (CS Fixer + PHPStan) to prevent CI failures
- 4,794 tests, 8,509 assertions, 0 failures, 87 skipped

## [v1.0-beta](changelog/v1.0-beta.md) — 2026-02-26

**First Public Beta** — Open-source readiness release.

- Version bump from `0.5.4` to `1.0-beta` across all source, config, and documentation files
- 4,564 tests, 8,178 assertions, 102 test classes, 0 skipped
- Composer-compatible package management documentation (prerequisite, compose workflow, per-distributor isolation)
- `build.php` updated with CLI path arguments for PHAR export
- Full open-source governance: LICENSE, CONTRIBUTING, CODE_OF_CONDUCT, SECURITY, issue/PR templates
- Docker infrastructure: production, dev, and test compose files with GHCR publish CI
- Standalone class extraction (`Razy\Distributor\Standalone` + `DistributorInterface`)
- 62 documentation HTML files and all wiki pages updated to v1.0-beta

## [v0.5.4](changelog/v0.5.4.md) — 2024-12-27 → 2026-02-16

**Post-build 238** — Major expansion release.

- Multi-database driver architecture (MySQL, PostgreSQL, SQLite)
- Async threading system (`Thread`, `ThreadManager`, `Mailer::sendAsync()`)
- Cross-distributor bridge command system for inter-process RPC
- FrankenPHP worker mode support
- `FlowManager` / `Flow` / `Transmitter` renamed to `Pipeline` / `Action` / `Relay` for clarity
- Complete Pipeline API rewrite: `pipe()`, `then()`, `execute()`, `when()`, `tap()`
- `PLUGIN_FLOWMANAGER` → `PLUGIN_PIPELINE` constant rename
- Repository-based module management (`install`, `pack`, `publish`, `sync`, `search`)
- OAuth2 / Office365 SSO / SSE classes
- Native YAML parser/dumper (no extensions required)
- Fluent `TableHelper` / `ColumnHelper` replacing `Table\Alter`
- Skills documentation generator CLI command and templates
- Comprehensive PHPUnit test suite (102 test classes, 4,564 tests)
- 16 new library classes, 11 new CLI commands, 30 new source files

## [v0.5.0](changelog/v0.5.0.md) — 2024-10-27 → 2024-12-27

**Builds 220–238** — The v0.5 milestone.

- Simplified application lifecycle (`__onInit` → `__onLoad` → `__onRequire` → `__onReady` → `__onDispose`)
- Introduced `Pipeline` / `Action` system (originally `FlowManager` / `Flow`, replacing `Action` / `Validation`)
- New `WRAPPER` template block type
- PSR-compliant autoloading and dependency-ordered module loading
- Route entity for complex routing with data containers
- View tables, data folder mapping, enhanced `.htaccess` rewrite engine

## [v0.4.4](changelog/v0.4.4.md) — 2024-10-15

**Build 219** — Transitional release preparing for v0.5.

- Added `Route` entity and execution method tracking
- `Controller::__onEntry()` event
- Groundwork for CLI-based module activation and APCu caching

## [v0.4.3](changelog/v0.4.3.md) — 2023-11-29 → 2024-02-14

**Builds 213–218** — PHP 8.2+ upgrade, template plugin overhaul, Action/Validation workflows.

- Upgraded to PHP 8.2+
- Template plugins restructured: `TFunction`, `TFunctionCustom`, `TModifier`
- `Action`, `Action\Plugin`, `Action\Validation` classes
- `Statement\Plugin` system for preset statements
- Extensive database and flow enhancements

## [v0.4.2](changelog/v0.4.2.md) — 2023-11-24

**Build 212** — Module package restructure and versioning.

- Module file structure changed (`default` folder convention)
- `vendor/module` code format enforced
- Extracted `ModuleInfo` from `Module`
- Terminal `commit` command for module versioning
- Removed `unpackasset`; added `rewrite` command

## [v0.4.1](changelog/v0.4.1.md) — 2022-09-29 → 2023-04-11

**Builds 206–211** — Major refactoring, Mailer, WebSocket, API overhaul.

- Controller changed to anonymous class
- Module code format: `vendor/package`
- API Emitter, `Mailer` class, `WebSocket::Server`
- `Controller::fork()`, Distributor `await` logic
- CLI script events, shadow assets

## [v0.4.0](changelog/v0.4.0.md) — 2021-08-29 → 2022-09-24

**Builds 194–205** — Inaugural public release.

- Core architecture: routing, module lifecycle, template engine, database abstraction
- CLI tooling foundation
- WhereSyntax, FQDN matching, STOMP protocol
- Template function tags, parameter extensions
