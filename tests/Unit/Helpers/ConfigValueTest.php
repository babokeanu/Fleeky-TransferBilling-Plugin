<?php

namespace FleekyTransferBilling\Tests\Unit\Helpers;

use FleekyTransferBilling\Helpers\ConfigValue;
use PHPUnit\Framework\TestCase;

class ConfigValueTest extends TestCase
{
    // ---------------------------------------------------------------- bool

    /**
     * @dataProvider boolProvider
     */
    public function testBoolAcceptsDocumentedVariants($value, bool $expected)
    {
        // The documented variants never depend on the default.
        $this->assertSame($expected, ConfigValue::bool($value, false));
        $this->assertSame($expected, ConfigValue::bool($value, true));
    }

    public function boolProvider(): array
    {
        return [
            'string 1' => ['1', true],
            'string true' => ['true', true],
            'int 1' => [1, true],
            'bool true' => [true, true],
            'string false' => ['false', false],
            'string 0' => ['0', false],
            'int 0' => [0, false],
            'bool false' => [false, false],
            'empty string' => ['', false],
            'null' => [null, false],
        ];
    }

    /**
     * @dataProvider boolGarbageProvider
     */
    public function testBoolFallsBackToDefaultForGarbage($value)
    {
        $this->assertFalse(ConfigValue::bool($value, false));
        $this->assertTrue(ConfigValue::bool($value, true));
    }

    public function boolGarbageProvider(): array
    {
        return [
            'yes' => ['yes'],
            'on' => ['on'],
            'two' => ['2'],
            'int 2' => [2],
            'negative' => [-1],
            'array' => [[]],
            'float 1.0' => [1.0],
        ];
    }

    public function testBoolDefaultIsFalse()
    {
        $this->assertFalse(ConfigValue::bool('garbage'));
    }

    // ---------------------------------------------------------------- string

    public function testStringTrimsAndConvertsScalars()
    {
        $this->assertSame('abc', ConfigValue::string('  abc  '));
        $this->assertSame('2480', ConfigValue::string(2480));
        $this->assertSame('8.1', ConfigValue::string(8.1));
        $this->assertSame('', ConfigValue::string(null));
        $this->assertSame('fallback', ConfigValue::string(null, 'fallback'));
        $this->assertSame('fallback', ConfigValue::string(['x'], 'fallback'));
        $this->assertSame('fallback', ConfigValue::string(true, 'fallback'));
    }

    // ---------------------------------------------------------------- positiveInt

    /**
     * @dataProvider positiveIntProvider
     */
    public function testPositiveInt($value, $expected)
    {
        $this->assertSame($expected, ConfigValue::positiveInt($value));
    }

    public function positiveIntProvider(): array
    {
        return [
            'numeric string' => ['2480', 2480],
            'int' => [2480, 2480],
            'padded with spaces' => [' 2480 ', 2480],
            'leading zeros' => ['0002480', 2480],
            'whole float' => [2480.0, 2480],
            'eighteen digits' => ['999999999999999999', 999999999999999999],
            'zero' => ['0', null],
            'int zero' => [0, null],
            'negative' => ['-5', null],
            'plus sign' => ['+5', null],
            'decimal' => ['24.80', null],
            'fractional float' => [2480.5, null],
            'letters' => ['12a', null],
            'inner space' => ['24 80', null],
            'empty' => ['', null],
            'null' => [null, null],
            'bool true' => [true, null],
            'nineteen digits' => ['1234567890123456789', null],
        ];
    }

    // ---------------------------------------------------------------- int

    /**
     * @dataProvider intProvider
     */
    public function testInt($value, int $expected)
    {
        $this->assertSame($expected, ConfigValue::int($value, 3));
    }

    public function intProvider(): array
    {
        return [
            'string' => ['5', 5],
            'int' => [5, 5],
            'padded' => [' 7 ', 7],
            'zero' => ['0', 0],
            'negative' => ['-2', -2],
            'whole float' => [5.0, 5],
            'decimal string' => ['5.5', 3],
            'letters' => ['abc', 3],
            'empty' => ['', 3],
            'null' => [null, 3],
            'plus sign' => ['+5', 3],
            'nineteen digits' => ['1234567890123456789', 3],
        ];
    }

    // ---------------------------------------------------------------- referrerId / canonicalDecimal

    /**
     * @dataProvider referrerIdProvider
     */
    public function testReferrerId($value, $expected)
    {
        $this->assertSame($expected, ConfigValue::referrerId($value));
    }

