<?php

namespace FleekyTransferBilling\Tests\Unit\Services;

use FleekyTransferBilling\Helpers\PeriodHelper;
use FleekyTransferBilling\Services\DailyCapture;
use FleekyTransferBilling\Tests\TestContainer;
use FleekyTransferBilling\Tests\Unit\Support\FakePlenty;
use PHPUnit\Framework\TestCase;

/** Spec 5.1: once a day, new and changed transfers with the price of the day, write-once. */
class DailyCaptureTest extends TestCase
{
    protected function setUp(): void
    {
        TestContainer::reset();
    }

    private static function berlin(string $time)
    {
        return PeriodHelper::parseDateTime($time)->setTimezone(PeriodHelper::timezone());
    }

    public function testFirstCaptureThenOnlyChanges()
    {
        $plenty = new FakePlenty($this, 'FL');
        $plenty->runner()->run(self::berlin('2026-12-08T12:00:00+01:00'));
        $capture = $plenty->logged('dailyCapture')[0][3];
        // window: transfers created from 01.10.2026; 451825 is not there yet (created 08.12. 10:49 – it is)
        $this->assertSame('diagnose/capture/FL/2026-12/2026-12-08.json', $capture['file']);
        $this->assertSame(0, $capture['changed']);
        $this->assertContains(451825, $capture['transferIds']);
        $this->assertNotContains(430393, $capture['transferIds'], 'created 15.09., outside the two-month window');
        $doc = json_decode($plenty->storage->objects[$capture['file']], true);
        $wax = array_values(array_filter($doc['transfers'], function ($t) {
            return $t['id'] === 451825;
        }))[0];
        $this->assertSame([1211, 0.0, null, 'FL-46075'], [$wax['lines'][0]['variationId'], $wax['lines'][0]['salesPrice'], $wax['lines'][0]['netCents'], $wax['lines'][0]['number']]);
        $heater = array_values(array_filter($doc['transfers'], function ($t) {
            return $t['id'] === 444758;
        }))[0];
        $this->assertSame([44.99, 3781, 189050], [$heater['lines'][0]['salesPrice'], $heater['lines'][0]['netCents'], $heater['lines'][0]['unitTT']]);

        $index = json_decode($plenty->storage->objects['diagnose/state/FL/captured.json'], true);
        $this->assertSame(['salesPrice' => 44.99, 'capturedOn' => '2026-12-08', 'salesPriceId' => 1], $index['transfers']['444758']['prices']['1279']);
        $prices = DailyCapture::capturedPrices($index);
        $this->assertSame(['salesPrice' => 44.99, 'capturedOn' => '2026-12-08'], $prices['444758/1279']);

        // Next day: the sales price of the heater rises, Wax Oil gets a price, 446039 changes its quantity.
        $plenty->variations['1279']['salesPrices']['1'] = 49.99;
        $plenty->variations['1211']['salesPrices']['1'] = 3.5;
        foreach ($plenty->transfers as $k => $t) {
            if ($t['id'] === 446039) {
                $plenty->transfers[$k]['orderItems'][0]['quantity'] = 60;
            }
        }
        $plenty->clearLogs();
        $plenty->runner()->run(self::berlin('2026-12-09T12:00:00+01:00'));
        $capture = $plenty->logged('dailyCapture')[0][3];
        $this->assertSame([0, 1, 2], [$capture['new'], $capture['changed'], $capture['priceMissingBefore']]);
        $this->assertSame([451825, 446039, 444231], $capture['transferIds'], 'Wax Oil, the changed transfer, cartridges still at 0');
        $index = json_decode($plenty->storage->objects['diagnose/state/FL/captured.json'], true);
        $this->assertSame(44.99, $index['transfers']['444758']['prices']['1279']['salesPrice'], 'the first captured price stays');
        $this->assertSame(['salesPrice' => 3.5, 'capturedOn' => '2026-12-09', 'salesPriceId' => 1], $index['transfers']['451825']['prices']['1211'], 'a missing price is filled in');
        $this->assertSame('2026-12-08', $index['transfers']['446039']['firstSeen']);
        $this->assertSame('2026-12-09', $index['transfers']['446039']['lastCaptured']);
        $this->assertCount(2, $plenty->storage->keys('diagnose/capture/'));

        // Same day again (manual run): no second capture.
        $plenty->config['general.runToken'] = 'x';
        $plenty->clearLogs();
        $plenty->runner()->run(self::berlin('2026-12-09T13:00:00+01:00'));
        $this->assertSame([], $plenty->logged('dailyCapture'));
    }

    public function testNothingNewWritesNoFile()
    {
        $plenty = new FakePlenty($this, 'FL');
        $plenty->runner()->run(self::berlin('2026-12-08T12:00:00+01:00'));
        // A transfer with a price of 0 is captured again every day until it has a price (here: Wax Oil, cartridges).
        foreach ($plenty->variations as $id => $variation) {
            if (($variation['salesPrices']['1'] ?? 0) <= 0) {
                $plenty->variations[$id]['salesPrices']['1'] = 3.5;
            }
        }
        $plenty->runner()->run(self::berlin('2026-12-09T12:00:00+01:00'));
        $plenty->clearLogs();
        $plenty->runner()->run(self::berlin('2026-12-10T12:00:00+01:00'));
        $capture = $plenty->logged('dailyCapture')[0][3];
        $this->assertNull($capture['file']);
        $this->assertSame(0, $capture['new'] + $capture['changed'] + $capture['priceMissingBefore']);
        $this->assertCount(2, $plenty->storage->keys('diagnose/capture/'));
    }

    public function testTheMonthUsesTheCapturedPrice()
    {
        $plenty = new FakePlenty($this, 'FL');
        $plenty->config['route1.billFrom'] = '2026-11-01';
        $plenty->runner()->run(self::berlin('2026-11-25T12:00:00+01:00'));
        $plenty->variations['1279']['salesPrices']['1'] = 59.5;
        $plenty->clearLogs();
        $results = $plenty->runner()->run(self::berlin('2026-12-01T06:30:00+01:00'));
        $this->assertSame(97263, $results['FL-AM']['netCents'], 'November billed at the captured prices, not the raised one');
        $lines = $plenty->logged('diagnoseLines')[0][3]['lines'];
        $this->assertSame(['erfassung', '2026-11-25'], [$lines[0]['source'], $lines[0]['capturedOn']]);
    }
}
