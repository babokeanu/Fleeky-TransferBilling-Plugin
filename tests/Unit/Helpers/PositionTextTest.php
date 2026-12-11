<?php

namespace FleekyTransferBilling\Tests\Unit\Helpers;

use FleekyTransferBilling\Helpers\PositionText;
use PHPUnit\Framework\TestCase;

class PositionTextTest extends TestCase
{
    public function testItemNameAsInTheSpec()
    {
        $sha = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';
        $this->assertSame(
            'Warenumbuchungen Fleeky an Augenmanufaktur Leistungsmonat Dezember 2026 (3 Umbuchungen, Archiv Umbuchungen_FL-AM_2026-12_v1.csv, SHA-256 0123456789ab)',
            PositionText::itemName('Fleeky an Augenmanufaktur', '2026-12', 3, 'Umbuchungen_FL-AM_2026-12_v1.csv', $sha)
        );
        $this->assertStringStartsWith('Warenumbuchungen Skinboom an Augenmanufaktur Leistungsmonat März 2027 (',
            PositionText::itemName('Skinboom an Augenmanufaktur', '2027-03', 1, 'x.csv', $sha));
    }

    public function testKeys()
    {
        $this->assertSame('UMB-FL-AM-2026-12', PositionText::externalOrderId('FL-AM', '2026-12'));
        $this->assertSame('UMB-SB-AM-2026-12', PositionText::externalOrderId('SB-AM', '2026-12'));
        $this->assertSame('UMB-AM-FL-2026-12', PositionText::externalOrderId('AM-FL', '2026-12'));
        $this->assertSame('UMB-EIN-SB-AM-2026-12', PositionText::inboundExternalId('SB-AM', '2026-12'));
        $this->assertSame('Umbuchungen_AM-FL_2027-01_v12', PositionText::archiveBaseName('AM-FL', '2027-01', 12));
    }

    public function testMailSubject()
    {
        $this->assertSame(
            'Fleeky GmbH – Rechnung – Warenumbuchungen an Augenmanufaktur by Adam & Eve Beautylounge GmbH – Leistungsmonat 11.2026 – Betrag 1.157,43 €',
            PositionText::mailSubject('Fleeky GmbH', 'Augenmanufaktur by Adam & Eve Beautylounge GmbH', '2026-11', 115743, false)
        );
        $this->assertStringStartsWith('[TEST] Augenmanufaktur', PositionText::mailSubject('Augenmanufaktur by Adam & Eve Beautylounge GmbH', 'Fleeky GmbH', '2026-12', 0, true));
    }
}
