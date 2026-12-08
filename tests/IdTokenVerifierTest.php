<?php

/**
 * This file is part of Razy.
 *
 * (c) Ray Fung <hello@rayfung.hk>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 *
 *
 * @license MIT
 */

declare(strict_types=1);

namespace Razy\Tests;

use Closure;
use DateInterval;
use Error;
use InvalidArgumentException;
use OpenSSLAsymmetricKey;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Razy\Cache\CacheInterface;
use Razy\Exception\OAuthException;
use Razy\Security\OAuth\IdTokenException;
use Razy\Security\OAuth\IdTokenExpectation;
use Razy\Security\OAuth\IdTokenRefusal;
use Razy\Security\OAuth\IdTokenVerifier;
use Razy\Security\OAuth\JoseCodec;
use Razy\Security\OAuth\JwksCache;
use Razy\Security\OAuth\RsaPublicKey;
use Razy\Security\OAuth\StateSigner;
use RuntimeException;

/**
 * Real RSA keys made once per run, real signatures, a fake fetcher and an
 * in-memory cache: no network.
 */
#[CoversClass(IdTokenVerifier::class)]
#[CoversClass(IdTokenExpectation::class)]
#[CoversClass(IdTokenException::class)]
#[CoversClass(JwksCache::class)]
#[CoversClass(RsaPublicKey::class)]
#[CoversClass(JoseCodec::class)]
class IdTokenVerifierTest extends TestCase
{
    private const NOW = 1800000000;

    private const ISS = 'https://id.example.test/dir-1/v2';

    private const AUD = 'client-1';

    private const NONCE = 'nonce-of-this-login';

    private const SKEW = 30;

    private const TTL = 3600;

    private const COOLDOWN = 300;

    /** @var array<string, OpenSSLAsymmetricKey> */
    private static array $pairs = [];

    /** @var CacheInterface&object{items: array<string, mixed>, ttls: array<string, mixed>} */
    private CacheInterface $cache;

    private int $fetches = 0;

    private int $now = self::NOW;

    /** @var string|null The document the fetcher serves; null = the fetch fails */
    private ?string $served = null;

    protected function setUp(): void
    {
        $this->cache = self::memoryCache();
        $this->fetches = 0;
        $this->now = self::NOW;
        $this->served = self::jwks([self::jwk('k1')]);
    }

    // --- form

    /** @return iterable<string, array{string}> */
    public static function malformedTokens(): iterable
    {
        $h = self::segment(['alg' => 'RS256', 'kid' => 'k1']);
        $p = self::segment(self::claims());

        yield 'empty' => [''];
        yield 'two segments' => [$h . '.' . $p];
        yield 'four segments' => [$h . '.' . $p . '.AA.AA'];
        yield 'empty header' => ['.' . $p . '.AA'];
        yield 'empty payload' => [$h . '..AA'];
        yield 'header not base64' => ['!!!.' . $p . '.AA'];
        yield 'payload not base64' => [$h . '.@@@@.AA'];
        yield 'signature not base64' => [$h . '.' . $p . '.@@@@'];
        yield 'padded header' => [$h . '=.' . $p . '.AA'];
        yield 'standard alphabet' => [$h . '.' . $p . '.+/+/'];
        yield 'stray trailing bits' => [$h . '.' . $p . '.AB'];
        yield 'white space' => [$h . '.' . $p . ".AA\n"];
        yield 'header not JSON' => [StateSigner::b64url('{alg') . '.' . $p . '.AA'];
        yield 'header a JSON list' => [StateSigner::b64url('["RS256"]') . '.' . $p . '.AA'];
        yield 'header a JSON string' => [StateSigner::b64url('"RS256"') . '.' . $p . '.AA'];
    }

    /** @return iterable<string, array{string}> */
    public static function payloadsThatAreNoObject(): iterable
    {
        yield 'not JSON' => ['{"iss":'];
        yield 'a list' => ['[1]'];
        yield 'a number' => ['7'];
    }

    // --- alg, crit, kid

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function refusedAlgorithms(): iterable
    {
        foreach (['none', 'nOnE', 'HS256', 'HS512', 'RS512', 'PS256', 'ES256', 'rs256', ''] as $alg) {
            yield 'alg "' . $alg . '"' => [['alg' => $alg]];
        }

        yield 'alg missing' => [['alg' => null]];
        yield 'alg a list' => [['alg' => ['RS256']]];
        yield 'alg true' => [['alg' => true]];
    }

