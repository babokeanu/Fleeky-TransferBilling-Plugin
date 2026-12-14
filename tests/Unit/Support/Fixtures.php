<?php

namespace FleekyTransferBilling\Tests\Unit\Support;

use FleekyTransferBilling\Helpers\TransferNormalizer;

/**
 * Test data in tests/fixtures/plenty/: fl/ and am/ are real, anonymized transfers of both systems since 09/2026
 * (read-only, FL 11.12.2026, AM 14.12.2026); am_synthetic/ holds made-up AM edge cases (reverse direction, foreign
 * warehouse, free-text position) that the real data does not contain. expected.json comes from the independent Python
 * oracle build_expected.py.
 */
class Fixtures
{
    const ROUTES = [
        'fl' => ['FL-AM' => ['senderWarehouseId' => 107, 'receiverWarehouseId' => 105], 'SB-AM' => ['senderWarehouseId' => 109, 'receiverWarehouseId' => 105]],
        'am' => ['AM-FL' => ['senderWarehouseId' => 116, 'receiverWarehouseId' => 112]],
        'am_synthetic' => ['AM-FL' => ['senderWarehouseId' => 116, 'receiverWarehouseId' => 112]],
    ];
    const TRANSFER_FILES = ['fl' => 'transfers_2026-09_2026-12.json', 'am' => 'transfers_2026-09_2026-12.json', 'am_synthetic' => 'transfers_2026-11_2026-12.json'];
    const CONTACT_FILES = ['fl' => 'contact_29439.json', 'am' => 'contact_134850.json', 'am_synthetic' => 'contact_134850.json'];

    public static function json(string $system, string $file): array
    {
        $data = json_decode((string)file_get_contents(__DIR__ . '/../../fixtures/plenty/' . $system . '/' . $file), true);
        if (!is_array($data)) {
            throw new \RuntimeException('Fixture not readable: ' . $system . '/' . $file);
        }
        return $data;
    }

    /** @return array[] REST form */
    public static function rawTransfers(string $system): array
    {
        return self::json($system, self::TRANSFER_FILES[$system])['entries'];
    }

    /** @return array[] normalized */
    public static function transfers(string $system): array
    {
        return array_map([TransferNormalizer::class, 'normalize'], self::rawTransfers($system));
    }

    public static function transfer(string $system, int $id): array
    {
        foreach (self::transfers($system) as $transfer) {
            if ($transfer['id'] === $id) {
                return $transfer;
            }
        }
        throw new \RuntimeException('No transfer ' . $id);
    }

    /** @return array[] REST form */
    public static function rawContactOrders(string $system): array
    {
        return self::json($system, self::CONTACT_FILES[$system])['entries'];
    }

    /** @return array[] normalized */
    public static function contactOrders(string $system): array
    {
        return array_map([TransferNormalizer::class, 'normalize'], self::rawContactOrders($system));
    }

    public static function variationData(string $system): array
    {
        return self::json($system, 'variations.json')['variations'];
    }

    /** variationId => ['number', 'name'] (ArchiveBuilder input) */
    public static function variations(string $system): array
    {
        $out = [];
        foreach (self::variationData($system) as $id => $variation) {
            $out[(int)$id] = ['number' => $variation['number'], 'name' => $variation['name']];
        }
        return $out;
    }

    /** variationId => ['price', 'error'] with sales price ID $salesPriceId (run-day prices) */
    public static function runDayPrices(string $system, int $salesPriceId = 1): array
    {
        $out = [];
        foreach (self::variationData($system) as $id => $variation) {
            $price = $variation['salesPrices'][(string)$salesPriceId] ?? null;
            $out[(int)$id] = ['price' => $price, 'error' => $price === null ? 'not linked' : null];
        }
        return $out;
    }

    public static function expected(string $system): array
    {
        return self::json($system, 'expected.json');
    }
}
