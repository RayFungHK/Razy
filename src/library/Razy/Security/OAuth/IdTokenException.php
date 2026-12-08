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

namespace Razy\Security\OAuth;

use Razy\Exception\OAuthException;
use Throwable;

/**
 * A refused id_token. The message is fixed by the reason and carries nothing
 * from the token or the key set; a chained `$previous` (a fetcher's failure)
 * is for the server log only.
 */
final class IdTokenException extends OAuthException
{
    /**
     * @param string|null $claim The caller's claim name, for `ClaimMismatch` only
     */
    public function __construct(
        public readonly IdTokenRefusal $reason,
        public readonly ?string $claim = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct('id_token refused: ' . $reason->value . '.', 0, $previous);
    }
}
