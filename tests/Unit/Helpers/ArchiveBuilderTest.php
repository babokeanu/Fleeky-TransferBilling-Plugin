<?php

namespace FleekyTransferBilling\Tests\Unit\Helpers;

use FleekyTransferBilling\Helpers\ArchiveBuilder;
use FleekyTransferBilling\Helpers\Checksum;
use FleekyTransferBilling\Helpers\CsvWriter;
use FleekyTransferBilling\Helpers\MoneyFormatter;
use FleekyTransferBilling\Helpers\TransferClassifier;
use FleekyTransferBilling\Helpers\TransferPricing;
use FleekyTransferBilling\Tests\Unit\Support\Fixtures;
use PHPUnit\Framework\TestCase;

/**
 * Priced lines, totals, ZERO_PRICE list and the archive files (spec 5.3, 5.4, 9).
 */
class ArchiveBuilderTest extends TestCase
{
    /**
     * Prices and totals of every route and month against the oracle (run-day prices of 11.12.2026).
     *
     * @dataProvider routeMonths
     */
    public function testLinesAndTotalsMatchTheOracle(string $system, string $route, string $period)
    {
        $expected = Fixtures::expected($system)['routes'][$route][$period];
        $selection = TransferClassifier::select(Fixtures::transfers($system), Fixtures::ROUTES[$system], $route, $period, 1960, '2026-12-01', []);
        foreach (['monthAll' => self::asEntries($selection['monthAll']), 'bill' => $selection['bill']] as $set => $entries) {
            $built = ArchiveBuilder::buildLines($entries, Fixtures::variations($system), [], Fixtures::runDayPrices($system), true, 19, 50);
            $totals = ArchiveBuilder::totals($built['lines'], 19);
            $this->assertSame($expected[$set]['net'], MoneyFormatter::formatPlain($totals['netCents']), $set . ' net');
            $this->assertSame($expected[$set]['vat'], MoneyFormatter::formatPlain($totals['vatCents']), $set . ' vat');
            $this->assertSame($expected[$set]['gross'], MoneyFormatter::formatPlain($totals['grossCents']), $set . ' gross');
            $this->assertSame($expected[$set]['lineCount'], $totals['lineCount'], $set . ' lines');
            $this->assertSame($expected[$set]['zeroPriceVariations'], array_column($built['zeroPrice'], 'variationId'), $set . ' zero price');
            foreach ($built['lines'] as $index => $line) {
                $oracle = $expected[$set]['lines'][$index];
                $this->assertSame([$oracle['transferId'], $oracle['variationId'], $oracle['quantity']], [$line['transferId'], $line['variationId'], $line['quantity']]);
                $this->assertSame($oracle['net'], MoneyFormatter::formatPlain($line['netCents']));
                $this->assertSame(MoneyFormatter::toTenThousandths($oracle['unit']), $line['unitTT']);
                $this->assertSame(MoneyFormatter::toTenThousandths($oracle['line']), $line['lineTT']);
                $this->assertSame('lauftag', $line['priceSource']);
            }
        }
    }

    public function routeMonths(): array
    {
        return [
            'FL-AM 10/2026 (4.143,03, elastic_sync)' => ['fl', 'FL-AM', '2026-10'],
            'FL-AM 11/2026 (972,63, elastic_sync)' => ['fl', 'FL-AM', '2026-11'],
            'FL-AM 12/2026 (Wax Oil 0 €)' => ['fl', 'FL-AM', '2026-12'],
            'SB-AM 09/2026' => ['fl', 'SB-AM', '2026-09'],
            'SB-AM 10/2026' => ['fl', 'SB-AM', '2026-10'],
            'SB-AM 11/2026' => ['fl', 'SB-AM', '2026-11'],
            'AM-FL 09/2026 (540,00)' => ['am', 'AM-FL', '2026-09'],
            'AM-FL 10/2026 (550,00)' => ['am', 'AM-FL', '2026-10'],
            'AM-FL 11/2026 (synthetic)' => ['am_synthetic', 'AM-FL', '2026-11'],
        ];
    }