    // --- claims

    /** @return iterable<string, array{array<string, mixed>, IdTokenRefusal}> */
    public static function refusedClaims(): iterable
    {
        yield 'iss other' => [['iss' => 'https://id.example.test/dir-2/v2'], IdTokenRefusal::IssuerMismatch];
        yield 'iss trailing slash' => [['iss' => self::ISS . '/'], IdTokenRefusal::IssuerMismatch];
        yield 'iss missing' => [['iss' => null], IdTokenRefusal::IssuerMismatch];
        yield 'iss true' => [['iss' => true], IdTokenRefusal::IssuerMismatch];
        yield 'aud other' => [['aud' => 'client-2'], IdTokenRefusal::AudienceMismatch];
        yield 'aud a list with ours' => [['aud' => [self::AUD]], IdTokenRefusal::AudienceMismatch];
        yield 'aud missing' => [['aud' => null], IdTokenRefusal::AudienceMismatch];
        yield 'aud true' => [['aud' => true], IdTokenRefusal::AudienceMismatch];
        yield 'nonce other' => [['nonce' => 'nonce-of-another-login'], IdTokenRefusal::NonceMismatch];
        yield 'nonce is the digest' => [['nonce' => \hash('sha256', self::NONCE)], IdTokenRefusal::NonceMismatch];
        yield 'nonce missing' => [['nonce' => null], IdTokenRefusal::NonceMismatch];
        yield 'nonce a number' => [['nonce' => 5], IdTokenRefusal::NonceMismatch];
        yield 'exp past the skew' => [['exp' => self::NOW - self::SKEW - 1], IdTokenRefusal::Expired];
        yield 'exp a string' => [['exp' => (string) (self::NOW + 3600)], IdTokenRefusal::Expired];
        yield 'exp a float' => [['exp' => self::NOW + 3600.5], IdTokenRefusal::Expired];
        yield 'exp true' => [['exp' => true], IdTokenRefusal::Expired];
        yield 'exp missing' => [['exp' => null], IdTokenRefusal::Expired];
        yield 'nbf past the skew' => [['nbf' => self::NOW + self::SKEW + 1], IdTokenRefusal::NotYetValid];
        yield 'nbf a string' => [['nbf' => (string) self::NOW], IdTokenRefusal::NotYetValid];
        yield 'iat past the skew' => [['iat' => self::NOW + self::SKEW + 1], IdTokenRefusal::NotYetValid];
        yield 'iat a string' => [['iat' => (string) self::NOW], IdTokenRefusal::NotYetValid];
    }

    // --- the key

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function unusableKeys(): iterable
    {
        yield 'not RSA' => [['kty' => 'EC']];
        yield 'for encryption' => [['use' => 'enc']];
        yield 'use null' => [['use' => null]];
        yield 'another alg' => [['alg' => 'RS512']];
        yield 'no modulus' => [['n' => '']];
        yield 'modulus not base64url' => [['n' => '++++']];
        yield 'zero modulus' => [['n' => 'AA']];
        yield 'no exponent' => [['e' => '']];
        yield 'exponent 1' => [['e' => StateSigner::b64url("\x01")]];
        yield 'exponent 1 behind a zero byte' => [['e' => StateSigner::b64url("\x00\x01")]];
        yield 'even exponent' => [['e' => StateSigner::b64url("\x01\x00\x00")]];
        yield 'huge exponent' => [['e' => StateSigner::b64url(\str_repeat("\xff", 9))]];
        yield 'issuer of another directory' => [['issuer' => 'https://id.example.test/dir-2/v2']];
        yield 'issuer not a string' => [['issuer' => 1]];
    }

    /** @return iterable<string, array{int}> */
    public static function staleAges(): iterable
    {
        yield 'at the TTL' => [self::TTL];
        yield 'stamped in the future' => [-1];
    }

