<?php

namespace NoncePay\Whmcs\Tests\Support;

use NoncePay\Whmcs\Api;

/**
 * A transport answering NoncePay routes from canned responses, recording every URL called and every body sent.
 */
final class FakeApi
{
    /** @var string[] */
    public $calls = [];
    /** @var array<int,array{method:string,body:?string}> */
    public $requests = [];
    /** @var array<string,array{0:int,1:string}> path prefix => response */
    public $responses = [];
    /** @var int */
    private $created = 0;

    public function api(): Api
    {
        return new Api('https://api.test', function (string $url, string $method = 'GET', ?string $body = null) {
            $this->calls[] = $url;
            $this->requests[] = ['method' => $method, 'body' => $body];
            $path = (string) parse_url($url, PHP_URL_PATH);
            foreach ($this->responses as $prefix => $response) {
                if (strpos($path, $prefix) === 0) {
                    return $response;
                }
            }
            if ($path === '/v2/checkouts' && $method === 'POST') {
                $this->created++;
                $uuid = sprintf('00000000-0000-4000-8000-%012d', $this->created);
                return [201, json_encode([
                    'object' => 'checkout',
                    'id' => sprintf('chk_%022d', $this->created),
                    'url' => 'https://checkout.noncepay.app/?id=' . $uuid,
                    'success_token' => 'token-' . $this->created,
                    'status' => 'open',
                ])];
            }
            if (strpos($path, '/v2/checkouts/') === 0) {
                return [200, json_encode(['object' => 'checkout', 'status' => 'open'])];
            }
            if (strpos($path, '/link/') === 0) {
                return [200, json_encode(['status' => 'success', 'link_status' => 'open'])];
            }
            return [404, json_encode(['error' => ['code' => 'not_found', 'message' => 'Resource not found', 'param' => null]])];
        });
    }

    /** The JSON body of the request at $index. */
    public function body(int $index): array
    {
        return json_decode((string) $this->requests[$index]['body'], true);
    }

    public function count(string $path, string $method = 'POST'): int
    {
        $count = 0;
        foreach ($this->calls as $i => $url) {
            if (parse_url($url, PHP_URL_PATH) === $path && $this->requests[$i]['method'] === $method) {
                $count++;
            }
        }
        return $count;
    }
}