    public function testZeroPriceListsAllVariationsAtOnceWithTheirTransfers()
    {
        $transfer = Fixtures::transfer('fl', 451825);
        $second = Fixtures::transfer('fl', 444231); // cartridges 2732–2734 with price 0 (status 5, here forced)
        $runDay = Fixtures::runDayPrices('fl');
        $built = ArchiveBuilder::buildLines(self::asEntries([$transfer, $second, $transfer]), Fixtures::variations('fl'), [], $runDay, true, 19, 50);
        $ids = array_column($built['zeroPrice'], 'variationId');
        $this->assertContains(1211, $ids, 'Wax Oil (spec 12.5)');
        $this->assertContains(2732, $ids);
        $this->assertContains(2734, $ids);
        $wax = $built['zeroPrice'][array_search(1211, $ids, true)];
        $this->assertSame(['variationId' => 1211, 'number' => 'FL-46075', 'name' => 'Wax Oil', 'reason' => 'price 0 or missing', 'transferIds' => [451825]], $wax);
    }

    public function testCapturedPriceWinsAndZeroCaptureFallsBackToTheRunDay()
    {
        $entries = self::asEntries([Fixtures::transfer('fl', 444758)]); // 46 × Wax Kit Heater 1279
        $runDay = Fixtures::runDayPrices('fl');
        $captured = ['444758/1279' => ['salesPrice' => 50.0, 'capturedOn' => '2026-11-20']];
        $line = ArchiveBuilder::buildLines($entries, Fixtures::variations('fl'), $captured, $runDay, true, 19, 50)['lines'][0];
        $this->assertSame('erfassung', $line['priceSource']);
        $this->assertSame('2026-11-20', $line['capturedOn']);
        $this->assertSame(4202, $line['netCents'], '50.00 / 1.19 = 42.016');

        $captured['444758/1279']['salesPrice'] = 0;
        $line = ArchiveBuilder::buildLines($entries, Fixtures::variations('fl'), $captured, $runDay, true, 19, 50)['lines'][0];
        $this->assertSame('lauftag', $line['priceSource']);
        $this->assertSame(3781, $line['netCents']);
    }

    public function testUnexpectedItemTypesAndInvalidQuantitiesAreListed()
    {
        $built = ArchiveBuilder::buildLines(self::asEntries([Fixtures::transfer('am_synthetic', 900005)]), Fixtures::variations('am_synthetic'), [], Fixtures::runDayPrices('am_synthetic'), true, 19, 50);
        $this->assertSame([['transferId' => 900005, 'itemId' => 9000051, 'typeId' => 9, 'name' => 'Freitext']], $built['unexpectedItems']);
        $transfer = Fixtures::transfer('am_synthetic', 900001);
        $transfer['items'][0]['quantity'] = 2.5;
        $built = ArchiveBuilder::buildLines(self::asEntries([$transfer]), Fixtures::variations('am_synthetic'), [], Fixtures::runDayPrices('am_synthetic'), true, 19, 50);
        $this->assertSame([['transferId' => 900001, 'variationId' => 7921, 'quantity' => 2.5]], $built['invalidQuantities']);
        $this->assertSame([], $built['lines']);
    }

