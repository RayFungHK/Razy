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
use InvalidArgumentException;
use Razy\ArchiveSafety;
use SensitiveParameter;

/**
 * How HttpClient moves a response: whether redirects are followed and where they
 * may lead, where the body goes, and how large it may be.
 */
trait ControlsTransfer
{
    private bool $followRedirects = true;

    private ?int $maxResponseBytes = null;

    /**
     * Do not follow redirects: a 3xx comes back as the response and nothing is
     * sent to its Location. Use it when the request carries a secret, or when
     * only the configured URL may answer (token exchange, key set fetch).
     *
     * `HttpResponse::throw()` lets a 3xx through: check `successful()`.
     */
    public function withoutRedirects(): static
    {
        $this->followRedirects = false;

        return $this;
    }

    /**
     * Follow redirects, at most MAX_REDIRECTS (default). Without the
     * insecure-transport opt-in they must stay on HTTPS.
     */
    public function withRedirects(): static
    {
        $this->followRedirects = true;

        return $this;
    }

    public function getFollowRedirects(): bool
    {
        return $this->followRedirects;
    }

    /**
     * Abort the transfer when the response body is larger than $bytes, with an
     * HttpResponseTooLargeException. A body of exactly $bytes passes.
     *
     * The count is of the bytes delivered to the client, after any content
     * decoding. Response headers are not counted (unless CURLOPT_HEADER puts them
     * in the body), nor are bodies cURL discards: a followed redirect, an answered
     * authentication challenge. With a sink, one attempt writes at most $bytes to it;
     * retries reuse a caller's stream resource, which can then hold more.
     *
     * While a limit is set it owns the write path: a CURLOPT_FILE or
     * CURLOPT_WRITEFUNCTION set by the caller is replaced.
     *
     * @param int|null $bytes At least 1, or null for no limit (default)
     *
     * @throws InvalidArgumentException when $bytes is below 1
     */
    public function maxResponseBytes(?int $bytes): static
    {
        if ($bytes !== null && $bytes < 1) {
            throw new InvalidArgumentException('The response size limit must be at least 1 byte, or null for no limit.');
        }

        $this->maxResponseBytes = $bytes;

        return $this;
    }

    public function getMaxResponseBytes(): ?int
    {
        return $this->maxResponseBytes;
    }

    /**
     * The opt-in for plain HTTP: this client's flag or the environment.
     * PackageManager::$allowInsecureTransport is not read here.
     */
    private function permitsInsecureTransport(): bool
    {
        return $this->allowInsecureTransport || ArchiveSafety::insecureTransportOptIn();
    }

    /**
     * @throws HttpTransportException when a failed transfer stopped at a redirect off HTTPS
     */
    private function throwIfRedirectRefused(CurlHandle $ch, string $method, #[SensitiveParameter] string $url): void
    {
        if (!$this->permitsInsecureTransport() && RedirectPolicy::refused($ch)) {
            throw new HttpTransportException(
                \sprintf('Insecure redirect refused (HTTPS required) for %s %s', \strtoupper($method), LogTarget::host($url))
                . ' — allowInsecureTransport(true) / RAZY_ALLOW_INSECURE_TRANSPORT=1 only for a trusted local mirror.',
                \curl_errno($ch),
            );
        }
    }

    private function applyRedirectPolicy(CurlHandle $ch): void
    {
        \curl_setopt($ch, CURLOPT_FOLLOWLOCATION, $this->followRedirects);
        \curl_setopt($ch, CURLOPT_MAXREDIRS, self::MAX_REDIRECTS);
    }

    /**
     * Stream the response into a path or a resource instead of buffering it.
     *
     * @return array{0: resource, 1: bool} The handle, and whether it was opened here
     *
     * @throws HttpTransportException when the path cannot be opened
     */
    private function openSink(CurlHandle $ch, #[SensitiveParameter] mixed $sink, string $method, #[SensitiveParameter] string $url): array
    {
        $opened = !\is_resource($sink);
        $handle = $opened ? @\fopen((string) $sink, 'wb') : $sink;

        if ($handle === false) {
            // The sink is not named: a file name is often built from the URL.
            throw new HttpTransportException(\sprintf('Cannot open download sink for %s %s', \strtoupper($method), LogTarget::host($url)));
        }

        \curl_setopt($ch, CURLOPT_RETURNTRANSFER, false);
        \curl_setopt($ch, CURLOPT_FILE, $handle);

        return [$handle, $opened];
    }

    /**
     * Must run after the custom cURL options and the beforeSending() callback,
     * so that an option set there does not undo a restriction the caller asked for.
     * A cURL callback that calls curl_setopt() during the transfer still can.
     *
     * @param resource|null $sink
     */
    private function enforceTransferLimits(CurlHandle $ch, mixed $sink): ?BoundedBodyWriter
    {
        if (!$this->permitsInsecureTransport()) {
            // The start URL too: cURL reads a URL without a scheme, and `http:///host`, as plain HTTP.
            \curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTPS);
            \curl_setopt($ch, CURLOPT_REDIR_PROTOCOLS, CURLPROTO_HTTPS);
        }

        if (!$this->followRedirects) {
            \curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
        }

        if ($this->maxResponseBytes === null) {
            return null;
        }

        $writer = new BoundedBodyWriter($this->maxResponseBytes, $sink);
        \curl_setopt($ch, CURLOPT_WRITEFUNCTION, $writer);

        return $writer;
    }
}
