<?php

namespace FleekyTransferBilling\Tests\Unit\Services;

use FleekyTransferBilling\Helpers\PeriodHelper;
use FleekyTransferBilling\Services\StateStore;
use FleekyTransferBilling\Tests\Unit\Support\MemoryStorage;
use FleekyTransferBilling\Tests\Unit\Support\Unguard;
use PHPUnit\Framework\TestCase;

/** Status files per route and month, fail closed (Douglas StateStore, spec 5.10). */
class StateStoreTest extends TestCase
{
    public function testKeys()
    {
        $this->assertSame('diagnose/state/FL-AM/2026-12.json', StateStore::stateKey('diagnose/', 'FL-AM', '2026-12'));
        $this->assertSame('state/AM-FL/2026-12.json', StateStore::stateKey('', 'AM-FL', '2026-12'));
        $this->assertSame('diagnose/state/FL/captured.json', StateStore::captureIndexKey('diagnose/', 'FL'));
        $this->assertSame('state/AM/billed.json', StateStore::billedKey('', 'AM'));
    }

    public function testFreshStateSaveAndLoad()
    {
        $storage = new MemoryStorage();
        $store = new StateStore($storage, Unguard::make());
        $state = $store->load('diagnose/', 'FL-AM', '2026-12');
        $this->assertSame([], $state->attempts());
        $state->startAttempt(PeriodHelper::parseDateTime('2027-01-01T06:10:00+01:00'), 'schedule', 'DIAGNOSE');
        $store->save('diagnose/', $state);
        $this->assertSame(['diagnose/state/FL-AM/2026-12.json'], $storage->keys());
        $this->assertCount(1, $store->load('diagnose/', 'FL-AM', '2026-12')->attempts());
    }

    public function testUnreadableStateThrowsAndIsNeverReplaced()
    {
        $storage = new MemoryStorage();
        $storage->objects['diagnose/state/FL-AM/2026-12.json'] = 'kein json';
        $store = new StateStore($storage, Unguard::make());
        try {
            $store->load('diagnose/', 'FL-AM', '2026-12');
            $this->fail('no exception');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('not valid JSON', $e->getMessage());
        }
        $storage->objects['diagnose/state/FL-AM/2026-12.json'] = '{}';
        $storage->failOn = ['diagnose/state/' => 'exists'];
        $this->expectException(\RuntimeException::class);
        $store->load('diagnose/', 'FL-AM', '2026-12');
    }

    public function testFailedWriteThrows()
    {
        $storage = new MemoryStorage();
        $storage->failOn = ['state/_global' => 'write'];
        $store = new StateStore($storage, Unguard::make());
        $this->expectException(\RuntimeException::class);
        $store->saveGlobal(['a' => 1]);
    }

    public function testLockHasAnOwnerAndIsReleasedOnlyByIt()
    {
        $storage = new MemoryStorage();
        $now = PeriodHelper::parseDateTime('2027-01-01T06:10:00+01:00');
        $first = new StateStore($storage, Unguard::make());
        $second = new StateStore($storage, Unguard::make());
        $this->assertTrue($first->acquireLock($now));
        $this->assertFalse($second->acquireLock($now->modify('+10 minutes')));
        $second->releaseLock();
        $this->assertArrayHasKey(StateStore::LOCK_KEY, $storage->objects);
        $this->assertTrue($first->lockOwnedByThisRun());
        $first->releaseLock();
        $this->assertArrayNotHasKey(StateStore::LOCK_KEY, $storage->objects);
        $this->assertTrue($first->acquireLock($now));
        $this->assertTrue($second->acquireLock($now->modify('+51 minutes')), 'stale after 50 minutes');
    }

    public function testRawTextAndJson()
    {
        $storage = new MemoryStorage();
        $store = new StateStore($storage, Unguard::make());
        $this->assertNull($store->readText('x.csv'));
        $this->assertFalse($store->exists('x.csv'));
        $store->writeText('x.csv', "\xEF\xBB\xBFa;b\r\n");
        $this->assertSame("\xEF\xBB\xBFa;b\r\n", $store->readText('x.csv'));
        $this->assertNull($store->loadJson('y.json'));
        $store->saveJson('y.json', ['price' => 1.0]);
        $this->assertSame(['price' => 1.0], $store->loadJson('y.json'));
        $check = $store->selfCheck(PeriodHelper::parseDateTime('2027-01-01T06:10:00+01:00'));
        $this->assertTrue($check['readBackMatches']);
        $this->assertFalse($check['missingKeyExists']);
    }
}
