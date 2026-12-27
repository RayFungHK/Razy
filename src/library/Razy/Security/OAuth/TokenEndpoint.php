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

namespace Razy\Security\OAuth;

use Razy\Exception\OAuthException;
use Razy\Http\ClientInterface;
use Razy\Http\HttpTransportException;
use SensitiveParameter;

/**
 * The token endpoint of a provider: one form goes there, one token comes back, and a refusal says why (RFC 6749 §5).
 *
 * `OAuth2` uses it for people who sign in. A program that signs in for itself, without a person and without a browser,
 * calls `clientCredentials()` directly.
 */
final class TokenEndpoint
{
    public function __construct(private readonly ClientInterface $client)
    {
    }

    /**
     * Get a token for the program itself (RFC 6749 §4.4), such as one for `Mailer::useToken()`.
     *
     * There is no refresh token: ask again when it ends.
     */
    public function clientCredentials(#[SensitiveParameter] string $url, OAuthConfig $config): TokenResponse
    {
        $scope = $config->scopes === '' ? [] : ['scope' => $config->scopes];

        return $this->request($url, ['grant_type' => 'client_credentials'] + $scope, $config);
    }

    /**
     * @param array<string,string> $params form fields (secrets stay out of logs — this method never logs)
     */
    public function request(#[SensitiveParameter] string $url, array $params, OAuthConfig $config): TokenResponse
    {
        $headers = [
            'Content-Type' => 'application/x-www-form-urlencoded',
            'Accept' => 'application/json',
        ];

        if ($config->basicAuth) {
            // RFC 6749 §2.3.1 — secret in the Basic header, never in the body
            $headers['Authorization'] = 'Basic ' . \base64_encode($config->clientId . ':' . $config->clientSecret);
        } else {
            $params['client_id'] = $config->clientId;

            if ($config->clientSecret !== '') {
                $params['client_secret'] = $config->clientSecret;
            }
        }

        try {
            $response = $this->client->send('POST', $url, [
                'headers' => $headers,
                'raw_body' => \http_build_query($params, '', '&'),
            ]);
        } catch (HttpTransportException $e) {
            throw new OAuthException('Token endpoint unreachable: ' . $e->getMessage(), 0, $e);
        }

        $data = $response->data(); // Content-Type aware: json OR urlencoded (GitHub's default) — §5 G8

        if ($response->status() >= 400) {
            $error = \is_array($data) && isset($data['error']) && \is_string($data['error'])
                ? $data['error']
                : 'http_' . $response->status();
            $description = \is_array($data) && isset($data['error_description']) && \is_string($data['error_description'])
                ? ': ' . $data['error_description']
                : '';

            throw new OAuthException('Token endpoint error "' . $error . '"' . $description, $response->status());
        }

        if (!\is_array($data) || !isset($data['access_token']) || !\is_string($data['access_token']) || $data['access_token'] === '') {
            throw new OAuthException('Token response carries no access_token.');
        }

        return TokenResponse::fromArray($data);
    }
}
