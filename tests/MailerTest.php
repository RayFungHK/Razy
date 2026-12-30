<?php

declare(strict_types=1);

namespace Razy\Tests;

use Error;
use ErrorException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Razy\Exception\MailerException;
use Razy\Mailer;
use Razy\Mailer\HeaderText;
use Razy\Thread;
use Razy\ThreadManager;
use ReflectionParameter;
use ReflectionProperty;
use SensitiveParameter;

/**
 * Mailer against a mail server on this machine (fixtures/smtp/server.php) with a certificate of its own.
 */
#[CoversClass(Mailer::class)]
#[CoversClass(HeaderText::class)]
#[RequiresPhpExtension('openssl')]
final class MailerTest extends TestCase
{
    private const PASSWORD = 'made-up password';

    private const TOKEN = 'made-up.token';

    private string $folder = '';

    /** @var resource|null */
    private $server = null;

    protected function setUp(): void
    {
        $this->folder = \sys_get_temp_dir() . '/rzmail-' . \bin2hex(\random_bytes(6));
        \mkdir($this->folder);
        $key = \openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $request = \openssl_csr_new(['commonName' => '127.0.0.1'], $key);
        \openssl_x509_export(\openssl_csr_sign($request, null, $key, 1), $certificate);
        \openssl_pkey_export($key, $private);
        \file_put_contents($this->folder . '/certificate.pem', $certificate . $private);
    }

    protected function tearDown(): void
    {
        if ($this->server) {
            \proc_terminate($this->server);
            \proc_close($this->server);
            $this->server = null;
        }
        \array_map('unlink', \glob($this->folder . '/*') ?: []);
        \rmdir($this->folder);
    }

    /** @return iterable<string, array{string}> */
    public static function serversWithoutEncryption(): iterable
    {
        yield 'refuses STARTTLS' => ['no-tls'];
        yield 'agrees and does not encrypt' => ['only-says-so'];
        yield 'sends more behind its answer, not encrypted' => ['more-behind'];
        yield 'has a certificate that nobody knows' => ['good'];
        yield 'hangs up' => ['busy'];
    }

    /** @return iterable<string, array{string, bool}> */
    public static function backgroundMails(): iterable
    {
        yield 'accepted' => ['good', true];
        yield 'not encrypted' => ['no-tls', false];
    }

    /** @return iterable<string, array{string, string, list<string>}> The answer, and what the server got after the command */
    public static function serversWithoutToken(): iterable
    {
        $signIn = \base64_encode("user=from@example.test\x01auth=Bearer " . self::TOKEN . "\x01\x01");
        yield 'does not know the command' => ['no-token', '502 unknown', []];
        yield 'refuses the token' => ['refuses-token', '535 5.7.3 not you', [$signIn]];
        yield 'says why, and waits for an empty line' => ['says-why-first', '535 5.7.8 not you', [$signIn, '']];
    }

    /** @return iterable<string, array{bool}> */
    public static function refusals(): iterable
    {
        yield 'at once, as without proc_open' => [false];
        yield 'after a time in the queue' => [true];
    }

    #[RunInSeparateProcess]
    public function testMailGoesOutEncryptedAndWithoutWaiting(): void
    {
        $mailer = $this->mailer('good', true)->cc('copy@example.test')->bcc('hidden@example.test', 'Hidden');

        $start = \microtime(true);
        $this->assertTrue($mailer->send());
        $this->assertLessThan(2, \microtime(true) - $start, 'An answer ends with its last line, not with the timeout.');

        $got = $this->got();
        $this->assertSame(['EHLO here', 'STARTTLS', 'TLS EHLO here', 'TLS AUTH LOGIN'], \array_slice($got, 0, 4));
        $this->assertContains('TLS ' . \base64_encode(self::PASSWORD), $got);
        $this->assertContains('TLS RCPT TO: <to@example.test>', $got);
        $this->assertContains('TLS RCPT TO: <copy@example.test>', $got);
        $this->assertContains('TLS Cc: copy@example.test', $got);
        $this->assertSame(['TLS RCPT TO: <hidden@example.test>'], \array_values(\preg_grep('/hidden/i', $got) ?: []), 'Only the server learns the hidden recipient.');
    }

