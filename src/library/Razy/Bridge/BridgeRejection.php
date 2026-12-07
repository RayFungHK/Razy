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

use Razy\Exception\SecurityException;

/**
 * R1: why the HTTP bridge refused a request.
 *
 * The reason is one of the constants below and is safe to log: it never holds a
 * header value, a body, a key or a signature. The caller sees only the public
 * error of the reason ({@see publicError()}): every authentication failure
 * answers the same `unauthorized`, so a caller cannot tell an unknown key from a
 * bad signature, a stale timestamp or a replay.
 */
final class BridgeRejection extends SecurityException
{
    public const METHOD = 'method_not_allowed';

    public const MEDIA_TYPE = 'unsupported_media_type';

    public const TOO_LARGE = 'body_too_large';

    public const MALFORMED = 'malformed_request';

    public const UNKNOWN_KEY = 'unknown_key';

    public const SKEW = 'timestamp_out_of_window';

    public const SIGNATURE = 'bad_signature';

    public const REPLAY = 'nonce_reused';

    public const STORE = 'nonce_store_unavailable';

    public const BAD_BODY = 'bad_body';

    public const NOT_ALLOWED = 'command_not_allowed';

    public const DENIED = 'denied_by_module';

    public const UNKNOWN_COMMAND = 'unknown_command';

    /** @var array<string, array{0: int, 1: string}> reason => [HTTP status, public error] */
    private const PUBLIC = [
        self::METHOD => [405, 'method_not_allowed'],
        self::MEDIA_TYPE => [415, 'unsupported_media_type'],
        self::TOO_LARGE => [413, 'body_too_large'],
        self::MALFORMED => [400, 'malformed_request'],
        self::UNKNOWN_KEY => [401, 'unauthorized'],
        self::SKEW => [401, 'unauthorized'],
        self::SIGNATURE => [401, 'unauthorized'],
        self::REPLAY => [401, 'unauthorized'],
        self::STORE => [503, 'unavailable'],
        self::BAD_BODY => [400, 'bad_body'],
        self::NOT_ALLOWED => [403, 'forbidden'],
        self::DENIED => [403, 'forbidden'],
        self::UNKNOWN_COMMAND => [404, 'unknown_command'],
    ];

    /**
     * @param string $reason One of the class constants
     * @param string $keyId The key the request named, when it named a known one ('' otherwise)
     */
    public function __construct(public readonly string $reason, public readonly string $keyId = '')
    {
        parent::__construct('Bridge request refused: ' . (isset(self::PUBLIC[$reason]) ? $reason : 'unknown reason') . '.');
    }

    public function httpStatus(): int
    {
        return self::PUBLIC[$this->reason][0] ?? 400;
    }

    public function publicError(): string
    {
        return self::PUBLIC[$this->reason][1] ?? 'malformed_request';
    }
}