    /** @return iterable<string, array{string|null}> */
    public static function unusableDocuments(): iterable
    {
        yield 'fetch fails' => [null];
        yield 'not JSON' => ['<html>'];
        yield 'a list' => ['[]'];
        yield 'no keys member' => ['{}'];
        yield 'keys not a list' => ['{"keys":{"a":{"kid":"k2"}}}'];
        yield 'no key' => ['{"keys":[]}'];
        yield 'an entry that is no object' => ['{"keys":["k2"]}'];
        yield 'keys an object with numeric names' => ['{"keys":{"0":{"kid":"k2"}}}'];
        yield 'an entry that is no object beside a key' => ['{"keys":["k2",{"kid":"k2"}]}'];
        yield 'no key with a kid' => ['{"keys":[{"kty":"RSA"}]}'];
        yield 'repeated kid' => ['{"keys":[{"kid":"k2"},{"kid":"k2"}]}'];
    }

    // --- configuration

    /** @return iterable<string, array{Closure}> */
    public static function refusedSettings(): iterable
    {
        $fetch = static fn (): string => '';
        $cache = self::memoryCache();
        $keys = new JwksCache($fetch, $cache, 'k', 60, 0);
        $digest = \str_repeat('a', 64);

        yield 'skew negative' => [static fn () => new IdTokenVerifier($keys, -1)];
        yield 'skew too wide' => [static fn () => new IdTokenVerifier($keys, IdTokenVerifier::MAX_SKEW + 1)];
        yield 'token limit zero' => [static fn () => new IdTokenVerifier($keys, maxBytes: 0)];
        yield 'no cache key' => [static fn () => new JwksCache($fetch, $cache, '', 60, 0)];
        yield 'ttl zero' => [static fn () => new JwksCache($fetch, $cache, 'k', 0, 0)];
        yield 'ttl too long' => [static fn () => new JwksCache($fetch, $cache, 'k', JwksCache::MAX_TTL + 1, 0)];
        yield 'cool-down negative' => [static fn () => new JwksCache($fetch, $cache, 'k', 60, -1)];
        yield 'document limit zero' => [static fn () => new JwksCache($fetch, $cache, 'k', 60, 0, null, 0)];
        yield 'empty issuer' => [static fn () => IdTokenExpectation::withNonce('', 'a', 'n')];
        yield 'empty audience' => [static fn () => IdTokenExpectation::withNonce('i', '', 'n')];
        yield 'empty nonce' => [static fn () => IdTokenExpectation::withNonce('i', 'a', '')];
        yield 'digest in upper case' => [static fn () => IdTokenExpectation::withNonceHash('i', 'a', \strtoupper($digest))];
        yield 'digest with a new line' => [static fn () => IdTokenExpectation::withNonceHash('i', 'a', $digest . "\n")];
        yield 'empty exact claim' => [static fn () => IdTokenExpectation::withNonce('i', 'a', 'n', ['tid' => ''])];
        yield 'empty placeholder' => [static fn () => IdTokenExpectation::withNonce('i', 'a', 'n', keyIssuerPlaceholders: ['' => 'v'])];
        yield 'placeholder list' => [static fn () => IdTokenExpectation::withNonce('i', 'a', 'n', keyIssuerPlaceholders: ['v'])];
        yield 'placeholder value a list' => [static fn () => IdTokenExpectation::withNonce('i', 'a', 'n', keyIssuerPlaceholders: ['{d}' => ['v']])];
        yield 'placeholder value a number' => [static fn () => IdTokenExpectation::withNonceHash('i', 'a', $digest, keyIssuerPlaceholders: ['{d}' => 1])];
        yield 'max age zero' => [static fn () => IdTokenExpectation::withNonce('i', 'a', 'n', maxAgeSeconds: 0)];
    }

    /** @return iterable<string, array{string, IdTokenRefusal}> A usable size gets as far as the signature */
    public static function modulusSizes(): iterable
    {
        $ones = static fn (int $bytes): string => \str_repeat("\xff", $bytes);

        yield '2047 bits' => ["\x7f" . $ones(255), IdTokenRefusal::BadKey];
        yield '2047 bits behind a zero byte' => ["\x00\x7f" . $ones(255), IdTokenRefusal::BadKey];
        yield '2048 bits' => [$ones(256), IdTokenRefusal::BadSignature];
        yield '16384 bits' => [$ones(2048), IdTokenRefusal::BadSignature];
        yield '16385 bits' => ["\x01" . $ones(2048), IdTokenRefusal::BadKey];
    }

