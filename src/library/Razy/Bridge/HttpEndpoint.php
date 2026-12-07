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

use Closure;
use JsonException;
use Razy\BridgeSignature;
use Razy\Distributor\ModuleRegistry;
use Razy\Exception\ConfigurationException;
use Razy\Http\RequestBody;
use Razy\Http\RequestContext;
use Razy\Http\Response;
use Razy\Module;
use Razy\ModuleInfo;
use Throwable;

/**
 * R1: the HTTP transport of bridge commands (protocol: docs/bridge-http.md).
 *
 * A module mounts it with `$agent->serveBridgeHttp($endpoint)`; it then answers
 * every request to its path, before the route table, and nothing else. A call is
 * `POST <path>` with a JSON body `{"module", "command", "args"}` and the four
 * signature headers. After {@see HttpVerifier} accepts the signature and uses up
 * the nonce, the key's allow-list is checked, then the call runs through the same
 * door as the MCP bridge: `Module::executeBridgeChecked()`, which looks
 * the command up in the module's bridge registry and asks `__onBridgeCall()` with
 * the key's source. The answer is JSON: `{"ok": true, "data": …}` or
 * `{"ok": false, "error": "<code>"}`. Output a handler or its `__onError()`
 * prints is dropped, so an error page or trace never reaches the caller (unless
 * the handler itself closes the endpoint's output buffer: handlers are trusted
 * code). The dist starts no PHP session for the endpoint's path.
 */
final class HttpEndpoint
{
    public const DEFAULT_PATH = '/_razy/bridge';

    public const DEFAULT_MAX_BODY = 1_048_576;

    public const MAX_BODY_LIMIT = 16_777_216;

    /** A command name, as addBridgeCommand() accepts it */
    public const COMMAND_PATTERN = '/^[a-z]\w*$/Di';

    private const BODY_KEYS = ['module' => true, 'command' => true, 'args' => true];

    private const JSON_DEPTH = 64;

    /**
     * @param HttpVerifier $verifier Keys, nonce store and clock skew
     * @param string $path Dist-relative path the endpoint answers
     * @param int $maxBodyBytes Largest body accepted (1 byte - 16 MiB)
     * @param Closure(BridgeRejection): void|null $onReject Told why a request was refused (log it; it holds no secret)
     *
     * @throws ConfigurationException On a bad path or body limit
     */
    public function __construct(
        private readonly HttpVerifier $verifier,
        private readonly string $path = self::DEFAULT_PATH,
        private readonly int $maxBodyBytes = self::DEFAULT_MAX_BODY,
        private readonly ?Closure $onReject = null,
    ) {
        if (!\preg_match('/^(\/[A-Za-z0-9_-][A-Za-z0-9._-]*)+$/D', $path)) {
            throw new ConfigurationException('The bridge endpoint path must look like /segment/segment (no dot segments).');
        }
        if ($maxBodyBytes < 1 || $maxBodyBytes > self::MAX_BODY_LIMIT) {
            throw new ConfigurationException('The bridge body limit must be 1-' . self::MAX_BODY_LIMIT . ' bytes.');
        }
    }

    /**
     * A module code as the framework accepts it (ModuleInfo::REGEX_MODULE_CODE), with no trailing newline.
     */
    public static function isModuleCode(string $code): bool
    {
        return \preg_match(ModuleInfo::REGEX_MODULE_CODE . 'D', $code) === 1;
    }

