<?php

namespace FleekyTransferBilling\Tests\Unit\Services;

use FleekyTransferBilling\Helpers\PeriodHelper;
use FleekyTransferBilling\Tests\TestContainer;
use FleekyTransferBilling\Tests\Unit\Support\FakePlenty;
use FleekyTransferBilling\Tests\Unit\Support\Fixtures;
use PHPUnit\Framework\TestCase;

/**
 * Whole runs against a Plenty system built from the real FL transfers (spec 9: idempotency with a mocked storage).
 * The order repository mock fails the test if any write method is called.
 */
class TransferRunnerTest extends TestCase
{
    protected function setUp(): void
    {
        TestContainer::reset();
    }

    private static function berlin(string $time)
    {
        return PeriodHelper::parseDateTime($time)->setTimezone(PeriodHelper::timezone());
    }

    public function testManualNovemberRunIsTheAcceptanceDiagnosisAndIsIdempotent()
    {
        $plenty = new FakePlenty($this, 'FL');
        $plenty->config += ['general.runToken' => 'abnahme-1', 'general.forcePeriod' => '2026-11'];
        $plenty->missingClients = [65431];
        $results = $plenty->runner()->run(self::berlin('2026-12-11T10:00:00+01:00'));

        $this->assertSame('ok', $results['capture']['result']);
        $this->assertSame(['result' => 'ok', 'verdict' => 'NOTHING_TO_BILL', 'stops' => [], 'netCents' => 0, 'monthNetCents' => 97263], $results['FL-AM']);
        $this->assertSame('stop', $results['SB-AM']['result']);
        $this->assertSame(['CLIENT_NOT_READY'], $results['SB-AM']['stops'], 'Skinboom client 65431 not readable (spec 12.4)');
        $this->assertSame(1286710, $results['SB-AM']['monthNetCents']);

        $summary = $plenty->logged('diagnoseSummary');
        $this->assertCount(2, $summary);
        $fl = $summary[0][3];
        $this->assertSame('Umbuchung FL-AM 2026-11', $summary[0][1]);
        $this->assertSame(['transfers' => 2, 'lines' => 2, 'net' => '972,63', 'vat' => '184,80', 'gross' => '1.157,43'], array_intersect_key($fl['month'], array_flip(['transfers', 'lines', 'net', 'vat', 'gross'])));
        $this->assertSame('0,00', $fl['bill']['net']);
        $this->assertSame('MODE_DIAGNOSE', $fl['writeGate']);
        $this->assertSame('UMB-FL-AM-2026-11', $fl['plannedOrder']['externalOrderId']);
        $this->assertSame(1173, $fl['plannedOrder']['variationId']);
        $this->assertSame(29439, $fl['plannedOrder']['contactId']);
        $this->assertSame('2026-11-30T12:00:00+01:00', $fl['plannedOrder']['invoiceDate']);
        $this->assertSame(['bu***@adameve-hamburg.de', 'sa***@augenmanufaktur.de'], $fl['mailPlan']['to']);
        $this->assertStringStartsWith('Warenumbuchungen Fleeky an Augenmanufaktur Leistungsmonat November 2026 (0 Umbuchungen, Archiv Umbuchungen_FL-AM_2026-11_v1.csv, SHA-256 ', $fl['plannedOrder']['itemName']);

        // elastic_sync comparison: both November transfers priced exactly like elastic_sync.
        $elastic = $plenty->logged('elasticSync')[0][3];
        $this->assertSame([0, 0], array_column($elastic['priceComparison'], 'differenceCents'));
        $this->assertSame([], $elastic['doubleBilling']);
        $this->assertSame([452052], array_column($elastic['elasticSyncOverlap'], 'orderId'), 'Wax Oil order from 09.12. overlaps the cutoff');

        // Archive and capture under diagnose/, nothing at the LIVE level.
        $this->assertSame([
            'diagnose/archive/FL-AM/2026-11/Umbuchungen_FL-AM_2026-11_v1.csv', 'diagnose/archive/FL-AM/2026-11/Umbuchungen_FL-AM_2026-11_v1.json',
            'diagnose/archive/SB-AM/2026-11/Umbuchungen_SB-AM_2026-11_v1.csv', 'diagnose/archive/SB-AM/2026-11/Umbuchungen_SB-AM_2026-11_v1.json',
        ], $plenty->storage->keys('diagnose/archive/'));
        $this->assertSame(['diagnose/capture/FL/2026-12/2026-12-11.json'], $plenty->storage->keys('diagnose/capture/'));
        $this->assertSame([], $plenty->storage->keys('archive/'));
        $this->assertArrayNotHasKey('state/_lock.json', $plenty->storage->objects, 'lock released');
        $uploads = count($plenty->storage->uploads);

        // Second manual run the same day: no second capture, no new archive version, one more attempt in the state.
        $plenty->config['general.runToken'] = 'abnahme-2';
        $plenty->clearLogs();
        $results = $plenty->runner()->run(self::berlin('2026-12-11T11:00:00+01:00'));
        $this->assertArrayNotHasKey('capture', $results);
        $this->assertSame('NOTHING_TO_BILL', $results['FL-AM']['verdict']);
        $this->assertCount(4, $plenty->storage->keys('diagnose/archive/'));
        $this->assertSame([false, 'unchanged', 1], [$plenty->logged('archiveStored')[0][3]['written'], $plenty->logged('archiveStored')[0][3]['reason'], $plenty->logged('archiveStored')[0][3]['version']]);
        $state = json_decode($plenty->storage->objects['diagnose/state/FL-AM/2026-11.json'], true);
        $this->assertCount(2, $state['attempts']);
        $this->assertSame('Umbuchungen_FL-AM_2026-11_v1.csv', $state['steps']['archived']['csvFile']);
        $this->assertFalse(isset($state['steps']['order_created']));
        foreach (array_slice($plenty->storage->uploads, $uploads) as $key) {
            $this->assertStringStartsNotWith('diagnose/archive/', $key, 'no archive file is written twice');
        }
    }

