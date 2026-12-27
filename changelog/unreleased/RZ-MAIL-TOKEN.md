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

## Good to know
- When the server does not take the token, `send()` throws a `MailerException` with the answer of the server, and sends
  nothing. With a password it still goes on and returns `false`.
- A server that does not know `AUTH XOAUTH2` never sees the token.
- A token only goes over an encrypted connection. With `SECURE_NONE`, `send()` throws a `MailerException` before it connects.
- A token of Microsoft or Google ends after about an hour. Get it right before the mail leaves. One token is enough for many
  mails.

## Unchanged
- `Security\OAuth\OAuth2` asks for its tokens as before. Its request moved to `TokenEndpoint`.