    #[RunInSeparateProcess]
    public function testATokenTakesThePlaceOfThePassword(): void
    {
        $token = \str_repeat('made-up.token_', 300);
        $mailer = $this->mailer('good', true)->useToken('from@example.test', $token);
        $this->assertStringNotContainsString(self::PASSWORD, \print_r($mailer, true), 'A background mail would write it into its file.');
        $this->assertTrue($mailer->send());

        $got = \array_slice($this->got(), 3, 3);
        $this->assertSame(['TLS AUTH XOAUTH2', 'TLS ' . \base64_encode("user=from@example.test\x01auth=Bearer $token\x01\x01"), 'TLS MAIL FROM: <from@example.test>'], $got);
    }

    #[RunInSeparateProcess]
    public function testTheLastSignInCounts(): void
    {
        $this->assertTrue($this->mailer('good', true)->useToken('from@example.test', self::TOKEN)->useLogin('made-up name', self::PASSWORD)->send());

        $this->assertContains('TLS AUTH LOGIN', $this->got());
        $this->assertNotContains('TLS AUTH XOAUTH2', $this->got());
    }

    /** @param list<string> $sent */
    #[DataProvider('serversWithoutToken')]
    #[RunInSeparateProcess]
    public function testNothingIsSentWhenTheServerDoesNotTakeTheToken(string $mode, string $answer, array $sent): void
    {
        try {
            $this->mailer($mode, true)->useToken('from@example.test', self::TOKEN)->send();
            $this->fail('The mail went out without a sign-in.');
        } catch (MailerException $error) {
            $this->assertStringContainsString($answer, $error->getMessage());
        }
        $this->assertSame(['TLS AUTH XOAUTH2', ...\preg_filter('/^/', 'TLS ', $sent)], \array_slice($this->got(), 3));
    }

    /** Two answers are late here: the ones to the sender and to the recipient. */
    #[RunInSeparateProcess]
    public function testAMailCountsAsSentOnlyWhenTheServerTookIt(): void
    {
        // What send() says, and whether the text went out. One of the two recipients is refused each time
        foreach (['slow' => [true, true], 'slow-refuses' => [false, false], 'refuses-text' => [false, true], 'talks-on' => [false, false]] as $mode => [$sent, $text]) {
            $this->assertSame($sent, $this->mailer($mode, true)->to('nobody@example.test')->send(), $mode);
            $got = \array_slice($this->got(), (int) \array_search('TLS DATA', $this->got(), true) + 1);
            $this->assertSame($text, \in_array('TLS Subject: Subject', $got, true), $mode);
            $this->assertSame('TLS QUIT', $got[$text ? \count($got) - 1 : 0], 'A server that refuses would take the mail for commands.');
            $this->tearDown();
            $this->setUp();
        }
    }

    /** An error may end up in a log with the arguments of each call. */
    public function testSecretsStayOutOfStackTraces(): void
    {
        foreach (['useLogin' => 'password', 'useToken' => 'token', 'signInWithToken' => 'token', 'push' => 'command', 'fromPayload' => 'payload', 'writePayloadFile' => 'payload'] as $method => $name) {
            $this->assertCount(1, (new ReflectionParameter([Mailer::class, $method], $name))->getAttributes(SensitiveParameter::class), $method);
        }
    }

    #[DataProvider('serversWithoutEncryption')]
    public function testNothingIsSentWithoutEncryption(string $mode): void
    {
        $mailer = $this->mailer($mode);

        try {
            $mailer->send();
            $this->fail('The mail went out without encryption.');
        } catch (MailerException $error) {
            $this->assertStringContainsString('STARTTLS', $error->getMessage());
        }
        $this->assertSame('EHLO here', $this->got()[0]);
        $this->assertDoesNotMatchRegularExpression('/AUTH|MAIL|' . \base64_encode(self::PASSWORD) . '/', \implode("\n", $this->got()));
    }