    public function referrerIdProvider(): array
    {
        return [
            'integer string' => ['4', '4'],
            'int' => [152, '152'],
            'sub referrer' => ['152.01', '152.01'],
            'german decimal comma' => ['152,01', '152.01'],
            'trailing zero removed' => ['152.10', '152.1'],
            'whole decimal' => ['4.00', '4'],
            'float' => [152.01, '152.01'],
            'padded' => [' 152.01 ', '152.01'],
            'three decimals' => ['152.001', null],
            'negative' => ['-1', null],
            'letters' => ['Douglas AT', null],
            'empty' => ['', null],
            'null' => [null, null],
            'trailing dot' => ['152.', null],
            'ten digits' => ['1234567890', null],
            'leading zero' => ['0152', '152'],
            'leading zero with sub referrer' => ['0152.01', '152.01'],
            'leading zeros and comma' => ['00152,10', '152.1'],
            'zero' => ['0', '0'],
            'zeros only' => ['000', '0'],
            'zero sub referrer' => ['0.01', '0.01'],
            'nine digits with leading zeros' => ['000000152', '152'],
        ];
    }

    /**
     * @dataProvider canonicalDecimalProvider
     */
    public function testCanonicalDecimal($value, string $expected)
    {
        $this->assertSame($expected, ConfigValue::canonicalDecimal($value));
    }

    public function canonicalDecimalProvider(): array
    {
        return [
            'int' => [152, '152'],
            'float with two decimals' => [152.01, '152.01'],
            'float with one decimal' => [152.1, '152.1'],
            'whole float' => [4.0, '4'],
            'string trailing zero' => ['152.10', '152.1'],
            'string whole decimal' => ['4.00', '4'],
            'string ten' => ['10.0', '10'],
            'string hundred' => ['100.00', '100'],
            'zero float' => [0.0, '0'],
            'zero decimal string' => ['0.00', '0'],
            'integer string untouched' => ['150', '150'],
            'empty' => ['', '0'],
            'leading zero' => ['0152', '152'],
            'leading zero with decimals' => ['0152.01', '152.01'],
            'leading zeros and trailing zeros' => ['00152.10', '152.1'],
            'zeros only' => ['000', '0'],
            'single zero' => ['0', '0'],
            'zero integer part kept' => ['0.5', '0.5'],
            'zero integer part collapsed' => ['00.10', '0.1'],
            'zeros everywhere' => ['000.000', '0'],
            'padded with leading zero' => [' 0152.01 ', '152.01'],
            'trailing zeros of integer kept' => ['1500', '1500'],
            'int zero' => [0, '0'],
        ];
    }

    public function testConfigAndOrderReferrerCompareEqual()
    {
        // Plenty returns referrerId as float on orders; config holds the string. Both must meet in one form.
        $this->assertSame(ConfigValue::canonicalDecimal(152.01), ConfigValue::referrerId('152,01'));
        $this->assertSame(ConfigValue::canonicalDecimal(4), ConfigValue::referrerId('4.00'));
        $this->assertSame(ConfigValue::canonicalDecimal(152.1), ConfigValue::referrerId('152.10'));
        $this->assertNotSame(ConfigValue::canonicalDecimal(152.01), ConfigValue::referrerId('152.1'));
    }

    /**
     * Regression: leading zeros used to survive canonicalization, so the config value "0152" never matched an
     * order with referrerId 152 (OrderMatcher compares canonicalDecimal strings), unlike positiveInt("0002480").
     */
    public function testCanonicalDecimalStripsLeadingZeros()
    {
        $this->assertSame('152', ConfigValue::referrerId('0152'));
        $this->assertSame('152.01', ConfigValue::canonicalDecimal('0152.01'));
        $this->assertSame('0', ConfigValue::canonicalDecimal('000'));
    }

    public function testConfigWithLeadingZerosMatchesTheOrderReferrer()
    {
        $this->assertSame(ConfigValue::canonicalDecimal(152), ConfigValue::referrerId('0152'));
        $this->assertSame(ConfigValue::canonicalDecimal(152.01), ConfigValue::referrerId('0152.01'));
        $this->assertSame(ConfigValue::canonicalDecimal(152.1), ConfigValue::referrerId('00152,10'));
        $this->assertNull(ConfigValue::referrerId('0152.010'), 'three decimals stay invalid, leading zeros or not');
    }