    /** @return array<string, mixed> */
    private static function header(): array
    {
        return ['alg' => 'RS256', 'kid' => 'k1'];
    }

    /** @return array<string, mixed> */
    private static function claims(): array
    {
        return [
            'iss' => self::ISS,
            'aud' => self::AUD,
            'sub' => 'subject-1',
            'nonce' => self::NONCE,
            'iat' => self::NOW - 5,
            'nbf' => self::NOW - 5,
            'exp' => self::NOW + 3600,
        ];
    }

    /** @param array<string, mixed> $header */
    private static function sign(array $header, string $payload, string $signer = 'k1'): string
    {
        $input = self::segment($header) . '.' . StateSigner::b64url($payload);
        \openssl_sign($input, $signature, self::pair($signer), OPENSSL_ALGO_SHA256);

        return $input . '.' . StateSigner::b64url($signature);
    }

    /** @param array<mixed> $value */
    private static function segment(array $value): string
    {
        return StateSigner::b64url((string) \json_encode($value, JSON_UNESCAPED_SLASHES));
    }

    private static function pair(string $name): OpenSSLAsymmetricKey
    {
        return self::$pairs[$name] ??= \openssl_pkey_new([
            'private_key_bits' => $name === 'short' ? 1024 : 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]) ?: throw new RuntimeException('openssl_pkey_new failed');
    }

    /** @return array<string, string> */
    private static function jwk(string $name, ?string $kid = null): array
    {
        $rsa = \openssl_pkey_get_details(self::pair($name))['rsa'];

        return ['kty' => 'RSA', 'use' => 'sig', 'kid' => $kid ?? $name, 'n' => StateSigner::b64url($rsa['n']), 'e' => StateSigner::b64url($rsa['e'])];
    }

    /** @param list<array<string, mixed>> $keys */
    private static function jwks(array $keys): string
    {
        return (string) \json_encode(['keys' => $keys], JSON_UNESCAPED_SLASHES);
    }

    private static function memoryCache(): CacheInterface
    {
        return new class() implements CacheInterface {
            /** @var array<string, mixed> */
            public array $items = [];

            /** @var array<string, mixed> */
            public array $ttls = [];

            public function get(string $key, mixed $default = null): mixed
            {
                return $this->items[$key] ?? $default;
            }

            public function set(string $key, mixed $value, null|int|DateInterval $ttl = null): bool
            {
                $this->items[$key] = $value;
                $this->ttls[$key] = $ttl;

                return true;
            }

            public function delete(string $key): bool
            {
                unset($this->items[$key]);

                return true;
            }

            public function clear(): bool
            {
                $this->items = [];

                return true;
            }

            public function getMultiple(iterable $keys, mixed $default = null): iterable
            {
                return [];
            }

            public function setMultiple(iterable $values, null|int|DateInterval $ttl = null): bool
            {
                return false;
            }

            public function deleteMultiple(iterable $keys): bool
            {
                return false;
            }

            public function has(string $key): bool
            {
                return isset($this->items[$key]);
            }
        };
    }

    // --- the good token

    public function testValidTokenReturnsItsClaims(): void
    {
        $claims = $this->verifier()->verify($this->token(), $this->expectation());

        self::assertSame(self::claims(), $claims);
        self::assertSame(1, $this->fetches);
        self::assertSame(self::TTL, $this->cache->ttls['jwks.test']);
        self::assertSame(['keys' => $this->served, 'fetched_at' => self::NOW], $this->cache->items['jwks.test']);
    }

    public function testNonceMayBeExpectedAsItsDigest(): void
    {
        $expected = IdTokenExpectation::withNonceHash(self::ISS, self::AUD, \hash('sha256', self::NONCE));

        self::assertSame(self::AUD, $this->verifier()->verify($this->token(), $expected)['aud']);
    }

    public function testRefusalIsAnOAuthExceptionThatCarriesNothingFromTheToken(): void
    {
        $e = $this->refusal($this->token(claims: ['aud' => 'canary-aud']));

        self::assertInstanceOf(OAuthException::class, $e);
        self::assertSame('id_token refused: aud_mismatch.', $e->getMessage());
        self::assertNull($e->claim);
    }

