<?php

namespace FleekyTransferBilling\Tests\Unit\Services;

use FleekyTransferBilling\Services\Notifier;
use PHPUnit\Framework\TestCase;

/** Review 2 #4: no log context above MAX_CONTEXT_BYTES. */
class NotifierTest extends TestCase
{
    public function testSmallContextsStayUnchanged()
    {
        $context = ['a' => [1, 2, 3], 'b' => 'x'];
        $this->assertSame($context, Notifier::fit($context));
    }

    public function testLargeListsAreCut()
    {
        $lines = [];
        for ($i = 0; $i < 2000; $i++) {
            $lines[] = ['transfer' => $i, 'name' => str_pad('Artikel', 40, 'x')];
        }
        $fitted = Notifier::fit(['route' => 'FL-AM', 'lines' => $lines, 'nested' => ['deep' => $lines]]);
        $this->assertLessThanOrEqual(Notifier::MAX_CONTEXT_BYTES, strlen(json_encode($fitted)));
        $this->assertSame('FL-AM', $fitted['route']);
        $this->assertSame(['more' => 'cut to ' . $fitted['_truncated']['listLimit']], end($fitted['lines']));
        $this->assertGreaterThan(Notifier::MAX_CONTEXT_BYTES, $fitted['_truncated']['bytes']);
    }

    public function testHopelessContextsKeepOnlyTheirKeys()
    {
        $fitted = Notifier::fit(['blob' => str_pad('', 40000, 'x'), 'code' => 1]);
        $this->assertSame(['blob', 'code'], $fitted['keys']);
        $this->assertSame(0, $fitted['_truncated']['listLimit']);
    }
}
