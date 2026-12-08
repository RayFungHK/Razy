# RZ-ID-TOKEN: id_token verification (RS256 + JWKS)

## Added
- `Razy\Security\OAuth\IdTokenVerifier(JwksCache $keys, int $skewSeconds = 60, ?Closure $clock = null,
  int $maxBytes = 16384)`; `verify(string $idToken, IdTokenExpectation $expected): array` returns the claims.
  Skew is 0 to 300 seconds. Needs ext-openssl (`ConfigurationException` without it).
- `Razy\Security\OAuth\IdTokenExpectation::withNonce(string $issuer, string $audience, string $nonce,
  array $claims = [], array $keyIssuerPlaceholders = [], ?int $maxAgeSeconds = null)` and
  `withNonceHash()` (the same with `hash('sha256', $nonce)`).
- `Razy\Security\OAuth\JwksCache(Closure $fetcher, CacheInterface $cache, string $cacheKey, int $ttlSeconds,
  int $cooldownSeconds, ?Closure $clock = null, int $maxBytes = 262144)`; TTL 1 to 86400 seconds.
- `Razy\Security\OAuth\IdTokenException` (`->reason`, `->claim`) and the enum `IdTokenRefusal`:
  `malformed`, `bad_alg`, `unknown_key`, `keys_unavailable`, `bad_key`, `bad_signature`, `iss_mismatch`,
  `aud_mismatch`, `claim_mismatch`, `nonce_mismatch`, `expired`, `not_yet_valid`.

## Rules
- `alg` must be the string `RS256`; it is judged before any key is looked at. `crit`, or no `kid`: refused.
  `jku`, `jwk`, `x5u`, `x5c` are never read.
- Key: `kty` RSA, `use` absent or `sig`, `alg` absent or `RS256`, 2048 to 16384 bits, odd exponent above 1,
  and its `issuer` member, when present, equal to the expected issuer after the placeholders are replaced.
- Claims, read only after the signature passed: `iss` exact; `aud` one string, exact (a list is refused);
  the caller's exact claims; `nonce`; `exp` required; `nbf` and `iat` judged when present. Time edges are
  inclusive (`exp + skew == now` passes). A non-integer time is refused.

## Limits
- The fetcher owns the transport: URL from configuration, TLS, no redirects, timeout, status. This change
  does not alter `HttpClient`, which follows redirects.
- The cool-down counts from the last successful fetch: while the provider is down, each call that needs a
  fetch makes one.
- Whoever can write the cache decides which signatures pass.
- Single use of `state` / `nonce` stays with the caller.

## Compatibility
- Additive. `OAuth2::verifyIdTokenClaims()`, `Office365SSO` and `parseJWT()` behave as before.
