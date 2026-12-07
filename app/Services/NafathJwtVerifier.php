<?php

namespace App\Services;

use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Cache;

class NafathJwtVerifier
{
    private NafathService $provider;

    public function __construct(NafathService $provider) { $this->provider = $provider; }

    private function keys(bool $refresh): array
    {
        $cacheKey = 'nafath:jwk:'.hash('sha256', (string) config('services.nafath.SERVER_URL').config('services.nafath.APP_ID'));
        if (! $refresh && is_array($keys = Cache::get($cacheKey))) { return $keys; }
        $result = $this->provider->getJwk();
        abort_unless($result['success'] ?? false, 503, 'Identity key service unavailable.');
        $keys = $result['data']['keys'] ?? null;
        abort_unless(is_array($keys) && count($keys) > 0 && count($keys) <= 20, 503, 'Identity key service unavailable.');
        $validated = [];
        try {
            foreach ($keys as $key) {
                if (($key['kty'] ?? null) !== 'RSA' || ($key['use'] ?? null) !== 'sig'
                    || ($key['alg'] ?? null) !== 'RS256' || ! is_string($key['kid'] ?? null)
                    || $key['kid'] === '' || isset($validated[$key['kid']]) || isset($key['d'])) {
                    throw new \UnexpectedValueException();
                }
                foreach (['n', 'e'] as $part) {
                    if (! is_string($key[$part] ?? null) || ! preg_match('/^[A-Za-z0-9_-]+$/D', $key[$part])) {
                        throw new \UnexpectedValueException();
                    }
                }
                $parsed = JWK::parseKey($key);
                $details = openssl_pkey_get_details($parsed->getKeyMaterial());
                if (! $details || $details['bits'] < 2048) { throw new \UnexpectedValueException(); }
                $validated[$key['kid']] = $key;
            }
        } catch (\Throwable $e) { abort(503, 'Identity key service unavailable.'); }
        Cache::put($cacheKey, $validated, max(60, min(86400, (int) config('services.nafath.jwk_cache_seconds', 3600))));
        return $validated;
    }

    public function verify(string $token): array
    {
        abort_unless(config('services.nafath.issuer') && config('services.nafath.audience'), 503, 'Identity verification configuration required.');
        try {
            $parts = explode('.', $token);
            if (count($parts) !== 3) { throw new \UnexpectedValueException(); }
            $header = json_decode(JWT::urlsafeB64Decode($parts[0]), true, 16, JSON_THROW_ON_ERROR);
            if (($header['alg'] ?? null) !== 'RS256' || ! is_string($header['kid'] ?? null)
                || isset($header['crit']) || strlen($header['kid']) > 255) { throw new \UnexpectedValueException(); }
        } catch (\Throwable $e) { abort(422, 'Invalid identity evidence.'); }
        $keys = $this->keys(false);
        if (! isset($keys[$header['kid']])) {
            // Bound refreshes across requests to prevent an unknown-kid fetch storm.
            if (Cache::add('nafath:jwk:refresh:'.hash('sha256', (string) config('services.nafath.SERVER_URL')), true, 5)) {
                $keys = $this->keys(true);
            }
        }
        abort_unless(isset($keys[$header['kid']]), 422, 'Invalid identity evidence.');
        $previousLeeway = JWT::$leeway;
        try {
            $skew = max(0, min(60, (int) config('services.nafath.clock_skew_seconds', 30)));
            JWT::$leeway = $skew;
            $claims = (array) JWT::decode($token, JWK::parseKey($keys[$header['kid']]));
            foreach (['exp', 'iat', 'nbf'] as $name) {
                if (! isset($claims[$name]) || ! is_int($claims[$name])) { throw new \UnexpectedValueException(); }
            }
            $now = time();
            if ($claims['iat'] > $now + $skew || $claims['nbf'] > $now + $skew
                || $claims['exp'] <= $now - $skew || $claims['iat'] > $claims['exp']
                || $claims['nbf'] > $claims['exp']
                || ($claims['iss'] ?? null) !== config('services.nafath.issuer')
                || ($claims['aud'] ?? null) !== config('services.nafath.audience')
                || ! is_string($claims['transId'] ?? null) || $claims['transId'] === ''
                || ! in_array($claims['status'] ?? null, ['COMPLETED', 'REJECTED', 'EXPIRED'], true)) {
                throw new \UnexpectedValueException();
            }
            return $claims;
        } catch (\Throwable $e) { abort(422, 'Invalid identity evidence.'); }
        finally { JWT::$leeway = $previousLeeway; }
    }
}
