<?php

namespace FleekyTransferBilling\Helpers;

/**
 * Dispatch protection modes (spec 5.7), taken over from the Douglas plugin.
 *
 * Unknown or empty values always resolve to DIAGNOSE. The effective mode of a route is the more cautious of the
 * global and the route mode, capped to what this version implements (MAX_SUPPORTED). Only LIVE may ever book on the
 * real counter contact or mail the real recipients, and v0.1 caps everything to DIAGNOSE, so it never does.
 */
class Mode
{
    const DIAGNOSE = 'DIAGNOSE';
    const TEST = 'TEST';
    const LIVE = 'LIVE';

    /** Lower rank = more cautious. */
    const RANK = [self::DIAGNOSE => 0, self::TEST => 1, self::LIVE => 2];

    /**
     * Highest mode this plugin version executes. v0.1 only reads Plenty and writes its own archive and status files in
     * the plugin storage; TEST and LIVE run as DIAGNOSE (logged as modeCapped).
     */
    const MAX_SUPPORTED = self::DIAGNOSE;

    /** Storage roots per mode (spec 5.7: DIAGNOSE under diagnose/, TEST under test/, LIVE at the top level). */
    const STORAGE_ROOT = [self::DIAGNOSE => 'diagnose/', self::TEST => 'test/', self::LIVE => ''];

    /** @param mixed $value */
    public static function normalize($value): string
    {
        $value = is_string($value) ? strtoupper(trim($value)) : '';
        return array_key_exists($value, self::RANK) ? $value : self::DIAGNOSE;
    }

    /**
     * Both modes must allow a step; an empty or unknown value on either side means DIAGNOSE.
     *
     * @param mixed $globalMode
     * @param mixed $routeMode
     */
    public static function effective($globalMode, $routeMode): string
    {
        return self::moreCautious(self::normalize($globalMode), self::normalize($routeMode));
    }

    public static function moreCautious(string $a, string $b): string
    {
        return self::RANK[self::normalize($a)] <= self::RANK[self::normalize($b)] ? self::normalize($a) : self::normalize($b);
    }

    /** Effective mode capped to what this version implements. */
    public static function capToSupported(string $mode): string
    {
        return self::moreCautious($mode, self::MAX_SUPPORTED);
    }

    /** Folder prefix of capture, archive and route status files for a mode (always capped first). */
    public static function storageRoot(string $mode): string
    {
        return self::STORAGE_ROOT[self::capToSupported($mode)];
    }

    /** The outbound order, the invoice and the inbound document may be written (TEST: test contact only). */
    public static function mayWriteOrder(string $mode): bool
    {
        $capped = self::capToSupported($mode);
        return $capped === self::TEST || $capped === self::LIVE;
    }

    /** The one and only gate for the real counter contact (29439, 134850) and the real recipients of spec 5.6. */
    public static function mayUseRealCounterparty(string $mode): bool
    {
        return self::capToSupported($mode) === self::LIVE;
    }

    public static function mayMailTestAddress(string $mode): bool
    {
        return self::capToSupported($mode) === self::TEST;
    }
}