    public function testTheCsvHasBomSemicolonsGermanNumbersAndTheHeaderBlock()
    {
        $built = $this->novemberArchive();
        $csv = $built['csv'];
        $this->assertSame(CsvWriter::BOM, substr($csv, 0, 3));
        $rows = explode("\r\n", substr($csv, 3));
        $this->assertSame('', end($rows), 'ends with CRLF');
        $this->assertSame('Umbuchungsrechnung;FL-AM', $rows[0]);
        $this->assertSame('System;FL', $rows[1]);
        $this->assertSame('Firma;Fleeky GmbH', $rows[2]);
        $this->assertSame('Gegenfirma;Augenmanufaktur by Adam & Eve Beautylounge GmbH', $rows[3]);
        $this->assertSame('Leistungsmonat;11.2026', $rows[4]);
        $this->assertSame('Anzahl Umbuchungen;2', $rows[5]);
        $this->assertSame('davon Nachträge;0', $rows[6]);
        $this->assertSame('Summe netto;972,63', $rows[7]);
        $this->assertSame('USt 19 %;184,80', $rows[8]);
        $this->assertSame('Summe brutto;1.157,43', $rows[9]);
        $this->assertSame('Prüfsumme Rohdaten (SHA-256);' . $built['rawHash'], $rows[10]);
        $this->assertSame('Erstellt;2026-12-01T06:05:00+01:00', $rows[11]);
        $this->assertSame('Plugin-Version;0.1.0', $rows[12]);
        $this->assertSame('Modus;DIAGNOSE', $rows[13]);
        $this->assertSame('', $rows[14]);
        $this->assertSame(implode(';', ArchiveBuilder::COLUMNS), $rows[15]);
        $this->assertSame('Umbuchung;446039;24.11.2026;19.6;107;105;2143;FL-80924;Vliesstreifen;50;4,8999;4,12;2,06;103,00;lauftag;', $rows[16]);
        $this->assertSame('Umbuchung;444758;20.11.2026;19.6;107;105;1279;FL-80252;Wax Kit Heater;46;44,99;37,81;18,905;869,63;lauftag;', $rows[17]);
        $this->assertSame(Checksum::sha256($csv), $built['csvSha256']);
        $this->assertSame('Umbuchungen_FL-AM_2026-11_v1.csv', $built['csvFile']);
    }

    public function testTheJsonHoldsAllRawValuesAndBothChecksums()
    {
        $built = $this->novemberArchive();
        $json = json_decode($built['json'], true);
        $this->assertSame($built['rawHash'], $json['rawHash']);
        $this->assertSame($built['csvSha256'], $json['csvSha256']);
        $this->assertSame('Umbuchungen_FL-AM_2026-11_v1.csv', $json['meta']['csvFile']);
        $this->assertSame(1, $json['meta']['version']);
        $this->assertSame(97263, $json['totals']['netCents']);
        $this->assertCount(2, $json['lines']);
        $this->assertSame(189050, $json['lines'][1]['unitTT']);
        $this->assertSame(6.65, $json['lines'][1]['orderPriceNet'], 'priceNet of the transfer order = purchase price of the variation (live)');
    }

    public function testRawHashIgnoresTimeModeAndVersionButNotTheLines()
    {
        $a = $this->novemberArchive();
        $b = $this->novemberArchive('2027-01-02T07:00:00+01:00', 'TEST', 3);
        $this->assertSame($a['rawHash'], $b['rawHash']);
        $this->assertNotSame($a['csvSha256'], $b['csvSha256']);
        $selection = TransferClassifier::select(Fixtures::transfers('fl'), Fixtures::ROUTES['fl'], 'FL-AM', '2026-11', 1960, '2026-11-01', []);
        $lines = ArchiveBuilder::buildLines($selection['bill'], Fixtures::variations('fl'), [], Fixtures::runDayPrices('fl'), true, 19, 50)['lines'];
        $lines[0]['quantity'] = 51;
        $this->assertNotSame($a['rawHash'], ArchiveBuilder::rawHash('FL-AM', '2026-11', $lines));
    }

    public function testTextFieldsAreQuotedAndProtectedAgainstFormulas()
    {
        $lines = [[
            'kind' => 'Korrektur', 'transferId' => 1, 'bookingDay' => '2026-12-01', 'bookingDateSource' => 'date11', 'status' => '19.6',
            'from' => 107, 'to' => 105, 'variationId' => 5, 'number' => '=HYPERLINK()', 'name' => 'Öl; "Spezial"', 'quantity' => -2,
            'salesPrice' => 0, 'salesPriceIsGross' => true, 'netCents' => 0, 'unitTT' => 189050, 'lineTT' => -378100,
            'priceSource' => 'erste Rechnung', 'capturedOn' => null, 'orderPriceNet' => null, 'purchasePrice' => null, 'firstInvoice' => 'RE-1',
        ]];
        $built = ArchiveBuilder::build($this->meta(), $lines, 2, 19);
        $this->assertStringContainsString("Korrektur;1;01.12.2026;19.6;107;105;5;'=HYPERLINK();\"Öl; \"\"Spezial\"\"\";-2;0,00;0,00;18,905;-37,81;erste Rechnung;RE-1", $built['csv']);
        $this->assertStringContainsString('Summe netto;-37,81', $built['csv']);
        $this->assertSame('Umbuchungen_FL-AM_2026-11_v2.csv', $built['csvFile']);
    }