    public function testAnUnknownProtocolDoesNotMeanNoEncryption(): void
    {
        $mailer = $this->mailer('no-tls');
        $port = (new ReflectionProperty(Mailer::class, 'port'))->getValue($mailer);

        try {
            $mailer->setProtocol('tls1.3', $port)->send();
            $this->fail('The mail went out without encryption.');
        } catch (MailerException $error) {
            $this->assertStringContainsString('tls1.3', $error->getMessage());
        }
        $this->assertFileDoesNotExist($this->folder . '/got.log', 'The server got nothing.');
    }

    public function testNoEncryptionOnRequest(): void
    {
        $mailer = $this->mailer('no-tls');
        $port = (new ReflectionProperty(Mailer::class, 'port'))->getValue($mailer);

        $this->assertTrue($mailer->setProtocol(Mailer::SECURE_NONE, $port)->send());
        $this->assertSame(['EHLO here', 'AUTH LOGIN'], \array_slice($this->got(), 0, 2));
    }

    public function testATokenNeedsEncryption(): void
    {
        $mailer = $this->mailer('no-tls');
        $port = (new ReflectionProperty(Mailer::class, 'port'))->getValue($mailer);

        try {
            $mailer->useToken('from@example.test', self::TOKEN)->setProtocol(Mailer::SECURE_NONE, $port)->send();
            $this->fail('The token went out without encryption.');
        } catch (MailerException $error) {
            $this->assertStringContainsString('encrypted', $error->getMessage());
        }
        $this->assertFileDoesNotExist($this->folder . '/got.log', 'The server got nothing.');
    }

    public function testEachProtocolHasItsStandardPort(): void
    {
        $port = new ReflectionProperty(Mailer::class, 'port');
        foreach ([Mailer::SECURE_TLSv12 => 587, ' TLS ' => 587, Mailer::SECURE_SSLv3 => 465, Mailer::SECURE_NONE => 25] as $protocol => $standard) {
            $this->assertSame($standard, $port->getValue((new Mailer('localhost', 2525))->setProtocol($protocol)));
            $this->assertSame(2525, $port->getValue((new Mailer('localhost'))->setProtocol($protocol, 2525)));
        }
    }

    public function testRecipientsNeedNoName(): void
    {
        \set_error_handler(static fn (int $level, string $message) => throw new ErrorException($message));

        try {
            $mailer = (new Mailer('localhost'))->to('a@example.test')->cc('b@example.test')->bcc('c@example.test')->replyTo('d@example.test');
        } finally {
            \restore_error_handler();
        }
        $this->assertSame(['a@example.test' => 'a@example.test'], (new ReflectionProperty(Mailer::class, 'recipient'))->getValue($mailer));
    }

    public function testOneCallTakesSeveralAddresses(): void
    {
        $mailer = new Mailer('localhost');
        foreach (['recipient' => 'to', 'carbonCopy' => 'cc', 'blindCarbonCopy' => 'bcc', 'replyTo' => 'replyTo'] as $list => $method) {
            $mailer->{$method}(['a@example.test' => 'A "quoted" name', 'b@example.test' => null, 'no address' => 'C', 'd@example.test'])->{$method}('e@example.test', ' E ');

            $this->assertSame([
                'a@example.test' => '"A \"quoted\" name" <a@example.test>',
                'b@example.test' => 'b@example.test',
                'e@example.test' => '"E" <e@example.test>',
            ], (new ReflectionProperty(Mailer::class, $list))->getValue($mailer), $method);
        }
    }

