# RZ-MAIL-TLS: no mail without the encryption that was asked for

## Security, behaviour change: a mail server without working STARTTLS stops working
**`Mailer` encrypts by default (`SECURE_TLSv12`), and now it means it.** Until now it went on when the server refused
STARTTLS, or agreed and did not encrypt, or had a certificate that did not pass the check. The account name, the
password and the mail then left in cleartext, and `send()` returned `true`. Anybody between both servers could bring
this about. A protocol that `Mailer` does not know, such as `setProtocol('tls1.3')`, also meant no encryption.

Now `send()` closes the connection before the sign-in and throws a `MailerException` with the reason:
`No encrypted connection (STARTTLS), so nothing was sent: <answer of the server or error of the handshake>`.
With an unknown protocol it does not even connect: `Unknown protocol "tls1.3", so nothing was sent. …`

What to do when that hits you:

- **The certificate does not pass:** repair it, or name the server as its certificate does.
- **The protocol is unknown:** use one of the `SECURE_` constants. `Mailer::SECURE_TLS` covers TLS 1.3.
- **A trusted local server has no encryption:** say so, with its port if it is not 25:

  ```php
  $mailer->setProtocol(Mailer::SECURE_NONE, 1025);
  ```

Check code that calls `send()` without a `try`.

## Security: hidden recipients stay hidden
The addresses of `bcc()` were also written into a `Bcc` header, which every recipient could read. Only the server
gets them now.

## Security: no password left behind by `sendAsync()`
When the background mail ended with an exception, its payload file, which holds the password, stayed in the temporary
folder. The process now removes it after an error too, and the message of the exception reaches the error output. When
the process could not start or was stopped, `ThreadManager` removes the file as soon as you wait for the thread or ask
for its status.

## Added
- `Mailer::setProtocol(string $protocol, ?int $port = null)`: without a port the standard one of the protocol, as before.

## Fixed
- An answer of several lines in one packet, as nearly every server sends after `EHLO`, held each mail up for the
  whole response timeout, twice (10 seconds by default).
- A server that hung up in the middle of the conversation left `send()` in an endless loop.
- `to()`, `cc()`, `bcc()` and `replyTo()` without a name no longer raise a deprecation.

## Not covered
- When the process of `sendAsync()` could not start and nobody waits for the thread or asks for its status, the file with
  the password (mode 600) stays in the temporary folder.
- `SECURE_SSL…` still opens a plain connection first and asks for STARTTLS. Servers that expect encryption from the
  first byte (port 465) do not work.
- `send()` still goes on after a refused sign-in or recipient. It returns `false` when the server does not take the mail.
