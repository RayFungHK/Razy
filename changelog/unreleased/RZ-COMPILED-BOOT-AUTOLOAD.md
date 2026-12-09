# RZ-COMPILED-BOOT-AUTOLOAD: compiled boot library autoloading, CLI script replay, and CLI `run` exit codes

**Fixed, behaviour change.** Affects compiled distributors (`'compiled_boot' => true`), compiled standalone apps, and CLI commands invoked through `Razy.phar` (notably `php Razy.phar run`).

## What was broken
1. **Module `library/` autoloading under compiled boot:** `Distributor::assembleCompiled()` and `Standalone::assembleCompiled()` invoked `Module::applyDeclarations()` (which includes and instantiates the module's controller) *before* placing the module into the registry's `$modules` map and *before* transitioning the module out of `ModuleStatus::Pending`. In a fresh PHP process, any controller that implemented an interface, used a trait, or referenced a class from its own (or a dependency's) `library/` directory failed with `Class "<ns>\<Class>" not found` (HTTP 500 and CLI failure). `ModuleScanner::autoload()` also returned `false` after loading an interface because it checked only `class_exists()` and `trait_exists()`.
2. **CLI script routes missing from compiled boot:** `BootCompiler::dump()` did not capture `RouteDispatcher::$CLIScripts`, so `addScript()` routes vanished in compiled mode and `php Razy.phar run <host>/<path>` returned 404 Not Found.
3. **CLI `run` exited 0 on failure:** `src/main.php` caught `Throwable` around terminal command execution, printed the message, and returned `true` (exit code `0`). Both 404 `NotFoundException` and uncaught boot/class-loading errors exited `0`, causing cron and wrapper scripts to treat failed runs as successful. Additionally, an HTTP `onNotFound()` handler could answer a missed CLI script route and mask the 404.

## Changed
- `Distributor::assembleCompiled()` and `Standalone::assembleCompiled()` construct and register all module shells in `$modules` first, apply enable-list/version checks, and then replay declarations in `queue_order`. `Module::applyDeclarations()` calls `standby()` (`ModuleStatus::Processing`) before `buildController()`, matching uncompiled boot semantics. `Standalone::initialize()` registers its own `WeakReference` autoloader so direct boots (such as `compile --standalone`) also resolve `library/` classes.
- `ModuleScanner::autoload()` checks `interface_exists($className, false)` alongside `class_exists()` and `trait_exists()`.
- `RouteDispatcher` adds `getScripts()` and `loadCompiledScripts()`, `BootCompiler::dump()` captures CLI script routes (bumping schema to `compiled-boot-5`), and `compile`'s replay self-proof verifies both routes and scripts.
- `src/main.php` writes caught CLI exceptions to stderr and exits `1` (and exits `1` on unknown/invalid commands). `src/system/terminal/run.inc.php` rejects an empty path with exit `1`. `NotFoundHandler::respond()` returns `false` in CLI mode so HTTP 404 handlers never swallow unmatched CLI script routes.

## What to do
- Recompile compiled dists and standalone apps (`php Razy.phar compile <dist>` or `--standalone=<path>`). Existing `compiled-boot-4` artifacts self-inactivate and fall back to full boot until recompiled.
- Scripts or callers that previously ignored `php Razy.phar run` exit codes will now receive exit code `1` on unmatched routes or uncaught errors.
