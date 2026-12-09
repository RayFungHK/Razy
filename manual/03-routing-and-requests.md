# 03 — Routing & Requests

Route registration, the routed-info contract, the `xhr()` object, superglobal policy, and
what changes under persistent worker mode. All `Agent` methods verified in
`src/library/Razy/Agent.php`; routed-info literal verified in
`src/library/Razy/Distributor/RouteDispatcher.php:496-506`.

---

## 1. Route registration (Agent)

Every route lives under your module's URL root (`/vendor/module/...`).

### `addLazyRoute` — nested paths = folders

```php
$agent->addLazyRoute([
    '/'          => 'main',              // slash-less → controller/<moduleClass>.main.php
    'demo'       => [                    // demo/ = controller/demo/ folder
        '/'       => 'demo/index',       // slash path → controller/demo/index.php
        'insert'  => 'demo/insert',      // NEVER add .php — loader appends it
    ],
]);
```

Array keys map URL levels to **folder levels** under `controller/`
(`Agent.php:268-271` docblock); files are resolved at match time ("lazy" — the file is
resolved, not preloaded). This is the shape the demos use
(`database_demo/default/controller/database_demo.php:49-63`).

### `addRoute` — regex-flavoured routes with capture placeholders

Placeholder vocabulary, verbatim from the `Agent::addRoute` docblock (`Agent.php:310-321`):

| Token | Matches |
|---|---|
| `:a` | any characters |
| `:d` | digits `0-9` |
| `:D` | non-digits |
| `:w` | alphabet `a-zA-Z` |
| `:W` | non-alphabet |
| `:[\w\d-@*]` | any inline regex character class |
| `{min,max}` suffix | length window, e.g. `:d{4}`; `:w{3,}` |

Captured values arrive in `getRoutedInfo()['arguments']` (see §2). Regex routes match with
priority over plain paths in URL-query routing (`Agent.php:310`).

### `group`, `middleware`, `reserve`, `addScript`, `addShadowRoute`

```php
$agent->group('v1', function (RouteGroup $v1): void {      // Agent.php:419-433
    $v1->middleware($authGuard);                            // group middleware
    $v1->addRoute('user/:d', 'api/user');                   // → /acme/mod/v1/user/{id}
    $v1->group('admin', function (RouteGroup $admin): void  // nested groups supported
        { $admin->addLazyRoute('panel' => 'api/panel'); });
});

$agent->middleware($globalGuard);                           // module-global; a closure: in __onLoad (below)
$agent->reserve('api')->addRoute(':w', 'api/edge');         // site-level '/api/*';
       // segment MUST be declared in dist.php 'reserve' (Agent.php:435-444).
       // Paths never include .php — ClosureLoader appends it (ClosureLoader.php:130)

$agent->addScript('post' => 'scripts/post_render');         // runs AFTER main route handler
       // (Agent.php:252-265; under CLI these are the CLIScripts table —
       //   RouteDispatcher.php:412-417)

$agent->addShadowRoute('legacy/thing', 'other/vendor_mod', 'thing/entry');
       // serve another module's closure under YOUR URL prefix;
       // shadowing your own module throws (Agent.php:244-246)
```

Middleware runs in **three levels**: module-global → group → route
(`readme.md` Routing; enforced ordering per `Agent.php:380-387`). Keep them stateless:
workers reuse the process.

A compiled boot (`'compiled_boot' => true`) does not re-run `__onInit`. Module middleware registered
there is replayed as `new $class()`, so `php Razy.phar compile` refuses a closure, or an object that
`new $class()` does not rebuild (constructor arguments, later configuration), in `__onInit`. Register
those in `__onLoad`, which runs on every boot, together with `identity()`, `resolveRequest()`,
`addAuthzAbility()`, `onAuthzDenied()` and `addHealthCheck()`: `compile` refuses these in `__onInit` too.
`compile` runs on the command line and can refuse only what it sees there: a registration that
`__onInit` makes only for web requests (under `if (WEB_MODE)`, say) passes the compile and is missing
from the compiled boot. Make such a registration in `__onLoad`.

### Prefix routes, exact routes and the not-found answer (RZ-56)

