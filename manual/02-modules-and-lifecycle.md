# 02 — Modules & Lifecycle

Modules are Razy's unit of everything: versioning, routing root, dependency scope, API
contract, and team boundary. This page covers anatomy, the hook chain, versions/tags,
`dist.php`, and the only three sanctioned ways for modules to talk.

Rules cross-references throughout refer to
[`skills/RAZY-AI-RULES.md`](../skills/RAZY-AI-RULES.md) (RZ-001…RZ-014).

---

## 1. Anatomy

Verified directory shapes (`demo_modules/data/database_demo/`,
`demo_modules/core/template_demo/`):

```
<vendor>/<module>/
├── module.php                 # module identity: module_code, name, author, description, version
│                              #   (database_demo/module.php:14-20)
└── <version-tag>/             # e.g. default/, v2/ — dist.php pins which tag a site runs
    ├── package.php            #   deps + api_name (ModuleInfo.php:238); see 06
    ├── controller/
    │   ├── <shortname>.php            # main controller — returns anonymous class
    │   ├── <shortname>.<method>.php   # handler closures bound to the controller ($this)
    │   └── <dir>/<handler>.php        # nested paths mirror URL folders (addLazyRoute)
    ├── view/                  # *.tpl templates (loadTemplate resolves view/<name>[.tpl],
    │                          #   Controller.php:382-390)
    ├── model/                 # ORM model files (loadModel, Controller.php:574,581)
    ├── migration/             # migrations (getMigrationManager, Controller.php:670-683)
    ├── plugins/               # optional Template/Collection/… plugins
    │                          #   (registerPluginLoader reads <module>/plugins/*,
    │                            Controller.php:693-699)
    ├── data/ and webassets/   # runtime data & assets — write only under
                               #   getDataPath()/getAssetPath() roots (RZ-006)
```

The main controller **returns an anonymous class** extending `Razy\Controller`
(`demo_modules/data/database_demo/default/controller/database_demo.php:43`). Handler files
return plain closures; inside them `$this` is the module controller
(`database_demo/default/controller/demo/insert.php:29-31`).

Undeclared method calls on the controller resolve in this order
(`Controller.php:219-222`): bindings from `Agent::bind()` first, then the external closure
file `controller/{ClassName}.{method}.php`.

## 2. The 13 lifecycle hooks

`Controller` exposes **13 overridable `__on*` hooks** (each line verified in
`src/library/Razy/Controller.php`). The readme diagram adds "(await callbacks)" as a 14th
*phase* — the callbacks scheduled by `Agent::await()` run once their peer module is ready
(`Module.php:228`) — but there are 13 hook **methods**.

| Hook | Signature | Return semantics | Use it for | Never |
|---|---|---|---|---|
| `__onInit` | `(Agent $agent): bool` (`:81`) | `false` → module **Failed** | register routes/APIs/events, bind | IO, API calls, DB, file writes (RZ-009) |
| `__onLoad` | `(Agent $agent): bool` (`:129`) | `false` → **Skipped** | react after all modules registered | side effects |
| `__onRequire` | `(): bool` (`:211`) | `false` → **Failed** | verify your module is ready | IO-heavy probes |
| `__onDispatch` | `(): bool` (`:99`) | `false` → removed from queue, silent | opt-in/opt-out per request | slow checks |
| `__onReady` | `(): void` (`:137`) | — | cross-module init once everyone's loaded | heavy IO |
| `__onScriptReady` | `(ModuleInfo $module): void` (`:118`) | — | observe another module about to run scripts | — |
| `__onRouted` | `(ModuleInfo $moduleInfo): void` (`:109`) | — | observe route match on the matched module | assuming "mine" — check the argument |
| `__onEntry` | `(array $routedInfo): void` (`:146`) | — | per-request state, request-scoped logging | mutating shared state (RZ-008) |
| `__onError` | `(string $path, Throwable $e): void` (`:158`) | default renders exception | translate/hide errors | rethrow-and-leak |
| `__onAPICall` | `(ModuleInfo $module, string $method, string $fqdn = ''): bool` (`:173`) | **default `true` — open** | allow-list who may call you | leaving unimplemented for sensitive commands |
| `__onBridgeCall` | `(string $sourceDistributor, string $command): bool` (`:187`) | **default `true` — open** | allow-list callers/commands | leaving unimplemented (RZ-002) |
| `__onTouch` | `(ModuleInfo $module, string $version, string $message = ''): bool` (`:201`) | bool | react to a peer touch (version probes) | heavy work |
| `__onDispose` | `(): void` (`:89`) | — | cleanup after dispatch | storing state for the next request |