    #[DataProvider('malformedTokens')]
    public function testMalformedTokenIsRefusedBeforeAnyFetch(string $token): void
    {
        self::assertSame(IdTokenRefusal::Malformed, $this->refusal($token)->reason);
        self::assertSame(0, $this->fetches);
    }

    public function testOversizeTokenIsRefused(): void
    {
        $token = $this->token();

        self::assertSame(self::AUD, $this->verifier(maxBytes: \strlen($token))->verify($token, $this->expectation())['aud']);
        self::assertSame(IdTokenRefusal::Malformed, $this->refusal($token, verifier: $this->verifier(maxBytes: \strlen($token) - 1))->reason);
    }

    #[DataProvider('payloadsThatAreNoObject')]
    public function testSignedPayloadThatIsNoJsonObjectIsMalformed(string $payload): void
    {
        self::assertSame(IdTokenRefusal::Malformed, $this->refusal(self::sign(self::header(), $payload))->reason);
    }

    /** @param array<string, mixed> $header */
    #[DataProvider('refusedAlgorithms')]
    public function testOnlyRs256IsAccepted(array $header): void
    {
        self::assertSame(IdTokenRefusal::BadAlg, $this->refusal($this->token(header: $header))->reason);
        self::assertSame(0, $this->fetches, 'the algorithm is judged before any key is looked at');
    }

    public function testAlgNoneWithoutASignatureIsRefused(): void
    {
        $token = self::segment(['alg' => 'none', 'kid' => 'k1']) . '.' . self::segment(self::claims()) . '.';

        self::assertSame(IdTokenRefusal::BadAlg, $this->refusal($token)->reason);
    }

    public function testHs256SignedWithThePublicKeyAsSecretIsRefused(): void
    {
        $public = \openssl_pkey_get_details(self::pair('k1'))['key'];
        $input = self::segment(['alg' => 'HS256', 'kid' => 'k1']) . '.' . self::segment(self::claims());
        $token = $input . '.' . StateSigner::b64url(\hash_hmac('sha256', $input, $public, true));

        self::assertSame(IdTokenRefusal::BadAlg, $this->refusal($token)->reason);

        // Relabelled RS256, the HMAC is simply not an RSA signature.
        $input = self::segment(self::header()) . '.' . self::segment(self::claims());
        $token = $input . '.' . StateSigner::b64url(\hash_hmac('sha256', $input, $public, true));

        self::assertSame(IdTokenRefusal::BadSignature, $this->refusal($token)->reason);
    }

    public function testCritAndAMissingKidAreRefused(): void
    {
        foreach ([['crit' => ['exp']], ['crit' => []], ['kid' => null], ['kid' => ''], ['kid' => 7]] as $header) {
            self::assertSame(IdTokenRefusal::Malformed, $this->refusal($this->token(header: $header))->reason, \json_encode($header));
        }

        self::assertSame(0, $this->fetches);
    }

    // --- signature

    public function testSignatureByAnotherKeyUnderAKnownKidIsRefused(): void
    {
        self::assertSame(IdTokenRefusal::BadSignature, $this->refusal($this->token(signer: 'attacker'))->reason);
    }

    public function testEmptySignatureIsRefused(): void
    {
        [$h, $p] = \explode('.', $this->token());

        self::assertSame(IdTokenRefusal::BadSignature, $this->refusal($h . '.' . $p . '.')->reason);
    }

    public function testTamperedPayloadIsRefused(): void
    {
        [$h, , $s] = \explode('.', $this->token());
        $token = $h . '.' . self::segment(['sub' => 'someone-else'] + self::claims()) . '.' . $s;

        self::assertSame(IdTokenRefusal::BadSignature, $this->refusal($token)->reason);
    }

    public function testTamperedHeaderIsRefused(): void
    {
        [, $p, $s] = \explode('.', $this->token());
        $token = self::segment(self::header() + ['typ' => 'at+jwt']) . '.' . $p . '.' . $s;

        self::assertSame(IdTokenRefusal::BadSignature, $this->refusal($token)->reason);
    }

