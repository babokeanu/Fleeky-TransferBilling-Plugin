<?php

namespace FleekyTransferBilling\Services;

/**
 * Registry of billed transfers (spec 5.8): <root>state/<system>/billed.json, transferId => month, invoice number and the
 * billed positions. It is written only after an invoice is verified (invoice_verified), so v0.1 only reads it (always
 * empty in DIAGNOSE). The write method comes with v0.2.
 */
class BilledRegistry
{
    /** @var StateStore */
    private $store;

    public function __construct(StateStore $store)
    {
        $this->store = $store;
    }

    /**
     * @return array ['transfers' => [transferId => entry]] (empty if the file does not exist)
     * @throws \RuntimeException if the file cannot be read (never treated as empty)
     */
    public function load(string $root, string $system): array
    {
        $data = $this->store->loadJson(StateStore::billedKey($root, $system));
        if ($data === null) {
            return ['transfers' => []];
        }
        if (!is_array($data['transfers'] ?? null)) {
            throw new \RuntimeException('Billed registry has no transfer list: ' . StateStore::billedKey($root, $system));
        }
        return $data;
    }

    /** @return int[] transfer ids billed for $route (all routes if $route is "") */
    public static function billedIds(array $registry, string $route = ''): array
    {
        $ids = [];
        foreach ($registry['transfers'] ?? [] as $transferId => $entry) {
            if ($route === '' || (is_array($entry) && ($entry['route'] ?? null) === $route)) {
                $ids[] = (int)$transferId;
            }
        }
        sort($ids);
        return $ids;
    }
}