Order (per readme Core Concepts, consistent with the code's hook docblocks):

```
Scan → __onInit (per module) → __onLoad (all registered) → __onRequire
     → [await callbacks] → __onReady → __onScriptReady
     → __onDispatch (pre-route) → __onRouted (route matched) → __onEntry → [handler]
     → script routes → __onDispose
```

**Read the `false`** (RZ-009). `__onInit` → Failed, `__onRequire` → Failed,
`__onDispatch`/`__onLoad` → Skipped; `__onRouted`/`__onReady`/`__onEntry`/`__onDispose` are
`void`. Do not silently swallow a peer's failure — handle it or log it.

## 3. Versioned modules & tags

One module folder holds several versions next to `module.php` (RZ-35,
`Distributor/ModuleVersionResolver.php`):

```
vendor/engine/
├── module.php
├── default/package.php   # the fallback; loaded when the dist pins nothing
├── 1.4.0/package.php     # a released version: the folder name is the semver number
├── 2.0.0/package.php
└── dev/package.php       # loaded only when pinned as 'dev'
```

A version folder is `default`, `dev`, or a semver number (`1.4.0`); any other name is a
load error (`ModuleInfo.php`). A numbered folder's `package.php` may declare
`'version'` only as its own number. `default/` and `dev/` take their version from the
`'version'` key their `package.php` declares.

Each distributor pins versions in `dist.php` `modules`: tag → `{ module_code => version }`.
The `'*'` set is the base, and the dist tag's set (`example.com@canary`, or path entries
`'/beta' => 'mysite@beta'` in `sites.inc.php`) overrides or adds entries
(`Distributor::parseModuleRequirements`). A version is:

| Pin | Loads |
|---|---|
| *(not pinned)* | `default/`; a module with no `default/` is not loaded (same as before RZ-35) |
| `'default'`, `'dev'`, `'1.4.0'` | that folder |
| `'*'` | the highest version, else `default/` |
| `'^1.4'`, `'~2.0.0'`, `'>=1.0 <2.0'`, `'1.4.*'`, `'^1 \|\| ^2'` | the highest version that satisfies the range (`VersionUtil::vc`, Composer rules) |

`default/` takes part in range matching with its declared version; a numbered folder wins
over `default/` at the same version. A pin that matches no folder stops the boot with
`ModuleVersionException` listing the folders found. A pin naming a module no folder has
prints an `E_USER_WARNING`.

`getVersion()` (and `Controller::getModuleVersion()`) returns the semver number: the
numbered folder, or the version `default/` / `dev/` declares; with none declared it
returns the folder name. `ModuleInfo::getVersionFolder()` is the folder;
webasset URLs keep using it (`webassets/<alias>/<folder>/`).

**`require` is checked.** Before any `__onInit` runs, every `package.php` `'require'`
constraint (`'vendor/engine' => '^2.0'`) must hold for the version of the dependency the
dist loads, or the boot stops with one `ModuleVersionException` that lists every
conflict. `''` and `'*'` always hold. A dependency with no semver version (an undeclared
`default/`) is not checked.

**One version of a module per PHP process.** Class names carry no version, and worker
mode keeps classes across requests, so a process that loaded `vendor/engine` 1.4.0 for one
dist refuses 2.0.0 for another (`ModuleVersionGuard`, clear error naming both dists).
A version is its folder plus its number, so `default/` declaring 1.4.0 and `1.4.0/` are not
loaded together either. Run dists on different versions in separate processes (separate worker pools, or a
non-worker SAPI). A metadata scan (`php Razy.phar rewrite`) loads no module code and is
not limited. Changing a pin under a running worker needs a worker restart.

CLI: `php Razy.phar serve --dist mysite@beta` (`serve.inc.php` usage).

Breaking API change? Ship a new major **directory**, update consumers, let both coexist —
RZ-012. `php Razy.phar validate <dist>` fails loudly on duplicate `api_name` across vendors
(throws with both module codes, `Distributor/ModuleRegistry.php:166-173`).

