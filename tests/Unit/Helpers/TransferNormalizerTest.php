<?php

namespace FleekyTransferBilling\Tests\Unit\Helpers;

use FleekyTransferBilling\Helpers\TransferNormalizer;
use FleekyTransferBilling\Tests\Unit\Support\Fixtures;
use PHPUnit\Framework\TestCase;

class TransferNormalizerTest extends TestCase
{
    public function testTheLiveExample451825()
    {
        $t = Fixtures::transfer('fl', 451825);
        $this->assertSame(15, $t['typeId']);
        $this->assertSame('19.6', $t['statusId']);
        $this->assertSame(1960, $t['statusHundredths']);
        $this->assertSame(107, $t['senderWarehouseId']);
        $this->assertSame(105, $t['receiverWarehouseId']);
        $this->assertSame('2026-12-08T10:31:54+01:00', $t['bookingDate'], 'date type 11, a few minutes before createdAt');
        $this->assertSame('2026-12-08T10:49:16+01:00', $t['createdAt']);
        $this->assertSame('date11', $t['bookingDateSource']);
        $this->assertSame('2026-12-08', TransferNormalizer::bookingDay($t));
        $this->assertSame('2026-12', TransferNormalizer::bookingPeriod($t));
        $this->assertSame([11, 2, 4], array_keys($t['dates']));
        $this->assertCount(1, $t['items']);
        $item = $t['items'][0];
        $this->assertSame([1, 1211, 450.0, 'Wax Oil', 1.3, 1.18], [$item['typeId'], $item['variationId'], $item['quantity'], $item['name'], $item['priceNet'], $item['purchasePrice']]);
        $this->assertSame('Rest', $t['properties'][66]);
        $this->assertSame([], $t['relationProblems']);
    }

    public function testElasticSyncOrderProperties()
    {
        $orders = Fixtures::contactOrders('fl');
        $o = $orders[0];
        $this->assertSame(452052, $o['id']);
        $this->assertSame('451825', $o['properties'][7]);
        $this->assertSame('2020317287', $o['properties'][33]);
        $this->assertSame('elastic_sync', $o['properties'][66]);
        $this->assertSame(29439, $o['contactReceiverId']);
        $this->assertSame(['invoice', 'reversal_document', 'invoice'], array_column($o['documents'], 'type'));
        $this->assertSame(9, $o['items'][0]['typeId']);
        $this->assertSame(50.0, $o['items'][0]['discount']);
    }

    public function testCreatedAtIsTheFallbackForTheBookingDate()
    {
        $raw = Fixtures::rawTransfers('fl')[0];
        $raw['dates'] = [];
        $t = TransferNormalizer::normalize($raw);
        $this->assertSame('createdAt', $t['bookingDateSource']);
        $this->assertSame($raw['createdAt'], $t['bookingDate']);
        $raw['dates'] = [['typeId' => 11, 'date' => 'kein Datum']];
        $this->assertSame('createdAt', TransferNormalizer::normalize($raw)['bookingDateSource']);
    }

    public function testMissingOrDoubleWarehouseRelations()
    {
        $raw = Fixtures::rawTransfers('fl')[0];
        $raw['relations'] = [];
        $t = TransferNormalizer::normalize($raw);
        $this->assertNull($t['senderWarehouseId']);
        $this->assertSame(['sender warehouse missing', 'receiver warehouse missing'], $t['relationProblems']);
        $raw['warehouseSenderId'] = 107;
        $raw['warehouseReceiverId'] = 105;
        $t = TransferNormalizer::normalize($raw);
        $this->assertSame([107, 105], [$t['senderWarehouseId'], $t['receiverWarehouseId']]);
        $raw = Fixtures::rawTransfers('fl')[0];
        $raw['relations'][] = ['referenceType' => 'warehouse', 'referenceId' => 109, 'relation' => 'sender'];
        $t = TransferNormalizer::normalize($raw);
        $this->assertNull($t['senderWarehouseId']);
        $this->assertSame(['sender warehouse ambiguous: 107,109'], $t['relationProblems']);
    }

    /** @dataProvider statuses */
    public function testStatus($value, $text, $hundredths)
    {
        $this->assertSame($text, TransferNormalizer::statusText($value));
        $this->assertSame($hundredths, TransferNormalizer::statusHundredths($value));
    }

    public function statuses(): array
    {
        return [
            [19.6, '19.6', 1960], ['19.60', '19.6', 1960], [5, '5', 500], [7.99, '7.99', 799], ['19.9', '19.9', 1990],
            ['x', null, null], [null, null, null], ['19.666', null, null], ['-1', null, null],
        ];
    }

    public function testBookingMonthConflict()
    {
        $t = Fixtures::transfer('fl', 446039);
        $this->assertFalse(TransferNormalizer::bookingMonthConflict($t));
        $t['dates'][11] = '2026-10-31T23:59:00+01:00';
        $this->assertTrue(TransferNormalizer::bookingMonthConflict($t));
        // 30.11. 23:30 UTC = 01.12. 00:30 Berlin: createdAt counts in Berlin time
        $t['dates'][11] = '2026-12-01T00:10:00+01:00';
        $t['createdAt'] = '2026-11-30T23:30:00Z';
        $this->assertFalse(TransferNormalizer::bookingMonthConflict($t));
    }

    public function testFingerprintChangesOnlyWithBillingRelevantData()
    {
        $t = Fixtures::transfer('fl', 444843);
        $fp = TransferNormalizer::fingerprint($t);
        $same = $t;
        $same['updatedAt'] = '2027-01-01T00:00:00+01:00';
        $same['items'] = array_reverse($same['items']);
        $this->assertSame($fp, TransferNormalizer::fingerprint($same), 'order of positions and updatedAt do not matter');
        $changed = $t;
        $changed['items'][0]['quantity'] = $changed['items'][0]['quantity'] + 1;
        $this->assertNotSame($fp, TransferNormalizer::fingerprint($changed));
        $status = $t;
        $status['statusId'] = '19.9';
        $this->assertNotSame($fp, TransferNormalizer::fingerprint($status));
    }
}
