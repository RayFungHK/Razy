<?php

/**
 * R1b: the HTTP bridge's error codes are a closed list. The table in
 * docs/bridge-http.md, HttpEndpoint::ERROR_CODES and the codes the endpoint can
 * actually answer (every BridgeRejection reason, every literal `error` in the
 * endpoint) must be the same set, with the same statuses; the refusal kinds
 * likewise. A code added in one place and not the others fails here.
 *
 * @license MIT
 */

declare(strict_types=1);

namespace Razy\Tests;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Razy\Bridge\BridgeKey;
use Razy\Bridge\BridgeRefusal;
use Razy\Bridge\BridgeRejection;
use Razy\Bridge\HttpEndpoint;
use Razy\Bridge\HttpVerifier;
use Razy\Bridge\NonceStore\ArrayNonceStore;
use Razy\Http\Response;
use ReflectionClass;
use ReflectionMethod;

#[CoversClass(HttpEndpoint::class)]
#[CoversClass(BridgeRejection::class)]
final class BridgeHttpErrorCodesTest extends TestCase
{
    private const DOC = __DIR__ . '/../docs/bridge-http.md';

    private const ENDPOINT = __DIR__ . '/../src/library/Razy/Bridge/HttpEndpoint.php';

    /**
     * Rows `| `name` | status | ...` of the table under a heading of the doc.
     *
     * @return array<string, string> name => status cell
     */
    private static function docTable(string $heading): array
    {
        $doc = (string) \file_get_contents(self::DOC);
        $start = \strpos($doc, "\n" . $heading . "\n");
        self::assertNotFalse($start, "the doc has a section {$heading}");
        $section = \substr($doc, $start + \strlen($heading) + 2);
        $section = \preg_split('/\n#{2,3} /', $section)[0] ?? '';
        \preg_match_all('/^\| `([a-z_]+)` \| ([0-9][^|]*) \|/m', $section, $rows, \PREG_SET_ORDER);

        $table = [];
        foreach ($rows as [, $name, $status]) {
            $table[$name] = \trim($status);
        }

        return $table;
    }

    /**
     * Every code the endpoint can answer, with its status ('refused' => 0: by kind).
     *
     * @return array<string, int>
     */
    private static function emitted(): array
    {
        $codes = [];
        foreach ((new ReflectionClass(BridgeRejection::class))->getConstants() as $reason) {
            if (\is_string($reason)) {
                $rejection = new BridgeRejection($reason);
                $codes[$rejection->publicError()] = $reason === BridgeRejection::REFUSED ? 0 : $rejection->httpStatus();
            }
        }
        // the endpoint's own literals: the answer for a thrown handler and for an unencodable result
        \preg_match_all("/\\[?(\\d{3}), (?:\\['ok' => false, 'error' => '|'\\{\"ok\":false,\"error\":\")([a-z_]+)/", (string) \file_get_contents(self::ENDPOINT), $literals, \PREG_SET_ORDER);
        foreach ($literals as [, $status, $code]) {
            $codes[$code] = (int) $status;
        }
        \preg_match_all("/'error' => '([a-z_]+)'|\"error\":\"([a-z_]+)\"/", (string) \file_get_contents(self::ENDPOINT), $all);
        foreach (\array_filter(\array_merge($all[1], $all[2])) as $code) {
            $codes[$code] ??= -1;
        }

        return $codes;
    }

    public function testTheDocumentedTableIsExactlyWhatTheEndpointCanAnswer(): void
    {
        $documented = self::docTable('### Error codes (closed)');
        $emitted = self::emitted();
        \ksort($emitted);
        $listed = HttpEndpoint::ERROR_CODES;
        \sort($listed);

        $this->assertSame(\array_keys($emitted), $listed, 'HttpEndpoint::ERROR_CODES is every code the endpoint can answer');
        $this->assertEqualsCanonicalizing($listed, \array_keys($documented), 'the doc table lists exactly HttpEndpoint::ERROR_CODES');
        $this->assertContains('unencodable_result', $listed);
        $this->assertContains('result_too_large', $listed);
    }

    public function testEveryErrorInTheEndpointIsALiteralFromTheClosedList(): void
    {
        // a code reached through a constant or a variable would escape the table test above
        \preg_match_all("/'error' =>\\s*(.{0,40})/", (string) \file_get_contents(self::ENDPOINT), $uses);
        $this->assertNotEmpty($uses[1]);
        foreach ($uses[1] as $use) {
            $this->assertMatchesRegularExpression("/^'([a-z_]+)'/", $use, 'an error code is written as a literal');
            \preg_match("/^'([a-z_]+)'/", $use, $code);
            $this->assertContains($code[1], HttpEndpoint::ERROR_CODES);
        }
    }

    public function testTheAnswerDoorTurnsACodeOutsideTheListIntoCommandFailed(): void
    {
        $endpoint = new HttpEndpoint(new HttpVerifier([new BridgeKey('k', \str_repeat('s', 32), 'w', [])], new ArrayNonceStore()));
        $answer = new ReflectionMethod(HttpEndpoint::class, 'answer');

        $teapot = $answer->invoke($endpoint, 418, ['ok' => false, 'error' => 'teapot']);
        $listed = $answer->invoke($endpoint, 409, ['ok' => false, 'error' => 'refused', 'kind' => 'conflict']);
        $data = $answer->invoke($endpoint, 200, ['ok' => true, 'data' => ['error' => 'teapot']]);

        $this->assertInstanceOf(Response::class, $teapot);
        $this->assertSame([500, '{"ok":false,"error":"command_failed"}'], [$teapot->getStatus(), $teapot->getBody()]);
        $this->assertSame((string) \strlen($teapot->getBody()), $teapot->getHeaders()['Content-Length'] ?? null);
        $this->assertSame([409, '{"ok":false,"error":"refused","kind":"conflict"}'], [$listed->getStatus(), $listed->getBody()]);
        $this->assertSame(200, $data->getStatus(), 'a result may hold any field named error');
    }

    public function testTheDocumentedStatusIsTheOneAnswered(): void
    {
        $documented = self::docTable('### Error codes (closed)');
        foreach (self::emitted() as $code => $status) {
            $this->assertGreaterThan(-1, $status, "{$code}: its status is found next to it in the endpoint");
            $expected = $status === 0 ? \implode(' / ', \array_values(BridgeRefusal::STATUS)) . ' (by `kind`)' : (string) $status;
            $this->assertSame($expected, $documented[$code] ?? null, $code);
        }
    }

    public function testTheDocumentedRefusalKindsAreTheClosedList(): void
    {
        $documented = self::docTable('### Typed refusals');
        $kinds = [];
        foreach (BridgeRefusal::STATUS as $kind => $status) {
            $kinds[$kind] = (string) $status;
            $this->assertSame($status, (new BridgeRejection(BridgeRejection::REFUSED, 'k', $kind))->httpStatus(), $kind);
            $this->assertSame(['ok' => false, 'error' => 'refused', 'kind' => $kind], (new BridgeRejection(BridgeRejection::REFUSED, 'k', $kind))->publicPayload());
        }

        $this->assertSame($kinds, $documented);
    }
}
