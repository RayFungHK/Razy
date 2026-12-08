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
use Razy\Http\Headers;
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
 *
 * R1b: a handler refuses with a typed outcome by throwing {@see BridgeRefusal}
 * (`{"ok": false, "error": "refused", "kind": …}`); every 503 carries
 * `Retry-After`; an answer over `maxResponseBytes` is refused as
 * `result_too_large`, never cut; every answer has a `Content-Length`. The
 * built-in `{"module": "razy", "command": "ping"}` answers the protocol and the
 * server clock to any valid key. The error codes are the closed list
 * {@see ERROR_CODES}. R1c: answers to accepted requests are signed ({@see ResponseSignature}).
 */
final class HttpEndpoint
{
    public const DEFAULT_PATH = '/_razy/bridge';

    public const DEFAULT_MAX_BODY = 1_048_576;

    public const MAX_BODY_LIMIT = 16_777_216;

    /** R1b: largest encoded answer by default, and the range accepted */
    public const DEFAULT_MAX_RESPONSE = 1_048_576;

    public const MIN_RESPONSE_LIMIT = 1024;

    public const MAX_RESPONSE_LIMIT = 16_777_216;

    /** R1b: Retry-After of every 503, in seconds, by default, and the largest accepted */
    public const DEFAULT_RETRY_AFTER = 2;

    public const MAX_RETRY_AFTER = 3600;

    /** R1b: the built-in call: no module code can be `razy` (a module code has a slash) */
    public const BUILTIN_MODULE = 'razy';

    public const PING_COMMAND = 'ping';

    /**
     * R1b: every `error` the endpoint can answer. Closed and additive-only; docs/bridge-http.md has the table.
     *
     * @var list<string>
     */
    public const ERROR_CODES = [
        'method_not_allowed', 'malformed_request', 'unsupported_media_type', 'body_too_large', 'unauthorized',
        'unavailable', 'bad_body', 'forbidden', 'unknown_command', 'refused', 'command_failed',
        'unencodable_result', 'result_too_large',
    ];

    /** A command name, as addBridgeCommand() accepts it */
    public const COMMAND_PATTERN = '/^[a-z]\w*$/Di';

    private const BODY_KEYS = ['module' => true, 'command' => true, 'args' => true];

    private const JSON_DEPTH = 64;

    /** R1b: the header the default __onError() renderer adds (ErrorRenderer::showException()); a refusal never carries it */
    private const ERROR_ID_HEADER = 'X-Error-Id';