## 4. `dist.php` in depth

Full field list as used in the working sample `playground/sites/appdemo/dist.php` and
`src/asset/setup/dist.php.tpl`:

| Key | Meaning |
|---|---|
| `dist` | distributor code |
| `global_module` / `autoload_shared` | pull in `shared/module` vs keep local |
| `greedy` | load every module folder present (demo/playground default) |
| `strict` | strict module resolution (see `standalone`/`pkg` serve strictness) |
| `modules` | tag → `{ module_code => version }`; `'*'` is the base set, the dist tag's set overrides it; a version is a folder name, `'*'` or a semver range (§3) |
| `config_mapping` | site-tag → config **folder name** (`'beta' => 'v2'`); lets several site tags share/overlay config folders (readme Routing section; per-domain mapping lives here, not in sites.inc.php) |
| `reserve` | site-level reserved path segments (e.g. `api`) — required for `Agent::reserve()` (`Agent.php:435-444`) |

## 5. Shared vs vendor modules

- **Local/distributor**: `modules/...` or `sites/<dist>/` module folders.
- **Shared**: `shared/module/<vendor>/<module>` — reference, never copy.
- **Vendor (installed)**: `vendor/module/` (e.g. from `php Razy.phar install owner/repo`) —
  never hand-edit (RZ-012 discipline; trust caveats in [06](06-packages-and-deployment.md)).

Per-distributor third-party libs land in `autoload/<dist>/` only — RZ-007; mechanism in
[06](06-packages-and-deployment.md).

## 6. The three sanctioned cross-module surfaces

### 6.1 API commands (request/response)

```php
// provider (module A, __onInit):
$agent->addAPICommand('getThing', 'api/get_thing');           // Agent.php:55
$agent->addAPICommand(['a' => 'api/a', 'b' => 'api/b']);      // batch form, Agent.php:57-62

// consumer (module B):
$data = $this->api('acme/store')->getThing($id);              // Controller.php:510-515
```

> **Closure-path rules** (`Module/ClosureLoader.php:117-130`): registration paths are
> relative to `controller/` and **never include `.php`** — the loader appends it (`:130`).
> A slash-less path resolves to `<moduleClass>.<path>.php` (or a real controller method,
> `:119-123`); a slash-containing path resolves to `controller/<path>.php`. Writing
> `'api/user.php'` resolves to `api/user.php.php` → never loads (strict mode:
> `ModuleLoadException`, `:141-143`).

`api()` returns **`?Emitter` — null when the target module isn't loaded**
(`Controller.php:508-513`); call sites must tolerate null (RZ-009). Emitter methods map to
registered command names via `__call` (`Emitter.php:50`); unknown commands resolve to null.
To probe availability, use `$this->api('acme/store')->has('getThing')` (`Emitter.php:68`) —
**never `method_exists()`**: the Emitter dispatches through `__call`, so `method_exists()` is
always false and a guard built on it silently disables the integration (dossier
MODULE-LIFECYCLE.md L0 found one doing exactly that in production).
Command name grammar: `/^#?[a-z]\w*$/i` (`Agent.php:76`). Duplicates throw at
registration (`CommandRegistry::addAPICommand()`).
A name that is a public method of `Razy\Controller` (`render`, `view`, `api`, `xhr`, `fork`, `resolve`, ...) is refused with a
`ModuleException` (bridge commands too): it would run that method, not your closure. The list is read from the class
(`CommandRegistry::reservedNames()`).

**What a caller gets back.** `api('vendor/mod')->cmd()` and `Module::execute()` return the value, or `null` for unknown,
denied (`__onAPICall` said no), failed and a real `null` alike. `Module::executeInternalCommand()` has no gate, so its
`null` is unknown, failed or a real `null` (deprecated: use `executeInternalChecked()`). To tell them apart call
`Module::executeChecked($caller, $cmd, $args)` or, without the gate, `executeInternalChecked($cmd, $args)`:
`['status' => 'ok|denied|unknown|failed', 'value' => ..., 'error' => ?Throwable]`. A handler that throws still reaches
`__onError()` (its default writes to stderr in CLI mode, never stdout).

**`bind()` vs `addAPICommand()` vs `#`** (RZ-010):

