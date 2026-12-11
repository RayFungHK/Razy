# 11 — Permissions (`razymod/permissions`)

The RBAC policy layer over the **app-provided** database. Ships as a module
(`modules/permissions/`, code `razymod/permissions`), not as framework core:
the framework ships the *seam* (`Razy\Auth`: SessionGuard/Gate/GateFactory,
manual/07 territory), this module ships *policy* — tables, decisions, the
template plugin, the audit event.

Design dossier: [`architecture/PERMISSION-MODULE.md`](../architecture/PERMISSION-MODULE.md)
(the S1–S5 story, phantoms caught, maintainer decisions Q1/Q2/Q4/Q5 on record).

## 1. One rule to remember

**Every surface denies by default.** No session actor → deny. No DB → deny
(never an exception, never an allow). Unknown ability → deny. Unknown caller
method → deny (`__onAPICall` allow-list). Absent module (null api) → deny.
Allowing is the thing data must prove.

## 2. Module config (per distributor)

Read via `$config['key'] ?? default` — `Configuration` is ArrayAccess
(extends `Collection` extends `ArrayObject`); there is **no `->get()`**
method (manual/04 ledger P8).

| key | meaning |
|-----|---------|
| `database` | config-connect block `['type' => …, 'connection' => […], 'name' => …]` — the module connects its OWN Database handle; false/absent/broken → every DB-backed check denies |
| `governor` | module code of the single module allowed to call `rolesOf` / `assignRole` / `revokeRole` (Q4); absent/empty = nobody |
| `super_actors` | list of actor keys (`"type:id"`) that pass every check |
| `system_actors` | CLI/service-posture actors (§7.5): consulted **only when `CLI_MODE`** — a web request can never wear one |
| `session_key` | `$_SESSION` key holding the actor (`"type:id"` string or int id → `"user:{id}"`); default `__auth_actor` |
| `cache_ttl` | seconds; **0 (default) = no cross-request cache at all**. >0 memoizes per-actor ability sets in `Razy\Cache` (writes through the API invalidate instantly — §7.6 mandate; out-of-band DB edits recover when the TTL expires) |
| `audit` | bool, default off — persists gated denials into `permission_audit_log` for the `auditActor` read side (event stays primary, §7) |

Super is `super_actors` ∪ env `RAZY_SUPER_ADMINS` (comma-separated) — the
escape hatch extends config, it never replaces it (ops break-glass).

## 3. Decision grammar (`support/Service.php`)

```
guest (no actor key)                      → deny   (super never applies)
actor ∈ super_actors ∪ RAZY_SUPER_ADMINS  → allow
otherwise                                  → DB join actor→roles→permissions
any failure anywhere                       → deny, never throw
```

## 4. The API surface (RZ-010)

`$this->api('razymod/permissions')->command(…)` — the one sanctioned path.

| command | who may call | returns |
|---------|--------------|---------|
| `can('group.action')` | any module | `bool` |
| `canAny(['a.b','c.d'])` | any module | `bool` |
| `abilities()` | any module | `list<string>` catalog codes |
| `defineAbility('group.action', 'label')` | any module (catalog = declare-as-used) | `array{ok,…}` |
| `rolesOf(type, id)` | governor only | `array` |
| `assignRole(type, id, role)` | governor only | `array` (idempotent) |
| `revokeRole(type, id, role)` | governor only | `array` (idempotent) |
| `auditActor(actorKey, limit?)` | governor only | `list` newest-first denial rows (needs `audit`) |

Ability codes: `^[a-z][a-z0-9_-]*(\.[a-z][a-z0-9_-]*)+$` (dot-grouped, the
razit `$module/$action` pair flattened into one code). `assignRole` refuses
unknown roles; ungranted-but-undefined codes still deny (the DB join is the
decision; the catalog is the UI registry).

## 5. Route gating — the loop, fail-closed

```php
// handler first line (the razit production loop, security debt paid):
$gate = $this->api('razymod/permissions');            // NULLABLE, Controller.php:510
if ($gate === null || $gate->can('golden.publish') !== true) {
    $this->xhr()->responseCode(403)->responseAsBody(['ok' => false, 'error' => 'forbidden']);
    return;
}
```

`!== true` catches false, null and any future shape in one comparison.
Working demo: [`demos/golden/policy/`](../demos/golden/policy) (declares the
module in `package.php` `require` per RZ-007).

## 6. Templates — `{@can}` (S4)

```html
{@can 'demo.publish'}<a href="/compose">Compose</a>{/can}
{@can 'demo.publish' 'demo.publish.all'}either grants{/can}
{@can $abilityFromTemplateData}…{/can}
```

* Function-tag syntax with `@` prefix (§05 §3.4), closer `{/can}`.
* The plugin ships inside the module and registers itself
  (`registerPluginLoader(PLUGIN_TEMPLATE)` at its `__onInit`) — consumers
  write the tag, zero glue (shape precedent: razit-multilang `function.ml.php`).
* Deny is **server-side**: the enclosed markup never ships.
* RZ-004 stays with the author: the plugin adds no escaping and no new
  interpolation; escape at the HTML boundary as everywhere else
  ([05 §4](05-templates.md)).