A route is a **prefix** by default: it answers its own path and every longer URL, and the
rest of the URL arrives as closure arguments. `'/' => 'main'` with no flag therefore answers
**every** URL of the dist with that page and status 200. Keep the prefix where a route takes a
tail (`'/chat/(:d)'`, a variadic `function (...$parts)`); mark a route `exact()` where it does not:

```php
use Razy\Http\RequestContext;
use Razy\Http\Response;
use Razy\Route;

$agent->addRoute([
    '/'      => (new Route('main'))->exact(),                       // '/' only
    '/pool'  => 'pool',                                             // '/pool/a/b' → pool('a', 'b')
    '/vault' => (new Route('vault'))->exact()->can('vault.open'),   // chains with the other flags
]);
$agent->addLazyRoute(['about' => (new Route('about'))->exact()]);   // lazy routes too
```

- An exact route matches its own path only, never a longer one. The query string is not part of
  the path (`/?x=1` is `/`).
- **One trailing-slash rule:** the front controller tidies every request path to end in `/`
  (`RequestUrl::urlQuery()`), so `/privacy` and `/privacy/` are the same URL for every route,
  exact or not.
- A URL no route matches (including one only an exact route could have claimed) is a **route
  miss**. A dist answers it with `$agent->onNotFound()`:

```php
public function __onLoad($agent): bool   // __onLoad: a compiled boot does not re-run __onInit
{
    $agent->onNotFound(fn (RequestContext $request): Response => new Response(
        404, $this->renderNotFoundPage($request->path), ['Content-Type' => 'text/html; charset=UTF-8'],
    ));
    return true;
}
```

The handler receives the request context (the same `RequestContext` a `resolveRequest()`
resolver gets) and returns a `Response`. The framework sends it with **status 404** whatever
status it carries, keeps the dist's security headers (CSP included, sent before the handler), and
sends no body to a `HEAD` request. Anything but a `Response` throws `UnexpectedValueException`
naming the module. A route miss runs no route guard first: a signed-out request for an unknown
URL is a 404, not a login redirect (authz, CSRF and readiness belong to the route that matched).
One module per dist owns the handler; another module's `onNotFound()` throws `LogicException`.
Register it in `__onLoad`: a compiled boot does not re-run `__onInit`, so `php Razy.phar compile`
refuses a dist whose module calls `onNotFound()` there. A standalone app takes the same hook.
With no handler the answer stays `Error::show404()`. A host that is not in `sites.inc.php` gets
the same plain 404 (it used to be a 500 configuration page).

## 2. The routed-info contract

`$this->getRoutedInfo(): array` (`Controller.php:498-501`) returns the literal built at
match time — exact keys from `RouteDispatcher.php:496-506`:

```php
[
    'url_query'    => string,   // the matched URL query
    'base_url'     => string,   // site URL + matched route (no trailing slash)
    'route'        => string,   // tidied registered route pattern
    'module'       => string,   // owning module code
    'closure_path' => string,   // resolved closure path
    'arguments'    => array,    // captured placeholder values
    'type'         => string,   // 'LazyRoute' | 'Route' | 'Script' | ...
    'method'       => string,   // HTTP method or '*' (default)
    'is_shadow'    => bool,     // matched via addShadowRoute
    // 'contains'   => mixed,   // present only for callable-routes with data (:509)
]
```

Read it defensively; in a 404 it can be empty — the dispatcher clears it per worker request
(`resetRoutedInfo()`, `RouteDispatcher.php:393-396`, added specifically to stop stale-route
leakage into error handlers).

Reading `arguments`: cast, always — the values are URL strings:

```php
$id = (int) ($this->getRoutedInfo()['arguments']['id'] ?? 0);   // rules-pack verified line
```

## 3. `xhr()` — the object factory

`$this->xhr(bool $returnAsArray = false): XHR` (`Controller.php:370`). It **builds then
sends**; there is no static JSON helper. Verified surface (`src/library/Razy/XHR.php`):