    /**
     * @param HttpVerifier $verifier Keys, nonce store and clock skew
     * @param string $path Dist-relative path the endpoint answers
     * @param int $maxBodyBytes Largest body accepted (1 byte - 16 MiB)
     * @param Closure(BridgeRejection): void|null $onReject Told why a request was refused (log it; it holds no secret)
     * @param int $maxResponseBytes Largest encoded answer (1 KiB - 16 MiB); a larger result is refused, not cut
     * @param int $retryAfterSeconds Retry-After of every 503 (1-3600)
     *
     * @throws ConfigurationException On a bad path, body or response limit, or Retry-After
     */
    public function __construct(
        private readonly HttpVerifier $verifier,
        private readonly string $path = self::DEFAULT_PATH,
        private readonly int $maxBodyBytes = self::DEFAULT_MAX_BODY,
        private readonly ?Closure $onReject = null,
        private readonly int $maxResponseBytes = self::DEFAULT_MAX_RESPONSE,
        private readonly int $retryAfterSeconds = self::DEFAULT_RETRY_AFTER,
    ) {
        if (!\preg_match('/^(\/[A-Za-z0-9_-][A-Za-z0-9._-]*)+$/D', $path)) {
            throw new ConfigurationException('The bridge endpoint path must look like /segment/segment (no dot segments).');
        }
        if ($maxBodyBytes < 1 || $maxBodyBytes > self::MAX_BODY_LIMIT) {
            throw new ConfigurationException('The bridge body limit must be 1-' . self::MAX_BODY_LIMIT . ' bytes.');
        }
        if ($maxResponseBytes < self::MIN_RESPONSE_LIMIT || $maxResponseBytes > self::MAX_RESPONSE_LIMIT) {
            throw new ConfigurationException('The bridge response limit must be ' . self::MIN_RESPONSE_LIMIT . '-' . self::MAX_RESPONSE_LIMIT . ' bytes.');
        }
        if ($retryAfterSeconds < 1 || $retryAfterSeconds > self::MAX_RETRY_AFTER) {
            throw new ConfigurationException('The bridge Retry-After must be 1-' . self::MAX_RETRY_AFTER . ' seconds.');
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
            && \is_string($data['module'] ?? null) && \is_string($data['command'] ?? null) && \is_array($data['args'] ?? [])
            && (self::isPing($data) || (self::isModuleCode($data['module']) && \preg_match(self::COMMAND_PATTERN, $data['command'])));
        if (!$valid) {
            throw new BridgeRejection(BridgeRejection::BAD_BODY, $keyId);
        }

        return [$data['module'], $data['command'], $data['args'] ?? []];
    }

    /**
     * The built-in ping: module `razy`, command `ping`, no arguments.
     *
     * @param array<array-key, mixed> $data
     */
    private static function isPing(array $data): bool
    {
        // `args` absent, [] or {}: an explicit null is not a ping
        return $data['module'] === self::BUILTIN_MODULE && $data['command'] === self::PING_COMMAND
            && (!\array_key_exists('args', $data) || $data['args'] === []);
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
     * R1c: once the verifier accepted the request, its answer is signed here, last, under the key it named: the one
     * exit, after the cap and every other decision (a Response is immutable). An answer before that is not signed.
     *
     * @param string $method Upper-case request method
     * @param string $target Request target as sent (path and query string)
     * @param array<string, string> $headers Content-Type and the four bridge headers, by canonical name
     * @param string $body Raw body (at most $maxBodyBytes + 1 bytes are needed)
     * @param Closure(string): ?Module $findModule Loaded module by code
     */
    public function handle(string $method, string $target, array $headers, string $body, Closure $findModule): Response
    {
        $accepted = null;
        $response = $this->respond($method, $target, $headers, $body, $findModule, $accepted);

        return $accepted === null ? $response : ResponseSignature::sign($response, $accepted, $headers);
    }

    /**
     * The answer, unsigned; $accepted becomes the request's key once the verifier accepted it (valid, nonce used).
     *
     * @param array<string, string> $headers
     * @param Closure(string): ?Module $findModule
     */
    private function respond(string $method, string $target, array $headers, string $body, Closure $findModule, ?BridgeKey &$accepted): Response
    {
        try {
            $this->checkEnvelope($method, $target, $headers, $body);
            $key = $this->verifier->verify($method, $target, $headers, $body);
            $accepted = $key;
            [$module, $command, $args] = self::parseBody($body, $key->id);
            if ($module === self::BUILTIN_MODULE && $command === self::PING_COMMAND) {
                // every valid key may ping: it runs no module code and tells a key holder only the protocol and the clock
                return $this->success(['protocol' => HttpVerifier::VERSION, 'now' => $this->verifier->now()], $key->id);
            }
            if (!$key->allows($module, $command)) {
                throw new BridgeRejection(BridgeRejection::NOT_ALLOWED, $key->id);
            }

            return $this->dispatch($key, $module, $command, $args, $findModule);
        } catch (BridgeRejection $rejection) {
            if ($this->onReject !== null) {
                ($this->onReject)($rejection);
            }

            return $this->answer($rejection->httpStatus(), $rejection->publicPayload());
        }
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function answer(int $status, array $payload): Response
    {
        if (\array_key_exists('error', $payload) && !\in_array($payload['error'], self::ERROR_CODES, true)) {
            // the one door every answer passes: a code outside the closed list never leaves
            [$status, $payload] = [500, ['ok' => false, 'error' => 'command_failed']];
        }
        try {
            $body = \json_encode($payload, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR);
        } catch (Throwable $e) {
            // not encodable, or a result's jsonSerialize() threw: the answer stays the bridge's own JSON
            [$status, $body] = $e instanceof JsonException ? [500, '{"ok":false,"error":"unencodable_result"}'] : [500, '{"ok":false,"error":"command_failed"}'];
        }

        $headers = [
            'Content-Type' => 'application/json; charset=UTF-8',
            'Content-Length' => (string) \strlen($body),
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ];
        if ($status === 503) {
            // both 503 causes (nonce store down, a command refusing as unavailable) mean: retry later, fail closed
            $headers['Retry-After'] = (string) $this->retryAfterSeconds;
        }

        return new Response($status, $body, $headers);
    }

    /**
     * A 200 answer, refused whole when it is over the response cap.
     *
     * @throws BridgeRejection result_too_large
     */
    private function success(mixed $data, string $keyId): Response
    {
        $response = $this->answer(200, ['ok' => true, 'data' => $data]);
        if ($response->getStatus() === 200 && \strlen($response->getBody()) > $this->maxResponseBytes) {
            throw new BridgeRejection(BridgeRejection::RESULT_TOO_LARGE, $keyId);
        }

        return $response;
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
     * @throws BridgeRejection When the module or command is unknown, the module gate or the command refuses, or the answer is too large
     */
    private function dispatch(BridgeKey $key, string $module, string $command, array $args, Closure $findModule): Response
    {
        $target = $findModule($module) ?? throw new BridgeRejection(BridgeRejection::UNKNOWN_COMMAND, $key->id);
        $level = \ob_get_level();
        \ob_start();
        try {
            $outcome = $target->executeBridgeChecked($key->source, $command, $args, self::innerMeta($key->source, $module, $command, $args), true);
            $refusal = $outcome['status'] === 'failed' && $outcome['error'] instanceof BridgeRefusal ? $outcome['error'] : null;
            // a refusal built without its constructor has no kind, or one outside the list: an ordinary failure
            if ($refusal !== null && isset($refusal->kind, BridgeRefusal::STATUS[$refusal->kind])) {
                // only the kind leaves: not the message, not the cause, not the id of the log record __onError() wrote
                Headers::remove(self::ERROR_ID_HEADER);

                throw new BridgeRejection(BridgeRejection::REFUSED, $key->id, $refusal->kind);
            }

            // encoded inside the buffer: what a result's jsonSerialize() prints is dropped too
            return match ($outcome['status']) {
                'ok' => $this->success($outcome['value'], $key->id),
                'unknown' => throw new BridgeRejection(BridgeRejection::UNKNOWN_COMMAND, $key->id),
                'denied' => throw new BridgeRejection(BridgeRejection::DENIED, $key->id),
                default => $this->answer(500, ['ok' => false, 'error' => 'command_failed']),
            };
        } finally {
            while (\ob_get_level() > $level) {
                \ob_end_clean();
            }
        }
    }
}
