<?php

/*
 * OAuth2 Client Bundle
 * Copyright (c) KnpUniversity <http://knpuniversity.com/>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace KnpU\OAuth2ClientBundle\Client;

use KnpU\OAuth2ClientBundle\Exception\InvalidStateException;
use KnpU\OAuth2ClientBundle\Exception\MissingAuthorizationCodeException;
use League\OAuth2\Client\Provider\Exception\IdentityProviderException;
use League\OAuth2\Client\Token\AccessToken;
use League\OAuth2\Client\Token\AccessTokenInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

/**
 * Subclass of OAuth2Client for handling OAuth 2.0 providers using PKCE extension (https://oauth.net/2/pkce/).
 *
 * @author Muhammad Lukman Nasaruddin (https://github.com/MLukman/)
 */
class OAuth2PKCEClient extends OAuth2Client
{
    public const VERIFIER_KEY = 'pkce_code_verifier';

    /**
     * Enhance the RedirectResponse prepared by OAuth2Client::redirect() with
     * PKCE code challenge and code challenge method parameters.
     *
     * @see OAuth2Client::redirect()
     *
     * @return RedirectResponse
     */
    public function redirect(array $scopes = [], array $options = [])
    {
        $this->getSession()->set(static::VERIFIER_KEY, $code_verifier = bin2hex(random_bytes(64)));
        $pkce = [
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $code_verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ];

        return parent::redirect($scopes, $options + $pkce);
    }

    /**
     * Enhance the token exchange calls by OAuth2Client::getAccessToken() with
     * PKCE code verifier parameter.
     *
     * The code verifier is removed from the session once it has been sent to
     * the OAuth2 server. A rejected callback (invalid state, missing code) does
     * not remove it, so it cannot break the authorization flow still in progress.
     *
     * If the token request itself fails, the verifier is removed too when the
     * client checks "state": the callback was then a genuine one, its authorization
     * code is spent, and replaying it must not reach the OAuth2 server again.
     * A stateless client cannot tell a genuine callback from a forged one, so it
     * keeps the verifier: a forged callback must not break the flow in progress.
     *
     * @see OAuth2Client::getAccessToken()
     *
     * @return AccessToken|AccessTokenInterface
     *
     * @throws \LogicException                   When there is no code verifier found in the session
     * @throws InvalidStateException
     * @throws MissingAuthorizationCodeException
     * @throws IdentityProviderException         If token cannot be fetched
     */
    public function getAccessToken(array $options = [])
    {
        $session = $this->getSession();

        if (!$session->has(static::VERIFIER_KEY)) {
            throw new \LogicException('Unable to fetch token from OAuth2 server because there is no PKCE code verifier stored in the session');
        }

        $pkce = ['code_verifier' => $session->get(static::VERIFIER_KEY)];

        try {
            $accessToken = parent::getAccessToken($options + $pkce);
        } catch (\Throwable $e) {
            // OAuth2Client removes the state only once the code was sent to the
            // OAuth2 server: if the state is still there, the callback was rejected
            // before the token request (invalid state, missing code, malformed
            // request...) and the flow in progress still needs the verifier
            if (!$this->isStateless() && !$session->has(self::OAUTH2_SESSION_STATE_KEY)) {
                $session->remove(static::VERIFIER_KEY);
            }

            throw $e;
        }

        $session->remove(static::VERIFIER_KEY);

        return $accessToken;
    }

    /**
     * @return SessionInterface
     */
    protected function getSession(bool $isPKCE = true)
    {
        return parent::getSession($isPKCE);
    }
}