    /**
     * @return array{0: string, 1: string, 2: array<array-key, mixed>} module, command, args
     *
     * @throws BridgeRejection When the body is not {"module", "command", "args"?} with valid names
     */
    private static function parseBody(string $body, string $keyId): array
    {
        try {
            $data = \json_decode($body, true, self::JSON_DEPTH, \JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new BridgeRejection(BridgeRejection::BAD_BODY, $keyId);
        }
        $valid = \is_array($data)
            && \array_diff_key($data, self::BODY_KEYS) === []
            && \is_string($data['module'] ?? null) && self::isModuleCode($data['module'])
            && \is_string($data['command'] ?? null) && \preg_match(self::COMMAND_PATTERN, $data['command'])
            && \is_array($data['args'] ?? []);
        if (!$valid) {
            throw new BridgeRejection(BridgeRejection::BAD_BODY, $keyId);
        }

        return [$data['module'], $data['command'], $data['args'] ?? []];
    }

    /**
     * The in-process envelope Module::executeBridgeChecked() demands when RAZY_BRIDGE_SECRET
     * is set, signed here as the MCP bridge does: the HTTP signature was already verified.
     *
     * @param array<array-key, mixed> $args
     *
     * @return array<string, mixed>
     */
    private static function innerMeta(string $source, string $module, string $command, array $args): array
    {
        if (!BridgeSignature::isEnabled()) {
            return [];
        }
        $envelope = BridgeSignature::signedPayload(BridgeSignature::secretFromEnv(), $source, $module, $command, $args);

        return ['ts' => $envelope['ts'], 'nonce' => $envelope['nonce'], 'sig' => $envelope['sig']];
    }

    /**
     * @param array<string, mixed> $payload
     */
    private static function json(int $status, array $payload): Response
    {
        try {
            $body = \json_encode($payload, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR);
        } catch (Throwable $e) {
            // not encodable, or a result's jsonSerialize() threw: the answer stays the bridge's own JSON
            [$status, $body] = [500, $e instanceof JsonException ? '{"ok":false,"error":"unencodable_result"}' : '{"ok":false,"error":"command_failed"}'];
        }

        return new Response($status, $body, [
            'Content-Type' => 'application/json; charset=UTF-8',
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Content-Type and the bridge headers of the live request.
     *
     * @return array<string, string>
     */
    private static function serverHeaders(): array
    {
        $headers = ['Content-Type' => (string) ($_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? '')];
        foreach ([HttpVerifier::HEADER_KEY, HttpVerifier::HEADER_TIMESTAMP, HttpVerifier::HEADER_NONCE, HttpVerifier::HEADER_SIGNATURE] as $name) {
            $server = 'HTTP_' . \strtoupper(\str_replace('-', '_', $name));
            if (isset($_SERVER[$server]) && \is_string($_SERVER[$server])) {
                $headers[$name] = $_SERVER[$server];
            }
        }

        return $headers;
    }

    /**
     * The dist-relative path this endpoint answers.
     */
    public function path(): string
    {
        return $this->path;
    }

    /**
     * The request resolver that answers this endpoint's path (null for any other path).
     *
     * @internal Module::serveBridgeHttp()
     *
     * @return Closure(RequestContext): ?Response
     */
    public function resolver(ModuleRegistry $registry): Closure
    {
        return function (RequestContext $request) use ($registry): ?Response {
            if ($request->path !== $this->path && $request->path !== $this->path . '/') {
                return null;
            }

            return $this->handle(
                $request->method,
                (string) ($_SERVER['REQUEST_URI'] ?? ''),
                self::serverHeaders(),
                RequestBody::rawUpTo($this->maxBodyBytes),
                static fn (string $code): ?Module => $registry->getLoadedModule($code),
            );
        };
    }

    /**
     * Answer one bridge request.
     *
     * @param string $method Upper-case request method
     * @param string $target Request target as sent (path and query string)
     * @param array<string, string> $headers Content-Type and the four bridge headers, by canonical name
     * @param string $body Raw body (at most $maxBodyBytes + 1 bytes are needed)
     * @param Closure(string): ?Module $findModule Loaded module by code
     */
    public function handle(string $method, string $target, array $headers, string $body, Closure $findModule): Response
    {
        try {
            $this->checkEnvelope($method, $target, $headers, $body);
            $key = $this->verifier->verify($method, $target, $headers, $body);
            [$module, $command, $args] = self::parseBody($body, $key->id);
            if (!$key->allows($module, $command)) {
                throw new BridgeRejection(BridgeRejection::NOT_ALLOWED, $key->id);
            }

            return $this->dispatch($key, $module, $command, $args, $findModule);
        } catch (BridgeRejection $rejection) {
            if ($this->onReject !== null) {
                ($this->onReject)($rejection);
            }

            return self::json($rejection->httpStatus(), ['ok' => false, 'error' => $rejection->publicError()]);
        }
    }

    /**
     * Method, query string, media type and size: checked before any signature work.
     *
     * @param array<string, string> $headers
     *
     * @throws BridgeRejection
     */
    private function checkEnvelope(string $method, string $target, array $headers, string $body): void
    {
        if ($method !== 'POST') {
            throw new BridgeRejection(BridgeRejection::METHOD);
        }
        if (\str_contains($target, '?') || \str_contains($target, '#')) {
            throw new BridgeRejection(BridgeRejection::MALFORMED);
        }
        $type = \is_string($headers['Content-Type'] ?? null) ? \strtolower(\trim(\explode(';', $headers['Content-Type'], 2)[0])) : '';
        if ($type !== 'application/json') {
            throw new BridgeRejection(BridgeRejection::MEDIA_TYPE);
        }
        if (\strlen($body) > $this->maxBodyBytes) {
            throw new BridgeRejection(BridgeRejection::TOO_LARGE);
        }
    }

    /**
     * Run the command through the module's bridge door and turn the outcome into JSON.
     *
     * @param array<array-key, mixed> $args
     * @param Closure(string): ?Module $findModule
     *
     * @throws BridgeRejection When the module or command is unknown, or the module gate refuses
     */
    private function dispatch(BridgeKey $key, string $module, string $command, array $args, Closure $findModule): Response
    {
        $target = $findModule($module) ?? throw new BridgeRejection(BridgeRejection::UNKNOWN_COMMAND, $key->id);
        $level = \ob_get_level();
        \ob_start();
        try {
            $outcome = $target->executeBridgeChecked($key->source, $command, $args, self::innerMeta($key->source, $module, $command, $args), true);

            // encoded inside the buffer: what a result's jsonSerialize() prints is dropped too
            return match ($outcome['status']) {
                'ok' => self::json(200, ['ok' => true, 'data' => $outcome['value']]),
                'unknown' => throw new BridgeRejection(BridgeRejection::UNKNOWN_COMMAND, $key->id),
                'denied' => throw new BridgeRejection(BridgeRejection::DENIED, $key->id),
                default => self::json(500, ['ok' => false, 'error' => 'command_failed']),
            };
        } finally {
            while (\ob_get_level() > $level) {
                \ob_end_clean();
            }
        }
    }
}
