# RZ-COMPILED-MIDDLEWARE: a compiled boot never drops a gate that `__onInit` registered

**Security, behaviour change.** It affects only apps that run a compiled boot: a dist with `'compiled_boot' => true`, or a
standalone app with a compiled artifact.

A compiled boot does not re-run `__onInit`; it replays what was recorded. A closure cannot be recorded, nor can a class
whose constructor needs arguments, and `compile` was meant to refuse both. It looked at its list of refusals before it
checked the module middleware, so the compile passed and the middleware was left out. Routes protected only by such a
middleware were served without it.

## What to do
- Recompile after the upgrade (`php Razy.phar compile <dist>` or `--standalone=<path>`). Older artifacts are ignored (the
  schema is now `compiled-boot-4`) and the app takes the full boot, with all its middleware, until then.
- If the compile is refused with `closure module middleware in __onInit`, `requires constructor arguments` or
  `carries state`, move that `$agent->middleware(...)` call to `__onLoad`, which runs on every boot. The exit code is 1,
  so a deploy step stops.
- If it is refused with `identity() in __onInit` (or `resolveRequest()`, `addAuthzAbility()`, `onAuthzDenied()`,
  `addHealthCheck()`), move that call to `__onLoad` as well. **An app that compiled before can be refused now.**

## Changed
- `compile` refuses a dist or standalone app that registers such middleware in `__onInit`, and names each one.
- `compile` also refuses a middleware object whose state a plain `new $class()` does not rebuild: an optional constructor
  argument (`new Gate(strict: true)` replayed as `new Gate()`) or a setter called after construction. This holds for
  module middleware in `__onInit` and for route and group middleware. The check builds one instance of the class at
  compile time, as every replay does; a middleware whose state cannot be serialized (it holds a closure), or whose class has its
  own `__serialize()` or `__sleep()` or implements `Serializable`, is refused too.
- `compile` refuses `identity()`, `resolveRequest()`, `addAuthzAbility()`, `onAuthzDenied()` and `addHealthCheck()` in
  `__onInit`. They are closures, so the artifact never carried them and a compiled boot ran without them: no request
  resolver (a 404 or redirect it would have answered was skipped), no identity (a signed-out request was no longer
  refused 401, and an ability was asked without a principal), every `can()` route refused 403, the default refusal
  page, and a readiness probe without its checks.
- Middleware registered in `__onLoad` is never recorded, so it may be a closure or any object. A plain class registered
  there used to run twice per request under a compiled boot; it now runs once.
- `compile` removes the previous artifact before it starts. A refused compile therefore means the full boot. With
  `RAZY_COMPILE_TRUST=1` an older artifact was replayed into the new one, so a changed module kept its old declarations.

## Not covered
- The state check sees the middleware object only. Static or global state that `__onInit` sets (`Gate::$strict = true`) is
  not replayed, and an object inside the middleware can hide state with its own serialization (`__serialize()`, `__sleep()`, `Serializable`). Register
  such a middleware, and set that state, in `__onLoad`.
- `compile` runs in the CLI. A registration that `__onInit` makes only for a web request (`if (WEB_MODE) …`) is not seen,
  so it is neither recorded nor refused. Do not make `__onInit` registrations depend on the environment.
- With `RAZY_COMPILE_TRUST=1`, or OPcache with `validate_timestamps` off, a changed module is not noticed until you
  recompile: the old artifact, without a gate added since, keeps serving. Recompile in every deploy.
