<?php

namespace FleekyTransferBilling\Tests\Unit\Lib;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../resources/lib/FtbPlentyHttp.php';

/** External SDK script (spec 6): only login + GET /rest/orders, only plentysystems.com, secrets masked. */
class FtbPlentyHttpTest extends TestCase
{
    /** @var array[] */
    private $requests = [];

    protected function setUp(): void
    {
        $this->requests = [];
        \FtbPlentyHttp::$transport = function ($method, $url, array $headers, $body, $timeout) {
            $this->requests[] = compact('method', 'url', 'headers', 'body', 'timeout');
            if ($method === 'POST') {
                $data = json_decode($body, true);
                return $data['password'] === 'pw-ok'
                    ? ['status' => 200, 'headers' => [], 'body' => '{"token_type":"Bearer","expires_in":86400,"access_token":"tok-1","refresh_token":"ref-1"}', 'error' => '']
                    : ['status' => 401, 'headers' => [], 'body' => '{"error":"wrong password pw-bad"}', 'error' => ''];
            }
            if (strpos($url, 'fail500') !== false) {
                return ['status' => 500, 'headers' => [], 'body' => 'boom tok-1', 'error' => ''];
            }
            return ['status' => 200, 'headers' => ['x-plenty-global-short-period-calls-left' => '39'], 'body' => '{"page":1,"isLastPage":true,"entries":[]}', 'error' => ''];
        };
    }

    protected function tearDown(): void
    {
        \FtbPlentyHttp::$transport = null;
    }

    public function testLoginReturnsOnlyTheAccessToken()
    {
        $result = \FtbPlentyHttp::handle(['action' => 'login', 'base_url' => 'https://p25661.my.plentysystems.com', 'username' => 'leser', 'password' => 'pw-ok']);
        $this->assertTrue($result['ok']);
        $this->assertSame('tok-1', $result['token']);
        $this->assertSame(86400, $result['expires_in']);
        $this->assertStringNotContainsString('ref-1', json_encode($result));
        $this->assertStringNotContainsString('pw-ok', json_encode($result));
        $this->assertSame('POST', $this->requests[0]['method']);
        $this->assertSame('https://p25661.my.plentysystems.com/rest/login', $this->requests[0]['url']);
    }

    public function testFailedLoginMasksThePassword()
    {
        $result = \FtbPlentyHttp::handle(['action' => 'login', 'base_url' => 'https://p25661.my.plentysystems.com', 'username' => 'leser', 'password' => 'pw-bad']);
        $this->assertFalse($result['ok']);
        $this->assertSame(401, $result['status']);
        $this->assertStringNotContainsString('pw-bad', json_encode($result));
        $this->assertStringContainsString('***', $result['body_snippet']);
    }

    public function testGetOrders()
    {
        $result = \FtbPlentyHttp::handle([
            'action' => 'get', 'base_url' => 'https://p49768.my.plentysystems.com', 'token' => 'tok-1', 'path' => '/rest/orders',
            'query' => ['orderType' => 15, 'createdAtFrom' => '2026-11-01T00:00:00+01:00', 'with' => ['dates'], 'page' => 1, 'itemsPerPage' => 100],
        ]);
        $this->assertTrue($result['ok']);
        $this->assertSame(['page' => 1, 'isLastPage' => true, 'entries' => []], $result['body']);
        $this->assertSame('GET', $this->requests[0]['method']);
        $this->assertSame('https://p49768.my.plentysystems.com/rest/orders?orderType=15&createdAtFrom=2026-11-01T00%3A00%3A00%2B01%3A00&with%5B%5D=dates&page=1&itemsPerPage=100', $this->requests[0]['url']);
        $this->assertContains('Authorization: Bearer tok-1', $this->requests[0]['headers']);
        $this->assertSame(['x-plenty-global-short-period-calls-left' => '39'], $result['meta']['rate']);
        $this->assertStringNotContainsString('tok-1', json_encode($result));
    }

    public function testErrorsMaskTheToken()
    {
        $result = \FtbPlentyHttp::handle(['action' => 'get', 'base_url' => 'https://fail500.plentysystems.com', 'token' => 'tok-1', 'path' => '/rest/orders/5', 'query' => []]);
        $this->assertSame([false, 500, 'http 500'], [$result['ok'], $result['status'], $result['lib_error']]);
        $this->assertSame('boom ***', $result['body_snippet']);
    }

    /** @dataProvider refused */
    public function testRefusedRequestsSendNothing(array $params, string $error)
    {
        $result = \FtbPlentyHttp::handle($params + ['token' => 'tok-1', 'query' => []]);
        $this->assertFalse($result['ok']);
        $this->assertStringStartsWith($error, $result['lib_error']);
        $this->assertSame([], $this->requests);
    }

    public function refused(): array
    {
        $base = 'https://p25661.my.plentysystems.com';
        return [
            'http' => [['action' => 'get', 'base_url' => 'http://p25661.my.plentysystems.com', 'path' => '/rest/orders'], 'base_url must be an https URL'],
            'foreign host' => [['action' => 'get', 'base_url' => 'https://evil.example.com', 'path' => '/rest/orders'], 'base_url host'],
            'lookalike host' => [['action' => 'get', 'base_url' => 'https://plentysystems.com.evil.de', 'path' => '/rest/orders'], 'base_url host'],
            'path in base' => [['action' => 'get', 'base_url' => $base . '/x', 'path' => '/rest/orders'], 'base_url must not contain a path'],
            'port' => [['action' => 'get', 'base_url' => 'https://p25661.my.plentysystems.com:8443', 'path' => '/rest/orders'], 'base_url must not contain'],
            'items' => [['action' => 'get', 'base_url' => $base, 'path' => '/rest/items/variations'], 'path not allowed'],
            'order status' => [['action' => 'get', 'base_url' => $base, 'path' => '/rest/orders/statuses'], 'path not allowed'],
            'traversal' => [['action' => 'get', 'base_url' => $base, 'path' => '/rest/orders/1/../../login'], 'path not allowed'],
            'query key' => [['action' => 'get', 'base_url' => $base, 'path' => '/rest/orders', 'query' => ['contactId' => 1]], 'query parameter not allowed'],
            'nested query' => [['action' => 'get', 'base_url' => $base, 'path' => '/rest/orders', 'query' => ['with' => [['x']]]], 'query parameter must be scalar'],
            'no token' => [['action' => 'get', 'base_url' => $base, 'path' => '/rest/orders', 'token' => ''], 'token missing'],
            'other action' => [['action' => 'put', 'base_url' => $base, 'path' => '/rest/orders'], 'unknown action'],
            'login without password' => [['action' => 'login', 'base_url' => $base, 'username' => 'x', 'password' => ''], 'username or password missing'],
        ];
    }

    public function testBuildQuery()
    {
        $this->assertSame('a=1&with%5B%5D=x&with%5B%5D=y&b=true', \FtbPlentyHttp::buildQuery(['a' => 1, 'with' => ['x', 'y'], 'n' => null, 'b' => true]));
    }
}