    public function testKeysNamedByTheHeaderAreNeverRead(): void
    {
        $token = $this->token(
            header: ['jku' => 'https://keys.evil.test/jwks', 'x5u' => 'https://keys.evil.test/c', 'jwk' => self::jwk('attacker', 'k1')],
            signer: 'attacker',
        );

        self::assertSame(IdTokenRefusal::BadSignature, $this->refusal($token)->reason);
        self::assertSame(1, $this->fetches);
    }

    public function testNoClaimIsJudgedBeforeTheSignature(): void
    {
        $token = $this->token(claims: ['iss' => 'x', 'exp' => 1], signer: 'attacker');

        self::assertSame(IdTokenRefusal::BadSignature, $this->refusal($token)->reason);
    }

    /** @param array<string, mixed> $claims */
    #[DataProvider('refusedClaims')]
    public function testRefusedClaim(array $claims, IdTokenRefusal $reason): void
    {
        self::assertSame($reason, $this->refusal($this->token(claims: $claims))->reason);
    }

    public function testTimeEdgesAreInclusiveAndNbfAndIatMayBeAbsent(): void
    {
        foreach ([
            ['exp' => self::NOW - self::SKEW],
            ['nbf' => self::NOW + self::SKEW],
            ['iat' => self::NOW + self::SKEW],
            ['nbf' => null, 'iat' => null],
        ] as $claims) {
            self::assertSame(self::AUD, $this->verifier()->verify($this->token(claims: $claims), $this->expectation())['aud']);
        }
    }

    public function testExactClaimsOfTheCaller(): void
    {
        $expected = IdTokenExpectation::withNonce(self::ISS, self::AUD, self::NONCE, ['tid' => 'dir-1']);

        self::assertSame('dir-1', $this->verifier()->verify($this->token(claims: ['tid' => 'dir-1']), $expected)['tid']);

        foreach (['DIR-1', 'dir-2', null, ['dir-1'], true] as $tid) {
            $e = $this->refusal($this->token(claims: ['tid' => $tid]), $expected);

            self::assertSame(IdTokenRefusal::ClaimMismatch, $e->reason);
            self::assertSame('tid', $e->claim);
        }
    }

    public function testMaximumAgeRequiresARecentIat(): void
    {
        $expected = IdTokenExpectation::withNonce(self::ISS, self::AUD, self::NONCE, maxAgeSeconds: 600);
        $edge = self::NOW - 600 - self::SKEW;

        self::assertSame($edge, $this->verifier()->verify($this->token(claims: ['iat' => $edge]), $expected)['iat']);
        self::assertSame(IdTokenRefusal::Expired, $this->refusal($this->token(claims: ['iat' => $edge - 1]), $expected)->reason);
        self::assertSame(IdTokenRefusal::Expired, $this->refusal($this->token(claims: ['iat' => null]), $expected)->reason);
    }

    /** @param array<string, mixed> $override */
    #[DataProvider('unusableKeys')]
    public function testUnusableKeyIsRefused(array $override): void
    {
        $this->served = self::jwks([$override + self::jwk('k1')]);

        self::assertSame(IdTokenRefusal::BadKey, $this->refusal($this->token())->reason);
    }

    public function testShortKeyIsRefusedThoughItsSignatureIsGood(): void
    {
        $this->served = self::jwks([self::jwk('short', 'k1')]);

        self::assertSame(IdTokenRefusal::BadKey, $this->refusal($this->token(signer: 'short'))->reason);
    }

    #[DataProvider('modulusSizes')]
    public function testModulusSizeBounds(string $modulus, IdTokenRefusal $reason): void
    {
        $this->served = self::jwks([['n' => StateSigner::b64url($modulus)] + self::jwk('k1')]);

        self::assertSame($reason, $this->refusal($this->token())->reason);
    }

