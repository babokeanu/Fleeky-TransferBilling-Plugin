<?php

namespace FleekyTransferBilling\Tests\Unit\Models;

use FleekyTransferBilling\Helpers\PeriodHelper;
use FleekyTransferBilling\Models\RunState;
use PHPUnit\Framework\TestCase;

/** Status per route and month (spec 5.10). */
class RunStateTest extends TestCase
{
    public function testRoundTripAndAttempts()
    {
        $state = RunState::create('FL-AM', '2026-12');
        $i = $state->startAttempt(PeriodHelper::parseDateTime('2027-01-01T06:10:00+01:00'), 'schedule', 'DIAGNOSE');
        $state->finishAttempt($i, RunState::RESULT_STOP, 'ZERO_PRICE', ['verdict' => 'STOP']);
        $state->setLastDiagnosis(['verdict' => 'STOP']);
        $copy = RunState::fromArray(json_decode(json_encode($state->toArray()), true), 'FL-AM', '2026-12');
        $this->assertSame($state->toArray(), $copy->toArray());
        $this->assertSame('ZERO_PRICE', $copy->attempts()[0]['code']);
        $this->assertTrue($copy->wasAttemptedOn('2027-01-01', PeriodHelper::timezone()));
        $this->assertFalse($copy->wasAttemptedOn('2027-01-02', PeriodHelper::timezone()));
        // 31.12. 23:30 UTC is 01.01. in Berlin
        $late = RunState::create('FL-AM', '2026-12');
        $late->startAttempt(PeriodHelper::parseDateTime('2026-12-31T23:30:00Z'), 'manual', 'DIAGNOSE');
        $this->assertTrue($late->wasAttemptedOn('2027-01-01', PeriodHelper::timezone()));
    }

    public function testAttemptsAreLimited()
    {
        $state = RunState::create('AM-FL', '2026-12');
        for ($n = 0; $n < 25; $n++) {
            $state->startAttempt(PeriodHelper::parseDateTime('2027-01-01T06:10:00+01:00')->modify('+' . $n . ' hours'), 'manual', 'DIAGNOSE');
        }
        $this->assertCount(RunState::MAX_ATTEMPTS, $state->attempts());
    }

    public function testStepsAreWriteOnceButTheArchiveKeepsItsHistory()
    {
        $state = RunState::create('FL-AM', '2026-12');
        $state->setStep(RunState::STEP_ORDER_CREATED, ['orderId' => 1]);
        $this->assertTrue($state->hasStep('order_created'));
        try {
            $state->setStep(RunState::STEP_ORDER_CREATED, ['orderId' => 2]);
            $this->fail('second order_created');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame(['orderId' => 1], $state->step('order_created'));
        }
        $state->recordArchive(['version' => 1, 'csvFile' => 'a_v1.csv']);
        $state->recordArchive(['version' => 2, 'csvFile' => 'a_v2.csv']);
        $archived = $state->step(RunState::STEP_ARCHIVED);
        $this->assertSame(2, $archived['version']);
        $this->assertSame([['version' => 1, 'csvFile' => 'a_v1.csv']], $archived['history']);
        $this->expectException(\InvalidArgumentException::class);
        $state->setStep('unknown', []);
    }

    public function testForeignOrUnknownStateIsRejected()
    {
        $data = RunState::create('FL-AM', '2026-12')->toArray();
        foreach ([['SB-AM', '2026-12'], ['FL-AM', '2026-11']] as $other) {
            try {
                RunState::fromArray($data, $other[0], $other[1]);
                $this->fail('accepted foreign state');
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('State belongs to', $e->getMessage());
            }
        }
        $data['schema'] = 2;
        $this->expectException(\InvalidArgumentException::class);
        RunState::fromArray($data, 'FL-AM', '2026-12');
    }
}