| Method | Line | Behaviour |
|---|---|---|
| `->allowOrigin(string)` | `:92` | CORS header; **defaults to this request's site origin (`RequestUrl::current()->siteUrlRoot()`, RZ-18), not `*`** |
| `->corp(string)` | `:114` | CORP header; default `cross-origin` (`:48`); constants `CORP_SAME_SITE/_SAME_ORIGIN/_CROSS_ORIGIN` (`:33-39`) |
| `->data($dataset)` | `:130` | sets body content; recursively parses scalars/iterables/`__toString` (`:288-314`) |
| `->set($name, $v)` | `:254` | adds a named `params` entry to envelopes |
| `->responseCode(int)` | `:140` | clamps to 100-599 (`:142`) |
| `->onComplete(callable)` | `:274` | runs after output |
| `->sendData(bool $success, string $msg='')` | `:152` | **Razy JSON envelope**: `{success, hash, timestamp, message?, data?, params?}` |
| `->responseAsBody(array)` | `:185` | **sets only** a pre-built flat body — nothing is sent yet |
| `->sendEnvelope()` | `:197` | emits the `responseAsBody` set body; throws if unset (`:199-201`) |
| `->send(bool $success=true, string $msg='')` | `:219` | legacy envelope `{result, hash, timestamp, response, message?, params?}` |

Terminal behaviour: every send path ends in `output()` (`:324-343`) which sets headers,
`ob_clean()`s the buffer (`:333-335`), echoes JSON, runs `onComplete`, then **throws an
internal `HttpException` to unwind the dispatch stack** (`:342`). Code after a send is dead
by design — structure handlers accordingly (early-return, no cleanup after send; put
cleanup in `onComplete`).

```php
return function (): void {
    /** @var Razy\Controller $this */
    $id = (int) ($this->getRoutedInfo()['arguments']['id'] ?? 0);
    if ($id <= 0) {
        $this->xhr()->responseCode(422)->responseAsBody(['error' => 'bad id'])->sendEnvelope();
    }
    $this->xhr()
        ->allowOrigin($this->getSiteURL())
        ->responseAsBody(['data' => $this->api('acme/store')?->getProduct($id)])
        ->sendEnvelope();
};
```
*illustrative* — composes verified methods (`responseCode` clamp `:142`, `sendEnvelope`
contract `:197-208`, `api()` nullability `:508-513`).

`$this->xhr(true)` returns the envelope **as array without outputting** — handy for tests
and internal composition (`Controller.php:370` param, `sendData`/`sendEnvelope` return
branches `:172-177`, `:203-205`).

## 4. Superglobals policy (RZ-003)

`$_GET/$_POST/$_COOKIE/$_SERVER/$_ENV/$_FILES` are available — Razy does not wrap
requests — but you own the discipline:

1. **Prefer `addRoute` placeholders** (`:d`/`:w`, §1) over ad-hoc query parsing.
2. Cast immediately or validate. Working demo pattern
   (`demo_modules/core/event_demo/default/controller/event_demo.order.php:13-15`, each
   line carrying its `// lint-allow: RZ-003` justification):

   ```php
   $product  = htmlspecialchars($_GET['product'] ?? 'Unknown Product', ENT_QUOTES, 'UTF-8');
   $quantity = max(1, (int) ($_GET['quantity'] ?? 1));
   $price    = (float) ($_GET['price'] ?? 29.99);
   ```

3. Never interpolate superglobal values into SQL (RZ-003 → [04 §Security](04-database.md))
   or into raw template output (RZ-004 → [05](05-templates.md)).
4. `$_SERVER` in worker mode: route state is **recomputed per request**; framework
   constants like `URL_QUERY` are explicitly not trusted stale across requests (per
   `benchmark/results/COMPARISON-REPORT.md` worker-fix notes) — read request facts from
   `getRoutedInfo()`, not from long-lived constants.

File uploads: validate type/size, store under `getDataPath()` only (RZ-006).

## 5. Worker mode (persistent process)

`php Razy.phar serve --dist <dist> --worker [--max-requests N]` (`serve.inc.php` usage,
default 500). Production pattern: FrankenPHP worker + Caddy. The claim rewrites to
the front controller. Bare `php_server` is `try_files {path}` and would publish the
document root (RZ-24). `benchmark/docker/Caddyfile.razy` and `deploy/Caddyfile` are
still the old `php_server` shape; regenerate from `caddyfile.tpl` (`php Razy.phar
rewrite --caddy`) rather than copying them.

