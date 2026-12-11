<?php

namespace FleekyTransferBilling\Tests\Unit\Compliance;

use FleekyTransferBilling\Models\StopException;
use FleekyTransferBilling\Services\Notifier;
use PHPUnit\Framework\TestCase;

/** Every log code and every STOP has a German and an English text (Douglas docs/stub-checks.md (g)). */
class LogCodesTest extends TestCase
{
    public function testEveryCodeHasTextsInBothLanguages()
    {
        $codes = Notifier::CODES;
        foreach (StopException::ALL as $stop) {
            $codes[] = Notifier::stopLogCode($stop);
        }
        foreach (['de', 'en'] as $lang) {
            $properties = (string)file_get_contents(__DIR__ . '/../../../resources/lang/' . $lang . '/Log.properties');
            foreach ($codes as $code) {
                $this->assertMatchesRegularExpression('/^' . preg_quote($code, '/') . '=.+$/m', $properties, $lang . ': ' . $code);
            }
        }
    }

    public function testEveryCodeUsedInSrcIsKnown()
    {
        $known = array_flip(Notifier::CODES);
        foreach (glob(__DIR__ . '/../../../src/*/*.php') as $file) {
            preg_match_all('/Notifier::([A-Z_]+)\b/', (string)file_get_contents($file), $m);
            foreach ($m[1] as $constant) {
                if (in_array($constant, ['CODES', 'CODE_PREFIX'], true)) {
                    continue;
                }
                $this->assertTrue(defined(Notifier::class . '::' . $constant), basename($file) . ' uses unknown Notifier::' . $constant);
                $this->assertArrayHasKey(constant(Notifier::class . '::' . $constant), $known, $constant . ' is not in Notifier::CODES');
            }
        }
    }

    public function testCronLogsTheKnownCode()
    {
        $this->assertStringContainsString("'FleekyTransferBilling::Log.unexpectedError'", (string)file_get_contents(__DIR__ . '/../../../src/Crons/MonthlyBillingCron.php'));
        $this->assertSame('FleekyTransferBilling::Log.', Notifier::CODE_PREFIX);
    }
}
