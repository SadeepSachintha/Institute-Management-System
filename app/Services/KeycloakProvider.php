<?php

namespace App\Services;

use Illuminate\Support\Arr;
use Laravel\Socialite\Two\AbstractProvider;
use Laravel\Socialite\Two\InvalidStateException;
use Laravel\Socialite\Two\ProviderInterface;
use Laravel\Socialite\Two\User;

class KeycloakProvider extends AbstractProvider implements ProviderInterface
{
    public const NONCE_SESSION_KEY = 'sso_oidc_nonce';

    protected $scopeSeparator = ' ';

    protected $scopes = ['openid', 'profile', 'email'];

    /**
     * Disable stateless mode to guarantee strict CSRF state and OIDC nonce validation.
     */
    public function stateless()
    {
        throw new \LogicException('Stateless mode is disabled for Keycloak OIDC security.');
    }

    protected function getAuthUrl($state)
    {
        return $this->buildAuthUrlFromBase($this->getBaseUrl() . '/protocol/openid-connect/auth', $state);
    }

    protected function getCodeFields($state = null)
    {
        $nonce = bin2hex(random_bytes(32));
        $this->request->session()->put(self::NONCE_SESSION_KEY, $nonce);

        return array_merge(parent::getCodeFields($state), [
            'nonce' => $nonce,
        ]);
    }

    protected function hasInvalidState()
    {
        $sessionState = $this->request->session()->pull('state');
        $requestState = (string) $this->request->input('state', '');

        if (!is_string($sessionState) || $sessionState === '' || $requestState === '') {
            return true;
        }

        return !hash_equals($sessionState, $requestState);
    }

    protected function getTokenUrl()
    {
        return $this->getBaseUrl() . '/protocol/openid-connect/token';
    }

    protected function getUserByToken($token)
    {
        $response = $this->getHttpClient()->get($this->getBaseUrl() . '/protocol/openid-connect/userinfo', [
            'headers' => [
                'Authorization' => 'Bearer ' . $token,
            ],
        ]);

        return json_decode((string) $response->getBody(), true) ?? [];
    }

    public function user()
    {
        if ($this->user) {
            return $this->user;
        }

        if ($this->hasInvalidState()) {
            throw new InvalidStateException('Invalid OAuth2 state parameter.');
        }

        $expectedNonce = $this->request->session()->pull(self::NONCE_SESSION_KEY);
        if (!is_string($expectedNonce) || $expectedNonce === '') {
            throw new InvalidStateException('Missing OIDC nonce in session.');
        }

        $response = $this->getAccessTokenResponse($this->getCode());
        $idToken = Arr::get($response, 'id_token');
        if (!is_string($idToken) || $idToken === '') {
            throw new \RuntimeException('Missing ID token in Keycloak token response.');
        }

        $claims = app(OidcTokenValidator::class)->validate($idToken, $expectedNonce);

        $accessToken = Arr::get($response, 'access_token');
        $userInfo = is_string($accessToken) && $accessToken !== ''
            ? $this->getUserByToken($accessToken)
            : [];

        if (isset($userInfo['sub']) && !hash_equals((string) $claims->sub, (string) $userInfo['sub'])) {
            throw new \RuntimeException('OIDC subject mismatch between ID token and UserInfo.');
        }

        $mergedUser = array_merge($userInfo, [
            'sub' => (string) $claims->sub,
            'email' => $claims->email ?? ($userInfo['email'] ?? null),
            'email_verified' => (bool) ($claims->email_verified ?? ($userInfo['email_verified'] ?? false)),
            'name' => $claims->name ?? ($userInfo['name'] ?? null),
            'preferred_username' => $claims->preferred_username ?? ($userInfo['preferred_username'] ?? null),
        ]);

        $this->user = $this->mapUserToObject($mergedUser);

        return $this->user
            ->setToken($accessToken)
            ->setRefreshToken(Arr::get($response, 'refresh_token'))
            ->setExpiresIn(Arr::get($response, 'expires_in'));
    }

    protected function mapUserToObject(array $user)
    {
        return (new User)->setRaw($user)->map([
            'id' => $user['sub'] ?? null,
            'nickname' => $user['preferred_username'] ?? null,
            'name' => $user['name'] ?? null,
            'email' => $user['email'] ?? null,
            'avatar' => null,
        ]);
    }

    protected function getBaseUrl()
    {
        $baseUrl = config('services.keycloak.base_url');
        $realm = config('services.keycloak.realms');

        return rtrim((string) $baseUrl, '/') . '/realms/' . trim((string) $realm, '/');
    }
}
