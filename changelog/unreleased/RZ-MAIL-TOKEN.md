# RZ-MAIL-TOKEN: sign in to a mail server with a token instead of a password

## Added
- **`Mailer::useToken(string $username, string $token)`** signs in with an OAuth 2.0 access token (`AUTH XOAUTH2`). Mail
  providers switch the sign-in with a password off, Microsoft 365 step by step from the end of January 2027 on. The last
  call of `useToken()` or `useLogin()` counts. `sendAsync()` works too.
- **`Razy\Security\OAuth\TokenEndpoint`** gets such a token. `clientCredentials()` is for a program that signs in for
  itself, without a person and without a browser (RFC 6749 §4.4):

  ```php
  $token = (new TokenEndpoint((new HttpClient())->withoutRedirects()))->clientCredentials(
      (new MicrosoftProvider($tenantId))->tokenUrl(),
      new OAuthConfig($clientId, $clientSecret, scopes: 'https://outlook.office365.com/.default'),
  );
  $mailer->useToken('sender@example.com', $token->accessToken);
  ```

## Fixed
- `send()` took a late answer of the mail server for the one to the next line. So it could report a mail as sent that the
  server had refused, or as not sent although it was. It now waits for the answer to `DATA`, and without `354` the mail
  stays here. Until now a server that refused got the lines of the mail as commands.
- The arguments in a stack trace no longer show the password, the token or the client secret (`#[SensitiveParameter]`).
- A token endpoint that refuses with status 200, or answers with a redirect that was not followed, is reported with its
  reason or its status. Before, the message only said that there was no `access_token`.
- **Behaviour change:** with `OAuthConfig(basicAuth: true)` the client ID and the secret go URL-encoded into the Basic header
  (RFC 6749 §2.3.1). Until now an ID with a colon could not work, and a secret with `%` or `+` arrived as another one.
  Letters, digits and `-._~` stay as they are. A provider that does not decode them now refuses other characters: use
  `basicAuth: false` there, if it takes both in the body.
- An `expires_in` beyond the range of an integer ended in a `TypeError`. The lifetime is now at most `PHP_INT_MAX`. A large
  negative one counted as a token without an end, and now as one that has ended.
- `sendAsync()` lost a mail in a charset other than UTF-8, or with a broken character. It arrives now.

## Good to know
- When the server does not take the token, `send()` throws a `MailerException` with the answer of the server, and sends
  nothing. With a password it still goes on and returns `false`.
- A server that does not know `AUTH XOAUTH2` never sees the token.
- A token only goes over an encrypted connection. With `SECURE_NONE`, `send()` throws a `MailerException` before it connects.
- A token of Microsoft or Google ends after about an hour. Get it right before the mail leaves. One token is enough for many
  mails.

## Unchanged
- `Security\OAuth\OAuth2` asks for its tokens as before. Its request moved to `TokenEndpoint`, with the repairs above.
