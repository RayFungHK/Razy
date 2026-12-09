# RZ-WORKER-BOOT: a worker reuses its boot however the first route ended

**Fixed, with a behaviour change for a standalone worker that answers only by XHR and keeps its login in the native
`$_SESSION`: see "What an application sees".** In a multi-site worker, the request that built the cached distributor had to end by a plain return. An XHR
answer, a redirect and a 404 end by exception, so the distributor was cached but never marked as booted, and every later
request of that worker answered 500 "Core not initialized" until the worker was restarted.

## What changes
- `Distributor::matchRoute()` and `Standalone::matchRoute()` mark the boot as done as soon as the lifecycle has finished
  (awaits and `__onReady`), before the resolvers and the route run.
- `Domain` caches a distributor only when its lifecycle finished. A boot that failed (for example an exception in
  `__onReady`) and a setup request (`/__setup/…`), which is answered before the lifecycle, are no longer cached: the next
  request builds a new distributor.
- The worker loop in `main.php` leaves the full-boot path after the first request however it ended. A worker that only
  gave XHR answers booted the whole app again on every request. A standalone app whose boot failed still boots again.

## What an application sees
- No more lasting 500s after an XHR answer, a redirect or a 404 on the second request of a multi-site worker.
- `__onInit`, `__onLoad` and `__onReady` run once per worker in standalone mode and twice in multi-site mode (the first
  request builds its own distributor). Code that relied on them running for each XHR request now gets the documented
  fast path: use the request hooks.
- **Native session.** The full boot calls `session_start()`; the fast path never did. A standalone worker that answered
  only by XHR booted again on every request, so `$_SESSION` happened to be open on each of them. Now it is open on the
  first request only: later requests see an empty `$_SESSION` and such an app treats every user as signed out (nothing
  of one request's session reaches another). A dist sets the `session` config. A standalone app has no such config and
  must open its session itself on each request.
- While a boot keeps failing, each request shows that failure, not "Core not initialized".

## Added
- `Distributor::isCoreInitialized(): bool` and `Standalone::isCoreInitialized(): bool`: whether the lifecycle finished.
