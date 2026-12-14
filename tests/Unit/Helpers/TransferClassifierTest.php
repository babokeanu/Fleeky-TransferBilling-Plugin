<?php

namespace FleekyTransferBilling\Tests\Unit\Helpers;

use FleekyTransferBilling\Helpers\TransferClassifier;
use FleekyTransferBilling\Helpers\TransferNormalizer;
use FleekyTransferBilling\Tests\Unit\Support\Fixtures;
use PHPUnit\Framework\TestCase;

/**
 * Warehouse rule (spec 4, 5.2) and the selection per route and month (5.8, 5.9), checked against the real FL transfers
 * 09–12/2026 and the independent oracle (tests/fixtures/plenty/build_expected.py).
 */
class TransferClassifierTest extends TestCase
{
    /** @dataProvider classification */
    public function testClassification(?int $sender, ?int $receiver, string $class, ?string $route)
    {
        $result = TransferClassifier::classify(['senderWarehouseId' => $sender, 'receiverWarehouseId' => $receiver], Fixtures::ROUTES['fl']);
        $this->assertSame(['class' => $class, 'route' => $route], $result);
    }

    public function classification(): array
    {
        return [
            'FL 107 → 105 outbound FL-AM' => [107, 105, 'outbound', 'FL-AM'],
            'FL 109 → 105 outbound SB-AM' => [109, 105, 'outbound', 'SB-AM'],
            'FL 105 → 107 inbound FL-AM' => [105, 107, 'inbound', 'FL-AM'],
            'FL 105 → 109 inbound SB-AM' => [105, 109, 'inbound', 'SB-AM'],
            'new combination 109 → 107 unmatched' => [109, 107, 'unmatched', null],
            '107 → 120 unmatched' => [107, 120, 'unmatched', null],
            '120 → 105 unmatched' => [120, 105, 'unmatched', null],
            'internal 120 → 121' => [120, 121, 'internal', null],
            'missing receiver unmatched' => [107, null, 'unmatched', null],
            'missing both unmatched' => [null, null, 'unmatched', null],
        ];
    }

    public function testAmRoutes()
    {
        $routes = Fixtures::ROUTES['am_synthetic'];
        $this->assertSame('outbound', TransferClassifier::classify(['senderWarehouseId' => 116, 'receiverWarehouseId' => 112], $routes)['class']);
        $this->assertSame('inbound', TransferClassifier::classify(['senderWarehouseId' => 112, 'receiverWarehouseId' => 116], $routes)['class']);
        $this->assertSame('unmatched', TransferClassifier::classify(['senderWarehouseId' => 116, 'receiverWarehouseId' => 113], $routes)['class']);
        $this->assertSame('internal', TransferClassifier::classify(['senderWarehouseId' => 110, 'receiverWarehouseId' => 111], $routes)['class']);
    }

    public function testRealTransfersAreAllOutboundOfTheTwoFlRoutes()
    {
        $byRoute = [];
        foreach (Fixtures::transfers('fl') as $transfer) {
            $class = TransferClassifier::classify($transfer, Fixtures::ROUTES['fl']);
            $this->assertSame('outbound', $class['class'], 'transfer ' . $transfer['id']);
            $byRoute[$class['route']][] = $transfer['id'];
        }
        $this->assertCount(8, $byRoute['FL-AM']);
        $this->assertCount(8, $byRoute['SB-AM'], 'spec 4: 8 Skinboom transfers 109 → 105 since 09/2026');
    }

    /** @dataProvider statuses */
    public function testBillableStatus($status, bool $billable, bool $cancelled)
    {
        $transfer = ['statusHundredths' => TransferNormalizer::statusHundredths($status)];
        $this->assertSame($billable, TransferClassifier::isBillableStatus($transfer, 1960));
        $this->assertSame($cancelled, TransferClassifier::isCancelled($transfer));
    }

    public function statuses(): array
    {
        return [
            '19.6 Ware umgebucht' => [19.6, true, false],
            '19.7 Umbuchung fakturiert' => [19.7, true, false],
            '19.9 Lieferung storniert (live 436879)' => [19.9, false, true],
            '19.5 Abgeschlossen' => [19.5, false, false],
            '5 Freigabe Versand' => [5, false, false],
            '8 Storniert' => [8, false, true],
            '8.1' => ['8.1', false, true],
            '20' => [20, true, false],
            'invalid' => ['x', false, false],
        ];
    }

    public function testCancelledStatusesAreConfigurable()
    {
        $transfer = ['statusHundredths' => 1990];
        $this->assertTrue(TransferClassifier::isBillableStatus($transfer, 1960, []));
        $this->assertFalse(TransferClassifier::isBillableStatus(['statusHundredths' => 1970], 1960, [1970]));
    }