    public function testDecemberStopsWithZeroPriceAndDoubleBilling()
    {
        $plenty = new FakePlenty($this, 'FL');
        $results = $plenty->runner()->run(self::berlin('2027-01-01T06:30:00+01:00'));
        $this->assertSame(['ZERO_PRICE', 'DOUBLE_BILLING'], $results['FL-AM']['stops']);
        $this->assertSame('STOP', $results['FL-AM']['verdict']);
        $zero = array_values(array_filter($plenty->logs, function (array $log) {
            return $log[2] === 'stop_ZERO_PRICE';
        }))[0][3];
        $this->assertSame([1211], array_column($zero['variations'], 'variationId'), 'Wax Oil (spec 12.5)');
        $this->assertSame([451825], $zero['variations'][0]['transferIds']);
        $double = array_values(array_filter($plenty->logs, function (array $log) {
            return $log[2] === 'stop_DOUBLE_BILLING';
        }))[0][3];
        $this->assertSame([['transferId' => 451825, 'orderId' => 452052, 'invoiceNumber' => '2020317287', 'netCents' => 0, 'origin' => 'elastic_sync']], $double['orders']);
        $this->assertSame('NOTHING_TO_BILL', $results['SB-AM']['verdict'], 'no Skinboom transfer in December');
    }

    public function testScheduledTicks()
    {
        $plenty = new FakePlenty($this, 'FL');
        // Not a run day: only the daily capture, once.
        $results = $plenty->runner()->run(self::berlin('2026-12-11T09:00:00+01:00'));
        $this->assertSame(['capture'], array_keys($results));
        $results = $plenty->runner()->run(self::berlin('2026-12-11T10:00:00+01:00'));
        $this->assertSame([], $results);
        $this->assertCount(1, $plenty->logged('tick'));
        // Execution day before 06:00: nothing due except the capture of the new day.
        $results = $plenty->runner()->run(self::berlin('2027-01-01T05:00:00+01:00'));
        $this->assertSame(['capture'], array_keys($results));
        // From 06:00: both routes once per run day.
        $results = $plenty->runner()->run(self::berlin('2027-01-01T06:10:00+01:00'));
        $this->assertSame(['FL-AM', 'SB-AM', 'counterpart'], array_keys($results));
        $results = $plenty->runner()->run(self::berlin('2027-01-01T07:10:00+01:00'));
        $this->assertSame([], $results);
        $results = $plenty->runner()->run(self::berlin('2027-01-02T07:10:00+01:00'));
        $this->assertSame(['capture', 'FL-AM', 'SB-AM', 'counterpart'], array_keys($results), 'control day');
        $results = $plenty->runner()->run(self::berlin('2027-01-04T07:10:00+01:00'));
        $this->assertSame(['capture'], array_keys($results), 'after the control days');
    }

