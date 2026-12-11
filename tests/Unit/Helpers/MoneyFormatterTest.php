<?php

namespace FleekyTransferBilling\Tests\Unit\Helpers;

use FleekyTransferBilling\Helpers\MoneyFormatter;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class MoneyFormatterTest extends TestCase
{
    public function testToCents()
    {
        $this->assertSame(123456, MoneyFormatter::toCents(1234.56));
        $this->assertSame(123456, MoneyFormatter::toCents('1234.56'));
        $this->assertSame(100, MoneyFormatter::toCents(1));
        $this->assertSame(0, MoneyFormatter::toCents(0));
        $this->assertSame(-5, MoneyFormatter::toCents(-0.05));
        $this->assertSame(30, MoneyFormatter::toCents(0.1 + 0.2));
    }

    public function testToCentsRoundsHalfAwayFromZero()
    {
        $this->assertSame(123457, MoneyFormatter::toCents(1234.565));
        $this->assertSame(-123457, MoneyFormatter::toCents(-1234.565));
        $this->assertSame(101, MoneyFormatter::toCents(1.005));
    }

    public function testToCentsRejectsGarbage()
    {
        $this->expectException(InvalidArgumentException::class);
        MoneyFormatter::toCents('12,50');
    }

    public function testToCentsRejectsNull()
    {
        $this->expectException(InvalidArgumentException::class);
        MoneyFormatter::toCents(null);
    }

    /**
     * @dataProvider tenThousandthsProvider
     */
    public function testToTenThousandths($value, int $expected)
    {
        $this->assertSame($expected, MoneyFormatter::toTenThousandths($value));
    }

    public function tenThousandthsProvider(): array
    {
        return [
            // Live four-decimal prices of the September orders (433158, 433154, 433155).
            'DE net price' => [9106.2521, 91062521],
            'CH net price' => [1586.605, 15866050],
            'CH EUR gross' => [1816.672, 18166720],
            'CH EUR net' => [1680.5476, 16805476],
            'PL EUR price' => [85.8551, 858551],
            'AT price' => [550.4, 5504000],
            'int' => [1462, 14620000],
            'zero' => [0, 0],
            'float zero' => [0.0, 0],
            'numeric string' => ['9106.2521', 91062521],
            'padded string' => [' 1.0336 ', 10336],
            'negative' => [-0.0001, -1],
            'fifth decimal rounds half away from zero' => [0.00005, 1],
            'binary noise' => [0.1 + 0.2, 3000],
            'largest' => [100000000000, 1000000000000000],
        ];
    }

    /**
     * @dataProvider invalidTenThousandthsProvider
     */
    public function testToTenThousandthsRejectsGarbage($value)
    {
        $this->expectException(InvalidArgumentException::class);
        MoneyFormatter::toTenThousandths($value);
    }

    public function invalidTenThousandthsProvider(): array
    {
        return [
            'German decimal comma' => ['9106,2521'],
            'null' => [null],
            'bool' => [true],
            'array' => [[1.0]],
            'empty string' => [''],
            'text' => ['zehn'],
            'NAN' => [NAN],
            'INF' => [INF],
            'too large' => [1.0e12],
        ];
    }

    public function testFormatGerman()
    {
        $this->assertSame('1.234,56', MoneyFormatter::formatGerman(123456));
        $this->assertSame('0,05', MoneyFormatter::formatGerman(5));
        $this->assertSame('0,00', MoneyFormatter::formatGerman(0));
        $this->assertSame('-0,05', MoneyFormatter::formatGerman(-5));
        $this->assertSame('1.234.567,89', MoneyFormatter::formatGerman(123456789));
        $this->assertSame('999,00', MoneyFormatter::formatGerman(99900));
    }

    public function testFormatPlainAndFloat()
    {
        $this->assertSame('1234.56', MoneyFormatter::formatPlain(123456));
        $this->assertSame('-0.05', MoneyFormatter::formatPlain(-5));
        $this->assertSame('0.00', MoneyFormatter::formatPlain(0));
        $this->assertSame(1234.56, MoneyFormatter::toFloat(123456));
    }

    public function testParseUserAmount()
    {
        $this->assertSame(123456, MoneyFormatter::parseUserAmountToCents('1.234,56'));
        $this->assertSame(123456, MoneyFormatter::parseUserAmountToCents('1234,56 €'));
        $this->assertSame(123456, MoneyFormatter::parseUserAmountToCents('1234.56'));
    }
}
