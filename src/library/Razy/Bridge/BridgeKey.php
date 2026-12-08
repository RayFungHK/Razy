<?php

/**
 * This file is part of Razy.
 *
 * (c) Ray Fung <hello@rayfung.hk>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

declare(strict_types=1);

namespace Razy\Bridge;

use LogicException;
use Razy\Exception\ConfigurationException;
use SensitiveParameter;
use WeakMap;

/**
 * R1: one signing key of the HTTP bridge (docs/bridge-http.md).
 *
 * A key is an identity: its `source` is the caller name the module gate
 * `__onBridgeCall($source, $command)` sees (never a value from the request), and
 * its allow-list names every `module:command` it may call (`module:*` for all of
 * one module's bridge commands). An empty allow-list reaches nothing.
 *
 * The secret is not a property: it sits in a private map keyed by the key
 * object, so var_dump, print_r, var_export, (array) casts, json_encode and
 * exception messages never show it. A key cannot be serialized, unserialized or
 * cloned, and only {@see mac()} reads the secret. Only its length is checked:
 * draw it from a random source.
 */
final class BridgeKey
{
    /** Key ids and sources: letters, digits and `._-@`, 1-64 characters */
    public const ID_PATTERN = '/^[A-Za-z0-9._@-]{1,64}$/D';

    /** Shortest secret accepted, in bytes (256 bits) */
    public const MIN_SECRET_BYTES = 32;

    /** @var WeakMap<self, string>|null key => secret, outside the object's properties */
    private static ?WeakMap $secrets = null;

    /** @var array<string, true> allow-list entry => true */
    private readonly array $allow;

    /**
     * @param string $id Key id the caller names in X-Razy-Bridge-Key
     * @param string $secret Shared HMAC secret, at least 32 bytes
     * @param string $source Caller name passed to __onBridgeCall()
     * @param array<array-key, mixed> $allow `module:command` / `module:*` strings
     *
     * @throws ConfigurationException On a bad id, source, short secret or allow-list entry
     */
    public function __construct(
        public readonly string $id,
        #[SensitiveParameter]
        string $secret,
        public readonly string $source,
        array $allow,
    ) {
        if (!\preg_match(self::ID_PATTERN, $id) || !\preg_match(self::ID_PATTERN, $source)) {
            throw new ConfigurationException('A bridge key id and source must be 1-64 characters of letters, digits and ._@-.');
        }
        if (\strlen($secret) < self::MIN_SECRET_BYTES) {
            throw new ConfigurationException('The secret of bridge key "' . $id . '" is shorter than ' . self::MIN_SECRET_BYTES . ' bytes.');
        }
        $entries = [];
        foreach ($allow as $entry) {
            if (!\is_string($entry) || !self::isAllowEntry($entry)) {
                throw new ConfigurationException('Bridge key "' . $id . '" has an allow-list entry that is not module:command or module:*.');
            }
            $entries[$entry] = true;
        }
        $this->allow = $entries;
        self::$secrets ??= new WeakMap();
        self::$secrets[$this] = $secret;
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['id' => $this->id, 'source' => $this->source, 'allow' => \array_keys($this->allow), 'secret' => '[redacted]'];
    }

    /**
     * @throws LogicException Always: a key holds a secret and is never serialized
     */
    public function __serialize(): array
    {
        throw new LogicException('A bridge key is not serializable.');
    }

    /**
     * @param array<mixed> $data
     *
     * @throws LogicException Always: a key is built only by its constructor
     */
    public function __unserialize(array $data): void
    {
        throw new LogicException('A bridge key is not serializable.');
    }

    /**
     * @throws LogicException Always: a copy would have no secret
     */
    public function __clone()
    {
        throw new LogicException('A bridge key cannot be cloned.');
    }

    /**
     * `<module code>:<command>` or `<module code>:*`, with the framework's module codes (HttpEndpoint::isModuleCode()).
     */
    private static function isAllowEntry(string $entry): bool
    {
        $colon = \strrpos($entry, ':');
        if ($colon === false) {
            return false;
        }
        $command = \substr($entry, $colon + 1);

        return HttpEndpoint::isModuleCode(\substr($entry, 0, $colon)) && ($command === '*' || \preg_match(HttpEndpoint::COMMAND_PATTERN, $command) === 1);
    }

    /**
     * Whether this key may call $command of $module.
     */
    public function allows(string $module, string $command): bool
    {
        return isset($this->allow[$module . ':' . $command]) || isset($this->allow[$module . ':*']);
    }

    /**
     * HMAC-SHA256 of $canonical under this key, lowercase hex.
     *
     * @internal HttpVerifier, HttpSigner and ResponseSignature only
     */
    public function mac(string $canonical): string
    {
        return \hash_hmac('sha256', $canonical, self::$secrets[$this] ?? throw new LogicException('This bridge key has no secret.'));
    }
}
