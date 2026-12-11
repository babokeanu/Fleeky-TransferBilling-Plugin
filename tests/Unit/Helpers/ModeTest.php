<?php

namespace FleekyTransferBilling\Tests\Unit\Helpers;

use FleekyTransferBilling\Helpers\Mode;
use PHPUnit\Framework\TestCase;

/** Spec 5.7: DIAGNOSE is the default, v0.1 caps every mode to DIAGNOSE. */
class ModeTest extends TestCase
{
    public function testNormalizeAndEffective()
    {
        $this->assertSame('DIAGNOSE', Mode::normalize(''));
        $this->assertSame('DIAGNOSE', Mode::normalize(null));
        $this->assertSame('DIAGNOSE', Mode::normalize('foo'));
        $this->assertSame('LIVE', Mode::normalize(' live '));
        $this->assertSame('TEST', Mode::effective('LIVE', 'TEST'));
        $this->assertSame('DIAGNOSE', Mode::effective('LIVE', ''));
        $this->assertSame('LIVE', Mode::effective('LIVE', 'LIVE'));
    }

    public function testVersionCapIsDiagnose()
    {
        $this->assertSame('DIAGNOSE', Mode::MAX_SUPPORTED);
        foreach (['DIAGNOSE', 'TEST', 'LIVE'] as $mode) {
            $this->assertSame('DIAGNOSE', Mode::capToSupported($mode));
            $this->assertFalse(Mode::mayWriteOrder($mode));
            $this->assertFalse(Mode::mayUseRealCounterparty($mode));
            $this->assertFalse(Mode::mayMailTestAddress($mode));
            $this->assertSame('diagnose/', Mode::storageRoot($mode), 'v0.1 stores everything under diagnose/');
        }
    }
}