| Register | Visible to `$this->` | Visible to `api()` |
|---|---|---|
| `$agent->bind('helper', 'helpers/x')` (`Agent.php:95`) | ✅ | ❌ |
| `$agent->addAPICommand('getThing', 'api/x')` | ❌ | ✅ |
| `$agent->addAPICommand('#both', 'api/x')` (the `#` = dual-registration, `CommandRegistry::addAPICommand()`) | ✅ | ✅ |

A released `addAPICommand` is a **contract** — semver it (RZ-012), ship a test (RZ-014).
Peers must never reach into your `api/*.php` files directly (RZ-001/RZ-010).

### 6.2 Events (fire-and-collect)

Verified firing pattern from the working demo
(`demo_modules/core/event_demo/default/controller/event_demo.php:61-71`):

```php
// producer:
$emitter = $this->trigger('order_placed');            // Controller.php:339 — returns EventEmitter
$emitter->resolve($orderData);                        // dispatch to listeners with payload
$responses = $emitter->getAllResponse();              // collect listener return values
```

```php
// consumer, in __onInit (both callable and file forms verified:
//   database_demo/default/controller/database_demo.php:71-80 (callable),
//   Agent.php listen(string, callable) / observe(...) (:166/:200)):
$agent->listen('acme/store:orderPlaced', function (array $payload): array {
    return ['received' => true, 'id' => $payload['id'] ?? null];
});

$agent->listen('core/auth:onLogin', 'listeners/login');   // file form → controller/listeners/login.php
```

`listen()` runs the callback **when triggered**; `observe()` runs it **once and
unsubscribes** (`readme.md` Core Concepts). Event names in the demos are namespaced
`vendor/module:hook` (`demo/demo_index:register_demo`, `core/auth:onLogin`) — adopt that
convention so `--dist` audits stay greppable. No cross-module shared state via event
payloads by reference — send plain values (RZ-008).

**A listener that throws.** By default the throw goes to that listener module's
`__onError()`; the default hook replaces the caller's buffered response with the error page,
and a hook that rethrows stops the later listeners (so a module can fail closed). Where a
failed listener is tolerable, ask the emitter to contain it:

```php
$emitter = $this->trigger('order_placed')->isolate()->resolve($orderData);
$responses = $emitter->getAllResponse();   // a failed listener's slot is null, order unchanged
foreach ($emitter->getFailures() as $f) {  // ['source', 'event', 'listener', 'slot', 'error', 'error_id']
    // each was already reported through ErrorReporter with the module code and the event
}
```

