<?php

namespace FleekyTransferBilling\Tests\Unit\Helpers;

use FleekyTransferBilling\Helpers\CsvWriter;
use PHPUnit\Framework\TestCase;

class CsvWriterTest extends TestCase
{
    public function testQuotingAndFormulaGuard()
    {
        $this->assertSame('Wax Oil', CsvWriter::text('Wax Oil'));
        $this->assertSame('"a;b"', CsvWriter::text('a;b'));
        $this->assertSame('"sagt ""hallo"""', CsvWriter::text('sagt "hallo"'));
        $this->assertSame("\"zwei\nZeilen\"", CsvWriter::text("zwei\nZeilen"));
        $this->assertSame('" Rand"', CsvWriter::text(' Rand'));
        $this->assertSame("'=1+1", CsvWriter::text('=1+1'));
        $this->assertSame("'-Rabatt", CsvWriter::text('-Rabatt'));
        $this->assertSame("'@x", CsvWriter::text('@x'));
        $this->assertSame('-37,81', CsvWriter::number('-37,81'), 'numbers are never changed');
        $this->assertSame('"1;2"', CsvWriter::number('1;2'));
        $this->assertSame('', CsvWriter::text(null));
        $this->assertSame('1', CsvWriter::number(true));
        $this->assertSame('450', CsvWriter::number(450));
    }

    public function testDocumentHasBomAndCrlf()
    {
        $doc = CsvWriter::document([CsvWriter::row(['a', 'b']), CsvWriter::row(['c', 'd'])]);
        $this->assertSame("\xEF\xBB\xBFa;b\r\nc;d\r\n", $doc);
        $this->assertTrue(mb_check_encoding($doc, 'UTF-8'));
    }
}