    public function testKeyMayOmitUseAndIssuerOrPublishAnIssuerTemplate(): void
    {
        $bare = self::jwk('k1');
        unset($bare['use']);
        $this->served = self::jwks([$bare]);
        self::assertSame(self::AUD, $this->verifier()->verify($this->token(), $this->expectation())['aud']);

        $this->cache->clear();
        $this->served = self::jwks([['alg' => 'RS256', 'issuer' => 'https://id.example.test/{dir}/v2'] + self::jwk('k1')]);
        $expected = IdTokenExpectation::withNonce(self::ISS, self::AUD, self::NONCE, keyIssuerPlaceholders: ['{dir}' => 'dir-1']);
        self::assertSame(self::AUD, $this->verifier()->verify($this->token(), $expected)['aud']);

        // Without the replacement the template is not the issuer.
        self::assertSame(IdTokenRefusal::BadKey, $this->refusal($this->token())->reason);
    }

    public function testWrongKidIsRefused(): void
    {
        $token = $this->token(header: ['kid' => 'k9']);

        self::assertSame(IdTokenRefusal::UnknownKey, $this->refusal($token)->reason);
        self::assertSame(1, $this->fetches, 'a first fetch is not followed by a second one');
    }

    public function testKidSelectsTheKeyOfASetAndKeysWithoutOneAreSkipped(): void
    {
        $nameless = self::jwk('attacker');
        unset($nameless['kid']);
        $this->served = self::jwks([$nameless, self::jwk('k1'), self::jwk('k2')]);

        self::assertSame(self::AUD, $this->verifier()->verify($this->token(header: ['kid' => 'k2'], signer: 'k2'), $this->expectation())['aud']);
        self::assertSame(IdTokenRefusal::BadSignature, $this->refusal($this->token(header: ['kid' => 'k2'], signer: 'k1'))->reason);
    }

    // --- cache and rotation

    public function testKeysAreCachedUntilTheTtl(): void
    {
        $this->cached([self::jwk('k1')], age: self::TTL - 1);
        $this->served = null;

        self::assertSame(self::AUD, $this->verifier()->verify($this->token(), $this->expectation())['aud']);
        self::assertSame(0, $this->fetches);
    }

    #[DataProvider('staleAges')]
    public function testStaleKeysAreFetchedAgainAndNeverUsedWhenThatFails(int $age): void
    {
        $this->cached([self::jwk('k1')], $age);
        self::assertSame(self::AUD, $this->verifier()->verify($this->token(), $this->expectation())['aud']);
        self::assertSame(1, $this->fetches);

        $this->cached([self::jwk('k1')], $age);
        $this->served = null;
        self::assertSame(IdTokenRefusal::KeysUnavailable, $this->refusal($this->token())->reason);
    }

    public function testWithdrawnKeyIsRefusedOnceTheTtlEnds(): void
    {
        $this->cached([self::jwk('k1')], age: self::TTL);
        $this->served = self::jwks([self::jwk('k2')]);

        self::assertSame(IdTokenRefusal::UnknownKey, $this->refusal($this->token())->reason);
        self::assertSame(1, $this->fetches);
    }

    public function testKeyRotationIsFoundByOneRefetchAfterTheCoolDown(): void
    {
        $this->cached([self::jwk('k1')], age: self::COOLDOWN - 1);
        $this->served = self::jwks([self::jwk('k1'), self::jwk('k2')]);
        $token = $this->token(header: ['kid' => 'k2'], signer: 'k2');

        self::assertSame(IdTokenRefusal::UnknownKey, $this->refusal($token)->reason);
        self::assertSame(0, $this->fetches);

        ++$this->now;
        self::assertSame(self::AUD, $this->verifier()->verify($token, $this->expectation())['aud']);
        self::assertSame(1, $this->fetches);
        self::assertSame($this->now, $this->cache->items['jwks.test']['fetched_at']);
    }

    public function testUnknownKidDoesNotRefetchAgainInsideTheCoolDown(): void
    {
        $this->cached([self::jwk('k1')], age: self::COOLDOWN);
        $token = $this->token(header: ['kid' => 'k9']);

        self::assertSame(IdTokenRefusal::UnknownKey, $this->refusal($token)->reason);
        self::assertSame(IdTokenRefusal::UnknownKey, $this->refusal($token)->reason);
        self::assertSame(1, $this->fetches);
    }