    public function testMissingOwnSystemStopsOncePerDay()
    {
        $plenty = new FakePlenty($this, 'FL');
        $plenty->config = [];
        $this->assertSame(['stop' => 'CONFIG_INCOMPLETE'], $plenty->runner()->run(self::berlin('2026-12-11T09:00:00+01:00')));
        $plenty->runner()->run(self::berlin('2026-12-11T10:00:00+01:00'));
        $this->assertCount(1, array_filter($plenty->logs, function (array $log) {
            return $log[2] === 'stop_CONFIG_INCOMPLETE';
        }));
        $this->assertSame([], $plenty->storage->keys('diagnose/'));
    }

    public function testInvalidForcedMonthConsumesTheToken()
    {
        $plenty = new FakePlenty($this, 'FL');
        $plenty->config += ['general.runToken' => 'x', 'general.forcePeriod' => '2026-12'];
        $this->assertSame(['stop' => 'CONFIG_INVALID'], $plenty->runner()->run(self::berlin('2026-12-11T09:00:00+01:00')));
        $plenty->runner()->run(self::berlin('2026-12-11T10:00:00+01:00'));
        $this->assertCount(1, array_filter($plenty->logs, function (array $log) {
            return $log[2] === 'stop_CONFIG_INVALID';
        }));
    }

    public function testCounterpartCheckReadsTheOtherSystemAndNeverLogsSecrets()
    {
        $plenty = new FakePlenty($this, 'FL');
        $plenty->config += ['general.runToken' => 't', 'general.forcePeriod' => '2026-11', 'remote.user' => 'leser', 'remote.password' => 'lese-pw'];
        $plenty->remoteTransfers = Fixtures::rawTransfers('am_synthetic');
        $results = $plenty->runner()->run(self::berlin('2026-12-11T10:00:00+01:00'));
        $this->assertSame(['result' => 'ok', 'remote' => true, 'expectedLines' => 1, 'matched' => 0], $results['counterpart']);
        $counterpart = $plenty->logged('diagnoseCounterpart')[0][3];
        $this->assertSame('https://p25661.my.plentysystems.com', $counterpart['remoteBaseUrl']);
        $this->assertSame([900001], $counterpart['counterpartOutbound']['AM-FL']['transfers']);
        $this->assertSame('name', $counterpart['match']['key']);
        $this->assertCount(1, $counterpart['match']['missing'], 'no goods in at FL for AM transfer 900001 (spec 4: inbound booking unknown)');
        $stock = $plenty->logged('diagnoseStock')[0][3];
        $this->assertSame(107, $stock['warehouseId']);
        $this->assertSame(2, $stock['rowsRead']);
        $this->assertSame([101, 201], array_keys($stock['byReason']));
        $all = json_encode($plenty->logs);
        $this->assertStringNotContainsString('secret-token-123', $all);
        $this->assertStringNotContainsString('lese-pw', $all);
        $this->assertSame('login', $plenty->libCalls[0]['action']);
        foreach (array_slice($plenty->libCalls, 1) as $call) {
            $this->assertSame('get', $call['action']);
            $this->assertSame('/rest/orders', $call['path']);
            $this->assertArrayNotHasKey('password', $call);
        }
    }

    public function testWrongRemotePasswordIsReportedNotFatal()
    {
        $plenty = new FakePlenty($this, 'FL');
        $plenty->config += ['general.runToken' => 't', 'general.forcePeriod' => '2026-11', 'remote.user' => 'leser', 'remote.password' => 'falsch'];
        $results = $plenty->runner()->run(self::berlin('2026-12-11T10:00:00+01:00'));
        $this->assertSame('LOGIN_FAILED', $results['counterpart']['code']);
        $this->assertSame('ok', $results['FL-AM']['result']);
        $this->assertStringNotContainsString('falsch', json_encode($plenty->logs));
    }