```
{
	frankenphp
	order php_server before file_server
}
:8080 {
	root * /app/site
	handle {
		route {
			rewrite * /index.php
			php {
				worker /app/site/index.php
			}
		}
	}
}
```

**How Razy decides it runs as a worker** (`src/system/bootstrap.inc.php`,
`Razy\RuntimeMode::detectWorker()`): `WORKER_MODE` is `true` when FrankenPHP runs the script
as a worker (FrankenPHP sets `FRANKENPHP_WORKER=1` for worker scripts) and
`frankenphp_handle_request()` exists, or when the environment sets `CADDY_WORKER_MODE=true`.
Classic FrankenPHP (`php_server` with no `worker` directive) also has
`frankenphp_handle_request()` but no marker, so it takes the normal per-request path. To force
a mode, define the constant in your entry script before the phar boots
(`define('WORKER_MODE', false);`); bootstrap only defines `CLI_MODE`, `WEB_MODE` and
`WORKER_MODE` when they are not already defined.

What happens per request (verified in the benchmark post-mortem —
`benchmark/results/COMPARISON-REPORT.md` "Worker Mode Fixes" + `Worker Mode Optimization`
table): the full application graph boots **once**; per request Razy resets
`http_response_code(200)`, strips stale headers, drains output buffers, recomputes the URL
from `$_SERVER`, clears the routed-info, resets the session writer, and runs GC every 500
requests. The per-request cost of your module code is therefore fully yours.

Module guidance:

- **Read URLs per request (RZ-18).** `HOSTNAME`, `PORT`, `SITE_URL_ROOT`, `RAZY_URL_ROOT`,
  `SCRIPT_URL`, `URL_QUERY` and `FULL_URL_QUERY` are constants, so a worker keeps the values
  of its boot (host `UNKNOWN`). They are **deprecated**. Use `$this->getSiteURL()` or
  `Razy\Http\RequestUrl::current()` (`host`, `port`, `scheme`, `siteUrlRoot()`,
  `razyUrlRoot()`, `scriptUrl()`, `urlQuery()`, `fullUrlQuery()`), which the worker loop
  rebuilds from `$_SERVER` before every request. The framework's own readers (`getSiteURL()`,
  the router, `XHR`'s default CORS origin) already do.
- **Be stateless.** Module classes stay loaded; static properties persist across requests.
  The framework resets its own module runtime (route/closure/event registries) between
  worker dispatches (`Module::resetForWorker`, referenced by the optimization doc
  `COMPARISON-REPORT.md:20-36`) but **not your statics**.
- No cross-request caches keyed by request data (RZ-008). If you need caching, use the
  Cache service (PSR-16 adapters: File/Redis/Null in `src/library/Razy/Cache/`).
- `Database` keeps a persistent PDO by default in the MySQL driver
  (`Database/Driver/MySQL.php` `getConnectionOptions()` returns `PDO::ATTR_PERSISTENT =>
  true`) — connections survive requests; wrap per-request work in transactions
  ([04](04-database.md)).
- `WORKER_MAX_REQUESTS` bounds process lifetime (`benchmark/results/BENCHMARK-REPORT.md`
  worker fixes: worker loop with max-requests support) — leak-tolerant deploys should still
  set it.
- Hot updates (file-change → drain/restart strategies) exist as a **library**
  (`src/library/Razy/Worker/`), not wired into the default request path
  (`RAZY-ANALYSIS-REPORT.md` §8.2). Treat zero-downtime hotplug as **[planned]**.

## 6. Validating input — the FormRequest door (v1.2+)

The Validation family (`src/library/Razy/Validation/`) had an engine since v0.5 but no
door until FORMREQUEST-RAIL: handlers used to pay a five-line boilerplate tax per
endpoint and almost nobody paid it. One call now owns the whole surface:

```php
$data = $this->validated(UserRequest::class); // only ever runs on PASS
// $data is the validated payload, rules-scoped (unlisted junk never appears)
```

The Request class is the payload contract, written once:

