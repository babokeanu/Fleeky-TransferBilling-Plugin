<?php

namespace FleekyTransferBilling\Tests\Unit\Helpers;

use FleekyTransferBilling\Helpers\ArchiveBuilder;
use FleekyTransferBilling\Helpers\CounterpartMatcher;
use FleekyTransferBilling\Helpers\TransferClassifier;
use FleekyTransferBilling\Tests\Unit\Support\Fixtures;
use PHPUnit\Framework\TestCase;

/** Spec 5.5 cross-check: goods out of the other system ↔ goods in here, and the counterpart archive. */
class CounterpartMatcherTest extends TestCase
{
    public function testOutboundLinesOfTheOtherSystem()
    {
        // Seen from the AM system: FL's goods out to AM in 11/2026 (FL-AM and SB-AM).
        $lines = CounterpartMatcher::outboundLines(Fixtures::transfers('fl'), Fixtures::ROUTES['fl'], '2026-11', 1960);
        $byRoute = [];
        foreach ($lines as $line) {
            $byRoute[$line['route']][$line['transferId']] = true;
        }
        ksort($byRoute['FL-AM']);
        ksort($byRoute['SB-AM']);
        $this->assertSame([444758, 446039], array_keys($byRoute['FL-AM']));
        $this->assertSame([443625, 443874, 444843, 445697], array_keys($byRoute['SB-AM']));
    }

    public function testMatchByNameWhenNumbersAreMissing()
    {
        $expected = CounterpartMatcher::outboundLines(Fixtures::transfers('fl'), ['FL-AM' => Fixtures::ROUTES['fl']['FL-AM']], '2026-11', 1960);
        $actual = [
            ['transferId' => 1, 'number' => '', 'name' => ' wax  kit heater', 'quantity' => 46],
            ['transferId' => 2, 'number' => '', 'name' => 'Vliesstreifen', 'quantity' => 40],
            ['transferId' => 3, 'number' => '', 'name' => 'Etwas anderes', 'quantity' => 1],
        ];
        $match = CounterpartMatcher::match($expected, $actual);
        $this->assertSame('name', $match['key']);
        $this->assertSame(['wax kit heater'], array_column($match['matched'], 'key'));
        $this->assertSame([['key' => 'vliesstreifen', 'expected' => 50, 'actual' => 40, 'expectedTransfers' => [446039], 'actualTransfers' => [2]]], $match['quantityDifferences']);
        $this->assertSame(['etwas anderes'], array_column($match['unexpected'], 'key'));
        $this->assertSame([], $match['missing']);
    }

    public function testMatchByNumberWhenBothSidesHaveOne()
    {
        $match = CounterpartMatcher::match(
            [['transferId' => 1, 'number' => 'FL-80252', 'name' => 'A', 'quantity' => 2], ['transferId' => 1, 'number' => 'FL-1', 'name' => 'B', 'quantity' => 1]],
            [['transferId' => 9, 'number' => 'fl-80252', 'name' => 'ganz anders', 'quantity' => 2]]
        );
        $this->assertSame('number', $match['key']);
        $this->assertSame(['fl-80252'], array_column($match['matched'], 'key'));
        $this->assertSame(['fl-1'], array_column($match['missing'], 'key'));
    }

    public function testCheckArchive()
    {
        $selection = TransferClassifier::select(Fixtures::transfers('fl'), Fixtures::ROUTES['fl'], 'FL-AM', '2026-11', 1960, '2026-11-01', []);
        $lines = ArchiveBuilder::buildLines($selection['bill'], Fixtures::variations('fl'), [], Fixtures::runDayPrices('fl'), true, 19, 50)['lines'];
        $built = ArchiveBuilder::build(['system' => 'FL', 'company' => 'F', 'counterCompany' => 'A', 'route' => 'FL-AM', 'period' => '2026-11', 'mode' => 'LIVE', 'pluginVersion' => '0.1.0', 'createdAt' => 'x'], $lines, 1, 19);
        $archive = json_decode($built['json'], true);
        $outbound = CounterpartMatcher::outboundLines(Fixtures::transfers('fl'), Fixtures::ROUTES['fl'], '2026-11', 1960);
        $this->assertSame([], CounterpartMatcher::checkArchive($archive, 97263, $outbound));

        $this->assertSame(['invoice net 97264 != archive 97263'], CounterpartMatcher::checkArchive($archive, 97264, $outbound));
        $tampered = $archive;
        $tampered['totals']['netCents'] = 1;
        $tampered['lines'][0]['quantity'] = 49;
        $this->assertSame([
            'archive total 1 != sum of lines 97263',
            'archive line 446039/2143 quantity 49 != transfer 50',
        ], CounterpartMatcher::checkArchive($tampered, null, $outbound));
        $missing = $archive;
        array_pop($missing['lines']);
        $missing['meta']['csvFile'] = 'other.csv';
        $problems = CounterpartMatcher::checkArchive($missing, null, $outbound);
        $this->assertContains('archive file name does not match route, period and version', $problems);
        $this->assertContains('transfer position 444758/1279 is not in the archive', $problems);
    }
}