    public function testAmSystemWithSyntheticData()
    {
        $plenty = new FakePlenty($this, 'AM', 'am_synthetic');
        $plenty->config += ['general.runToken' => 't', 'general.forcePeriod' => '2026-11', 'route1.billFrom' => '2026-11-01'];
        $results = $plenty->runner()->run(self::berlin('2026-12-11T10:00:00+01:00'));
        $this->assertSame(['AM-FL'], array_values(array_diff(array_keys($results), ['capture', 'counterpart'])));
        $this->assertSame('STOP', $results['AM-FL']['verdict']);
        $this->assertSame(['DOUBLE_BILLING'], $results['AM-FL']['stops'], 'synthetic elastic_sync order 412357 for transfer 900001');
        $this->assertSame(27500, $results['AM-FL']['netCents']);
        $transfers = $plenty->logged('diagnoseTransfers')[0][3];
        $this->assertSame(['outbound' => 1, 'inbound' => 1, 'unmatched' => 1, 'internal' => 1], $transfers['overview']['counts']);
        $this->assertSame([900003], array_column($transfers['overview']['unmatchedTransfer'], 'id'));
    }

    /** Real AM data (14.12.2026): October 20 × Lash & Brow Elixir = 550.00, elastic_sync invoiced it with 0.00 €. */
    public function testAmSystemWithRealData()
    {
        $plenty = new FakePlenty($this, 'AM');
        $plenty->config += ['general.runToken' => 't', 'general.forcePeriod' => '2026-10', 'route1.billFrom' => '2026-10-01'];
        $results = $plenty->runner()->run(self::berlin('2026-12-14T10:00:00+01:00'));
        $this->assertSame(55000, $results['AM-FL']['netCents']);
        $this->assertSame(['DOUBLE_BILLING'], $results['AM-FL']['stops'], 'elastic_sync order 412357, invoice AM-RE361577');
        $elastic = $plenty->logged('elasticSync')[0][3];
        $this->assertSame([412224, 412357, 'AM-RE361577', 55000, 0], [
            $elastic['priceComparison'][0]['transferId'], $elastic['priceComparison'][0]['orderId'],
            $elastic['priceComparison'][0]['invoiceNumber'], $elastic['priceComparison'][0]['ourNetCents'],
            $elastic['priceComparison'][0]['elasticNetCents'],
        ], 'elastic_sync billed 0.00 € (no item lines)');
        $plenty->config['general.forcePeriod'] = '2026-11';
        $plenty->config['general.runToken'] = 't2';
        $results = $plenty->runner()->run(self::berlin('2026-12-14T11:00:00+01:00'));
        $this->assertSame(['DOUBLE_BILLING'], $results['AM-FL']['stops'], 'October comes back as catch-up and is billed already');
        $this->assertSame(1, $plenty->logged('diagnoseSummary')[1][3]['bill']['catchUp']);
        $plenty->config['route1.billFrom'] = '2026-11-01';
        $plenty->config['general.runToken'] = 't3';
        $results = $plenty->runner()->run(self::berlin('2026-12-14T12:00:00+01:00'));
        $this->assertSame('NOTHING_TO_BILL', $results['AM-FL']['verdict'], 'no AM transfer in November');
    }

    public function testStorageErrorDuringArchiveIsAStop()
    {
        $plenty = new FakePlenty($this, 'FL');
        $plenty->config += ['general.runToken' => 't', 'general.forcePeriod' => '2026-11'];
        $plenty->storage->failOn = ['diagnose/archive/' => 'write'];
        $results = $plenty->runner()->run(self::berlin('2026-12-11T10:00:00+01:00'));
        $this->assertContains('ARCHIVE_UNWRITABLE', $results['FL-AM']['stops']);
        $this->assertArrayNotHasKey('state/_lock.json', $plenty->storage->objects);
    }

