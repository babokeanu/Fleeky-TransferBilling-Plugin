<?php

namespace FleekyTransferBilling\Tests\Unit\Services;

use FleekyTransferBilling\Helpers\ArchiveBuilder;
use FleekyTransferBilling\Helpers\Checksum;
use FleekyTransferBilling\Helpers\TransferClassifier;
use FleekyTransferBilling\Services\ArchiveService;
use FleekyTransferBilling\Services\StateStore;
use FleekyTransferBilling\Tests\Unit\Support\Fixtures;
use FleekyTransferBilling\Tests\Unit\Support\MemoryStorage;
use FleekyTransferBilling\Tests\Unit\Support\Unguard;
use PHPUnit\Framework\TestCase;

/** Spec 5.4 and 9: write-once, never overwritten, a new state becomes v<n+1>. */
class ArchiveServiceTest extends TestCase
{
    /** @var MemoryStorage */
    private $storage;
    /** @var ArchiveService */
    private $archive;

    protected function setUp(): void
    {
        $this->storage = new MemoryStorage();
        $this->archive = new ArchiveService(new StateStore($this->storage, Unguard::make()));
    }

    private function lines(int $quantityDelta = 0): array
    {
        $selection = TransferClassifier::select(Fixtures::transfers('fl'), Fixtures::ROUTES['fl'], 'FL-AM', '2026-11', 1960, '2026-11-01', []);
        $lines = ArchiveBuilder::buildLines($selection['bill'], Fixtures::variations('fl'), [], Fixtures::runDayPrices('fl'), true, 19, 50)['lines'];
        $lines[0]['quantity'] += $quantityDelta;
        return $lines;
    }

    private function meta(string $createdAt): array
    {
        return ['system' => 'FL', 'company' => 'Fleeky GmbH', 'counterCompany' => 'AM', 'route' => 'FL-AM', 'period' => '2026-11',
            'mode' => 'DIAGNOSE', 'pluginVersion' => '0.1.0', 'createdAt' => $createdAt];
    }

    public function testFirstUnchangedAndChangedVersions()
    {
        $first = $this->archive->storeMonthly('diagnose/', $this->meta('2026-12-01T06:05:00+01:00'), $this->lines(), 19);
        $this->assertSame([true, 'first', 1, 'Umbuchungen_FL-AM_2026-11_v1.csv'], [$first['written'], $first['reason'], $first['version'], $first['csvFile']]);
        $this->assertSame([
            'diagnose/archive/FL-AM/2026-11/Umbuchungen_FL-AM_2026-11_v1.csv',
            'diagnose/archive/FL-AM/2026-11/Umbuchungen_FL-AM_2026-11_v1.json',
        ], $this->storage->keys('diagnose/archive/'));
        $this->assertSame($first['csvSha256'], Checksum::sha256($this->storage->objects[$first['csvKey']]));

        // Same lines on the next control day: nothing is written (idempotent), the pointer stays at v1.
        $again = $this->archive->storeMonthly('diagnose/', $this->meta('2026-12-02T06:05:00+01:00'), $this->lines(), 19);
        $this->assertSame([false, 'unchanged', 1], [$again['written'], $again['reason'], $again['version']]);
        $this->assertSame($first['csvSha256'], $again['csvSha256']);
        $this->assertCount(2, $this->storage->keys('diagnose/archive/'));

        // Changed data: v2, v1 stays untouched.
        $v1 = $this->storage->objects[$first['csvKey']];
        $changed = $this->archive->storeMonthly('diagnose/', $this->meta('2026-12-03T06:05:00+01:00'), $this->lines(1), 19);
        $this->assertSame([true, 'changed', 2, 1], [$changed['written'], $changed['reason'], $changed['version'], $changed['previousVersion']]);
        $this->assertSame($v1, $this->storage->objects[$first['csvKey']]);
        $this->assertCount(4, $this->storage->keys('diagnose/archive/'));
        foreach (array_count_values($this->storage->uploads) as $key => $count) {
            $this->assertSame(1, $count, 'written once: ' . $key);
        }
    }

    public function testAnInterruptedVersionIsSkippedNotOverwritten()
    {
        $this->storage->objects['diagnose/archive/FL-AM/2026-11/Umbuchungen_FL-AM_2026-11_v1.csv'] = 'half written';
        $stored = $this->archive->storeMonthly('diagnose/', $this->meta('2026-12-01T06:05:00+01:00'), $this->lines(), 19);
        $this->assertSame([2, 'first', 1], [$stored['version'], $stored['reason'], $stored['skippedIncomplete']]);
        $this->assertSame('half written', $this->storage->objects['diagnose/archive/FL-AM/2026-11/Umbuchungen_FL-AM_2026-11_v1.csv']);
    }

    public function testStorageErrorsThrow()
    {
        $this->storage->failOn = ['diagnose/archive/' => 'write'];
        $this->expectException(\RuntimeException::class);
        $this->archive->storeMonthly('diagnose/', $this->meta('2026-12-01T06:05:00+01:00'), $this->lines(), 19);
    }

    public function testCapturesOfTheSameDayGetVersions()
    {
        $a = $this->archive->storeCapture('diagnose/', 'FL', '2026-12-08', ['n' => 1]);
        $b = $this->archive->storeCapture('diagnose/', 'FL', '2026-12-08', ['n' => 2]);
        $this->assertSame('diagnose/capture/FL/2026-12/2026-12-08.json', $a['key']);
        $this->assertSame('diagnose/capture/FL/2026-12/2026-12-08_v2.json', $b['key']);
        $this->assertSame(['n' => 1], json_decode($this->storage->objects[$a['key']], true));
    }
}