    #[RunInSeparateProcess]
    public function testBackgroundMailGoesOutAsItWasWritten(): void
    {
        $threads = new ThreadManager();
        $mailer = $this->mailer('good', true)->useToken('from@example.test', self::TOKEN)->cc('copy@example.test')->bcc('hidden@example.test')
            ->replyTo('answers@example.test')->setText("Gr\xF6\xDFe")->setHTML("<b>Gr\xF6\xDFe</b>")->setCharset('iso-8859-1')->setHeader('X-Made-Up', 'yes');
        $thread = $mailer->sendAsync($threads);
        $threads->await($thread->getId(), 10000);

        $this->assertSame(Thread::STATUS_COMPLETED, $thread->getStatus());
        $got = $this->got();
        foreach ([
            'AUTH XOAUTH2', \base64_encode("user=from@example.test\x01auth=Bearer " . self::TOKEN . "\x01\x01"), 'MAIL FROM: <from@example.test>',
            'RCPT TO: <to@example.test>', 'RCPT TO: <copy@example.test>', 'RCPT TO: <hidden@example.test>', 'Subject: Subject',
            'Reply-To: answers@example.test', 'X-Made-Up: yes', \base64_encode("Gr\xF6\xDFe"), \base64_encode("<b>Gr\xF6\xDFe</b>"),
        ] as $line) {
            $this->assertContains('TLS ' . $line, $got);
        }
        $this->assertNotEmpty(\preg_grep('/charset="?iso-8859-1/', $got));
    }

    #[RunInSeparateProcess]
    public function testAMailThatWaitedDuringAnUpdateArrivesComplete(): void
    {
        $port = (new ReflectionProperty(Mailer::class, 'port'))->getValue($this->mailer('good', true));
        // As the version before wrote it, without a token
        \file_put_contents($this->folder . '/payload', \json_encode([
            'hostname' => '127.0.0.1', 'port' => $port, 'connection_timeout' => 5, 'response_timeout' => 1, 'origin' => 'here', 'protocol' => 'tls1.2',
            'username' => 'made-up name', 'password' => self::PASSWORD, 'from' => ['from@example.test', ''], 'recipient' => ['to@example.test' => 'to@example.test'],
            'carbon_copy' => ['copy@example.test' => 'copy@example.test'], 'blind_carbon_copy' => ['hidden@example.test' => 'hidden@example.test'],
            'reply_to' => ['answers@example.test' => 'answers@example.test'], 'subject' => 'Subject', 'text_message' => 'Text', 'html_message' => '<b>Text</b>',
            'charset' => 'utf-8', 'attachments' => [], 'headers' => ['X-Made-Up' => 'yes'],
        ]));

        $this->assertTrue(Mailer::sendPayloadFile($this->folder . '/payload'));
        $got = $this->got();
        foreach ([
            'AUTH LOGIN', \base64_encode(self::PASSWORD), 'RCPT TO: <copy@example.test>', 'RCPT TO: <hidden@example.test>', 'Reply-To: answers@example.test',
            'X-Made-Up: yes', \base64_encode('Text'), \base64_encode('<b>Text</b>'),
        ] as $line) {
            $this->assertContains('TLS ' . $line, $got);
        }
    }

    public function testTheFileOfABackgroundMailMakesNoObjects(): void
    {
        $asked = [];
        $loader = static function (string $class) use (&$asked): void {
            $asked[] = $class;
        };
        \spl_autoload_register($loader);

        try {
            foreach (['O:7:"Made\Up":0:{}', 'null', ''] as $content) {
                \file_put_contents($this->folder . '/payload', $content);
                $this->assertFalse(Mailer::sendPayloadFile($this->folder . '/payload'), $content);
            }
            $this->assertSame([], $asked);
        } finally {
            \spl_autoload_unregister($loader);
        }
    }

    #[DataProvider('backgroundMails')]
    #[RunInSeparateProcess]
    public function testBackgroundMailLeavesNoPasswordBehind(string $mode, bool $accepted): void
    {
        $threads = new ThreadManager();
        $thread = $this->mailer($mode, $accepted)->sendAsync($threads);
        \preg_match_all('#([\'"])(.+?)\1#', $thread->getCommand(), $files);
        $threads->await($thread->getId(), 10000);

        $this->assertSame($accepted ? Thread::STATUS_COMPLETED : Thread::STATUS_FAILED, $thread->getStatus());
        $this->assertCount(2, $files[2], 'The script and what it has to send, with the password.');
        foreach ($files[2] as $file) {
            $this->assertFileDoesNotExist($file);
        }
    }

