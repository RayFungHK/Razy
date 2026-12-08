# RZ-ENV-LOOKUP: library code reads the environment without a global `env()`

## Security: `RAZY_ALLOW_INSECURE_TRANSPORT` now takes effect, and only as `1` or `true`
**If you set this variable to `1` or `true` and saw no effect, you will now get plain HTTP.** Check every
environment, `.env` file and deployment manifest before you upgrade, and remove it unless a trusted local mirror
needs it.

`HttpClient` and `PackageVerifier` asked for a global `env()` that does not exist, so they ignored the variable and
refused plain HTTP. They now read it. It is process-wide: it covers every `HttpClient` request (OAuth token calls
included, with their secrets), repository lookups, archive and dist downloads and the `install` / `search` /
`pkg` / `sync` downloads, and since [RZ-SSE-HTTPS](RZ-SSE-HTTPS.md) the SSE stream proxy.

Every reader now uses one strict rule, `ArchiveSafety::insecureTransportOptIn()`. It judges the value as loaded: the
`.env` parser trims an unquoted value first, so `RAZY_ALLOW_INSECURE_TRANSPORT= 1` in a `.env` file allows.

| Value | Plain HTTP |
|---|---|
| `1`, `true` (any letter case) | allowed |
| anything else: unset, empty, `0`, `false`, `no`, `off`, `yes`, `on`, `(true)`, a value with spaces around it, any other text | refused |

**Stricter than before for `PackageManager`'s dist-URL check**, which already read the variable and allowed any
value PHP treats as true (`no`, `off`, `yes`, `(true)`, other text). If you relied on such a value there, set `1`.

Limit: the static flag `PackageManager::$allowInsecureTransport` is unchanged. The package and repository checks
honour it, but `HttpClient` does not read it: a download that goes through `HttpClient` still needs the variable (or
`allowInsecureTransport()` on that client), even when the flag let the URL check pass.

The variable is read from a loaded `.env` file, `$_ENV`, `$_SERVER` and the process environment, in that order. A
`.env` file does not replace a variable that was already set when it loaded, so a real `0` still refuses.

The check described here covers the URL a request starts with. [RZ-HTTPS-START](RZ-HTTPS-START.md) closes the forms of
that URL it let through, and redirects from HTTPS to plain HTTP need the same opt-in since
[RZ-HTTPS-REDIRECT](RZ-HTTPS-REDIRECT.md). Both list what is not covered.

## Security: a global `env()` is no longer consulted, which can turn bridge enforcement off
**If your application or a library declares a global `env()` that supplied `RAZY_BRIDGE_SECRET` from somewhere other
than the environment, signature enforcement is off after the upgrade, with no error: unsigned bridge calls reach
`__onBridgeCall()`, which allows all by default.** Set the variable in the environment before you upgrade, and check
that `BridgeSignature::isEnabled()` is `true`. The same holds for the other variables below: a registry key supplied
that way is no longer seen, and a missing OAuth state secret is an error. For the two registry keys:
`RAZY_REGISTRY_PUBKEY` falls back to the pinned key, but `RAZY_REGISTRY_SIGNKEY` has no fallback: `pkg publish --push`
then uploads `index.json` unsigned (it prints `[UNVERIFIED]`) and leaves an older `index.sig` in place,
which no longer matches. Set the signing key in the environment as well.

## Fixed
- `RepoInstaller` threw `Error: Call to undefined function env()` on every archive download, unless
  `PackageManager::$allowInsecureTransport` was already `true`.

## Changed
- `RAZY_REGISTRY_PUBKEY` and `RAZY_REGISTRY_SIGNKEY` are now read from a loaded `.env` file, `$_ENV` and `$_SERVER`
  first (before: the process environment only). A value there, even an empty one, wins over a later `putenv()`; use
  `Env::set()` to change one at run time.
- `RAZY_BRIDGE_SECRET` is read as written, as before, with one difference: the secret `0` now enables
  enforcement (it was read as unset).
- The `oauth` module (0.1.2) reads its state secret and the variables named by `client_id_env` / `client_secret_env`
  in the same order. Values are not cast, and surrounding whitespace is trimmed as before.
