<?php

namespace App\Services;

use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class OidcTokenValidator
{
    public const ALLOWED_ALGS = [
        'RS256',
        'RS384',
        'RS512',
        'ES256',
        'ES384',
        'ES512',
        'PS256',
    ];

    /**
     * Validate a Keycloak OIDC ID token's signature, algorithm, iss, aud, exp, and nonce.
     *
     * @throws \RuntimeException
     */
    public function validate(string $idToken, string $expectedNonce, ?array $jwksOverride = null): object
    {
        if (trim($idToken) === '' || trim($expectedNonce) === '') {
            throw new \RuntimeException('Missing ID token or expected nonce.');
        }

        $parts = explode('.', $idToken);
        if (count($parts) !== 3) {
            throw new \RuntimeException('Malformed JWT structure.');
        }

        $headerJson = JWT::urlsafeB64Decode($parts[0]);
        $header = json_decode($headerJson, true);
        if (!is_array($header)) {
            throw new \RuntimeException('Invalid JWT header.');
        }

        $alg = $header['alg'] ?? null;
        if (!is_string($alg) || !in_array($alg, self::ALLOWED_ALGS, true)) {
            throw new \RuntimeException('Unsupported or insecure JWT signing algorithm.');
        }

        $jwks = $jwksOverride ?? $this->fetchJwks();
        if (empty($jwks['keys']) || !is_array($jwks['keys'])) {
            throw new \RuntimeException('OIDC JWKS key set is empty or invalid.');
        }

        try {
            $keys = JWK::parseKeySet($jwks, $alg);
            $claims = JWT::decode($idToken, $keys);
        } catch (\Throwable $e) {
            throw new \RuntimeException('ID token signature or expiration verification failed: ' . $e->getMessage(), 0, $e);
        }

        $this->validateClaims($claims, $expectedNonce);

        return $claims;
    }

    /**
     * Fetch and cache the Keycloak realm's JWKS keys.
     */
    public function fetchJwks(): array
    {
        $issuer = $this->getExpectedIssuer();
        $cacheKey = 'keycloak_jwks_' . sha1($issuer);
        $ttl = max(60, (int) config('services.keycloak.jwks_cache_ttl', 3600));

        return Cache::remember($cacheKey, $ttl, function () use ($issuer) {
            $response = Http::timeout(5)->get($issuer . '/protocol/openid-connect/certs');
            if (!$response->successful()) {
                throw new \RuntimeException('Unable to retrieve OIDC JWKS endpoint.');
            }

            $data = $response->json();
            if (!is_array($data) || empty($data['keys'])) {
                throw new \RuntimeException('Invalid JWKS payload returned by OIDC provider.');
            }

            return $data;
        });
    }

    /**
     * Compute expected Keycloak realm issuer URL.
     */
    public function getExpectedIssuer(): string
    {
        $baseUrl = (string) config('services.keycloak.base_url');
        $realm = (string) config('services.keycloak.realms');

        if (trim($baseUrl) === '' || trim($realm) === '') {
            throw new \RuntimeException('Keycloak issuer configuration is incomplete.');
        }

        return rtrim($baseUrl, '/') . '/realms/' . trim($realm, '/');
    }

    /**
     * Validate standard OIDC claims (iss, exp, aud, azp, nonce, sub).
     */
    protected function validateClaims(object $claims, string $expectedNonce): void
    {
        $expectedIssuer = $this->getExpectedIssuer();
        if (!isset($claims->iss) || !is_string($claims->iss) || !hash_equals($expectedIssuer, rtrim($claims->iss, '/'))) {
            throw new \RuntimeException('ID token issuer mismatch.');
        }

        if (!isset($claims->exp) || !is_numeric($claims->exp) || (int) $claims->exp <= time()) {
            throw new \RuntimeException('ID token has expired.');
        }

        $clientId = (string) config('services.keycloak.client_id');
        if ($clientId === '') {
            throw new \RuntimeException('Keycloak client_id is not configured.');
        }

        if (!isset($claims->aud)) {
            throw new \RuntimeException('ID token audience claim missing.');
        }

        if (is_string($claims->aud)) {
            if (!hash_equals($clientId, $claims->aud)) {
                throw new \RuntimeException('ID token audience mismatch.');
            }
        } elseif (is_array($claims->aud)) {
            if (!in_array($clientId, $claims->aud, true)) {
                throw new \RuntimeException('ID token audience does not include this client.');
            }

            if (count($claims->aud) > 1) {
                if (!isset($claims->azp) || !is_string($claims->azp) || !hash_equals($clientId, $claims->azp)) {
                    throw new \RuntimeException('ID token authorized party (azp) mismatch.');
                }
            }
        } else {
            throw new \RuntimeException('Invalid ID token audience format.');
        }

        if (!isset($claims->nonce) || !is_string($claims->nonce) || !hash_equals($expectedNonce, $claims->nonce)) {
            throw new \RuntimeException('ID token nonce mismatch.');
        }

        if (!isset($claims->sub) || !is_string($claims->sub) || trim($claims->sub) === '') {
            throw new \RuntimeException('ID token subject (sub) missing.');
        }
    }
}