```php
final class UserRequest extends \Razy\Validation\FormRequest
{
    protected function rules(): array
    {
        return ['name' => [new Required(), new MinLength(2), new MaxLength(64)]];
    }

    protected function messages(): array          // key: field.ruleName (lcfirst'd class)
    {
        return ['data.minLength' => 'At least 2 characters, please.'];
    }

    protected function authorize(): bool { return true; }          // your 403 verdict
    protected function prepareForValidation(array $data): array { return $data; }
}
```

Content-Type picks the source (`application/json` → `fromJson()`, else `$_GET`+`$_POST`;
**no `$_FILES`** — file validation is out of scope by decision). Failure answers itself
with a **named envelope** and ends dispatch on the same `HttpException` control-flow as
every other rail — the handler physically never runs on rejected input:

| verdict | code | envelope |
|---|---|---|
| `authorize()` false | 403 | `{"error":"forbidden","message":…,"fix":…}` |
| rule miss | 422 | `{"error":"validation-failed","errors":{field:[msgs]},"fix":…}` |

The door sits **behind** the CSRF door (manual/07 §4) — 419 means "you aren't this
session's client", 422 means "you are, and your data is wrong". Captured live from the
playground's `demo/csrfdemo` (armed dist, valid CSRF token, payload `'a'` under a
2-character minimum — so the ONLY possible answer is the validation door's):

```
$ curl -s -i -b cj --data-urlencode "_token=$TOKEN" -d 'data=a' .../csrfdemo/save/
HTTP/1.1 422
Content-Type: application/json

{"error":"validation-failed","errors":{"data":["At least 2 characters, please."]},
 "fix":"correct the listed fields and resend the full payload (rules live in CsrfdemoSaveRequest)"}
```

Hand-rolled access keeps working (`fromGlobals()/fromJson()/validate()/errors()/validated()`)
— with one honest caveat: `passes()` ANDs authorize into the verdict, which is why the
door reads `isAuthorized()` and `validate()` as two verdicts instead. The family's two
doc-era lies (`$_FILES` claimed in `fromGlobals`, `messages()` taught but never consumed)
were retired at the same milestone — see `architecture/FORMREQUEST-RAIL.md`.


## 7. Server-Sent Events (`Razy\SSE`, `Razy\SSE\StreamProxy`)

```php
$sse = new \Razy\SSE(retry: 3000, heartbeatInterval: 15);
$from = $sse->lastEventId();               // browser's Last-Event-ID on reconnect, or null
foreach ($feed->since($from) as $row) {
    if ($sse->isAborted()) {               // client left: stop and release resources
        break;
    }
    $sse->send(json_encode($row), 'update', (string) $row['id']);
    $sse->heartbeatIfDue();                // ": ping" after 15 s of silence
}
```

- `send($data, $event, $id)` splits data on every line ending into `data:` lines; an event
  name or id containing CR, LF or NUL throws `InvalidArgumentException`. `retry($ms)` changes
  the reconnect delay; `comment()`, `heartbeat()` and `close()` send comments.
- `isAborted()` checks `connection_aborted()` (inject another probe in the constructor); once
  the client is gone nothing more is written. PHP only notices a disconnect when it writes,
  so a loop that waits on something should call `heartbeatIfDue()` regularly.
- Relaying an upstream stream: `(new StreamProxy($sse))->relay($url, $headers, $method, $body,
  $timeout)` returns `completed`, `aborted` or `failed`. It cancels the upstream transfer
  when the client leaves, sends heartbeats while the upstream is idle, forwards the client's
  `Last-Event-ID` (unless `$headers` sets one), and on a transport error or an upstream
  4xx/5xx logs the detail through `Error::report`'s logger and sends only
  `event: error` / `data: upstream unavailable`. `SSE::proxy()` is deprecated and
  delegates to it.
- The upstream must be HTTPS, at the start and at every redirect: `$headers` often carry a
  credential. A plain-HTTP or scheme-less URL fails the same way before anything is sent. For a
  trusted local server with no HTTPS only, write `http://` and call
  `(new StreamProxy($sse))->allowInsecureTransport()->relay(...)`. `RAZY_ALLOW_INSECURE_TRANSPORT=1`
  also allows it, for the whole process. `SSE::proxy()` has no per-call opt-in.
- Tests: pass a writer closure and an abort probe to the constructor to capture frames
  without a client.

Next: [04-database.md](04-database.md).