    // ---------------------------------------------------------------- emailList / email

    public function testEmailListSplitsOnCommaSemicolonAndWhitespace()
    {
        $list = ConfigValue::emailList("a@x.de, b@y.de;c@z.de  d@w.de\ne@v.de ;; ,f@u.de");
        $this->assertSame(['a@x.de', 'b@y.de', 'c@z.de', 'd@w.de', 'e@v.de', 'f@u.de'], $list['valid']);
        $this->assertSame([], $list['invalid']);
    }

    public function testEmailListKeepsTheDouglasDefaultRecipients()
    {
        $list = ConfigValue::emailList('Douglas_DE_partnerprogram_accounting@douglas.de, kostenrechnungen0021@douglas.de');
        $this->assertSame(
            ['Douglas_DE_partnerprogram_accounting@douglas.de', 'kostenrechnungen0021@douglas.de'],
            $list['valid']
        );
        $this->assertSame([], $list['invalid']);
    }

    public function testEmailListSeparatesInvalidEntriesInOrder()
    {
        $list = ConfigValue::emailList('a@x.de, not-an-address, b@y, c@z.de, <d@w.de>');
        $this->assertSame(['a@x.de', 'c@z.de'], $list['valid']);
        $this->assertSame(['not-an-address', 'b@y', '<d@w.de>'], $list['invalid']);
    }

    public function testEmailListRemovesDuplicatesCaseInsensitivelyKeepingFirstSpelling()
    {
        $list = ConfigValue::emailList('Buchhaltung@Fleeky.de, b@y.de; buchhaltung@fleeky.de BUCHHALTUNG@FLEEKY.DE');
        $this->assertSame(['Buchhaltung@Fleeky.de', 'b@y.de'], $list['valid']);
        $this->assertSame([], $list['invalid']);
    }

    /**
     * @dataProvider emptyEmailListProvider
     */
    public function testEmailListEmptyInputs($value)
    {
        $this->assertSame(['valid' => [], 'invalid' => []], ConfigValue::emailList($value));
    }

    public function emptyEmailListProvider(): array
    {
        return [
            'empty' => [''],
            'null' => [null],
            'separators only' => [' , ; '],
            'array' => [['a@x.de']],
        ];
    }

    /**
     * @dataProvider emailProvider
     */
    public function testEmailRequiresExactlyOneValidAddress($value, string $expected)
    {
        $this->assertSame($expected, ConfigValue::email($value));
    }

    public function emailProvider(): array
    {
        return [
            'single' => ['a@x.de', 'a@x.de'],
            'padded' => ['  a@x.de ', 'a@x.de'],
            'single with trailing separator' => ['a@x.de;', 'a@x.de'],
            'duplicate of same address' => ['a@x.de, A@x.de', 'a@x.de'],
            'two addresses' => ['a@x.de, b@y.de', ''],
            'valid plus invalid' => ['a@x.de, nope', ''],
            'invalid' => ['nope', ''],
            'empty' => ['', ''],
            'null' => [null, ''],
        ];
    }

    // ---------------------------------------------------------------- maskEmail / maskEmails

    /**
     * @dataProvider maskEmailProvider
     */
    public function testMaskEmail(string $value, string $expected)
    {
        $masked = ConfigValue::maskEmail($value);

        $this->assertSame($expected, $masked);
        $this->assertTrue(mb_check_encoding($masked, 'UTF-8'), 'the masked text stays valid UTF-8 for the JSON log');
    }

