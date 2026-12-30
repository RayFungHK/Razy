<?php

/**
 * This file is part of Razy.
 *
 * (c) Ray Fung <hello@rayfung.hk>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 *
 * SMTP mailer implementation for sending emails with support for
 * attachments, HTML/text bodies, CC/BCC, TLS/SSL encryption,
 * and asynchronous background sending via ThreadManager.
 *
 *
 * @license MIT
 */

namespace Razy;

use Razy\Exception\MailerException;
use SensitiveParameter;

/**
 * SMTP mailer for composing and sending emails.
 *
 * Provides a fluent API for building email messages with recipients,
 * attachments, and content, then sending them via an SMTP server
 * with configurable encryption protocols. Also supports async
 * sending through a background PHP process.
 *
 * @class Mailer
 */
class Mailer
{
    /** @var string CRLF line ending required by the SMTP protocol (RFC 2821) */
    public const CRLF = "\r\n";

    /** @var string No encryption */
    public const SECURE_NONE = '';

    /** @var string SSLv2 encryption protocol */
    public const SECURE_SSLv2 = 'sslv2';

    /** @var string SSLv2/v3 combined encryption protocol */
    public const SECURE_SSLv23 = 'sslv23';

    /** @var string SSLv3 encryption protocol */
    public const SECURE_SSLv3 = 'sslv3';

    /** @var string TLS encryption protocol (generic) */
    public const SECURE_TLS = 'tls';

    /** @var string TLS v1.0 encryption protocol */
    public const SECURE_TLSv10 = 'tls1.0';

    /** @var string TLS v1.1 encryption protocol */
    public const SECURE_TLSv11 = 'tls1.1';

    /** @var string TLS v1.2 encryption protocol (default) */
    public const SECURE_TLSv12 = 'tls1.2';

    /** @var array<string, string> What a background mail needs besides the arguments of the constructor: key => property */
    private const PAYLOAD = [
        'protocol' => 'protocol', 'username' => 'username', 'password' => 'password', 'token' => 'token', 'from' => 'from',
        'recipient' => 'recipient', 'carbon_copy' => 'carbonCopy', 'blind_carbon_copy' => 'blindCarbonCopy', 'reply_to' => 'replyTo',
        'subject' => 'subject', 'text_message' => 'textMessage', 'html_message' => 'htmlMessage', 'charset' => 'charset',
        'attachments' => 'attachments', 'headers' => 'headers',
    ];

    /** @var array<string, string> File path => filename map of attachments */
    private array $attachments = [];

    /** @var array<string, string> BCC recipients: email => formatted address */
    private array $blindCarbonCopy = [];

    /** @var array<string, string> CC recipients: email => formatted address */
    private array $carbonCopy = [];

    /** @var string Character encoding for the email body */
    private string $charset = 'utf-8';

    /** @var array{0: string, 1: string} Sender address and display name */
    private array $from = ['', ''];

    /** @var array<string, string> Custom SMTP headers: header name => value */
    private array $headers = [];

    /** @var string HTML message body content */
    private string $htmlMessage = '';

    /** @var array<int, string> SMTP session log entries for debugging */
    private array $logs = [];

    /** @var string SMTP authentication password */
    private string $password = '';

    /** @var string Active encryption protocol identifier */
    private string $protocol = self::SECURE_TLSv12;

    /** @var array<string, string> Primary recipients: email => formatted address */
    private array $recipient = [];

    /** @var array<string, string> Reply-To addresses: email => formatted address */
    private array $replyTo = [];

    /** @var resource|null The active SMTP socket connection */
    private mixed $socket = null;

    /** @var string Email subject line */
    private string $subject = '';

    /** @var string Plain-text message body content */
    private string $textMessage = '';

    /** @var string|null Access token for the sign-in, null for one with a password */
    private ?string $token = null;

    /** @var string SMTP authentication username */
    private string $username = '';

    /**
     * Mailer constructor.
     *
     * @param string $hostname
     * @param int $port
     * @param int $connectionTimeout
     * @param int $responseTimeout
     * @param string $origin
     */
    public function __construct(private readonly string $hostname, private int $port = 25, private readonly int $connectionTimeout = 30, private readonly int $responseTimeout = 5, private string $origin = '')
    {
        $this->origin = (empty($this->origin)) ? \gethostname() : $this->origin;
        $this->setHeader('X-Mailer', 'PHP/' . \phpversion());
        $this->setHeader('MIME-Version', '1.0');
    }

