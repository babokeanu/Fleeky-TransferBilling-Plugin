<?php

namespace FleekyTransferBilling\Tests\Unit\Helpers;

use FleekyTransferBilling\Helpers\Checksum;
use PHPUnit\Framework\TestCase;

class ChecksumTest extends TestCase
{
    public function testSha256()
    {
        $this->assertSame(Checksum::ABC_DIGEST, Checksum::sha256('abc'));
        $this->assertTrue(Checksum::selfTest());
        $this->assertSame('ba7816bf8f01', Checksum::short(Checksum::ABC_DIGEST));
    }

    public function testCanonicalJsonIgnoresKeyOrderButNotListOrder()
    {
        $this->assertSame(Checksum::ofData(['b' => 1, 'a' => ['y' => 2, 'x' => 3]]), Checksum::ofData(['a' => ['x' => 3, 'y' => 2], 'b' => 1]));
        $this->assertNotSame(Checksum::ofData(['l' => [1, 2]]), Checksum::ofData(['l' => [2, 1]]));
        $this->assertSame('{"a":"ü/","b":1.0}', Checksum::canonicalJson(['b' => 1.0, 'a' => 'ü/']));
        $this->assertSame('[]', Checksum::canonicalJson([]));
    }
}
