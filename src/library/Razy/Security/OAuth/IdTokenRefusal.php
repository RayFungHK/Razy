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

/**
 * Why `IdTokenVerifier` refused a token. The list is closed; the values are
 * stable and safe to log (none of them holds anything from the token).
 */
enum IdTokenRefusal: string
{
    /** Not a compact JWS the verifier reads: size, segments, base64url, JSON, `crit`, no `kid` */
    case Malformed = 'malformed';

    /** `alg` is anything but the string `RS256` (`none`, HS*, PS*, missing, ...) */
    case BadAlg = 'bad_alg';

    /** No key of the set carries the token's `kid` */
    case UnknownKey = 'unknown_key';

    /** The key set could not be fetched or is not a usable JWKS document */
    case KeysUnavailable = 'keys_unavailable';

    /** The named key may not verify this token: type, use, alg, size, exponent or issuer */
    case BadKey = 'bad_key';

    case BadSignature = 'bad_signature';

    case IssuerMismatch = 'iss_mismatch';

    case AudienceMismatch = 'aud_mismatch';

    /** One of the caller's exact claims differs; `IdTokenException::$claim` names it */
    case ClaimMismatch = 'claim_mismatch';

    case NonceMismatch = 'nonce_mismatch';

    /** `exp` is past or not an integer, or the token is older than the caller's maximum age */
    case Expired = 'expired';

    /** `nbf` or `iat` lies in the future or is not an integer */
    case NotYetValid = 'not_yet_valid';
}