    /**
     * Send email using a payload file (used by background runner).
     *
     * @param string $payloadPath
     *
     * @return bool
     */
    public static function sendPayloadFile(string $payloadPath): bool
    {
        if (!\is_file($payloadPath)) {
            return false;
        }

        $content = (string) \file_get_contents($payloadPath);
        // The version before wrote JSON, and its mail may still wait
        $payload = \str_starts_with($content, '{') ? \json_decode($content, true) : @\unserialize($content, ['allowed_classes' => false]);

        return \is_array($payload) && self::fromPayload($payload)->send();
    }

    /** Rebuild a mail from what buildPayload() has written. */
    private static function fromPayload(#[SensitiveParameter] array $payload): self
    {
        $mailer = new self(
            (string) ($payload['hostname'] ?? ''),
            (int) ($payload['port'] ?? 25),
            (int) ($payload['connection_timeout'] ?? 30),
            (int) ($payload['response_timeout'] ?? 5),
            (string) ($payload['origin'] ?? ''),
        );

        foreach (self::PAYLOAD as $key => $property) {
            $mailer->{$property} = $payload[$key] ?? $mailer->{$property};
        }

        return $mailer;
    }

    /**
     * Set the header.
     *
     * @param string $key
     * @param string $value
     *
     * @return $this
     */
    public function setHeader(string $key, string $value = ''): self
    {
        // Strip CRLF to prevent header injection attacks
        $this->headers[\str_replace(["\r", "\n"], '', $key)] = \str_replace(["\r", "\n"], '', \trim($value));

        return $this;
    }

    /**
     * Add the file as attachment.
     *
     * @param array|string $attachment
     * @param string $name
     *
     * @return $this
     */
    public function addAttachment(array|string $attachment, string $name = ''): self
    {
        if (\is_array($attachment)) {
            foreach ($attachment as $path => $filename) {
                $this->addAttachment($path, $filename);
            }
        } elseif (\is_string($attachment)) {
            if (\file_exists($attachment)) {
                $this->attachments[\realpath($attachment)] = (\trim($name)) ?: \pathinfo($attachment, PATHINFO_BASENAME);
            }
        }

        return $this;
    }

    /**
     * Add a hidden recipient, or several from an array "address => name".
     *
     * @return $this
     */
    public function bcc(array|string $email, ?string $name = null): self
    {
        return $this->addAddress($this->blindCarbonCopy, $email, $name);
    }

    /**
     * Add a recipient of a copy, or several from an array "address => name".
     *
     * @return $this
     */
    public function cc(array|string $email, ?string $name = null): self
    {
        return $this->addAddress($this->carbonCopy, $email, $name);
    }

    /**
     * Set the sender.
     *
     * @param string $address
     * @param string $name
     *
     * @return $this
     */
    public function from(string $address, string $name = ''): self
    {
        $this->from = [\str_replace(["\r", "\n"], '', $address), $name];

        return $this;
    }

    /**
     * Add an address for the answers, or several from an array "address => name".
     *
     * @return $this
     */
    public function replyTo(array|string $email, ?string $name = null): self
    {
        return $this->addAddress($this->replyTo, $email, $name);
    }

    /**
     * Start send the email via SMTP.
     *
     * @return bool
     *
     * @throws MailerException
     */
    public function send(): bool
    {
        $cryptoMethod = $this->resolveCryptoMethod();
        $this->openSmtpConnection();
        $this->performSmtpHandshake($cryptoMethod);

        // Generate a unique MIME boundary for multipart message separation
        $boundary = \bin2hex(\random_bytes(16));
        $body = $this->buildMimeBody($boundary);
        $headers = $this->buildMimeHeaders($boundary);

        return $this->transmitAndClose($headers, $body);
    }

    /**
     * Set the email charset.
     *
     * @param string $charset
     *
     * @return $this
     */
    public function setCharset(string $charset): self
    {
        $this->charset = \str_replace(["\r", "\n"], '', $charset);

        return $this;
    }

    /**
     * Set the HTML message body.
     *
     * @param string $message
     *
     * @return $this
     */
    public function setHTML(string $message): self
    {
        $this->htmlMessage = $message;

        return $this;
    }

    /**
     * Set the secure protocol.
     *
     * @param string $protocol One of the SECURE_ constants
     * @param int|null $port Null for the standard one: 465 for SSL, the submission port 587 for TLS, 25 without encryption
     *
     * @return $this
     */
    public function setProtocol(string $protocol, ?int $port = null): self
    {
        $this->protocol = \strtolower(\trim($protocol));
        $this->port = $port ?? match (\substr($this->protocol, 0, 3)) {
            'ssl' => 465,
            'tls' => 587,
            default => 25,
        };

        return $this;
    }

    /**
     * Set the subject.
     *
     * @param string $subject
     *
     * @return $this
     */
    public function setSubject(string $subject): self
    {
        $this->subject = $subject;

        return $this;
    }

    /**
     * Set the text message body.
     *
     * @param string $message
     *
     * @return $this
     */
    public function setText(string $message): self
    {
        $this->textMessage = $message;

        return $this;
    }

    /**
     * Add a recipient, or several from an array "address => name".
     *
     * @return $this
     */
    public function to(array|string $email, ?string $name = null): self
    {
        return $this->addAddress($this->recipient, $email, $name);
    }

    /**
     * Set the username and password for SMTP authentication.
     *
     * @return $this
     */
    public function useLogin(string $username, #[SensitiveParameter] string $password): self
    {
        $this->username = $username;
        $this->password = $password;
        $this->token = null;

        return $this;
    }

    /**
     * Sign in with an OAuth 2.0 access token (AUTH XOAUTH2) instead of a password. It needs an encrypted connection.
     *
     * @param string $username The mailbox that sends
     * @param string $token Such a token ends after about an hour, so get it right before the mail leaves
     *
     * @return $this
     */
    public function useToken(string $username, #[SensitiveParameter] string $token): self
    {
        $this->username = $username;
        $this->password = '';
        $this->token = $token;

        return $this;
    }

    /**
     * Send the email via a background process (non-blocking).
     *
     * @param ThreadManager $threadManager
     * @param string|null $phpBinary
     *
     * @return Thread
     *
     * @throws MailerException
     */
    public function sendAsync(ThreadManager $threadManager, ?string $phpBinary = null): Thread
    {
        $runnerPath = $this->writeRunnerFile();
        $payloadPath = $this->writePayloadFile($this->buildPayload());
        $thread = $threadManager->spawnProcessCommand($phpBinary ?? PHP_BINARY, [$runnerPath, $payloadPath]);
        // The process removes both files, and the payload holds the password. This is for one that cannot start or is stopped
        $thread->setTempFile($payloadPath, $runnerPath);

        return $thread;
    }

    /**
     * Add an address with its name, or several from an array "address => name", to one of the lists.
     *
     * @param array<string, string> $list
     *
     * @return $this
     */
    private function addAddress(array &$list, array|string $email, ?string $name): self
    {
        foreach (\is_array($email) ? $email : [$email => $name] as $address => $addressName) {
            if (\filter_var($address, FILTER_VALIDATE_EMAIL)) {
                $list[$address] = $this->formatAddress($address, \trim((string) $addressName));
            }
        }

        return $this;
    }

    /**
     * Format the email address with the name.
     *
     * @param string $address
     * @param string $name
     *
     * @return string
     */
    private function formatAddress(string $address, string $name = ''): string
    {
        return (!$name) ? $address : '"' . \addslashes($name) . '" <' . $address . '>';
    }

    /**
     * Open a TCP socket connection to the SMTP server.
     *
     * @throws MailerException
     */
    private function openSmtpConnection(): void
    {
        // Open a TCP socket connection to the SMTP server
        $this->socket = \stream_socket_client('tcp://' . $this->hostname . ':' . $this->port, $errno, $error, $this->connectionTimeout);
        if (!$this->socket) {
            throw new MailerException($errno . ' - ' . $error);
        }
    }

    /**
     * Resolve the PHP stream crypto method constant for the configured protocol.
     *
     * @return int The STREAM_CRYPTO_METHOD_* constant, or 0 for no encryption
     *
     * @throws MailerException
     */
    private function resolveCryptoMethod(): int
    {
        if ($this->token !== null && $this->protocol === self::SECURE_NONE) {
            throw new MailerException('An access token only goes over an encrypted connection, so nothing was sent.');
        }
        // Map the configured protocol to the PHP stream crypto constant
        // SSLv2/v3 constants may be unavailable in PHP 8.1+; use TLS instead
        $map = [
            self::SECURE_NONE => 0,
            self::SECURE_TLS => STREAM_CRYPTO_METHOD_TLS_CLIENT,
            self::SECURE_TLSv10 => STREAM_CRYPTO_METHOD_TLSv1_0_CLIENT,
            self::SECURE_TLSv11 => STREAM_CRYPTO_METHOD_TLSv1_1_CLIENT,
            self::SECURE_TLSv12 => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT,
        ];

        // Conditionally include deprecated SSL methods if PHP still defines them
        if (\defined('STREAM_CRYPTO_METHOD_SSLv2_CLIENT')) {
            $map[self::SECURE_SSLv2] = STREAM_CRYPTO_METHOD_SSLv2_CLIENT;
        }
        if (\defined('STREAM_CRYPTO_METHOD_SSLv23_CLIENT')) {
            $map[self::SECURE_SSLv23] = STREAM_CRYPTO_METHOD_SSLv23_CLIENT;
        }
        if (\defined('STREAM_CRYPTO_METHOD_SSLv3_CLIENT')) {
            $map[self::SECURE_SSLv3] = STREAM_CRYPTO_METHOD_SSLv3_CLIENT;
        }

        return $map[$this->protocol] ?? throw new MailerException('Unknown protocol "' . $this->protocol . '", so nothing was sent. Use one of the SECURE_ constants of Mailer.');
    }

    /**
     * Perform the SMTP handshake: EHLO, STARTTLS, AUTH, MAIL FROM, and RCPT TO.
     *
     * @param int $cryptoMethod The stream crypto method constant (0 for no encryption)
     */
    private function performSmtpHandshake(int $cryptoMethod): void
    {
        // Begin SMTP handshake: read server greeting and send EHLO
        $this->logs = [$this->getResponse()];
        $this->logs[] = $this->push('EHLO ' . $this->origin);

        if ($cryptoMethod) {
            // Upgrade connection to encrypted channel via STARTTLS. Never go on without it, the password follows:
            // also not when more came behind the answer, as that was not encrypted
            $this->logs[] = $answer = $this->push('STARTTLS');
            \error_clear_last();
            if (!\str_starts_with($answer, '220') || \stream_get_meta_data($this->socket)['unread_bytes']
                || @\stream_socket_enable_crypto($this->socket, true, $cryptoMethod) !== true) {
                \fclose($this->socket);
                throw new MailerException('No encrypted connection (STARTTLS), so nothing was sent: ' . (\error_get_last()['message'] ?? $answer));
            }
            // Re-send EHLO after TLS handshake as required by RFC 3207
            $this->logs[] = $this->push('EHLO ' . $this->origin);
        }

        if ($this->token !== null) {
            $this->signInWithToken($this->token);
        } else {
            // Authenticate with base64-encoded credentials (AUTH LOGIN)
            $this->logs[] = $this->push('AUTH LOGIN');
            $this->logs[] = $this->push(\base64_encode($this->username));
            $this->logs[] = $this->push(\base64_encode($this->password));
        }
        $this->logs[] = $this->push('MAIL FROM: <' . $this->from[0] . '>');

        // Notify the server of all recipients (To, CC, and BCC combined)
        $recipients = \array_merge($this->recipient, $this->carbonCopy, $this->blindCarbonCopy);
        foreach ($recipients as $address => $fullAddress) {
            $this->logs[] = $this->push('RCPT TO: <' . $address . '>');
        }
    }

    /**
     * Sign in with AUTH XOAUTH2, or say what the server answered.
     *
     * @throws MailerException
     */
    private function signInWithToken(#[SensitiveParameter] string $token): void
    {
        // The token gets a line of its own, as it is too long for the one of the command (RFC 4954). A server that does not know
        // the command never sees it, and one that refuses it may send the reason first and wait for an empty line
        foreach (['AUTH XOAUTH2', \base64_encode("user=$this->username\x01auth=Bearer $token\x01\x01"), ''] as $line) {
            $this->logs[] = $answer = $this->push($line);
            if (!\str_starts_with($answer, '334')) {
                break;
            }
        }
        if (!\str_starts_with($answer, '235')) {
            \fclose($this->socket);
            throw new MailerException('The mail server did not accept the access token, so nothing was sent: ' . ($answer ?: 'no answer'));
        }
    }

    /**
     * Build the MIME headers string for the email.
     *
     * Sets Date, Subject, From, Return-Path, To, Reply-To, CC, and Content-Type headers, then formats
     * them into a single CRLF-delimited string. The BCC recipients stay hidden: only the server gets them.
     *
     * @param string $boundary The MIME boundary identifier
     *
     * @return string The formatted header string
     */
    private function buildMimeHeaders(string $boundary): string
    {
        $this->setHeader('Date', \date('r'));
        $this->setHeader('Subject', $this->subject);
        $this->setHeader('From', $this->formatAddress($this->from[0], $this->from[1]));
        $this->setHeader('Return-Path', $this->formatAddress($this->from[0], $this->from[1]));
        $this->setHeader('To', \implode(', ', $this->recipient));

        if (!empty($this->replyTo)) {
            $this->setHeader('Reply-To', \implode(', ', $this->replyTo));
        }

        if (!empty($this->carbonCopy)) {
            $this->setHeader('Cc', \implode(', ', $this->carbonCopy));
        }

        if (!empty($this->attachments)) {
            $this->headers['Content-Type'] = 'multipart/mixed; boundary="' . $boundary . '"';
        } else {
            $this->headers['Content-Type'] = 'multipart/alternative; boundary="alt-' . $boundary . '"';
        }

        // Build the final header string from all accumulated headers
        $headers = '';
        foreach ($this->headers as $header => $value) {
            $headers .= Mailer\HeaderText::line($header, $value, $this->charset) . self::CRLF;
        }

        return $headers;
    }

    /**
     * Build the MIME message body with text/HTML parts and file attachments.
     *
     * @param string $boundary The MIME boundary identifier
     *
     * @return string The complete MIME body content
     */
    private function buildMimeBody(string $boundary): string
    {
        $message = '';

        if (!empty($this->attachments)) {
            // With attachments: use mixed boundary for parts, alternative for body variants
            $message .= '--' . $boundary . self::CRLF;
            $message .= 'Content-Type: multipart/alternative; boundary="alt-' . $boundary . '"' . self::CRLF . self::CRLF;
        }

        // Encode and attach the plain-text body part (if provided)
        if (!empty($this->textMessage)) {
            $message .= '--alt-' . $boundary . self::CRLF;
            $message .= 'Content-Type: text/plain; charset=' . $this->charset . self::CRLF;
            $message .= 'Content-Transfer-Encoding: base64' . self::CRLF . self::CRLF;
            $message .= \chunk_split(\base64_encode($this->textMessage)) . self::CRLF;
        }

        // Encode and attach the HTML body part (if provided)
        if (!empty($this->htmlMessage)) {
            $message .= '--alt-' . $boundary . self::CRLF;
            $message .= 'Content-Type: text/html; charset=' . $this->charset . self::CRLF;
            $message .= 'Content-Transfer-Encoding: base64' . self::CRLF . self::CRLF;
            $message .= \chunk_split(\base64_encode($this->htmlMessage)) . self::CRLF;
        }

        // Close the alternative boundary section
        $message .= '--alt-' . $boundary . '--' . self::CRLF . self::CRLF;

        // Encode each file attachment as a base64 MIME part
        if (!empty($this->attachments)) {
            foreach ($this->attachments as $attachment => $filename) {
                $contents = \file_get_contents($attachment);
                $type = \function_exists('mime_content_type') ? \mime_content_type($attachment) : false;

                if (!$type) {
                    $type = 'application/octet-stream';
                }

                $message .= '--' . $boundary . self::CRLF;
                // Sanitize filename for MIME headers to prevent header injection
                $safeFilename = \str_replace(['"', "\r", "\n", '\\'], '', $filename);
                $message .= 'Content-Type: ' . $type . '; ' . Mailer\HeaderText::parameter('name', $safeFilename, $this->charset) . self::CRLF;
                $message .= 'Content-Disposition: attachment; ' . Mailer\HeaderText::parameter('filename', $safeFilename, $this->charset) . self::CRLF;
                $message .= 'Content-Transfer-Encoding: base64' . self::CRLF . self::CRLF;
                $message .= \chunk_split(\base64_encode($contents)) . self::CRLF;
            }

            $message .= '--' . $boundary . '--';
        }

        return $message;
    }

    /**
     * Transmit the email data over SMTP and close the connection.
     *
     * Sends the DATA command, transmits headers and body ending with ".",
     * sends QUIT, and closes the socket.
     *
     * @param string $headers The formatted MIME headers
     * @param string $body The MIME message body
     *
     * @return bool True if the server accepted the message (SMTP 250 response)
     */
    private function transmitAndClose(string $headers, string $body): bool
    {
        // Each line without an answer may still get it, late, in front of the one to DATA
        $late = \count(\array_keys($this->logs, '', true));
        $this->logs[] = $ready = $this->push('DATA');
        while ($late-- && !\str_starts_with($ready, '354')) {
            $this->logs[] = $ready = $this->getResponse();
        }
        $this->logs[] = $body;
        $this->logs[] = $headers;
        // Without its 354 the server would take the lines of the mail for commands
        $this->logs[] = $response = \str_starts_with($ready, '354') ? $this->push($headers . self::CRLF . $body . self::CRLF . '.') : '';
        $this->logs[] = $this->push('QUIT');
        \fclose($this->socket);

        // SMTP 250 response indicates the message was accepted for delivery
        return \str_starts_with($response, '250');
    }

    /**
     * Retrieve the response.
     *
     * @return string
     */
    private function getResponse(): string
    {
        $response = '';
        \stream_set_timeout($this->socket, $this->responseTimeout);
        while (($line = \fgets($this->socket)) !== false) {
            $response .= \trim($line) . "\n";
            // SMTP multi-line responses use "-" as the 4th char, but not in the final line
            if (\substr($line, 3, 1) !== '-') {
                break;
            }
        }

        return \trim($response);
    }

    /** Send a line to the mail server and return its answer. */
    private function push(#[SensitiveParameter] string $command): string
    {
        if ($this->socket) {
            \fwrite($this->socket, $command . self::CRLF);

            return $this->getResponse();
        }

        return '';
    }

    /** Collect what the background process needs to send the mail. */
    private function buildPayload(): array
    {
        $payload = [
            'hostname' => $this->hostname,
            'port' => $this->port,
            'connection_timeout' => $this->connectionTimeout,
            'response_timeout' => $this->responseTimeout,
            'origin' => $this->origin,
        ];
        foreach (self::PAYLOAD as $key => $property) {
            $payload[$key] = $this->{$property};
        }

        return $payload;
    }

    /**
     * Write payload to a temp file.
     *
     * @param array $payload
     *
     * @return string
     *
     * @throws MailerException
     */
    private function writePayloadFile(#[SensitiveParameter] array $payload): string
    {
        $payloadPath = \tempnam(\sys_get_temp_dir(), 'razy-mailer-');
        if (!$payloadPath) {
            throw new MailerException('Unable to create payload file for Mailer.');
        }

        // Not as JSON: that takes UTF-8 only, and a mail can have another charset
        \file_put_contents($payloadPath, \serialize($payload));
        // Restrict permissions: only owner can read/write (contains credentials)
        \chmod($payloadPath, 0o600);
        return $payloadPath;
    }

    /**
     * Write the background runner file.
     *
     * @return string
     *
     * @throws MailerException
     */
    private function writeRunnerFile(): string
    {
        $runnerPath = \tempnam(\sys_get_temp_dir(), 'razy-mailer-runner-');
        if (!$runnerPath) {
            throw new MailerException('Unable to create runner file for Mailer.');
        }

        $library = \str_replace('\\', '/', \dirname(__DIR__));
        \file_put_contents($runnerPath, "<?php\n" .
            // Also after an error: the payload holds the password
            "register_shutdown_function(static fn () => [@unlink(\$argv[1]), @unlink(__FILE__)]);\n" .
            "spl_autoload_register(static fn (\$class) => require '" . $library . "/' . strtr(\$class, '\\\\', '/') . '.php');\n" .
            "exit(Razy\\Mailer::sendPayloadFile(\$argv[1]) ? 0 : 1);\n");
        return $runnerPath;
    }
}
