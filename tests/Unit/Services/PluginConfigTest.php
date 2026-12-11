<?php

namespace FleekyTransferBilling\Tests\Unit\Services;

use FleekyTransferBilling\Services\PluginConfig;
use FleekyTransferBilling\Tests\Unit\Support\Config;
use PHPUnit\Framework\TestCase;

/** Spec 7.2: defaults by own system, configuration wins, one warehouse pair per active route. */
class PluginConfigTest extends TestCase
{
    private function config(array $values): PluginConfig
    {
        return new PluginConfig(Config::repository($this, $values));
    }

    public function testFleekySystemDefaults()
    {
        $config = $this->config(['general.ownSystem' => 'FL']);
        $global = $config->globalSettings();
        $this->assertSame('FL', $global->ownSystem);
        $this->assertSame('DIAGNOSE', $global->mode);
        $this->assertSame([19, 50, '19.6', 1960, ['19.9'], true, [2, 5]], [$global->taxPercent, $global->discountPercent, $global->minStatus, $global->minStatusHundredths, $global->cancelledStatusTexts, $global->salesPriceGross, $global->compareSalesPriceIds]);
        $this->assertSame('https://p25661.my.plentysystems.com', $global->remoteBaseUrl);
        $this->assertSame(['AM-FL' => 29439], $global->supplierContacts);
        $routes = $config->routes($global);
        $this->assertSame(['FL-AM', 'SB-AM', '', ''], array_map(function ($r) {
            return $r->code;
        }, array_values($routes)));
        $this->assertSame([true, true, false, false], array_map(function ($r) {
            return $r->active;
        }, array_values($routes)));
        $fl = $routes[1];
        $this->assertSame([107, 105, 49768, 29439, 1173, 1, '2026-12-01', 111111], [$fl->senderWarehouseId, $fl->receiverWarehouseId, $fl->plentyId, $fl->contactId, $fl->placeholderVariationId, $fl->salesPriceId, $fl->billFrom, $fl->placeholderItemId]);
        $this->assertSame(['buchhaltung@adameve-hamburg.de', 'sales@augenmanufaktur.de'], $fl->mailTo);
        $this->assertSame(['sales@fleeky.de'], $fl->mailCc);
        $sb = $routes[2];
        $this->assertSame([109, 105, 65431, 29439, 'Skinboom GmbH', 'Skinboom an Augenmanufaktur'], [$sb->senderWarehouseId, $sb->receiverWarehouseId, $sb->plentyId, $sb->contactId, $sb->issuer, $sb->label]);
        $this->assertSame([], $sb->mailCc);
        $this->assertSame([], $fl->problems);
        $this->assertSame([], $sb->problems);
    }

    public function testAmSystemDefaults()
    {
        $config = $this->config(['general.ownSystem' => 'AM']);
        $global = $config->globalSettings();
        $this->assertSame(['FL-AM' => 134850, 'SB-AM' => 166894], $global->supplierContacts);
        $this->assertSame('https://p49768.my.plentysystems.com', $global->remoteBaseUrl);
        $routes = $config->routes($global);
        $am = $routes[1];
        $this->assertSame(['AM-FL', true, 116, 112, 25661, 134850, 5141], [$am->code, $am->active, $am->senderWarehouseId, $am->receiverWarehouseId, $am->plentyId, $am->contactId, $am->placeholderVariationId]);
        $this->assertSame(['buchhaltung@adameve-hamburg.de', 'sales@fleeky.de'], $am->mailTo);
        $this->assertSame(['sales@augenmanufaktur.de'], $am->mailCc);
        $this->assertFalse($routes[2]->active);
    }

    public function testNoOwnSystemMeansNoRoute()
    {
        $config = $this->config([]);
        $global = $config->globalSettings();
        $this->assertSame('', $global->ownSystem);
        foreach ($config->routes($global) as $route) {
            $this->assertFalse($route->active);
        }
        $this->assertSame(['general.ownSystem' => 'must be FL or AM'], $this->config(['general.ownSystem' => 'SB'])->globalSettings()->problems);
    }

