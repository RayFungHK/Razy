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
 *
 * Two reasons come after the command ran: `refused_by_command` (the handler threw a
 * {@see BridgeRefusal}; its kind is in `$kind` and its status is the kind's) and
 * `result_too_large` (the encoded answer is over the endpoint's response cap).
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

    /** R1b: the command threw a BridgeRefusal; `$kind` says which */
    public const REFUSED = 'refused_by_command';

    /** R1b: the command ran, but its encoded answer is over the response cap */
    public const RESULT_TOO_LARGE = 'result_too_large';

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
        self::REFUSED => [500, 'refused'],
        self::RESULT_TOO_LARGE => [500, 'result_too_large'],
    ];

    /**
     * @param string $reason One of the class constants
     * @param string $keyId The key the request named, when it named a known one ('' otherwise)
     * @param string $kind For `refused_by_command`: the BridgeRefusal kind ('' otherwise)
     */
    public function __construct(public readonly string $reason, public readonly string $keyId = '', public readonly string $kind = '')
    {
        parent::__construct('Bridge request refused: ' . (isset(self::PUBLIC[$reason]) ? $reason : 'unknown reason') . '.');
    }

    public function httpStatus(): int
    {
        if ($this->reason === self::REFUSED) {
            return BridgeRefusal::STATUS[$this->kind] ?? 500;
        }

        return self::PUBLIC[$this->reason][0] ?? 400;
    }

    public function publicError(): string
    {
        return self::PUBLIC[$this->reason][1] ?? 'malformed_request';
    }

    /**
     * The JSON answer: `{"ok": false, "error": <code>}`, plus `"kind"` for a refusal.
     *
     * @return array<string, mixed>
     */
    public function publicPayload(): array
    {
        $payload = ['ok' => false, 'error' => $this->publicError()];
        if ($this->reason === self::REFUSED && isset(BridgeRefusal::STATUS[$this->kind])) {
            $payload['kind'] = $this->kind;
        }

        return $payload;
    }
}