    /** Review finding: a price above 0 that rounds to 0.00 € net is ZERO_PRICE, not a 0 € line. */
    public function testANetPriceOfZeroIsAZeroPrice()
    {
        $runDay = Fixtures::runDayPrices('fl');
        $runDay[1279] = ['price' => 0.005, 'error' => null];
        $built = ArchiveBuilder::buildLines(self::asEntries([Fixtures::transfer('fl', 444758)]), Fixtures::variations('fl'), [], $runDay, true, 19, 50);
        $this->assertSame([], $built['lines']);
        $this->assertSame('net price rounds to 0.00 (lauftag)', $built['zeroPrice'][0]['reason']);
    }

    /** Review finding: positions added to a billed transfer are billed as corrections naming the first invoice. */
    public function testNewPositionsOfBilledTransfersArePriced()
    {
        $transfer = Fixtures::transfer('fl', 446039);
        $transfer['items'][] = ['id' => 9, 'typeId' => 1, 'variationId' => 1279, 'quantity' => 2.0, 'name' => 'Wax Kit Heater', 'priceNet' => 6.65, 'purchasePrice' => 6.65];
        $built = ArchiveBuilder::priceNewPositions(
            [['transferId' => 446039, 'variationId' => 1279, 'quantity' => 2, 'invoiceNumber' => 'RE-11']],
            [446039 => $transfer], Fixtures::variations('fl'), [], Fixtures::runDayPrices('fl'), true, 19, 50
        );
        $line = $built['lines'][0];
        $this->assertSame(['Korrektur', 446039, 1279, 2, 378100, 'RE-11'], [$line['kind'], $line['transferId'], $line['variationId'], $line['quantity'], $line['lineTT'], $line['firstInvoice']]);
        $totals = ArchiveBuilder::totals($built['lines'], 19);
        $this->assertSame([0, 1, 1, 3781], [$totals['transferCount'], $totals['correctionCount'], $totals['correctionTransferCount'], $totals['netCents']]);
    }

    public function testThePositionNameWinsOverTheVariationName()
    {
        $selection = TransferClassifier::select(Fixtures::transfers('am'), Fixtures::ROUTES['am'], 'AM-FL', '2026-10', 1960, '2026-10-01', []);
        $line = ArchiveBuilder::buildLines($selection['bill'], Fixtures::variations('am'), [], Fixtures::runDayPrices('am'), true, 19, 50)['lines'][0];
        $this->assertSame(['Lash & Brow Elixir', 'AUG-44606', 20, 275000], [$line['name'], $line['number'], $line['quantity'], $line['unitTT']]);
    }

    private function novemberArchive(string $createdAt = '2026-12-01T06:05:00+01:00', string $mode = 'DIAGNOSE', int $version = 1): array
    {
        $selection = TransferClassifier::select(Fixtures::transfers('fl'), Fixtures::ROUTES['fl'], 'FL-AM', '2026-11', 1960, '2026-11-01', []);
        $built = ArchiveBuilder::buildLines($selection['bill'], Fixtures::variations('fl'), [], Fixtures::runDayPrices('fl'), true, 19, 50);
        $meta = $this->meta();
        $meta['createdAt'] = $createdAt;
        $meta['mode'] = $mode;
        return ArchiveBuilder::build($meta, $built['lines'], $version, 19);
    }

    private function meta(): array
    {
        return [
            'system' => 'FL', 'company' => 'Fleeky GmbH', 'counterCompany' => 'Augenmanufaktur by Adam & Eve Beautylounge GmbH',
            'route' => 'FL-AM', 'period' => '2026-11', 'mode' => 'DIAGNOSE', 'pluginVersion' => '0.1.0',
            'createdAt' => '2026-12-01T06:05:00+01:00',
        ];
    }

    private static function asEntries(array $transfers): array
    {
        return array_map(function (array $transfer) {
            return ['transfer' => $transfer, 'kind' => TransferClassifier::KIND_TRANSFER];
        }, $transfers);
    }
}