    public function testSavedValuesWin()
    {
        $config = $this->config([
            'general.ownSystem' => 'FL', 'route1.contactId' => '4711', 'route1.billFrom' => '2026-11-01', 'route1.mode' => 'TEST',
            'route2.active' => 'no', 'mail.cc' => 'a@b.de', 'route1.mailCc' => 'c@d.de', 'general.cancelledStatuses' => '19.9, 19.8',
            'remote.baseUrl' => 'https://p1.my.plentysystems.com/', 'remote.user' => 'leser', 'remote.password' => 'geheim',
        ]);
        $global = $config->globalSettings();
        $routes = $config->routes($global);
        $this->assertSame([4711, '2026-11-01', 'TEST'], [$routes[1]->contactId, $routes[1]->billFrom, $routes[1]->mode]);
        $this->assertFalse($routes[2]->active);
        $this->assertSame(['c@d.de'], $routes[1]->mailCc);
        $this->assertSame(['a@b.de'], $routes[2]->mailCc);
        $this->assertSame([1990, 1980], $global->cancelledStatuses);
        $this->assertSame('https://p1.my.plentysystems.com', $global->remoteBaseUrl);
        $this->assertTrue($global->remoteConfigured());
        $log = json_encode($global->toLogArray());
        $this->assertStringNotContainsString('geheim', $log, 'the password never appears in a log array');
        $this->assertStringContainsString('"remotePasswordSet":true', $log);
    }

    public function testConflictsAndInvalidValues()
    {
        $config = $this->config([
            'general.ownSystem' => 'FL', 'route3.code' => 'FL-AM', 'route3.active' => 'yes', 'route4.code' => 'AM-FL', 'route4.active' => 'yes',
            'route2.senderWarehouseId' => '107', 'route1.billFrom' => '1.12.2026', 'general.discountPercent' => '50,5',
            'remote.baseUrl' => 'https://example.com', 'general.minStatus' => 'x',
        ]);
        $global = $config->globalSettings();
        $routes = $config->routes($global);
        $this->assertSame('route FL-AM is active in slot 1 too', $routes[3]->problems['code']);
        $this->assertSame('warehouse pair 107>105 is active in slot 1 too', $routes[2]->problems['warehouses']);
        $this->assertSame('route AM-FL is billed in system AM, not here', $routes[4]->problems['code']);
        $this->assertSame('not a date YYYY-MM-DD', $routes[1]->problems['billFrom']);
        $this->assertSame(50, $global->discountPercent);
        $this->assertArrayHasKey('general.discountPercent', $global->problems);
        $this->assertSame('', $global->remoteBaseUrl);
        $this->assertArrayHasKey('remote.baseUrl', $global->problems);
        $this->assertSame(1960, $global->minStatusHundredths);
    }

    /** Every key PluginConfig reads exists in config.json, and every config.json key is read (generate_config.py). */
    public function testKeysAreInSyncWithConfigJson()
    {
        $config = json_decode((string)file_get_contents(__DIR__ . '/../../../config.json'), true);
        $keys = [];
        foreach ($config['menu'] as $tab) {
            foreach (array_keys($tab['formFields']) as $key) {
                $keys[] = $key;
            }
        }
        sort($keys);
        $read = [];
        $repository = $this->getMockBuilder(\Plenty\Plugin\ConfigRepository::class)->getMockForAbstractClass();
        $repository->method('get')->willReturnCallback(function (string $key, $default = null) use (&$read) {
            $read[substr($key, strlen('FleekyTransferBilling.'))] = true;
            return $key === 'FleekyTransferBilling.general.ownSystem' ? 'FL' : $default;
        });
        $plugin = new PluginConfig($repository);
        $plugin->routes($plugin->globalSettings());
        $global = $plugin->globalSettings();
        // inbound keys of the other system's routes are only read in the AM system
        $am = $this->getMockBuilder(\Plenty\Plugin\ConfigRepository::class)->getMockForAbstractClass();
        $am->method('get')->willReturnCallback(function (string $key, $default = null) use (&$read) {
            $read[substr($key, strlen('FleekyTransferBilling.'))] = true;
            return $key === 'FleekyTransferBilling.general.ownSystem' ? 'AM' : $default;
        });
        (new PluginConfig($am))->globalSettings();
        $readKeys = array_keys($read);
        sort($readKeys);
        $this->assertSame($keys, $readKeys);
        $this->assertNotNull($global);
    }

    public function testLabelsExistInBothLanguages()
    {
        $config = (string)file_get_contents(__DIR__ . '/../../../config.json');
        preg_match_all('/"Config\.([A-Za-z0-9]+)"/', $config, $m);
        foreach (['de', 'en'] as $lang) {
            $properties = (string)file_get_contents(__DIR__ . '/../../../resources/lang/' . $lang . '/Config.properties');
            foreach (array_unique($m[1]) as $label) {
                $this->assertMatchesRegularExpression('/^' . $label . '=.+$/m', $properties, $lang . ': ' . $label);
            }
        }
        $this->assertStringContainsString('"isPassword": true', $config);
    }
}