    /**
     * Every route and month of the fixtures against the oracle (cutoff 2026-12-01, empty registry).
     *
     * @dataProvider routeMonths
     */
    public function testSelectionMatchesTheOracle(string $system, string $route, string $period)
    {
        $expected = Fixtures::expected($system)['routes'][$route][$period];
        $selection = TransferClassifier::select(Fixtures::transfers($system), Fixtures::ROUTES[$system], $route, $period, 1960, '2026-12-01', []);

        $monthIds = array_column($selection['monthAll'], 'id');
        sort($monthIds);
        $this->assertSame($expected['monthAll']['transfers'], $monthIds, 'monthAll');
        $billIds = array_map(function (array $entry) {
            return $entry['transfer']['id'];
        }, $selection['bill']);
        sort($billIds);
        $this->assertSame($expected['bill']['transfers'], $billIds, 'bill');
        $pending = array_column($selection['statusPending'], 'id');
        sort($pending);
        $this->assertSame($expected['statusPending'], $pending, 'statusPending');
        $this->assertSame($expected['cancelled'], $selection['cancelled'], 'cancelled');
        foreach ($selection['bill'] as $entry) {
            $this->assertSame(TransferClassifier::KIND_TRANSFER, $entry['kind']);
        }
        // Everything before the cutoff in the month is listed as beforeCutoff, nothing of it is billed (spec 5.9).
        if ($period < '2026-12') {
            $before = $selection['beforeCutoff'];
            sort($before);
            $this->assertSame($monthIds, $before);
        }
    }

    public function routeMonths(): array
    {
        $cases = [];
        foreach (['fl' => ['FL-AM', 'SB-AM'], 'am' => ['AM-FL'], 'am_synthetic' => ['AM-FL']] as $system => $routes) {
            foreach ($routes as $route) {
                foreach (array_keys(Fixtures::expected($system)['routes'][$route]) as $period) {
                    $cases[$route . ' ' . $period] = [$system, $route, $period];
                }
            }
        }
        return $cases;
    }

    public function testCatchUpTransfersBookedBeforeTheMonthButAfterTheCutoff()
    {
        // Cutoff 2026-10-01: in December the not yet billed October/November transfers are "Nachtrag Vormonat".
        $selection = TransferClassifier::select(Fixtures::transfers('fl'), Fixtures::ROUTES['fl'], 'FL-AM', '2026-12', 1960, '2026-10-01', [436856, 436898]);
        $kinds = [];
        foreach ($selection['bill'] as $entry) {
            $kinds[$entry['transfer']['id']] = $entry['kind'];
        }
        ksort($kinds);
        $this->assertSame([
            438078 => 'Nachtrag Vormonat', 438081 => 'Nachtrag Vormonat', 444758 => 'Nachtrag Vormonat',
            446039 => 'Nachtrag Vormonat', 451825 => 'Umbuchung',
        ], $kinds);
        $this->assertSame([436879], $selection['cancelled']);
        $this->assertSame([], $selection['alreadyBilled'], 'alreadyBilled only lists transfers of the month itself');
    }

    public function testBilledTransfersOfTheMonthAreNotBilledAgain()
    {
        $selection = TransferClassifier::select(Fixtures::transfers('fl'), Fixtures::ROUTES['fl'], 'FL-AM', '2026-11', 1960, '2026-11-01', [444758]);
        $this->assertSame([446039], array_map(function (array $entry) {
            return $entry['transfer']['id'];
        }, $selection['bill']));
        $this->assertSame([444758], $selection['alreadyBilled']);
        $this->assertCount(2, $selection['monthAll']);
    }

    public function testTransfersBeforeTheCutoffNeverBecomeCatchUps()
    {
        // SB-AM: 8 transfers 09–11/2026 were never billed and are not billed by the plugin either (Keanu 11.12.2026).
        $selection = TransferClassifier::select(Fixtures::transfers('fl'), Fixtures::ROUTES['fl'], 'SB-AM', '2026-12', 1960, '2026-12-01', []);
        $this->assertSame([], $selection['bill']);
        $this->assertSame([], $selection['statusPending'], 'pending ones before the cutoff are not reported for December');
    }

    public function testOverviewCountsAndUnmatchedSums()
    {
        $transfers = Fixtures::transfers('am_synthetic');
        $overview = TransferClassifier::overview($transfers, Fixtures::ROUTES['am_synthetic'], '2026-11');
        $this->assertSame(['outbound' => 1, 'inbound' => 1, 'unmatched' => 1, 'internal' => 1], $overview['counts']);
        $this->assertSame(['inbound/AM-FL' => 1, 'outbound/AM-FL' => 1], $overview['byRoute']);
        $this->assertSame(900002, $overview['inbound'][0]['id']);
        $this->assertSame('AM-FL', $overview['inbound'][0]['route']);
        $this->assertSame(900003, $overview['unmatched'][0]['id']);
        $this->assertSame(5500, $overview['unmatched'][0]['netCents'], '1 × 55.00 from the order prices');
    }

    public function testBookingConflictsAndMissingDatesAreReported()
    {
        $transfer = Fixtures::transfer('fl', 446039);
        $transfer['dates'][11] = '2026-10-31T23:50:00+01:00';
        $transfer['bookingDate'] = '2026-10-31T23:50:00+01:00';
        $noDate = Fixtures::transfer('fl', 444758);
        $noDate['bookingDate'] = null;
        $selection = TransferClassifier::select([$transfer, $noDate], Fixtures::ROUTES['fl'], 'FL-AM', '2026-10', 1960, '2026-01-01', []);
        $this->assertSame([446039], $selection['bookingConflicts']);
        $this->assertSame([444758], $selection['noBookingDate']);
    }
}
