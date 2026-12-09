# RZ-COMPILED-MIDDLEWARE: a compiled boot never drops a module's middleware

**Security, behaviour change.** It affects only apps that run a compiled boot: a dist with `'compiled_boot' => true`, or a
standalone app with a compiled artifact.

A compiled boot does not re-run `__onInit`; it replays what was recorded. A closure cannot be recorded, nor can a class
whose constructor needs arguments, and `compile` was meant to refuse both. It looked at its list of refusals before it
checked the module middleware, so the compile passed and the middleware was left out. Routes protected only by such a
middleware were served without it.

## What to do
- Recompile after the upgrade (`php Razy.phar compile <dist>` or `--standalone=<path>`). Older artifacts are ignored (the
  schema is now `compiled-boot-4`) and the app takes the full boot, with all its middleware, until then.
- If the compile is refused with `closure module middleware in __onInit` or `requires constructor arguments`, move that
  `$agent->middleware(...)` call to `__onLoad`, which runs on every boot. The exit code is 1, so a deploy step stops.

## Changed
- `compile` refuses a dist or standalone app that registers such middleware in `__onInit`, and names each one.
- Middleware registered in `__onLoad` is never recorded, so it may be a closure or any object. A plain class registered
  there used to run twice per request under a compiled boot; it now runs once.
- `compile` removes the previous artifact before it starts. A refused compile therefore means the full boot. With
  `RAZY_COMPILE_TRUST=1` an older artifact was replayed into the new one, so a changed module kept its old declarations.

## Not covered
- A middleware class with optional constructor arguments is still rebuilt with none: `new Gate(strict: true)` in
  `__onInit` replays as `new Gate()`. Register it in `__onLoad`.
- `identity()`, `addAuthzAbility()`, `resolveRequest()`, `onAuthzDenied()` and `addHealthCheck()` in `__onInit` are still
  not replayed and not refused. With a compiled boot, register them in `__onLoad`.