    public function testUnreadableStateIsNeverOverwritten()
    {
        $plenty = new FakePlenty($this, 'FL');
        $plenty->config += ['general.runToken' => 't', 'general.forcePeriod' => '2026-11'];
        $plenty->storage->objects['diagnose/state/FL-AM/2026-11.json'] = 'kaputt';
        $results = $plenty->runner()->run(self::berlin('2026-12-11T10:00:00+01:00'));
        $this->assertSame(['result' => 'stop', 'code' => 'STATE_UNREADABLE'], $results['FL-AM']);
        $this->assertSame('kaputt', $plenty->storage->objects['diagnose/state/FL-AM/2026-11.json']);
    }

    public function testCappedModeIsReported()
    {
        $plenty = new FakePlenty($this, 'FL');
        $plenty->config += ['general.runToken' => 't', 'general.forcePeriod' => '2026-11', 'general.mode' => 'LIVE', 'route1.mode' => 'LIVE'];
        $plenty->runner()->run(self::berlin('2026-12-11T10:00:00+01:00'));
        $capped = $plenty->logged('modeCapped');
        $this->assertSame(['configured' => 'LIVE', 'executed' => 'DIAGNOSE', 'version' => '0.1.1'], $capped[0][3]);
        $this->assertSame([], $plenty->storage->keys('archive/'), 'LIVE configured, still only diagnose/');
        $this->assertSame([], $plenty->storage->keys('test/'));
    }

    public function testUnresolvableLookupAndStockContractsOnlyCostTheirPart()
    {
        $plenty = new FakePlenty($this, 'FL');
        $plenty->config += ['general.runToken' => 't', 'general.forcePeriod' => '2026-11'];
        $runner = $plenty->runner();
        TestContainer::reset(); // pluginApp(SystemLookup/StockProbe) now fails like an unknown contract would
        $results = $runner->run(self::berlin('2026-12-11T10:00:00+01:00'));
        $this->assertSame(['CLIENT_NOT_READY'], $results['FL-AM']['stops'], 'fail closed: client not checked');
        $this->assertSame(97263, $results['FL-AM']['monthNetCents'], 'the diagnosis itself still runs');
        $stages = array_map(function (array $log) {
            return $log[3]['stage'];
        }, $plenty->logged('unexpectedError'));
        $this->assertSame(['lookup', 'stock'], $stages);
        $this->assertStringStartsWith('stock probe unavailable', $plenty->logged('diagnoseStock')[0][3]['error']);
        $this->assertCount(1, $plenty->logged('runFinished'));
    }

    /** Pages in ascending ID order must not end the contact search early (the December invoice is on the last page). */
    public function testContactSearchDoesNotStopEarlyWhenOrdersAreNotDescending()
    {
        $plenty = new FakePlenty($this, 'FL');
        $plenty->contactAscending = true;
        // 100 old orders first, then the real ones: with per-page 100 the first page is entirely older than the window.
        $old = [];
        for ($i = 1; $i <= 100; $i++) {
            $old[] = ['id' => $i, 'typeId' => 1, 'statusId' => 7, 'createdAt' => '2020-01-01T00:00:00+01:00', 'properties' => [], 'orderItems' => [], 'documents' => []];
        }
        $plenty->contactOrders = array_merge($old, $plenty->contactOrders);
        $results = $plenty->runner()->run(self::berlin('2027-01-01T06:30:00+01:00'));
        $this->assertContains('DOUBLE_BILLING', $results['FL-AM']['stops']);
        $this->assertFalse($plenty->logged('elasticSync')[0][3]['contactSearch']['idsDescending']);
    }