* A dead database hides the block instead of breaking the render (the
  never-throw hot-path contract, `Service.php` catches Throwable → deny).

## 7. Audit — `permission.denied` (event, not a table)

```php
$agent->listen('razymod/permissions:permission.denied', function (array $p): array {
    // ['actor_key' => …, 'ability' => …, 'source' => 'gate']
});
```

Fires on gated denials that reached the DB layer (`via === 'db'`); plain
`api()->can()` reads stay silent (razit-loop volume would bury evidence).

**S5 added the opt-in read side.** With config `audit` on, the module
listens to its own event and logs rows to `permission_audit_log`
(ships as the module's second migration); the governor can then ask:

```php
$denials = $this->api('razymod/permissions')->auditActor('user:7'); // newest first
```

Default off keeps the §8 doctrine exactly: event-only, empty table, no
storage promises. The log is best-effort by contract (an audit surface
that can break the decision path it observes is worse than none);
retention is an ops concern. The razit-loop's plain `can()` reads still
never reach this table — it records gated denials, not traffic.

## 8. Schema and deploy

* Four tables (`permissions`, `roles`, `permission_role`, `actor_role`) arrive
  via the module's own `migration/` (module-scoped tracking row, M0+M1).
* `package.php` declares `'migration' => 'deploy'` — schema moves with
  `php Razy.phar migrate <dist>` (M2+M3); `--status` is the read-only gate.
* **Web requests never migrate** (MIGRATION-GOVERNANCE Q-M2): no lifecycle
  hook in this module touches DDL.
* `actor_role.actor_type` defaults to `'user'`; api-client/service actors are
  explicit types (§7.5).

## 9. Migrating from razit (`razit-group` → this module)

| razit (production-sample) | razymod/permissions |
|---------------------------|---------------------|
| `$this->api('razit_group')->auth($module, $action)` | `$this->api('razymod/permissions')->can($module . '.' . $action)` |
| superuser flag on the user row (`auth.php:9`) | `super_actors` config ∪ `RAZY_SUPER_ADMINS` (env extends) |
| `checkSession()` then auth, in every handler | same loop, but identity is resolved by the module from `session_key` — handlers stop passing ids |
| `razit/api/getDB` ambient db | `database` config-connect block (explicit or deny) |
| module+action pair columns | one dot-grouped ability code |
| user table inside razit | users stay app-side forever (Q1); this module only stores the `type:id` key |

The loop shape is deliberately identical — the razit sample is the proof
that user rows living elsewhere still work; what changed is the security
debt (ambient db, flag ambiguity, no audit, no gate).

## 10. The route-level seam (`Route::can`, shipped v1.2.1)

The framework door that the PERMISSION-MODULE dossier deferred (its §
"Route gating v1" documented the razit loop because nothing declarative
existed yet) now exists: `Razy\Authz` — permanently mounted at boot,
**inert on every dist that never declares `->can()`** (zero-BC), reading
only the routed context (object-free, like `csrf_exempt`), and
**fail-closed**: an ability nobody defined refuses the request and says
so honestly (browser page + XHR JSON + `authz.failed` event for audit).

An identity resolver registered with `Agent::identity()` must return `null` for
signed-out, invalid, or expired credentials and throw only for outages. On a
`->can()` route, a `null` result at the gate leads to HTTP 401 or a configured
login redirect. An outage leads to HTTP 503 before the ability runs. The authz
middleware resets an earlier lookup before every route unless the resolver
already failed in that request.

The built-in denial renderer sends HTTP 503 with a generic message,
`Cache-Control: no-store`, and `Retry-After: 5`. A custom renderer registered
via `Agent::onAuthzDenied()` owns the HTTP response. When
`$refusal->unavailable` is `true`, the custom renderer must send HTTP 503 and
both headers itself. A legacy renderer that branches only on
`$refusal->unauthenticated` and defaults to 403 will send 403 without either
header. The `authz.failed` event includes the `unavailable` flag.

Policy stays in this module; the door only ever asks yes/no. The wiring
module code (RZ-001/017-clean — one `api()` call):

```php
// in the wiring module's __onInit (register, never act — RZ-009)
$agent->addAuthzAbility('queue-admin.purge', function (array $ctx): bool {
    return $this->api('razymod/permissions')->can('queue-admin.purge') === true;
});

// and the protected route declares the name
(new Route('queue/purge'))->can('queue-admin.purge')
```

The predicate may equally delegate to `Razy\Auth\Gate::allows()` for
sites that adopted the `Razy\Auth` guard stack (`Gate::addBefore()` is
the seam razymod/permissions answers through, §3 grammar unchanged) —
the door is deliberately policy-agnostic.

Distinct from the older `Razy\Auth\AuthorizeMiddleware`: that one is the
imperative per-route form for sites running `AuthManager` themselves —
the `Razy\Auth` stack has **no boot wiring** and stays a module-side
opt-in; `->can()` is the declarative form that survives the compiler
round-trip (compile/replay re-declares it byte-identically) and guards
every verb including GET page views.
