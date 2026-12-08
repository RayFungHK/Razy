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

namespace Razy\Http;

/**
 * The transfer was aborted because the response body passed the limit set with
 * HttpClient::maxResponseBytes(). There is no usable response, so it is a
 * transport failure and an existing `catch (HttpTransportException)` sees it.
 */
class HttpResponseTooLargeException extends HttpTransportException
{
    public function __construct(
        string $message,
        private readonly int $limit,
        int $curlErrno = 0,
    ) {
        parent::__construct($message, $curlErrno);
    }

    /**
     * The limit that was passed, in bytes.
     */
    public function getLimit(): int
    {
        return $this->limit;
    }
}
