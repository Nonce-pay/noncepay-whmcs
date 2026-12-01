<?php

namespace NoncePay\Whmcs;

/**
 * Client for the NoncePay HTTP API. Calls only the configured base URL.
 */
final class Api
{
    const VERSION = '0.2.0';

    /** @var string */
    private $base;
    /** @var callable(string $url, string $method, ?string $body): array{0:int,1:string} */
    private $transport;
    /** @var callable|null fn(string $action, string $url, $response) for the WHMCS module log */
    private $logger;

    public function __construct(string $base, ?callable $transport = null, ?callable $logger = null)
    {
        $this->base = rtrim($base, '/');
        $this->transport = $transport ?: [self::class, 'curl'];
        $this->logger = $logger;
    }

    /**
     * @return array{id:string,url:string,success_token:string}
     * @throws ApiException
     */
    public function createCheckout(array $body): array
    {
        $checkout = $this->request('POST', '/v2/checkouts', [], $body);
        foreach (['id', 'url', 'success_token'] as $field) {
            if (!isset($checkout[$field]) || !is_string($checkout[$field]) || $checkout[$field] === '') {
                throw new ApiException('NoncePay answered /v2/checkouts without ' . $field);
            }
        }
        if (!preg_match('/^chk_[A-Za-z0-9]{1,60}$/', $checkout['id']) || strpos($checkout['url'], 'https://') !== 0) {
            throw new ApiException('NoncePay answered /v2/checkouts with an unexpected checkout');
        }
        return $checkout;
    }

    /** @throws ApiException */
    public function checkoutStatus(string $checkoutId): string
    {
        $body = $this->request('GET', '/v2/checkouts/' . rawurlencode($checkoutId));
        return isset($body['status']) && is_string($body['status']) ? $body['status'] : '';
    }

    /**
     * The status of a v1 payment link, for the links created before the module used API v2.
     *
     * @throws ApiException
     */
    public function linkStatus(string $linkId): string
    {
        $body = $this->request('GET', '/link/' . rawurlencode($linkId) . '/');
        return isset($body['link_status']) && is_string($body['link_status']) ? $body['link_status'] : '';
    }

    /** @throws ApiException */
    public function publicKey(): string
    {
        $body = $this->request('GET', '/v2/public-key');
        if (empty($body['pem']) || !is_string($body['pem'])) {
            throw new ApiException('NoncePay answered /v2/public-key without a key');
        }
        return $body['pem'];
    }

    /** @throws ApiException */
    private function request(string $method, string $path, array $query = [], ?array $payload = null): array
    {
        $url = $this->base . $path . ($query ? '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986) : '');
        $json = $payload === null ? null : (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        list($code, $raw) = call_user_func($this->transport, $url, $method, $json);
        $body = json_decode((string) $raw, true);
        if ($this->logger) {
            call_user_func($this->logger, $method . ' ' . $path, $json === null ? $url : $url . ' ' . $json, is_array($body) ? $body : (string) $raw);
        }
        if ($code === 0) {
            throw new ApiException('NoncePay API unreachable: ' . $raw);
        }
        if (!is_array($body)) {
            throw new ApiException(sprintf('NoncePay API %s answered HTTP %d with a non-JSON body', $path, $code));
        }
        if ($code < 200 || $code > 299 || (isset($body['status']) && $body['status'] === 'error')) {
            throw new ApiException(sprintf('NoncePay API %s error (HTTP %d): %s', $path, $code, self::errorMessage($body, $code)));
        }
        return $body;
    }

    /** v1 answers {"error": "…"}, v2 {"error": {"code", "message", "param"}}. */
    private static function errorMessage(array $body, int $code): string
    {
        $error = $body['error'] ?? null;
        if (is_string($error)) {
            return $error;
        }
        if (is_array($error) && isset($error['message']) && is_string($error['message'])) {
            $code = isset($error['code']) && is_string($error['code']) ? $error['code'] . ': ' : '';
            $param = isset($error['param']) && is_string($error['param']) ? ' (' . $error['param'] . ')' : '';
            return $code . $error['message'] . $param;
        }
        return 'HTTP ' . $code;
    }

    /**
     * @return array{0:int,1:string} HTTP status (0 when unreachable) and body (or the error).
     */
    public static function curl(string $url, string $method = 'GET', ?string $body = null): array
    {
        $headers = ['Accept: application/json'];
        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
            CURLOPT_USERAGENT => 'NoncePay-for-WHMCS/' . self::VERSION,
        ];
        if ($method === 'POST') {
            $options[CURLOPT_POST] = true;
            $options[CURLOPT_POSTFIELDS] = (string) $body;
            $headers[] = 'Content-Type: application/json';
        }
        $options[CURLOPT_HTTPHEADER] = $headers;
        $ch = curl_init($url);
        curl_setopt_array($ch, $options);
        $response = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        curl_close($ch);
        if ($response === false) {
            return [0, $error];
        }
        return [$code, (string) $response];
    }
}
