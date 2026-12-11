<?php

namespace FleekyTransferBilling\Helpers;

/**
 * Master data of both Plenty systems and the three billing routes (spec 2, 4, 5.6, 7.2), read on 11.12.2026.
 *
 * The same plugin runs in the Fleeky system (49768) and in the Augenmanufaktur system (25661). config.json cannot hold
 * defaults that depend on another field, so every value that depends on "eigenes System" comes from here; a value
 * saved in the plugin configuration always wins (spec 7.2).
 */
class SystemDefaults
{
    const FL = 'FL';
    const AM = 'AM';
    const SYSTEMS = [self::FL, self::AM];

    const ROUTE_FL_AM = 'FL-AM';
    const ROUTE_SB_AM = 'SB-AM';
    const ROUTE_AM_FL = 'AM-FL';

    /** Route slots per system (one config tab each, spec 7.2: up to 4 routes per system). */
    const MAX_ROUTE_SLOTS = 4;

    /** First performance month of the new procedure (spec 3 "Start", 5.9 "Stichtag"). */
    const DEFAULT_BILL_FROM = '2026-12-01';
    /** Sales price ID 1 "Preis" (standard price), stored gross (spec 5.3). */
    const DEFAULT_SALES_PRICE_ID = 1;
    /** Logged next to ID 1 when they differ: 2 "UVP - EU", 5 "GH UVP" (spec 5.3). */
    const DEFAULT_COMPARE_SALES_PRICE_IDS = [2, 5];
    const DEFAULT_TAX_PERCENT = 19;
    /** Discount on the net sales price; the transfer price is net × (100 − 50) % (spec 5.3, as elastic_sync). */
    const DEFAULT_DISCOUNT_PERCENT = 50;
    /** "19.6 Ware umgebucht" (spec 5.2). */
    const DEFAULT_MIN_STATUS = '19.6';
    /** Placeholder item of the collective order and of the inbound document (spec 5.5). */
    const PLACEHOLDER_ITEM_ID = 111111;

    const ACCOUNTING_ADDRESS = 'buchhaltung@adameve-hamburg.de';

    const SYSTEM_DATA = [
        self::FL => [
            'plentyId' => 49768,
            'restUrl' => 'https://p49768.my.plentysystems.com',
            'company' => 'Fleeky GmbH',
            'brandWarehouseId' => 107,
            'partnerWarehouseId' => 105,
            'placeholderVariationId' => 1173,
            'salesAddress' => 'sales@fleeky.de',
        ],
        self::AM => [
            'plentyId' => 25661,
            'restUrl' => 'https://p25661.my.plentysystems.com',
            'company' => 'Augenmanufaktur by Adam & Eve Beautylounge GmbH',
            'brandWarehouseId' => 116,
            'partnerWarehouseId' => 112,
            'placeholderVariationId' => 5141,
            'salesAddress' => 'sales@augenmanufaktur.de',
        ],
    ];

    /**
     * The billing routes (spec 2 table). contactId = the receiving company as customer in the issuing system;
     * supplierContactId = the issuing company as supplier in the receiving system (inbound document, spec 5.5).
     * SB-AM: client 65431 is UNVERIFIED as Skinboom (spec 12.4); the Skinboom address for the CC is not known yet.
     */
    const ROUTES = [
        self::ROUTE_FL_AM => [
            'system' => self::FL,
            'slot' => 1,
            'senderWarehouseId' => 107,
            'receiverWarehouseId' => 105,
            'plentyId' => 49768,
            'contactId' => 29439,
            'supplierContactId' => 134850,
            'issuer' => 'Fleeky GmbH',
            'recipient' => 'Augenmanufaktur by Adam & Eve Beautylounge GmbH',
            'label' => 'Fleeky an Augenmanufaktur',
            'mailTo' => 'buchhaltung@adameve-hamburg.de, sales@augenmanufaktur.de',
            'mailCc' => 'sales@fleeky.de',
        ],
        self::ROUTE_SB_AM => [
            'system' => self::FL,
            'slot' => 2,
            'senderWarehouseId' => 109,
            'receiverWarehouseId' => 105,
            'plentyId' => 65431,
            'contactId' => 29439,
            'supplierContactId' => 166894,
            'issuer' => 'Skinboom GmbH',
            'recipient' => 'Augenmanufaktur by Adam & Eve Beautylounge GmbH',
            'label' => 'Skinboom an Augenmanufaktur',
            'mailTo' => 'buchhaltung@adameve-hamburg.de, sales@augenmanufaktur.de',
            'mailCc' => '',
        ],
        self::ROUTE_AM_FL => [
            'system' => self::AM,
            'slot' => 1,
            'senderWarehouseId' => 116,
            'receiverWarehouseId' => 112,
            'plentyId' => 25661,
            'contactId' => 134850,
            'supplierContactId' => 29439,
            'issuer' => 'Augenmanufaktur by Adam & Eve Beautylounge GmbH',
            'recipient' => 'Fleeky GmbH',
            'label' => 'Augenmanufaktur an Fleeky',
            'mailTo' => 'buchhaltung@adameve-hamburg.de, sales@fleeky.de',
            'mailCc' => 'sales@augenmanufaktur.de',
        ],
    ];

    /** @param mixed $value */
    public static function isSystem($value): bool
    {
        return is_string($value) && in_array($value, self::SYSTEMS, true);
    }

    public static function otherSystem(string $system): string
    {
        return $system === self::FL ? self::AM : self::FL;
    }

    /** @param mixed $code */
    public static function isRoute($code): bool
    {
        return is_string($code) && array_key_exists($code, self::ROUTES);
    }

    /**
     * Route codes billed by $system (its own outbound routes), in slot order.
     *
     * @return string[]
     */
    public static function routesOf(string $system): array
    {
        $codes = [];
        foreach (self::ROUTES as $code => $route) {
            if ($route['system'] === $system) {
                $codes[$route['slot']] = $code;
            }
        }
        ksort($codes);
        return array_values($codes);
    }

    /**
     * Routes of the other system: they bill to this system's company, so this system checks them as incoming goods
     * (spec 5.5 inbound side).
     *
     * @return string[]
     */
    public static function foreignRoutes(string $system): array
    {
        return self::routesOf(self::otherSystem($system));
    }

    /**
     * @return string|null the default route of a config slot (1–4) in $system
     */
    public static function routeForSlot(string $system, int $slot)
    {
        foreach (self::ROUTES as $code => $route) {
            if ($route['system'] === $system && $route['slot'] === $slot) {
                return $code;
            }
        }
        return null;
    }

    public static function route(string $code): array
    {
        if (!self::isRoute($code)) {
            throw new \InvalidArgumentException('Unknown route: ' . $code);
        }
        return self::ROUTES[$code];
    }

    public static function system(string $system): array
    {
        if (!self::isSystem($system)) {
            throw new \InvalidArgumentException('Unknown system: ' . $system);
        }
        return self::SYSTEM_DATA[$system];
    }
}
