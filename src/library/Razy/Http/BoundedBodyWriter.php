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

use CurlHandle;
use SensitiveParameter;

/**
 * The cURL write callback behind HttpClient::maxResponseBytes(). It refuses the
 * chunk that would pass the limit, which makes cURL abort the transfer.
 *
 * @internal
 */
final class BoundedBodyWriter
{
    private string $body = '';

    private int $received = 0;

    private bool $exceeded = false;

    /**
     * @param int $limit Largest body accepted, in bytes
     * @param resource|null $sink Where the body goes; null buffers it
     */
    public function __construct(
        private readonly int $limit,
        private readonly mixed $sink = null,
    ) {
    }

    /**
     * @return int Bytes taken; anything short of the chunk length aborts the transfer
     */
    public function __invoke(CurlHandle $ch, string $chunk): int
    {
        $length = \strlen($chunk);

        if ($length > $this->limit - $this->received) {
            $this->exceeded = true;

            return 0;
        }

        $this->received += $length;

        if ($this->sink === null) {
            $this->body .= $chunk;

            return $length;
        }

        return (int) @\fwrite($this->sink, $chunk);
    }

    public function exceeded(): bool
    {
        return $this->exceeded;
    }

    /**
     * The buffered body ('' when a sink took it).
     */
    public function body(): string
    {
        return $this->body;
    }

    public function tooLarge(string $method, #[SensitiveParameter] string $url, int $curlErrno): HttpResponseTooLargeException
    {
        return new HttpResponseTooLargeException(
            \sprintf('Response body for %s %s exceeds the limit of %d bytes', \strtoupper($method), LogTarget::host($url), $this->limit),
            $this->limit,
            $curlErrno,
        );
    }
}
