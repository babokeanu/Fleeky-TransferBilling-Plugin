<?php

namespace FleekyTransferBilling\Tests\Unit\Helpers;

use FleekyTransferBilling\Helpers\SystemDefaults;
use PHPUnit\Framework\TestCase;

/** Spec 2 (routes), 4 (master data), 5.6 (recipients). */
class SystemDefaultsTest extends TestCase
{
    public function testRoutesAsInTheSpec()
    {
        $this->assertSame(['FL-AM', 'SB-AM'], SystemDefaults::routesOf('FL'));
        $this->assertSame(['AM-FL'], SystemDefaults::routesOf('AM'));
        $this->assertSame(['AM-FL'], SystemDefaults::foreignRoutes('FL'));
        $this->assertSame(['FL-AM', 'SB-AM'], SystemDefaults::foreignRoutes('AM'));
        $expect = [
            'FL-AM' => [107, 105, 49768, 29439, 134850],
            'SB-AM' => [109, 105, 65431, 29439, 166894],
            'AM-FL' => [116, 112, 25661, 134850, 29439],
        ];
        foreach ($expect as $code => $values) {
            $r = SystemDefaults::route($code);
            $this->assertSame($values, [$r['senderWarehouseId'], $r['receiverWarehouseId'], $r['plentyId'], $r['contactId'], $r['supplierContactId']], $code);
        }
        $this->assertSame('Skinboom GmbH', SystemDefaults::route('SB-AM')['issuer']);
        $this->assertSame('FL-AM', SystemDefaults::routeForSlot('FL', 1));
        $this->assertSame('SB-AM', SystemDefaults::routeForSlot('FL', 2));
        $this->assertNull(SystemDefaults::routeForSlot('FL', 3));
        $this->assertSame('AM-FL', SystemDefaults::routeForSlot('AM', 1));
        $this->assertNull(SystemDefaults::routeForSlot('AM', 2));
    }

    public function testMasterData()
    {
        $this->assertSame(1173, SystemDefaults::system('FL')['placeholderVariationId']);
        $this->assertSame(5141, SystemDefaults::system('AM')['placeholderVariationId']);
        $this->assertSame('https://p25661.my.plentysystems.com', SystemDefaults::system(SystemDefaults::otherSystem('FL'))['restUrl']);
        $this->assertSame(111111, SystemDefaults::PLACEHOLDER_ITEM_ID);
        $this->assertSame('2026-12-01', SystemDefaults::DEFAULT_BILL_FROM);
    }

    public function testRecipientsOfSpec56()
    {
        $this->assertSame('buchhaltung@adameve-hamburg.de, sales@augenmanufaktur.de', SystemDefaults::route('FL-AM')['mailTo']);
        $this->assertSame('sales@fleeky.de', SystemDefaults::route('FL-AM')['mailCc']);
        $this->assertSame('buchhaltung@adameve-hamburg.de, sales@fleeky.de', SystemDefaults::route('AM-FL')['mailTo']);
        $this->assertSame('sales@augenmanufaktur.de', SystemDefaults::route('AM-FL')['mailCc']);
        $this->assertSame('', SystemDefaults::route('SB-AM')['mailCc'], 'Skinboom address UNVERIFIED (spec 12.4)');
    }

    public function testUnknownValues()
    {
        $this->assertFalse(SystemDefaults::isSystem('SB'));
        $this->assertFalse(SystemDefaults::isRoute('FL-SB'));
        $this->expectException(\InvalidArgumentException::class);
        SystemDefaults::route('FL-SB');
    }
}
