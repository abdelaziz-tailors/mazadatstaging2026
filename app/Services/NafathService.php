<?php
namespace App\Services;

use GuzzleHttp\Client;
use Illuminate\Support\Str;

class NafathService
{
    private Client $http;
    public function __construct(?Client $http = null) { $this->http = $http ?? new Client(); }

    private function request(string $path, array $body, array $query = [], string $method = 'POST'): array
    {
        try {
            $base = config('services.nafath.SERVER_URL');
            if (parse_url($base, PHP_URL_SCHEME) !== 'https') { throw new \LogicException('HTTPS required'); }
            $ip = request()->ip();
            $serverIp = config('services.nafath.server_public_ip');
            if (! filter_var($ip, FILTER_VALIDATE_IP) || ! filter_var($serverIp, FILTER_VALIDATE_IP)) {
                throw new \LogicException('Nafath IP configuration required');
            }
            $headers = ['Accept' => 'application/json', 'Content-Type' => 'application/json',
                'APP-ID' => config('services.nafath.APP_ID'), 'APP-KEY' => config('services.nafath.APP_KEY'),
                'X-Forwarded-For' => $ip.','.$serverIp];
            $response = $this->http->request($method, rtrim($base, '/').'/'.$path, [
                'headers' => $headers, 'body' => $method === 'GET' ? null : json_encode($body, JSON_THROW_ON_ERROR), 'query' => $query,
                'connect_timeout' => 5, 'timeout' => (int) config('services.nafath.http_timeout', 10), 'verify' => true, 'allow_redirects' => false,
            ]);
            $data = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
            if ($response->getStatusCode() < 200 || $response->getStatusCode() >= 300 || ! is_array($data)) {
                throw new \UnexpectedValueException('Invalid response');
            }
            return ['success' => true, 'status_code' => 200, 'data' => $data];
        } catch (\Throwable $e) {
            return ['success' => false, 'status_code' => 502, 'data' => null, 'error' => 'Nafath provider unavailable'];
        }
    }

    public function sendMfaRequest(string $nationalId, string $service, string $locale = 'ar', ?string $requestId = null): array
    {
        $requestId = $requestId ?? (string) Str::uuid();
        return $this->request('api/v1/mfa/request', ['nationalId' => $nationalId, 'service' => $service],
            ['local' => $locale, 'requestId' => $requestId]) + ['request_id' => $requestId];
    }

    public function getRequestStatus(string $nationalId, string $transId, string $random): array
    {
        return $this->request('api/v1/mfa/request/status', compact('nationalId', 'transId', 'random'));
    }

    public function getJwk(): array
    {
        return $this->request('api/v1/mfa/jwk', [], [], 'GET');
    }
}