    #[DataProvider('unusableDocuments')]
    public function testUnusableDocumentIsRefusedAndReplacesNothing(?string $document): void
    {
        $this->cached([self::jwk('k1')], age: self::COOLDOWN);
        $before = $this->cache->items['jwks.test'];
        $this->served = $document;

        $e = $this->refusal($this->token(header: ['kid' => 'k2']));

        self::assertSame(IdTokenRefusal::KeysUnavailable, $e->reason);
        self::assertSame($before, $this->cache->items['jwks.test']);
        self::assertSame($document === null, $e->getPrevious() instanceof RuntimeException);
    }

    public function testFetcherThatThrowsAnErrorIsRefused(): void
    {
        $error = new Error('fetcher bug');
        $keys = new JwksCache(static fn () => throw $error, $this->cache, 'jwks.test', self::TTL, self::COOLDOWN);

        $e = $this->refusal($this->token(), verifier: new IdTokenVerifier($keys));

        self::assertSame(IdTokenRefusal::KeysUnavailable, $e->reason);
        self::assertSame($error, $e->getPrevious());
    }

    public function testFetcherThatReturnsNoStringIsRefused(): void
    {
        $keys = new JwksCache(static fn () => ['keys' => []], $this->cache, 'jwks.test', self::TTL, self::COOLDOWN);

        self::assertSame(IdTokenRefusal::KeysUnavailable, $this->refusal($this->token(), verifier: new IdTokenVerifier($keys))->reason);
    }

    public function testOversizeDocumentIsRefused(): void
    {
        $length = \strlen((string) $this->served);

        self::assertSame('k1', $this->keys($length)->key('k1')['kid']);
        $this->cache->clear();

        $this->expectException(IdTokenException::class);
        $this->expectExceptionMessage('keys_unavailable');
        $this->keys($length - 1)->key('k1');
    }

    public function testBrokenCacheEntryIsFetchedAgain(): void
    {
        foreach (['text', ['keys' => 'x', 'fetched_at' => self::NOW], ['keys' => 5, 'fetched_at' => self::NOW], ['keys' => $this->served]] as $entry) {
            $this->cache->items['jwks.test'] = $entry;

            self::assertSame(self::AUD, $this->verifier()->verify($this->token(), $this->expectation())['aud']);
        }

        self::assertSame(4, $this->fetches);
    }

    #[DataProvider('refusedSettings')]
    public function testRefusedSetting(Closure $build): void
    {
        $this->expectException(InvalidArgumentException::class);
        $build();
    }

    // --- helpers

    private function keys(int $maxBytes = JwksCache::DEFAULT_MAX_BYTES): JwksCache
    {
        $fetch = function (): string {
            ++$this->fetches;

            return $this->served ?? throw new RuntimeException('provider down');
        };

        return new JwksCache($fetch, $this->cache, 'jwks.test', self::TTL, self::COOLDOWN, fn (): int => $this->now, $maxBytes);
    }

    private function verifier(int $maxBytes = IdTokenVerifier::DEFAULT_MAX_BYTES): IdTokenVerifier
    {
        return new IdTokenVerifier($this->keys(), self::SKEW, fn (): int => $this->now, $maxBytes);
    }

    private function expectation(): IdTokenExpectation
    {
        return IdTokenExpectation::withNonce(self::ISS, self::AUD, self::NONCE);
    }

    private function refusal(string $token, ?IdTokenExpectation $expected = null, ?IdTokenVerifier $verifier = null): IdTokenException
    {
        try {
            ($verifier ?? $this->verifier())->verify($token, $expected ?? $this->expectation());
        } catch (IdTokenException $e) {
            return $e;
        }

        self::fail('The token was accepted.');
    }

    /** @param list<array<string, mixed>> $keys */
    private function cached(array $keys, int $age): void
    {
        $this->cache->items['jwks.test'] = ['keys' => self::jwks($keys), 'fetched_at' => $this->now - $age];
    }

    /**
     * A token of the good shape with the given changes; a null value removes the member.
     *
     * @param array<string, mixed> $claims
     * @param array<string, mixed> $header
     */
    private function token(array $claims = [], array $header = [], string $signer = 'k1'): string
    {
        $present = static fn (mixed $value): bool => $value !== null;

        return self::sign(
            \array_filter(\array_merge(self::header(), $header), $present),
            (string) \json_encode(\array_filter(\array_merge(self::claims(), $claims), $present), JSON_UNESCAPED_SLASHES),
            $signer,
        );
    }
}
