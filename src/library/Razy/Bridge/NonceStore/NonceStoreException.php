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

namespace Razy\Bridge\NonceStore;

use RuntimeException;

/**
 * R1: a nonce store could not say whether a nonce was used. The bridge fails
 * closed: the request is refused (503), never run unchecked.
 */
final class NonceStoreException extends RuntimeException
{
}
