<?php

namespace FleekyTransferBilling\Tests\Unit\Services;

use FleekyTransferBilling\Helpers\PeriodHelper;
use FleekyTransferBilling\Services\CounterpartClient;
use PHPUnit\Framework\TestCase;
use Plenty\Modules\Plugin\Libs\Contracts\LibraryCallContract;

class CounterpartClientTest extends TestCase
{
    public function testLoginOnceThenPagesAndNoSecretsInErrors()
    {
        $calls = [];
        $lib = $this->getMockBuilder(LibraryCallContract::class)->getMock();
        $lib->method('call')->willReturnCallback(function (string $name, array $params) use (&$calls) {
            $calls[] = $params;
            if ($params['action'] === 'login') {
                return ['ok' => true, 'status' => 200, 'token' => 'T', 'expires_in' => 10];
            }
            $page = $params['query']['page'];
            return ['ok' => true, 'status' => 200, 'meta' => ['request' => 'GET /rest/orders'], 'body' => [
                'totalsCount' => 3, 'lastPageNumber' => 2, 'isLastPage' => $page === 2,
                'entries' => $page === 1 ? [['id' => 1, 'typeId' => 15], ['id' => 2, 'typeId' => 1]] : [['id' => 3, 'typeId' => 15]],
            ]];
        });
        $client = new CounterpartClient($lib);
        $this->assertFalse($client->isConnected());
        $this->assertTrue($client->connect('https://p1.my.plentysystems.com', 'u', 'p')['ok']);
        $this->assertTrue($client->connect('https://p1.my.plentysystems.com', 'u', 'p')['ok'], 'reuses the token');
        $result = $client->transfers(PeriodHelper::cycleStart('2026-11'), PeriodHelper::cycleEnd('2026-11'));
        $this->assertSame([1, 3], array_column($result['transfers'], 'id'));
        $this->assertSame(['pages' => 2, 'complete' => true, 'totalsCount' => 3, 'lastPageNumber' => 2, 'otherOrderTypes' => 1], $result['info']);
        $this->assertSame(['login', 'get', 'get'], array_column($calls, 'action'));
        $this->assertSame(15, $calls[1]['query']['orderType']);
        $this->assertSame(['dates'], $calls[1]['query']['with']);
        $this->assertSame('T', $calls[1]['token']);
        $this->assertArrayNotHasKey('password', $calls[1]);
        $client->reset();
        $this->assertFalse($client->isConnected());
        $this->assertSame('not connected', $client->ordersByExternalId('UMB-FL-AM-2026-11')['error']);
    }

    public function testErrorsAreReadableAndSafe()
    {
        $lib = $this->getMockBuilder(LibraryCallContract::class)->getMock();
        $lib->method('call')->willReturnOnConsecutiveCalls(
            ['ok' => false, 'status' => 401, 'lib_error' => 'http 401', 'meta' => ['request' => 'POST /rest/login']],
            ['error' => true, 'error_no' => 7, 'error_msg' => 'timeout'],
            $this->throwException(new \RuntimeException('sdk down'))
        );
        $client = new CounterpartClient($lib);
        $this->assertSame('HTTP 401 http 401 (POST /rest/login)', $client->connect('https://p1.my.plentysystems.com', 'u', 'geheim')['error']);
        $this->assertSame('External SDK error 7: timeout', $client->connect('https://p1.my.plentysystems.com', 'u', 'geheim')['error']);
        $this->assertStringContainsString('sdk down', $client->connect('https://p1.my.plentysystems.com', 'u', 'geheim')['error']);
        $this->assertSame(3, $client->observations()['errors']);
    }

    /** Review 2 #6: exception texts of the SDK call never carry the password or the token into the log. */
    public function testSecretsAreMaskedInErrors()
    {
        $lib = $this->getMockBuilder(LibraryCallContract::class)->getMock();
        $lib->method('call')->willReturnCallback(function (string $name, array $params) {
            if ($params['action'] === 'login') {
                return ['ok' => true, 'status' => 200, 'token' => 'tok-geheim'];
            }
            throw new \RuntimeException('call failed with token tok-geheim and password pw-geheim');
        });
        $client = new CounterpartClient($lib);
        $client->connect('https://p1.my.plentysystems.com', 'u', 'pw-geheim');
        $error = $client->ordersByExternalId('UMB-FL-AM-2026-11')['error'];
        $this->assertStringContainsString('token *** and password ***', $error);
    }

    /** Verification #7: masked before cut, so a secret on the cut stays hidden. */
    public function testSecretOnTheCutIsMasked()
    {
        $lib = $this->getMockBuilder(LibraryCallContract::class)->getMock();
        $lib->method('call')->willReturnCallback(function (string $name, array $params) {
            throw new \RuntimeException(str_pad('', 270, 'x') . 'pw-sehr-geheim-und-lang');
        });
        $client = new CounterpartClient($lib);
        $error = $client->connect('https://p1.my.plentysystems.com', 'u', 'pw-sehr-geheim-und-lang')['error'];
        $this->assertStringNotContainsString('pw-sehr', $error);
    }
}
