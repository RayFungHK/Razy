# RZ-ENV-LOOKUP: library code reads the environment without a global `env()`

## Security: `RAZY_ALLOW_INSECURE_TRANSPORT` now takes effect
**If you set this variable and saw no effect, you will now get plain HTTP.** Check every environment, `.env` file
and deployment manifest before you upgrade, and remove it unless a trusted local mirror needs it.

`HttpClient` and `PackageVerifier` asked for a global `env()` that does not exist, so they ignored the variable and
refused plain HTTP. They now read it. It is process-wide: it covers every `HttpClient` request (OAuth token calls
included, with their secrets), repository lookups and the `install` / `search` / `pkg` / `sync` downloads.
`PackageManager`'s dist-URL check already read it.

| Value | Plain HTTP |
|---|---|
| unset, empty, `0` | refused |
| `false`, `(false)`, `null`, `(null)`, `empty`, `(empty)`, in any letter case | refused |
| `1` (the documented value), `true`, `(true)` | allowed |
| **any other non-empty text, including `no` and `off`** | **allowed** |

To keep HTTPS only, unset the variable or set it to `0`. It is read from a loaded `.env` file, `$_ENV`,
`$_SERVER` and the process environment.

## Fixed
- `RepoInstaller` threw `Error: Call to undefined function env()` on every archive download, unless
  `PackageManager::$allowInsecureTransport` was already `true`.

## Changed
- `RAZY_REGISTRY_PUBKEY` and `RAZY_REGISTRY_SIGNKEY` are now read from `$_ENV` and `$_SERVER` too (before: the
  process environment only). A value there wins over the process environment.
- `RAZY_BRIDGE_SECRET` is read as written, as before, with one difference: the secret `0` now enables
  enforcement (it was read as unset).
- A global `env()` declared by an application or another library is no longer consulted for any of these
  variables. If yours supplied one of them from somewhere else (a bridge secret, say), set it in the environment.