Isolated, `__onError()` is not called for the contained throw and the response is untouched.
`slot` is the index into `getAllResponse()`, so a failed slot is told from a listener that
returned `null`; `getFailures()` holds the last `resolve()` only. Each isolated listener runs in
its own output buffer: its output reaches the caller's buffer when it returns and is dropped when
it throws, so a `flush()` inside it is held until it returns and all of its output is held in
memory until then (do not isolate a listener that streams a large body). Only buffers the listener
opens are managed: one it marks non-removable stays open, and closing more buffers than it
opened (which would destroy the caller's) is not undone. Only a `Throwable` is contained:
`exit()` and engine fatals (memory, time limit) still end the request.
Isolation covers listeners only, not `observe()` callbacks, and is per emitter (a listener's
own nested `trigger()` chooses for itself).

Known limits: (1) a nested `trigger()` inside an isolated listener that does not opt in still goes
to `__onError()`, and its error page is appended to the caller's body instead of replacing it
(the default hook clears only the top buffer, which is the isolated listener's); call
`isolate()` on the inner emitter too. (2) `slot` is valid only when `resolve()` returns: if the
per-listener callback throws after a failure, `resolve()` exits before that response is appended.

⚠️ The readme/RZ-008 snippet `$this->trigger('post:onPublished', ['id' => …])` passes an
array where the signature takes `?callable` (`Controller.php:339`) — use the
`trigger()/resolve()/getAllResponse()` pattern above instead (drift list in
[README](README.md) §Known drift).

### 6.3 Bridge commands (cross-distributor, gated, local IPC)

```php
$agent->addBridgeCommand('getSetting', 'bridge/setting');      // Agent.php:129 / Module.php:505
```

Execution path consults the gate before running
(`Module/CommandRegistry.php:168-176`: `executeBridgeCommand()` → `__onBridgeCall`), but
**the framework default gate allows everything** (`Controller.php:187-190`). Any module that
registers bridge commands must ship its own allow-list (RZ-002):

```php
public function __onBridgeCall(string $sourceDistributor, string $command): bool
{
    $allowed = [
        'clientb@1.0.0' => ['getSetting'],   // exact source string => command allow-list
    ];
    return in_array($command, $allowed[$sourceDistributor] ?? [], true);
}
```

Treat the source string as **unauthenticated**: same-host process transport, no HMAC,
spoofable (see [07 §bridge trust](07-security-guide.md)). Same for `__onAPICall` — default
is open (`Controller.php:173-176`).

## 7. Coordination without shared state

```php
$agent->await('acme/db', function (): void {            // Agent.php:292 — runs once acme/db ready
    // one-shot init against a peer that is guaranteed loaded
});

$threads = $agent->thread();                            // Agent.php:304 — per-module ThreadManager
$thread = $threads->spawn(fn() => long_task());         // process-isolated; 04/07 for rules
$result = $threads->await($thread->getId());
```

(RZ-008: no module-level statics carrying state across requests; RZ-011: never
`spawnPHPCode` with input-derived code — it is deprecated v1.0.3-beta+.)

Sizing the async tool (v1.0.3-beta+): one-shot isolation → `$agent->thread()`
(spawn-per-job, pays PHP boot each time); repeated/boot-heavy compute →
`new \Razy\WorkerPool(size: N)` — persistent workers fed file-based jobs
(`submit`/`submitCode`, in-worker deadlines, at-most-once, `shutdown()` owned by
the creator); durable/retriable work → `QueueManager` over `DatabaseStore` (CLI
`queue work`) or `Queue\RedisQueueStore` (inject a connected `\Redis`, same
family pattern as the Cache/Session Redis drivers).

## 8. DI fence

Module code gets a child DI container; resolving framework internals (`Application`,
`Container`, `Module`, … — a blocklist maintained in `Container.php` `blockedAbstracts`
/`blockAbstracts()` `:135/:185`) throws `SecurityException` (`:167`). That is a fence, not a
bug (RZ-005): use Controller helpers (`getDB`-style wiring, `getModuleConfig()`,
`getDataPath()`) and **your own** bindings.

## 9. Testing a module over HTTP — `Razy\Testing\Client` (RZ-15)

Run real web requests through a dist inside PHPUnit, no web server needed. The dist boots
afresh per request (FPM semantics). Modules, routes, middleware, CSRF/authz doors, `xhr()`
and the error pages all run, and status, headers, cookies and body come back:

```php
use Razy\Testing\Client;

$client = new Client(['/' => 'mysite'], 'shop.example.test');   // URL path => dist, host
$res = $client->get('/products/', ['page' => 2]);
$this->assertSame(200, $res->status());
$this->assertSame('nosniff', $res->header('X-Content-Type-Options'));

$res = $client->postJson('/api/cart/', ['sku' => 'A1']);         // body reaches RequestBody / FormRequest::fromJson()
$this->assertTrue($res->json()['result']);

$client->session()['user_id'] = 7;                               // seed the session ($_SESSION)
$client->post('/account/name/', ['name' => 'Ray']);              // cookies set by responses are sent back
```

`TestResponse`: `status()`, `body()`, `header($name)`, `headers()`, `json()`, `isRedirect()`,
`cookies()`. `Client`: `get`, `post` (form), `postJson` (any method), `request`, `withHeader`,
`withCookie`, `cookies()`, `session()`.

Needs the framework constants of a test bootstrap (`SYSTEM_ROOT`, `SITES_FOLDER`,
`DATA_FOLDER`, …; see `tests/bootstrap.php`). Limits:
- headers a module sends with PHP's `header()` are not seen, because the CLI SAPI keeps none.
  Use `Razy\Http\Headers::send()` / `Headers::cookie()` or return a `Razy\Http\Response`;
  the framework itself does.
- The session is the `$_SESSION` array the client keeps between requests (no session files).
- The setup wizard (`/__setup/…`) stays CLI-refused.

Next: [03-routing-and-requests.md](03-routing-and-requests.md).
