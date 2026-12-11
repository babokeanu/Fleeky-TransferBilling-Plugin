<?php

namespace FleekyTransferBilling\Tests\Unit\Helpers;

use FleekyTransferBilling\Helpers\WriteGate;
use FleekyTransferBilling\Models\StopException;
use PHPUnit\Framework\TestCase;

class WriteGateTest extends TestCase
{
    /** @dataProvider table */
    public function testTable(string $mode, string $verdict, bool $created, $testContact, bool $open, string $reason, $target)
    {
        $decision = WriteGate::evaluate($mode, $verdict, $created, $testContact);
        $this->assertSame([$open, $reason, $target], [$decision['open'], $decision['reason'], $decision['target']]);
    }

    public function table(): array
    {
        return [
            'DIAGNOSE' => ['DIAGNOSE', 'READY', false, 5, false, 'MODE_DIAGNOSE', null],
            'TEST ready with test contact' => ['TEST', 'READY', false, 5, true, 'OK', 'testContact'],
            'TEST without test contact' => ['TEST', 'READY', false, null, false, 'TEST_CONTACT_MISSING', null],
            'TEST stop' => ['TEST', 'STOP', false, 5, false, 'VERDICT_STOP', null],
            'TEST nothing to bill' => ['TEST', 'NOTHING_TO_BILL', false, 5, false, 'NOTHING_TO_BILL', null],
            'LIVE ready' => ['LIVE', 'READY', false, null, true, 'OK', 'realContact'],
            'LIVE already created' => ['LIVE', 'READY', true, null, false, 'ALREADY_CREATED', null],
            'unknown mode' => ['x', 'READY', false, 5, false, 'MODE_DIAGNOSE', null],
        ];
    }

    public function testDecideIsAlwaysClosedInThisVersion()
    {
        foreach (['DIAGNOSE', 'TEST', 'LIVE'] as $mode) {
            $decision = WriteGate::decide($mode, 'READY', false, 5);
            $this->assertFalse($decision['open']);
            $this->assertSame('MODE_DIAGNOSE', $decision['reason']);
        }
    }

    public function testAssertPermits()
    {
        WriteGate::assertPermits(['open' => true], 'FL-AM', '2026-12');
        try {
            WriteGate::assertPermits(WriteGate::decide('LIVE', 'READY', false, 5), 'FL-AM', '2026-12');
            $this->fail('no stop');
        } catch (StopException $e) {
            $this->assertSame('WRITE_GATE', $e->stopCode());
            $this->assertSame('MODE_DIAGNOSE', $e->context()['reason']);
        }
    }
}