    public function testBackgroundMailThatCannotStartLeavesNoPasswordBehind(): void
    {
        $threads = new ThreadManager();
        $thread = (new Mailer('127.0.0.1'))->useLogin('made-up name', self::PASSWORD)->sendAsync($threads, $this->folder . '/no-php');
        \preg_match_all('#([\'"])(.+?)\1#', $thread->getCommand(), $files);
        [$script, $payload] = $files[2];
        $this->assertStringContainsString(self::PASSWORD, (string) \file_get_contents($payload));

        $threads->await($thread->getId(), 10000);
        $this->assertSame(Thread::STATUS_FAILED, $thread->getStatus());
        $this->assertFileDoesNotExist($payload);
        $this->assertFileDoesNotExist($script);
    }

    public function testBackgroundMailThatIsStoppedLeavesNoPasswordBehind(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('PHP waits for the output of a process on Windows, so the process ends before it is stopped.');
        }
        // A server that never answers, so the process still waits when it is stopped
        $server = \stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) \substr((string) \strrchr((string) \stream_socket_get_name($server, false), ':'), 1);
        $threads = new ThreadManager();
        $thread = (new Mailer('127.0.0.1', $port, 30, 30))->useLogin('made-up name', self::PASSWORD)->sendAsync($threads);
        \preg_match_all('#([\'"])(.+?)\1#', $thread->getCommand(), $files);
        [$script, $payload] = $files[2];

        $this->assertNull($threads->await($thread->getId(), 0));
        $this->assertSame('Thread timeout.', $thread->getError()?->getMessage());
        $this->assertFileDoesNotExist($payload);
        $this->assertFileDoesNotExist($script);
    }

    #[DataProvider('refusals')]
    public function testBackgroundMailWithoutProcessLeavesNoPasswordBehind(bool $queued): void
    {
        $files = [];
        $thread = new Thread('refused');
        $threads = $this->createStub(ThreadManager::class);
        $threads->method('spawnProcessCommand')->willReturnCallback(static function (string $php, array $args) use (&$files, $thread, $queued): Thread {
            $files = $args;
            if (!$queued) {
                $thread->fail(new Error('Process backend is not available.'));
            }

            return $thread;
        });

        (new Mailer('127.0.0.1'))->useLogin('made-up name', self::PASSWORD)->sendAsync($threads);
        [$script, $payload] = $files;
        $this->assertSame([$queued, $queued], [\is_file($payload), \is_file($script)]);
        $thread->fail(new Error('Failed to start thread process.'));
        $this->assertFileDoesNotExist($payload);
        $this->assertFileDoesNotExist($script);
    }

    /** A mail for a server that behaves in this way. A test that trusts its certificate needs a process of its own. */
    #[RunInSeparateProcess]
    public function testTextOfEveryLanguageArrivesReadable(): void
    {
        $subject = '2026 年度通知：示範貿易有限公司的合約已經呈交，請於三個工作天內核對 😀 – Größe';
        $file = $this->folder . '/list.csv';
        \file_put_contents($file, 'a,b');
        $sent = $this->mailer('fine', true)->setCharset("utf-8\r\n")->from("from@example.test\r\n", '示範公司的寄件部門 "HK" \\')->to('one@example.test', '陳大文')->to('two@example.test', 'Chan, "Tai" Man')
            ->to('three@example.test')->cc('four@example.test', 'Zoë')->replyTo('five@example.test', 'Plain')
            ->setHeader('X-Report', '每月')->setHeader('X-Plain', 'monthly')->setSubject($subject)->addAttachment($file, '名單 (1).csv')->send();

        $this->assertTrue($sent);
        $lines = \str_replace('TLS ', '', $this->got());
        $this->assertSame([], \preg_grep('/[\x80-\xff]/', $lines), 'A mail server takes ASCII only.');
        $headers = \array_slice($lines, (int) \array_search('DATA', $lines, true) + 1);
        $headers = \array_slice($headers, 0, (int) \array_search('', $headers, true));
        $this->assertLessThanOrEqual(76, \max(\array_map('strlen', \preg_grep('/=\?/', $headers) ?: [''])));
        $read = \iconv_mime_decode_headers(\implode("\n", $headers), 0, 'UTF-8');
        $this->assertIsArray($read);
        $this->assertSame($subject, $read['Subject']);
        // The address stands on the next line. PHP leaves out the space there, mail programs read the address by itself
        $this->assertSame('示範公司的寄件部門 "HK" \<from@example.test>', $read['From']);
        $this->assertSame('"To" <to@example.test>, 陳大文<one@example.test>, "Chan, \"Tai\" Man" <two@example.test>, three@example.test', $read['To']);
        $this->assertSame('Zoë<four@example.test>', $read['Cc']);
        $this->assertContains('MAIL FROM: <from@example.test>', $lines);
        $this->assertSame('每月', $read['X-Report']);
        $this->assertContains('X-Plain: monthly', $headers);
        $this->assertContains('Reply-To: "Plain" <five@example.test>', $headers);
        $this->assertContains("Content-Disposition: attachment; filename*=utf-8''" . \rawurlencode('名單 (1).csv'), $lines);
    }

    public function testEachAddressGetsALine(): void
    {
        $line = HeaderText::line('To', \implode(', ', [
            '"陳大文" <a@example.test>', '"B, b?= <" <b@example.test>', 'c@example.test', "\t李 四 \t<d@example.test>", 'Plain E  <e@example.test>', '"é"  <f@example.test>', '<g@example.test>',
        ]), 'utf-8');

        $this->assertSame([
            'To: =?utf-8?B?' . \base64_encode('陳大文') . '?=', ' <a@example.test>,', ' "B, b?= <" <b@example.test>,', ' c@example.test,',
            " \t=?utf-8?B?" . \base64_encode('李 四') . '?=', ' <d@example.test>,', ' Plain E  <e@example.test>,', ' =?utf-8?B?w6k=?=', ' <f@example.test>,', ' <g@example.test>',
        ], \explode("\r\n", $line));
    }

    public function testALongNameArrivesWhole(): void
    {
        $name = \str_repeat('示範, "公司" ', 2000);
        $plain = '"' . \str_repeat('C, ', 20000) . '" <c@example.test>';
        $line = HeaderText::line('To', '"' . \addslashes($name) . '" <a@example.test>, 陳 "B" <b@example.test>, ' . $plain . ', d@example.test', 'utf-8');

        $this->assertStringEndsWith("\r\n <a@example.test>,\r\n =?utf-8?B?" . \base64_encode('陳') . "?=\r\n \"B\" <b@example.test>,\r\n {$plain},\r\n d@example.test", $line);
        $this->assertStringStartsWith('To: ' . $name . '<a@example.test>, 陳"B" <b@example.test>, "C, C, ', \iconv_mime_decode($line, 0, 'UTF-8'));
        // Text without an address stays as it is
        $this->assertSame('To: ' . \str_repeat('陳 ', 50000), HeaderText::line('To', \str_repeat('陳 ', 50000), 'utf-8'));
    }

    public function testASpaceStandsBehindAnEncodedName(): void
    {
        $name = '=?utf-8?B?' . \base64_encode('é') . '?=';
        $this->assertSame("Sender: {$name}\r\n <a@example.test>", HeaderText::line('Sender', '"é"<a@example.test>', 'utf-8'));
        $this->assertSame("Sender: {$name}", HeaderText::line('Sender', '"é"', 'utf-8'), 'Nothing follows');
        $this->assertSame("Resent-From: {$name}\r\n <a@example.test>", HeaderText::line('Resent-From', '"é" <a@example.test>', 'utf-8'));
        $this->assertSame("To: {$name}\r\n \"x\"<a@example.test>, {$name} \"y\"", \str_replace(",\r\n ", ', ', HeaderText::line('To', '"é""x"<a@example.test>, "é" "y"', 'utf-8')));
        $this->assertSame("To: {$name}\r\n <a@example.test>,\r\n \"b?=<\" <b@example.test>,\r\n {$name}\r\n \"B\" <c@example.test>", HeaderText::line('To', 'é<a@example.test>, "b?=<" <b@example.test>, é"B" <c@example.test>', 'utf-8'));
    }

    public function testTheNameOfAFileFitsTheLinesOfAMail(): void
    {
        // The longest one that stays whole, in 800 characters, and one more
        $name = \str_repeat('界', 87) . 'abc.pdf';
        $this->assertSame("filename*=utf-8''" . \rawurlencode($name . 'xyz'), HeaderText::parameter('filename', $name . 'xyz', 'utf-8'));
        foreach ([$name . 'xyz1', \str_repeat('界 % ', 400) . '.pdf'] as $long) {
            $text = '';
            foreach (\explode(";\r\n ", HeaderText::parameter('filename', $long, 'utf-8')) as $number => $line) {
                $this->assertLessThanOrEqual(998, \strlen('Content-Disposition: attachment; ' . $line));
                $this->assertMatchesRegularExpression('/^filename\*' . $number . '\*=(?:%[0-9A-F]{2}|[^%])+$/D', $line);
                $text .= \explode('=', $line, 2)[1];
            }
            $this->assertGreaterThan(0, $number);
            $this->assertSame("utf-8''" . \rawurlencode($long), $text);
        }
    }

    public function testHalfACharacterDoesNotSpoilTheOthers(): void
    {
        $line = HeaderText::line('Subject', \substr('示範通知：合約已經呈交，請於三個工作天內核對', 0, -1), 'utf-8');

        $this->assertSame('示範通知：合約已經呈交，請於三個工作天內核' . "\u{FFFD}", \iconv_mime_decode(\substr($line, 9), 0, 'UTF-8'));
        $this->assertLessThanOrEqual(76, \max(\array_map('strlen', \explode("\r\n", $line))));
    }

    public function testHeadersInAsciiStayAsTheyAre(): void
    {
        foreach (['Subject' => '=?UTF-8?B?56S6?= done by the caller', 'To' => '"A, B" <a@example.test>, "C" <c@example.test>', 'X-Tab' => "a\tb"] as $header => $value) {
            $this->assertSame($header . ': ' . $value, HeaderText::line($header, $value, 'utf-8'));
        }
        $this->assertSame('name="report (1).pdf"', HeaderText::parameter('name', 'report (1).pdf', 'utf-8'));
    }

    public function testTextInAnotherCharsetIsNotCut(): void
    {
        // The bytes of the second one would also be text in UTF-8, with other characters
        foreach (['big5' => (string) \iconv('UTF-8', 'BIG5', '示範貿易有限公司的合約已經呈交'), 'gbk' => \str_repeat('你好', 10)] as $charset => $text) {
            $this->assertSame('Subject: =?' . $charset . '?B?' . \base64_encode($text) . '?=', HeaderText::line('Subject', $text, $charset));
        }
    }

    private function mailer(string $mode, bool $trusted = false): Mailer
    {
        $certificate = $this->folder . '/certificate.pem';
        if ($trusted) {
            // For this process, and for the one of a background mail. Windows does not look at SSL_CERT_FILE.
            \stream_context_set_default(['ssl' => ['cafile' => $certificate]]);
            \file_put_contents($this->folder . '/trust.ini', 'openssl.cafile="' . \strtr($certificate, '\\', '/') . '"');
            \putenv('PHP_INI_SCAN_DIR=' . \getenv('PHP_INI_SCAN_DIR') . PATH_SEPARATOR . $this->folder);
        }
        $command = [\PHP_BINARY, __DIR__ . '/fixtures/smtp/server.php', $mode, $this->folder . '/got.log', $certificate];
        $server = \proc_open($command, [1 => ['pipe', 'w'], 2 => ['file', $this->folder . '/errors.log', 'a']], $pipes);
        $this->assertIsResource($server);
        $this->server = $server;
        $port = (int) \fgets($pipes[1]);

        return (new Mailer('127.0.0.1', $port, 5, 1, 'here'))->useLogin('made-up name', self::PASSWORD)
            ->from('from@example.test')->to('to@example.test', 'To')->setSubject('Subject')->setText('Text');
    }

    /** @return list<string> Each line that the server got until its end */
    private function got(): array
    {
        for ($end = \microtime(true) + 10; \proc_get_status($this->server)['running'] && \microtime(true) < $end;) {
            \usleep(5000);
        }

        return \file($this->folder . '/got.log', FILE_IGNORE_NEW_LINES) ?: [];
    }
}