    public function maskEmailProvider(): array
    {
        return [
            // Shipped Douglas recipients (config.json defaults).
            'collective address' => ['kostenrechnungen0021@douglas.de', 'ko***@douglas.de'],
            'shared accounting address' => ['partnerprogram_accounting@douglas.de', 'pa***@douglas.de'],
            'personal ES address' => ['a.cristobal@douglas.es', 'a.***@douglas.es'],
            'personal PL address' => ['t.kondracka@douglas.pl', 't.***@douglas.pl'],
            'case kept' => ['DAF-ComptaAchat@nocibe.fr', 'DA***@nocibe.fr'],
            // Short local parts.
            'three characters keep two' => ['abc@x.de', 'ab***@x.de'],
            'two characters keep one' => ['ab@x.de', 'a***@x.de'],
            'one character kept' => ['a@x.de', 'a***@x.de'],
            'empty local part' => ['@douglas.de', '***@douglas.de'],
            // Invalid entries as they reach recipientsInvalid.
            'no at sign' => ['falsch', 'fa***'],
            'no at sign, one character' => ['x', 'x***'],
            'empty string' => ['', '***'],
            'domain without dot' => ['partnerprogram_accounting@douglas', 'pa***@douglas'],
            'angle brackets' => ['<d@w.de>', '<***@w.de>'],
            'trailing at' => ['kostenrechnungen@', 'ko***@'],
            // Multibyte: characters, not bytes, are counted and cut.
            'multibyte local part' => ['jörg.müller@douglas.de', 'jö***@douglas.de'],
            'multibyte first character' => ['Ömer@douglas.de', 'Öm***@douglas.de'],
            'multibyte two characters keep one' => ['öl@x.de', 'ö***@x.de'],
            'multibyte without at' => ['Müller', 'Mü***'],
            'multibyte domain kept' => ['info@düfte.de', 'in***@düfte.de'],
            // Two "@": the domain is what follows the last one, everything before it is the local part.
            'two at signs' => ['kosten@rechnungen@douglas.de', 'ko***@douglas.de'],
            'two at signs, short first part' => ['a@b@douglas.de', 'a@***@douglas.de'],
            // Already masked (review 2 #6): returned unchanged, whatever the number of characters kept.
            'already masked, one character kept' => ['r***@roaldchristoph.com', 'r***@roaldchristoph.com'],
            'already masked, two characters kept' => ['ke***@fleeky.de', 'ke***@fleeky.de'],
            'already masked, empty local part' => ['***@douglas.de', '***@douglas.de'],
            'already masked, angle bracket kept' => ['<***@w.de>', '<***@w.de>'],
            'already masked, multibyte character kept' => ['ö***@x.de', 'ö***@x.de'],
            'stars after more than two characters are masked' => ['abc***@x.de', 'ab***@x.de'],
        ];
    }

    /**
     * Review 2 #6: maskEmail() is idempotent, so a context that is masked twice (BillingRunner::logDiagnosis wraps the
     * already masked mailPlan and settings in maskEmailsDeep()) keeps the v0.1.9 masking. Before the fix the D7 address
     * rc@roaldchristoph.com became "r****@roaldchristoph.com" the second time.
     */
    public function testMaskingTwiceKeepsTheFirstMasking()
    {
        $this->assertSame(['r***@roaldchristoph.com'], ConfigValue::maskEmailsDeep(ConfigValue::maskEmails(['rc@roaldchristoph.com'])));

        $addresses = ['rc@roaldchristoph.com', 'keanu@fleeky.de', 'ab@x.de', 'a@x.de', 'invoicemp@douglas.pl', 'buchhaltung@adameve-hamburg.de', '@douglas.de', 'jörg.müller@douglas.de', 'öl@x.de'];
        $once = ConfigValue::maskEmails($addresses);
        $this->assertSame($once, ConfigValue::maskEmails($once));
        $this->assertSame($once, ConfigValue::maskEmailsDeep($once));
        $this->assertSame(['text' => 'CC: ' . implode(', ', $once)], ConfigValue::maskEmailsDeep(['text' => 'CC: ' . implode(', ', $once)]));
    }

    public function testMaskEmailNeverShowsMoreThanTwoCharactersOfTheLocalPart()
    {
        foreach (['kostenrechnungen0021@douglas.de', 'a.cristobal@douglas.es', 't.kondracka@douglas.pl'] as $address) {
            $local = substr($address, 0, strrpos($address, '@'));
            $masked = ConfigValue::maskEmail($address);
            $this->assertStringNotContainsString($local, $masked, $address);
            $this->assertStringNotContainsString(substr($local, 0, 3), $masked, $address);
            $this->assertStringEndsWith(substr($address, strrpos($address, '@')), $masked, 'the domain stays readable');
        }
    }

    public function testMaskEmailsMasksEveryEntryInOrder()
    {
        $this->assertSame(
            ['in***@douglas.pl', 't.***@douglas.pl', 'pa***@douglas.de', 'fa***'],
            ConfigValue::maskEmails(['invoicemp@douglas.pl', 't.kondracka@douglas.pl', 'partnerprogram_accounting@douglas.de', 'falsch'])
        );
    }

    public function testMaskEmailsOfAnEmptyList()
    {
        $this->assertSame([], ConfigValue::maskEmails([]));
    }

