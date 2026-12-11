<?php

namespace FleekyTransferBilling\Helpers;

/**
 * SHA-256 checksums of archive files and raw data (spec 5.4).
 *
 * hash() is on Plenty's allowlist of native functions (tools/plenty/allowed-functions.txt), hash_algos() is not; so the
 * algorithm cannot be listed at runtime. selfTest() checks the known digest of "abc" instead (FIPS 180-2 example), and
 * the runner logs the result with every run (docs/stub-checks.md).
 */
class Checksum
{
    const ALGORITHM = 'sha256';
    /** SHA-256("abc") */
    const ABC_DIGEST = 'ba7816bf8f01cfea414140de5dae2223b00361a396177a9cb410ff61f20015ad';
    /** Characters of the checksum shown in the position text (spec 5.5). */
    const SHORT_LENGTH = 12;

    public static function sha256(string $data): string
    {
        $digest = hash(self::ALGORITHM, $data);
        if (!is_string($digest) || !preg_match('/^[0-9a-f]{64}$/', $digest)) {
            throw new \RuntimeException('sha256 is not available');
        }
        return $digest;
    }

    public static function selfTest(): bool
    {
        try {
            return self::sha256('abc') === self::ABC_DIGEST;
        } catch (\Throwable $e) {
            return false;
        }
    }

    public static function short(string $digest): string
    {
        return substr($digest, 0, self::SHORT_LENGTH);
    }

    /**
     * Checksum of structured data: canonical JSON (keys sorted at every level, slashes and unicode unescaped), so the
     * same data always gives the same digest regardless of key order.
     */
    public static function ofData(array $data): string
    {
        return self::sha256(self::canonicalJson($data));
    }

    public static function canonicalJson(array $data): string
    {
        $json = json_encode(self::sortKeys($data), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        if (!is_string($json)) {
            throw new \RuntimeException('Data cannot be encoded as JSON');
        }
        return $json;
    }

    private static function sortKeys(array $data): array
    {
        $isList = array_keys($data) === range(0, count($data) - 1) || $data === [];
        if (!$isList) {
            ksort($data, SORT_STRING);
        }
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = self::sortKeys($value);
            }
        }
        return $data;
    }
}