    /**
     * Review findings: with a billed registry (from v0.2), deleted transfers are credited, added positions billed, and the
     * search reaches back to the billed month.
     */
    public function testCorrectionsAgainstTheBilledRegistry()
    {
        $plenty = new FakePlenty($this, 'FL');
        $plenty->config['route1.billFrom'] = '2026-10-01';
        $plenty->storage->objects['diagnose/state/FL/billed.json'] = json_encode(['transfers' => [
            '438078' => ['route' => 'FL-AM', 'period' => '2026-10', 'invoiceNumber' => 'RE-10', 'lines' => [
                ['variationId' => 2093, 'quantity' => 300, 'unitTT' => 75600, 'number' => 'x', 'name' => 'Magic Lip'],
            ]],
            '999999' => ['route' => 'FL-AM', 'period' => '2026-10', 'invoiceNumber' => 'RE-10', 'lines' => [
                ['variationId' => 2143, 'quantity' => 10, 'unitTT' => 20600, 'number' => 'FL-80924', 'name' => 'Vliesstreifen 20er'],
            ]],
            '444758' => ['route' => 'FL-AM', 'period' => '2026-12', 'invoiceNumber' => 'later', 'lines' => []],
        ]]);
        $variation = null;
        foreach ($plenty->transfers as $k => $t) {
            if ($t['id'] === 438078) {
                $variation = $t['orderItems'][0]['itemVariationId'];
                $plenty->transfers[$k]['orderItems'][] = ['id' => 1, 'typeId' => 1, 'itemVariationId' => 1279, 'quantity' => 2, 'orderItemName' => 'Wax Kit Heater', 'amounts' => []];
            }
        }
        $registry = json_decode($plenty->storage->objects['diagnose/state/FL/billed.json'], true);
        $registry['transfers']['438078']['lines'][0]['variationId'] = $variation;
        $plenty->storage->objects['diagnose/state/FL/billed.json'] = json_encode($registry);
        $plenty->config += ['general.runToken' => 't', 'general.forcePeriod' => '2026-11'];
        $results = $plenty->runner()->run(self::berlin('2026-12-11T10:00:00+01:00'));

        $summary = $plenty->logged('diagnoseSummary')[0][3];
        $this->assertSame([2, 0, [999999], [], 1], [$summary['corrections']['checked'], $summary['corrections']['unchanged'], $summary['corrections']['deleted'], $summary['corrections']['moved'], $summary['corrections']['newPositions']]);
        // 444758 is billed (in December) and never billed again, also not in a forced earlier month (verification
        // 11.12.2026): November 103.00 (446039) + catch-ups from October without 438078 (4,143.03 − 2,268.00 =
        // 1,875.03) + 2 × 18.905 (added heater) − 10 × 2.06 (deleted 999999) = 1,995.24.
        $this->assertSame(10300 + 187503 + 3781 - 2060, $results['FL-AM']['netCents']);
        $this->assertSame([4, 3, 2], [$summary['bill']['transfers'], $summary['bill']['catchUp'], $summary['bill']['corrections']]);
        $this->assertSame([444758], $plenty->logged('diagnoseTransfers')[0][3]['alreadyBilled']);
    }

    public function testRegistryBeforeKeepsOnlyEarlierMonthsOfTheRoute()
    {
        $registry = ['transfers' => [
            '1' => ['route' => 'FL-AM', 'period' => '2026-11'], '2' => ['route' => 'FL-AM', 'period' => '2026-12'],
            '3' => ['route' => 'SB-AM', 'period' => '2026-11'], '4' => 'kaputt',
        ]];
        $this->assertSame(['transfers' => ['1' => ['route' => 'FL-AM', 'period' => '2026-11']]], \FleekyTransferBilling\Services\TransferRunner::registryBefore($registry, 'FL-AM', '2026-12'));
    }

    /** Review 2 #1: a route with a configuration error is reported once per run day, not every hour. */
    public function testConfigErrorOfARouteIsReportedOncePerDay()
    {
        $plenty = new FakePlenty($this, 'FL');
        $plenty->config += ['route1.mailTo' => 'kaputt', 'remote.user' => 'leser', 'remote.password' => 'lese-pw'];
        $plenty->runner()->run(self::berlin('2027-01-01T06:10:00+01:00'));
        $calls = count($plenty->libCalls);
        $results = $plenty->runner()->run(self::berlin('2027-01-01T07:10:00+01:00'));
        $this->assertSame([], $results, 'second tick of the day: nothing due');
        $this->assertCount(1, array_filter($plenty->logs, function (array $log) {
            return $log[2] === 'stop_CONFIG_INVALID';
        }));
        $this->assertSame($calls, count($plenty->libCalls), 'no second REST login');
        $results = $plenty->runner()->run(self::berlin('2027-01-02T07:10:00+01:00'));
        $this->assertSame('CONFIG_INVALID', $results['FL-AM']['code'], 'reported again on the next run day');
    }

