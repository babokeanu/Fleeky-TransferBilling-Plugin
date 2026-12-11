<?php

namespace FleekyTransferBilling\Tests\Unit\Helpers;

use FleekyTransferBilling\Helpers\MoneyFormatter;
use FleekyTransferBilling\Helpers\TransferPricing;
use PHPUnit\Framework\TestCase;

/**
 * Spec 5.3 and 9: gross ÷ 1.19 rounded to the cent, × 50 % unrounded, line = quantity × price, month total rounded once.
 */
class TransferPricingTest extends TestCase
{
    /**
     * Live examples of 11.12.2026 (spec 5.3) and elastic_sync's prices (FL 446401: 4.12, 445020: 37.81).
     *
     * @dataProvider liveExamples
     */
    public function testNetPriceAndTransferPriceOfTheLiveExamples($gross, int $netCents, int $unitTT, string $unitText)
    {
        $net = TransferPricing::netCents($gross, true, 19);
        $this->assertSame($netCents, $net);
        $this->assertSame($unitTT, TransferPricing::unitTT($net, 50));
        $this->assertSame($unitText, TransferPricing::formatTT(TransferPricing::unitTT($net, 50)));
    }

    public function liveExamples(): array
    {
        return [
            'Vliesstreifen 2143: 4.8999 → 4.12 → 2.06' => [4.8999, 412, 20600, '2,06'],
            'spec 9: 4.90 → 4.12 → 2.06' => ['4.90', 412, 20600, '2,06'],
            'Wax Kit Heater 1279: 44.99 → 37.81 → 18.905' => [44.99, 3781, 189050, '18,905'],
            'AM Lash & Brow Elixir 7921: 65.45 → 55.00 → 27.50' => [65.45, 5500, 275000, '27,50'],
            'Peel Kit 2735: 570.01 → 479.00' => [570.01, 47900, 2395000, '239,50'],
            'Rich Glow Creme 2191: 79.0001 → 66.39' => [79.0001, 6639, 331950, '33,195'],
        ];
    }

    public function testHalfCentRoundsUp()
    {
        // 1.19 × 4.125 = 4.90875: 4.90875 / 1.19 = 4.125 exactly → 4.13
        $this->assertSame(413, TransferPricing::netCents('4.90875', true, 19));
        $this->assertSame(412, TransferPricing::netCents('4.9087', true, 19));
    }

    public function testNetSalesPriceIsOnlyRoundedToTheCent()
    {
        $this->assertSame(412, TransferPricing::netCents(4.1175, false, 19));
        $this->assertSame(3781, TransferPricing::netCents('37.81', false, 19));
    }

    public function testOtherDiscountsAndTaxRates()
    {
        $this->assertSame(3781 * 70, TransferPricing::unitTT(3781, 30));
        $this->assertSame(0, TransferPricing::unitTT(3781, 100));
        $this->assertSame(3781 * 100, TransferPricing::unitTT(3781, 0));
        $this->assertSame(4205, TransferPricing::netCents(44.99, true, 7)); // 44.99 / 1.07 = 42.0467
    }

    public function testTheMonthTotalIsRoundedOnlyOnceAtTheEnd()
    {
        // 3 × 18.905 = 56.715; twice: 113.43. Line by line rounded to cents would give 56.72 + 56.72 = 113.44.
        $line = TransferPricing::lineTT(3, 189050);
        $this->assertSame(567150, $line);
        $this->assertSame(11343, TransferPricing::totalCents([$line, $line]));
        $this->assertSame(5672, TransferPricing::totalCents([$line]));
        // 46 × 18.905 = 869.63 (FL 444758), 50 × 2.06 = 103.00 (FL 446039): November FL-AM 972.63
        $this->assertSame(97263, TransferPricing::totalCents([TransferPricing::lineTT(46, 189050), TransferPricing::lineTT(50, 20600)]));
    }

    public function testNegativeTotalsRoundAwayFromZero()
    {
        $this->assertSame(-5672, TransferPricing::totalCents([-567150]));
        $this->assertSame(-1, TransferPricing::totalCents([-50]));
        $this->assertSame(0, TransferPricing::totalCents([-49]));
        $this->assertSame(0, TransferPricing::totalCents([]));
    }

    public function testVat()
    {
        $this->assertSame(18480, TransferPricing::vatCents(97263, 19));
        $this->assertSame(0, TransferPricing::vatCents(0, 19));
        $this->assertSame(-18480, TransferPricing::vatCents(-97263, 19));
    }

    public function testNoFloatSumDrift()
    {
        // 10 000 lines of 0.1 € each: exactly 1000.00, which a float sum of 0.1 would miss.
        $lines = array_fill(0, 10000, TransferPricing::lineTT(1, 1000));
        $this->assertSame(100000, TransferPricing::totalCents($lines));
    }

    /** @dataProvider quantities */
    public function testWholeQuantity($value, $expected)
    {
        $this->assertSame($expected, TransferPricing::wholeQuantity($value));
    }

    public function quantities(): array
    {
        return [
            'float 450' => [450.0, 450], 'int' => [3, 3], 'string' => ['46', 46], 'zero' => [0, 0],
            'fraction' => [1.5, null], 'negative' => [-1, null], 'text' => ['x', null], 'null' => [null, null], 'array' => [[], null],
        ];
    }

    public function testFormatting()
    {
        $this->assertSame('2,06', TransferPricing::formatTT(20600));
        $this->assertSame('18,905', TransferPricing::formatTT(189050));
        $this->assertSame('12.345,6789', TransferPricing::formatTT(123456789));
        $this->assertSame('-18,905', TransferPricing::formatTT(-189050));
        $this->assertSame('0,00', TransferPricing::formatTT(0));
        $this->assertSame('4,8999', TransferPricing::formatTT(48999));
        $this->assertSame('18.9050', TransferPricing::plainTT(189050));
        $this->assertSame('-0.0050', TransferPricing::plainTT(-50));
    }

    public function testDivRound()
    {
        $this->assertSame(412, MoneyFormatter::divRound(41175, 100));
        $this->assertSame(411, MoneyFormatter::divRound(41149, 100));
        $this->assertSame(-1, MoneyFormatter::divRound(-2, 4));
        $this->assertSame(0, MoneyFormatter::divRound(-1, 4));
        $this->assertSame(-412, MoneyFormatter::divRound(-41150, 100));
        $this->expectException(\InvalidArgumentException::class);
        MoneyFormatter::divRound(1, 0);
    }
}