    public function testMaskEmailsKeepsDuplicatesAndCount()
    {
        // Two different addresses can mask to the same text; the list keeps both so counts stay right.
        $this->assertSame(
            ['pa***@douglas.de', 'pa***@douglas.de'],
            ConfigValue::maskEmails(['partnerprogram_accounting@douglas.de', 'partnerprogram@douglas.de'])
        );
    }

    // ---------------------------------------------------------------- maskEmailsDeep (order and preview dumps, design 7)

    /**
     * @dataProvider maskEmailsDeepTextProvider
     */
    public function testMaskEmailsDeepMasksAddressesInTexts(string $value, string $expected)
    {
        $this->assertSame(['value' => $expected], ConfigValue::maskEmailsDeep(['value' => $value]));
    }

    public function maskEmailsDeepTextProvider(): array
    {
        return [
            'plain address, like maskEmail' => ['kostenrechnungen0021@douglas.de', 'ko***@douglas.de'],
            'padded address' => [' t.kondracka@douglas.pl ', 't.***@douglas.pl'],
            'short local part' => ['ab@douglas.de', 'a***@douglas.de'],
            'one character' => ['a@douglas.de', 'a***@douglas.de'],
            'in a sentence' => ['Rechnung an invoicemp@douglas.pl und p.serra@douglas.es senden', 'Rechnung an in***@douglas.pl und p.***@douglas.es senden'],
            'in angle brackets' => ['Douglas AT <Kostenrechnungen0021@douglas.de>', 'Douglas AT <Ko***@douglas.de>'],
            'umlaut in the local part' => ['Jörg Müller, jörg.müller@douglas.de', 'Jörg Müller, jö***@douglas.de'],
            'after a line break' => ["c/o Buchhaltung\nbuchhaltung@adameve-hamburg.de", "c/o Buchhaltung\nbu***@adameve-hamburg.de"],
            'no domain dot: no address' => ['user@localhost', 'user@localhost'],
            'a lone @' => ['Preis @ 1,23', 'Preis @ 1,23'],
            'no @ at all' => ['Invoices Performance Period', 'Invoices Performance Period'],
            'already masked' => ['ko***@douglas.de', 'ko***@douglas.de'],
            'already masked, one character kept (review 2 #6)' => ['r***@roaldchristoph.com', 'r***@roaldchristoph.com'],
            'already masked, padded' => [' a***@x.de ', 'a***@x.de'],
        ];
    }

    public function testMaskEmailsDeepWalksNestedArraysAndKeepsEverythingElse()
    {
        $dump = [
            'id' => 433152,
            'statusId' => 7.99,
            'isNet' => true,
            'name' => null,
            'addresses' => [
                ['id' => 326081, 'options' => [['typeId' => 5, 'value' => 'kostenrechnungen0021@douglas.de']]],
                ['id' => 407039, 'name1' => 'Douglas GmbH', 'email' => 'BuchhaltungDouglasGmbh@douglas.de'],
            ],
            'buchhaltung@fleeky.de' => 'keys stay as they are',
            'orderItems' => [['orderItemName' => "Invoices Performance Period\nOctober 2026 minus Returns\nand\nCommission"]],
        ];

        $masked = ConfigValue::maskEmailsDeep($dump);

        $this->assertSame('ko***@douglas.de', $masked['addresses'][0]['options'][0]['value']);
        $this->assertSame('Bu***@douglas.de', $masked['addresses'][1]['email']);
        $dump['addresses'][0]['options'][0]['value'] = 'ko***@douglas.de';
        $dump['addresses'][1]['email'] = 'Bu***@douglas.de';
        $this->assertSame($dump, $masked, 'only the address texts changed, types and order are kept');
        $this->assertSame(0, preg_match('/[^*]@douglas/', (string)json_encode(array_values($masked))), 'no address left in the values');
    }

    public function testMaskEmailsDeepOfAnEmptyArray()
    {
        $this->assertSame([], ConfigValue::maskEmailsDeep([]));
    }

    /** A text that cannot be scanned (invalid UTF-8) but contains "@" is masked as a whole, never passed through. */
    public function testMaskEmailsDeepMasksUnscannableTexts()
    {
        $masked = ConfigValue::maskEmailsDeep(['value' => "kostenrechnungen\xB1@douglas.de"]);

        $this->assertStringNotContainsString('kostenrechnungen', $masked['value']);
        $this->assertStringEndsWith('***@douglas.de', $masked['value']);
    }

    /** The live September order dumps contain no address at all: nothing changes. */
}
