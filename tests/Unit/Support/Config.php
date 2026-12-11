<?php

namespace FleekyTransferBilling\Tests\Unit\Support;

use Plenty\Plugin\ConfigRepository;
use PHPUnit\Framework\TestCase;

/** A ConfigRepository mock over an array of saved values (keys without the plugin prefix). */
class Config
{
    public static function repository(TestCase $test, array $values): ConfigRepository
    {
        $mock = $test->getMockBuilder(ConfigRepository::class)->getMockForAbstractClass();
        $mock->method('get')->willReturnCallback(function (string $key, $default = null) use ($values) {
            $short = substr($key, strlen('FleekyTransferBilling.'));
            return array_key_exists($short, $values) ? $values[$short] : $default;
        });
        return $mock;
    }
}
