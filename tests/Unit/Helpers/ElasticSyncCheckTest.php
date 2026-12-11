<?php

namespace FleekyTransferBilling\Tests\Unit\Helpers;

use FleekyTransferBilling\Helpers\ArchiveBuilder;
use FleekyTransferBilling\Helpers\ElasticSyncCheck;
use FleekyTransferBilling\Helpers\TransferClassifier;
use FleekyTransferBilling\Helpers\TransferNormalizer;
use FleekyTransferBilling\Tests\Unit\Support\Fixtures;
use PHPUnit\Framework\TestCase;

/** Spec 5.9 with the real elastic_sync orders of contact 29439. */
class ElasticSyncCheckTest extends TestCase
{
    private function order(int $id): array
    {
        foreach (Fixtures::contactOrders('fl') as $order) {
            if ($order['id'] === $id) {
                return $order;
            }
        }
        throw new \RuntimeException('no order ' . $id);
    }

    public function testInvoiceStateOfTheLiveOrders()
    {
        $state = ElasticSyncCheck::invoiceState($this->order(452052));
        $this->assertSame([2, 1, true, '2020317287'], [$state['invoices'], $state['reversals'], $state['active'], $state['invoiceNumber']]);
        $this->assertTrue(ElasticSyncCheck::isElasticSync($this->order(452052)));
        $this->assertSame(451825, ElasticSyncCheck::transferReference($this->order(452052)));
        $reversed = $this->order(438180);
        $reversed['documents'][] = ['id' => 1, 'type' => 'reversal_document', 'number' => '0999', 'status' => 'done', 'createdAt' => null];
        $this->assertFalse(ElasticSyncCheck::invoiceState($reversed)['active']);
        $this->assertSame('', ElasticSyncCheck::invoiceState($reversed)['invoiceNumber']);
        $faulty = $this->order(438180);
        $faulty['documents'][0]['status'] = 'faulty';
        $this->assertFalse(ElasticSyncCheck::invoiceState($faulty)['active']);
    }

    public function testNetAmounts()
    {
        $this->assertSame(0, ElasticSyncCheck::orderNetCents($this->order(452052)), 'Wax Oil 0.00 € (spec 5.9)');
        $this->assertSame(10300, ElasticSyncCheck::orderNetCents($this->order(446401)), '50 × 4.12 − 50 %');
        $this->assertSame(86963, ElasticSyncCheck::orderNetCents($this->order(445020)), '46 × 37.81 − 50 %');
        $this->assertSame(61992, ElasticSyncCheck::orderNetCents($this->order(437031)), 'two lines');
        $this->assertSame(189050, ElasticSyncCheck::itemUnitTT(['priceOriginalNet' => 37.81, 'discount' => 50, 'isPercentage' => true]));
        $this->assertSame(368100, ElasticSyncCheck::itemUnitTT(['priceOriginalNet' => 37.81, 'discount' => 1, 'isPercentage' => false]), '37.81 − 1.00 €');
    }

    public function testOverlapFromTheCutoffOn()
    {
        $days = [];
        foreach (Fixtures::transfers('fl') as $t) {
            $days[$t['id']] = TransferNormalizer::bookingDay($t);
        }
        $overlap = ElasticSyncCheck::overlap(Fixtures::contactOrders('fl'), $days, '2026-12-01');
        $this->assertCount(1, $overlap);
        $this->assertSame([452052, 451825, '2026-12-08', 'transfer', '2020317287', true, 0],
            [$overlap[0]['orderId'], $overlap[0]['transferId'], $overlap[0]['day'], $overlap[0]['dayBasis'], $overlap[0]['invoiceNumber'], $overlap[0]['invoiceActive'], $overlap[0]['netCents']]);
        // 427582 refers to transfer 427464 (August, not in the fixture): its own creation day 01.09. decides.
        $overlap = ElasticSyncCheck::overlap(Fixtures::contactOrders('fl'), $days, '2026-09-01');
        $this->assertContains(427582, array_column($overlap, 'orderId'));
        $this->assertSame('orderCreatedAt', $overlap[array_search(427582, array_column($overlap, 'orderId'), true)]['dayBasis']);
    }

    public function testDoubleBillingFindsTheDecemberInvoice()
    {
        $double = ElasticSyncCheck::doubleBilling(Fixtures::contactOrders('fl'), [451825, 999]);
        $this->assertSame([['transferId' => 451825, 'orderId' => 452052, 'invoiceNumber' => '2020317287', 'netCents' => 0, 'origin' => 'elastic_sync']], $double);
        $this->assertSame([], ElasticSyncCheck::doubleBilling(Fixtures::contactOrders('fl'), []));
    }

    /** Acceptance v0.1: our November and October prices equal elastic_sync's, line by line and in sum. */
    public function testOurPricesEqualElasticSyncInOctoberAndNovember()
    {
        foreach (['2026-10' => 5, '2026-11' => 2] as $period => $count) {
            $selection = TransferClassifier::select(Fixtures::transfers('fl'), Fixtures::ROUTES['fl'], 'FL-AM', $period, 1960, '2026-01-01', []);
            $lines = ArchiveBuilder::buildLines(array_map(function (array $t) {
                return ['transfer' => $t, 'kind' => 'Umbuchung'];
            }, $selection['monthAll']), Fixtures::variations('fl'), [], Fixtures::runDayPrices('fl'), true, 19, 50)['lines'];
            $comparison = ElasticSyncCheck::comparison(Fixtures::contactOrders('fl'), $lines);
            $this->assertCount($count === 5 ? 4 : 2, $comparison);
            foreach ($comparison as $row) {
                $this->assertNotNull($row['orderId'], 'elastic_sync order for transfer ' . $row['transferId']);
                $this->assertSame(0, $row['differenceCents'], 'transfer ' . $row['transferId']);
                foreach ($row['lines'] as $line) {
                    $this->assertTrue($line['equal'], 'transfer ' . $row['transferId'] . ' variation ' . $line['variationId']);
                }
            }
        }
    }

    /** Review finding: without documents in the answer, property 33 still blocks a second invoice (fail closed). */
    public function testPropertyDocumentNumberCountsWhenDocumentsAreMissing()
    {
        $order = $this->order(452052);
        $order['documents'] = [];
        $state = ElasticSyncCheck::invoiceState($order);
        $this->assertSame([true, '2020317287', 'property33', false], [$state['active'], $state['invoiceNumber'], $state['source'], $state['documentsLoaded']]);
        $this->assertSame([451825], array_column(ElasticSyncCheck::doubleBilling([$order], [451825]), 'transferId'));
        unset($order['properties'][33]);
        $this->assertSame([], ElasticSyncCheck::doubleBilling([$order], [451825]));
    }
}