    /** Review 2 #2: invalid JSON in the global state is kept as a copy and started anew; a storage error is not. */
    public function testCorruptGlobalStateIsQuarantined()
    {
        $plenty = new FakePlenty($this, 'FL');
        $plenty->storage->objects['state/_global.json'] = '{kaputt';
        $results = $plenty->runner()->run(self::berlin('2026-12-11T09:00:00+01:00'));
        $this->assertSame('ok', $results['capture']['result']);
        $this->assertSame('{kaputt', $plenty->storage->objects['state/_global_unreadable_20261211-090000.json']);
        $this->assertSame('2026-12-11', json_decode($plenty->storage->objects['state/_global.json'], true)['lastCaptureDay']);
        $this->assertStringStartsWith('started anew', $plenty->logged('stateError')[0][3]['action']);
        // with a run token in the configuration the reset alone starts no manual run
        $withToken = new FakePlenty($this, 'FL');
        $withToken->config += ['general.runToken' => 'alt'];
        $withToken->storage->objects['state/_global.json'] = '{kaputt';
        $withToken->runner()->run(self::berlin('2026-12-11T09:00:00+01:00'));
        $this->assertSame([], $withToken->logged('manualRun'));
        $this->assertSame('alt', json_decode($withToken->storage->objects['state/_global.json'], true)['lastRunToken']);

        $other = new FakePlenty($this, 'FL');
        $other->storage->objects['state/_global.json'] = '{}';
        $other->storage->failOn = ['state/_global.json' => 'read'];
        $this->assertSame(['skipped' => 'GLOBAL_STATE_UNREADABLE'], $other->runner()->run(self::berlin('2026-12-11T09:00:00+01:00')));
        $this->assertSame('{}', $other->storage->objects['state/_global.json'], 'never reset on a storage error');
    }

    /** Review 2 #2: a corrupt capture index is repaired by the capture; the diagnosis says it used run-day prices. */
    public function testCorruptCaptureIndex()
    {
        $plenty = new FakePlenty($this, 'FL');
        $plenty->storage->objects['diagnose/state/FL/captured.json'] = 'x';
        $plenty->config += ['general.runToken' => 't', 'general.forcePeriod' => '2026-11'];
        $results = $plenty->runner()->run(self::berlin('2026-12-11T10:00:00+01:00'));
        $capture = $plenty->logged('dailyCapture')[0][3];
        $this->assertSame('diagnose/state/FL/captured_unreadable_20261211-100000.json', $capture['indexReset']);
        $this->assertSame('ok', $results['FL-AM']['result']);
        $this->assertNull($plenty->logged('diagnoseSummary')[0][3]['prices']['captureIndexError'], 'repaired before the diagnosis');

        // A storage error on the index is never priced silently with run-day prices: STOP.
        $plenty->storage->failOn = ['diagnose/state/FL/captured.json' => 'read'];
        $plenty->config['general.runToken'] = 't2';
        $plenty->clearLogs();
        $results = $plenty->runner()->run(self::berlin('2026-12-11T11:00:00+01:00'));
        $this->assertContains('STATE_UNREADABLE', $results['FL-AM']['stops']);
        $this->assertStringContainsString('could not be read', $plenty->logged('diagnoseSummary')[0][3]['prices']['captureIndexError']);
    }

    /** Verification #3: after a corrupt index the first captured prices survive (rebuilt from the capture files). */
    public function testRebuiltIndexKeepsTheFirstCapturedPrices()
    {
        $plenty = new FakePlenty($this, 'FL');
        $plenty->config['route1.billFrom'] = '2026-11-01';
        $plenty->runner()->run(self::berlin('2026-11-25T12:00:00+01:00'));
        $plenty->variations['1279']['salesPrices']['1'] = 67.49;
        $plenty->variations['2143']['salesPrices']['1'] = 7.35;
        $plenty->storage->objects['diagnose/state/FL/captured.json'] = '{kaputt';
        $plenty->config += ['general.runToken' => 't', 'general.forcePeriod' => '2026-11'];
        $plenty->clearLogs();
        $results = $plenty->runner()->run(self::berlin('2026-12-12T10:00:00+01:00'));
        $capture = $plenty->logged('dailyCapture')[0][3];
        $this->assertSame(1, $capture['indexRebuiltFrom']);
        $this->assertSame(1, $capture['new'], 'only 451825 (created 08.12.) is new after the rebuild');
        $this->assertSame(97263, $results['FL-AM']['netCents'], 'November at the prices of 25.11., not the raised ones');
    }

