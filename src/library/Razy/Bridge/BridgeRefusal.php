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
use Razy\Exception\ModuleException;
use Throwable;

/**
 * R1b: a bridge command refuses the call with a typed, non-leaky outcome.
 *
 * A handler (or `__onBridgeCall()`) throws it; the HTTP bridge answers
 * `{"ok": false, "error": "refused", "kind": "<kind>"}` with the kind's status
 * (docs/bridge-http.md). The kind list is closed. The message is fixed by the
 * kind and holds nothing the handler wrote; a chained `$previous` is for the
 * server's own error log only and never reaches the caller. There is no free-text
 * field: a string a handler builds could carry a secret, so none is offered.
 *
 * Any other exception from a handler is still an ordinary failure
 * (500 `command_failed`).
 */
final class BridgeRefusal extends ModuleException
{
    /** The thing the call names does not exist (404) */
    public const NOT_FOUND = 'not_found';

    /** The arguments are well-formed JSON but not acceptable to the command (422) */
    public const INVALID_INPUT = 'invalid_input';

    /** The command refuses this caller or this target (403) */
    public const FORBIDDEN = 'forbidden';

    /** The call conflicts with the current state (409) */
    public const CONFLICT = 'conflict';

    /** The input is larger than the command accepts (413) */
    public const TOO_LARGE = 'too_large';

    /** A dependency of the command is down: retry later, fail closed (503 with Retry-After) */
    public const UNAVAILABLE = 'unavailable';

    /** @var array<string, int> kind => HTTP status */
    public const STATUS = [
        self::NOT_FOUND => 404,
        self::INVALID_INPUT => 422,
        self::FORBIDDEN => 403,
        self::CONFLICT => 409,
        self::TOO_LARGE => 413,
        self::UNAVAILABLE => 503,
    ];

    /**
     * @param string $kind One of the class constants
     * @param Throwable|null $previous The cause, for the server log only
     *
     * @throws LogicException On a kind outside the closed list (the call then fails as `command_failed`)
     */
    public function __construct(public readonly string $kind, ?Throwable $previous = null)
    {
        if (!isset(self::STATUS[$kind])) {
            throw new LogicException('A bridge refusal kind must be one of: ' . \implode(', ', \array_keys(self::STATUS)) . '.');
        }
        parent::__construct('Bridge call refused: ' . $kind . '.', 0, $previous);
    }

    /**
     * @param array<mixed> $data
     *
     * @throws LogicException Always: a refusal is built only by its constructor, which checks the kind
     */
    public function __unserialize(array $data): void
    {
        throw new LogicException('A bridge refusal cannot be unserialized.');
    }

    public function httpStatus(): int
    {
        return self::STATUS[$this->kind];
    }
}
