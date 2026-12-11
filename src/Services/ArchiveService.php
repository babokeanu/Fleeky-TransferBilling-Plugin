<?php

namespace FleekyTransferBilling\Services;

use FleekyTransferBilling\Helpers\ArchiveBuilder;
use FleekyTransferBilling\Helpers\Checksum;
use FleekyTransferBilling\Helpers\PositionText;

/**
 * Write-once files in the plugin storage (spec 5.4): a file is never overwritten and never deleted; a new state gets
 * v<n+1>. Uses the fail-closed storage calls of StateStore (a failed or skipped call throws).
 *
 *   <root>archive/<route>/<YYYY-MM>/Umbuchungen_<route>_<YYYY-MM>_v<n>.csv and .json
 *   <root>capture/<system>/<YYYY-MM>/<YYYY-MM-DD>.json (a second capture of the same day: <YYYY-MM-DD>_v2.json)
 *
 * A version counts as taken as soon as its CSV or its JSON exists, so an interrupted write is never repeated on the same
 * name; only a version with its JSON is complete and compared.
 */
class ArchiveService
{
    const MAX_VERSIONS = 99;

    const REASON_FIRST = 'first';
    const REASON_CHANGED = 'changed';
    const REASON_UNCHANGED = 'unchanged';

    /** @var StateStore */
    private $store;

    public function __construct(StateStore $store)
    {
        $this->store = $store;
    }

    public static function archiveDir(string $root, string $route, string $period): string
    {
        return $root . 'archive/' . $route . '/' . $period . '/';
    }

    public static function archiveKey(string $root, string $route, string $period, int $version, string $extension): string
    {
        return self::archiveDir($root, $route, $period) . PositionText::archiveBaseName($route, $period, $version) . '.' . $extension;
    }

    public static function captureKey(string $root, string $system, string $day, int $version): string
    {
        return $root . 'capture/' . $system . '/' . substr($day, 0, 7) . '/' . $day . ($version > 1 ? '_v' . $version : '') . '.json';
    }

    /**
     * @return array ['taken' => highest version with a CSV or JSON, 'complete' => highest version with its JSON]
     * @throws \RuntimeException on a storage error
     */
    public function versions(string $root, string $route, string $period): array
    {
        $taken = 0;
        $complete = 0;
        for ($version = 1; $version <= self::MAX_VERSIONS; $version++) {
            $json = $this->store->exists(self::archiveKey($root, $route, $period, $version, 'json'));
            $csv = $json || $this->store->exists(self::archiveKey($root, $route, $period, $version, 'csv'));
            if (!$json && !$csv) {
                break;
            }
            $taken = $version;
            if ($json) {
                $complete = $version;
            }
        }
        return ['taken' => $taken, 'complete' => $complete];
    }

    /**
     * @return array|null decoded archive JSON of a version, null if it does not exist
     * @throws \RuntimeException on a storage error or invalid JSON
     */
    public function loadArchive(string $root, string $route, string $period, int $version)
    {
        $text = $this->store->readText(self::archiveKey($root, $route, $period, $version, 'json'));
        if ($text === null) {
            return null;
        }
        $data = json_decode($text, true);
        if (!is_array($data)) {
            throw new \RuntimeException('Archive is not valid JSON: ' . self::archiveKey($root, $route, $period, $version, 'json'));
        }
        return $data;
    }

    /**
     * Stores the archive of a route and month unless the newest complete version has the same lines (rawHash).
     *
     * @param array $meta see ArchiveBuilder::build (without version)
     * @return array written (bool), reason (first|changed|unchanged), version, csvFile, csvKey, jsonKey, csvSha256,
     *               rawHash, totals, previousVersion, skippedIncomplete
     * @throws \RuntimeException if a file exists already, a storage call fails or the read-back differs
     */
    public function storeMonthly(string $root, array $meta, array $lines, int $taxPercent): array
    {
        $route = (string)$meta['route'];
        $period = (string)$meta['period'];
        $versions = $this->versions($root, $route, $period);
        $rawHash = ArchiveBuilder::rawHash($route, $period, $lines);
        $previous = $versions['complete'] > 0 ? $this->loadArchive($root, $route, $period, $versions['complete']) : null;
        if ($previous !== null && ($previous['rawHash'] ?? null) === $rawHash) {
            return [
                'written' => false,
                'reason' => self::REASON_UNCHANGED,
                'version' => $versions['complete'],
                'csvFile' => (string)($previous['meta']['csvFile'] ?? ''),
                'csvKey' => self::archiveKey($root, $route, $period, $versions['complete'], 'csv'),
                'jsonKey' => self::archiveKey($root, $route, $period, $versions['complete'], 'json'),
                'csvSha256' => (string)($previous['csvSha256'] ?? ''),
                'rawHash' => $rawHash,
                'totals' => is_array($previous['totals'] ?? null) ? $previous['totals'] : [],
                'previousVersion' => $versions['complete'],
                'skippedIncomplete' => $versions['taken'] - $versions['complete'],
            ];
        }
        $version = $versions['taken'] + 1;
        if ($version > self::MAX_VERSIONS) {
            throw new \RuntimeException('Too many archive versions: ' . $route . ' ' . $period);
        }
        $built = ArchiveBuilder::build($meta, $lines, $version, $taxPercent);
        $csvKey = self::archiveKey($root, $route, $period, $version, 'csv');
        $jsonKey = self::archiveKey($root, $route, $period, $version, 'json');
        $this->writeOnce($csvKey, $built['csv']);
        $this->writeOnce($jsonKey, $built['json']);
        $readBack = $this->store->readText($csvKey);
        if ($readBack === null || Checksum::sha256($readBack) !== $built['csvSha256']) {
            throw new \RuntimeException('Archive read-back differs: ' . $csvKey);
        }
        return [
            'written' => true,
            'reason' => $previous === null ? self::REASON_FIRST : self::REASON_CHANGED,
            'version' => $version,
            'csvFile' => $built['csvFile'],
            'csvKey' => $csvKey,
            'jsonKey' => $jsonKey,
            'csvSha256' => $built['csvSha256'],
            'rawHash' => $built['rawHash'],
            'totals' => $built['totals'],
            'previousVersion' => $versions['complete'],
            'skippedIncomplete' => $versions['taken'] - $versions['complete'],
        ];
    }

    /**
     * Stores a capture document write-once; a second capture of the same day gets _v2, _v3, ...
     *
     * @return array ['key' => string, 'version' => int, 'sha256' => string]
     * @throws \RuntimeException on a storage error or if all versions are taken
     */
    public function storeCapture(string $root, string $system, string $day, array $document): array
    {
        $body = json_encode($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        if (!is_string($body)) {
            throw new \RuntimeException('Capture cannot be encoded: ' . $day);
        }
        for ($version = 1; $version <= self::MAX_VERSIONS; $version++) {
            $key = self::captureKey($root, $system, $day, $version);
            if (!$this->store->exists($key)) {
                $this->writeOnce($key, $body);
                return ['key' => $key, 'version' => $version, 'sha256' => Checksum::sha256($body)];
            }
        }
        throw new \RuntimeException('Too many captures on ' . $day);
    }

    /**
     * @throws \RuntimeException if the object exists already (never overwritten) or the write fails
     */
    private function writeOnce(string $key, string $body)
    {
        if ($this->store->exists($key)) {
            throw new \RuntimeException('Archive file exists already, not overwritten: ' . $key);
        }
        $this->store->writeText($key, $body);
    }
}