    /** Verification #4: a run that lost its lock saves nothing global any more. */
    public function testARunThatLostItsLockDoesNotOverwriteTheOtherRun()
    {
        $plenty = new FakePlenty($this, 'FL');
        $plenty->config += ['general.runToken' => 'T1', 'general.forcePeriod' => '2026-11'];
        $plenty->storage->afterUpload = function (string $key, $storage) {
            if (strpos($key, 'diagnose/capture/') === 0) {
                $storage->afterUpload = null;
                $storage->objects['state/_lock.json'] = json_encode(['since' => '2026-12-11T10:55:00+01:00', 'owner' => 'other']);
                $storage->objects['state/_global.json'] = json_encode(['lastRunToken' => 'T2', 'lastCaptureDay' => '2026-12-11']);
            }
        };
        $results = $plenty->runner()->run(self::berlin('2026-12-11T10:00:00+01:00'));
        $this->assertSame(['result' => 'error', 'code' => 'LOCK_LOST'], $results['FL-AM']);
        $this->assertArrayNotHasKey('counterpart', $results);
        $this->assertSame('T2', json_decode($plenty->storage->objects['state/_global.json'], true)['lastRunToken']);
        $this->assertSame('other', json_decode($plenty->storage->objects['state/_lock.json'], true)['owner'], 'the other lock is not deleted');
    }

    /** Review 2 #3: the capture day is stored before the capture runs. */
    public function testCaptureDayIsMarkedBeforeTheCapture()
    {
        $plenty = new FakePlenty($this, 'FL');
        $plenty->runner()->run(self::berlin('2026-12-11T09:00:00+01:00'));
        $globalWrite = array_search('state/_global.json', $plenty->storage->uploads, true);
        $captureWrite = array_search('diagnose/capture/FL/2026-12/2026-12-11.json', $plenty->storage->uploads, true);
        $this->assertIsInt($globalWrite);
        $this->assertLessThan($captureWrite, $globalWrite);
    }

    /** Review 2 #4: a large transfer is logged in parts, every entry stays small (FakePlenty fails above 38 KB). */
    public function testLargeTransfersAreLoggedInParts()
    {
        $plenty = new FakePlenty($this, 'FL');
        foreach ($plenty->transfers as $k => $t) {
            if ($t['id'] === 444758) {
                $item = $t['orderItems'][0];
                for ($i = 1; $i <= 150; $i++) {
                    $item['id'] = 9000 + $i;
                    $plenty->transfers[$k]['orderItems'][] = $item;
                }
            }
        }
        foreach ($plenty->contactOrders as $k => $o) {
            if ($o['id'] === 445020) {
                $item = $o['orderItems'][0];
                for ($i = 1; $i <= 150; $i++) {
                    $plenty->contactOrders[$k]['orderItems'][] = $item;
                }
            }
        }
        $plenty->config += ['general.runToken' => 't', 'general.forcePeriod' => '2026-11'];
        $plenty->runner()->run(self::berlin('2026-12-11T10:00:00+01:00'));
        $elastic = array_values(array_filter($plenty->logged('elasticSync'), function (array $log) {
            return $log[1] === 'Umbuchung FL-AM 2026-11';
        }));
        $this->assertSame('1/5', $elastic[0][3]['part'], '153 comparison lines in parts of 50 plus the summary');
        $this->assertCount(5, $elastic);
        $this->assertTrue($elastic[0][3]['priceComparison'][0]['allLinesEqual']);
        $this->assertCount(7, array_filter($plenty->logged('diagnoseLines'), function (array $log) {
            return $log[1] === 'Umbuchung FL-AM 2026-11';
        }), '153 month lines in parts of 25 (nothing billed before the cutoff)');
    }
}
