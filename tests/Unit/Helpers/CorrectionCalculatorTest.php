<?php

namespace FleekyTransferBilling\Tests\Unit\Helpers;

use FleekyTransferBilling\Helpers\ArchiveBuilder;
use FleekyTransferBilling\Helpers\CorrectionCalculator;
use FleekyTransferBilling\Tests\Unit\Support\Fixtures;
use PHPUnit\Framework\TestCase;

/** Spec 5.8 point 3: only the difference at the price of the first invoice, as "Korrektur". */
class CorrectionCalculatorTest extends TestCase
{
    private function registry(): array
    {
        return ['transfers' => [
            '444758' => ['route' => 'FL-AM', 'period' => '2026-11', 'invoiceNumber' => 'RE-11', 'lines' => [
                ['variationId' => 1279, 'quantity' => 46, 'unitTT' => 189050, 'number' => 'FL-80252', 'name' => 'Wax Kit Heater'],
            ]],
            '446039' => ['route' => 'FL-AM', 'period' => '2026-11', 'invoiceNumber' => 'RE-11', 'lines' => [
                ['variationId' => 2143, 'quantity' => 50, 'unitTT' => 20600, 'number' => 'FL-80924', 'name' => 'Vliesstreifen 20er'],
            ]],
            '445697' => ['route' => 'SB-AM', 'period' => '2026-11', 'invoiceNumber' => 'RE-SB', 'lines' => []],
        ]];
    }

    public function testUnchangedTransfersGiveNoLine()
    {
        $current = [444758 => Fixtures::transfer('fl', 444758), 446039 => Fixtures::transfer('fl', 446039)];
        $result = CorrectionCalculator::corrections($this->registry(), $current, 'FL-AM');
        $this->assertSame([], $result['lines']);
        $this->assertSame(2, $result['checked']);
        $this->assertSame(2, $result['unchanged']);
    }

    public function testQuantityChangeIsBilledAtTheFirstPrice()
    {
        $changed = Fixtures::transfer('fl', 444758);
        $changed['items'][0]['quantity'] = 40.0;
        $result = CorrectionCalculator::corrections($this->registry(), [444758 => $changed], 'FL-AM');
        $this->assertCount(1, $result['lines']);
        $line = $result['lines'][0];
        $this->assertSame(['Korrektur', 444758, 1279, -6, 189050, -1134300, 'RE-11', 'erste Rechnung'],
            [$line['kind'], $line['transferId'], $line['variationId'], $line['quantity'], $line['unitTT'], $line['lineTT'], $line['firstInvoice'], $line['priceSource']]);
    }

    public function testDeletedAndCancelledTransfersAreCreditedInFull()
    {
        $cancelled = Fixtures::transfer('fl', 446039);
        $cancelled['statusHundredths'] = 1990;
        $cancelled['statusId'] = '19.9';
        $result = CorrectionCalculator::corrections($this->registry(), [444758 => null, 446039 => $cancelled], 'FL-AM');
        $this->assertSame([-46, -50], array_column($result['lines'], 'quantity'));
        $this->assertSame('gelöscht', $result['lines'][0]['status']);
        $this->assertSame('19.9 (storniert)', $result['lines'][1]['status']);
        $totals = ArchiveBuilder::totals($result['lines'], 19);
        $this->assertSame(-97263, $totals['netCents'], 'negative month: NEGATIVE_TOTAL in the runner');
    }

    public function testNewPositionsAreReportedForPricing()
    {
        $more = Fixtures::transfer('fl', 446039);
        $more['items'][] = ['id' => 1, 'typeId' => 1, 'variationId' => 1279, 'quantity' => 2.0, 'name' => 'Wax Kit Heater', 'priceNet' => null, 'purchasePrice' => null];
        $result = CorrectionCalculator::corrections($this->registry(), [446039 => $more], 'FL-AM');
        $this->assertSame([], $result['lines']);
        $this->assertSame([['transferId' => 446039, 'variationId' => 1279, 'quantity' => 2, 'invoiceNumber' => 'RE-11']], $result['newVariations']);
    }

    public function testOtherRoutesAndTransfersNotLookedUpAreSkipped()
    {
        $result = CorrectionCalculator::corrections($this->registry(), [445697 => null], 'FL-AM');
        $this->assertSame(0, $result['checked']);
        $result = CorrectionCalculator::corrections(['transfers' => []], [], 'FL-AM');
        $this->assertSame(['lines' => [], 'newVariations' => [], 'invalid' => [], 'incomplete' => [], 'deleted' => [], 'moved' => [], 'checked' => 0, 'unchanged' => 0], $result);
    }

    /** Review finding: an unreadable quantity must never become a credit. */
    public function testInvalidPositionsStopInsteadOfCrediting()
    {
        $odd = Fixtures::transfer('fl', 446039);
        $odd['items'][0]['quantity'] = 10.5;
        $result = CorrectionCalculator::corrections($this->registry(), [446039 => $odd], 'FL-AM');
        $this->assertSame([], $result['lines']);
        $this->assertSame([['transferId' => 446039, 'itemId' => $odd['items'][0]['id'], 'typeId' => 1, 'quantity' => 10.5, 'problem' => 'quantity']], $result['invalid']);
        $text = Fixtures::transfer('fl', 446039);
        $text['items'][] = ['id' => 7, 'typeId' => 9, 'variationId' => 0, 'quantity' => 1.0, 'name' => 'Freitext', 'priceNet' => null, 'purchasePrice' => null];
        $this->assertSame('itemType', CorrectionCalculator::corrections($this->registry(), [446039 => $text], 'FL-AM')['invalid'][0]['problem']);
    }

    /** Review finding: a billed transfer moved away from the route's warehouses is credited in full. */
    public function testMovedTransfersAreCreditedAndDeletedOnesListed()
    {
        $moved = Fixtures::transfer('fl', 444758);
        $moved['receiverWarehouseId'] = 106;
        $pair = ['senderWarehouseId' => 107, 'receiverWarehouseId' => 105];
        $result = CorrectionCalculator::corrections($this->registry(), [444758 => $moved, 446039 => null], 'FL-AM', [1990], $pair);
        $this->assertSame([444758], $result['moved']);
        $this->assertSame([446039], $result['deleted']);
        $this->assertSame([-46, -50], array_column($result['lines'], 'quantity'));
        $this->assertSame('19.6 (Lager geändert)', $result['lines'][0]['status']);
        $unchanged = CorrectionCalculator::corrections($this->registry(), [444758 => Fixtures::transfer('fl', 444758)], 'FL-AM', [1990], $pair);
        $this->assertSame([], $unchanged['lines']);
    }

    /** Verification #5: a billed transfer without warehouses is never credited. */
    public function testMissingWarehousesAreIncompleteNotMoved()
    {
        $broken = Fixtures::transfer('fl', 444758);
        $broken['receiverWarehouseId'] = null;
        $broken['relationProblems'] = ['receiver warehouse missing'];
        $result = CorrectionCalculator::corrections($this->registry(), [444758 => $broken], 'FL-AM', [1990], ['senderWarehouseId' => 107, 'receiverWarehouseId' => 105]);
        $this->assertSame([], $result['lines']);
        $this->assertSame([], $result['moved']);
        $this->assertSame([['transferId' => 444758, 'problems' => ['receiver warehouse missing']]], $result['incomplete']);
    }
}
