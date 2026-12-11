<?php

namespace FleekyTransferBilling\Models;

use FleekyTransferBilling\Helpers\ConfigValue;

/**
 * One billing route (config tab "Strecke n", spec 2, 7.2), with the defaults of SystemDefaults filled in for empty
 * fields. A route belongs to exactly one system and is billed there.
 */
class RouteSettings
{
    /** @var int config slot 1–4 */
    public $slot;
    /** @var string "FL-AM", "SB-AM", "AM-FL" or "" if the slot has no route */
    public $code = '';
    /** @var bool */
    public $active = false;
    /** @var string "auto", "yes" or "no" as configured */
    public $activeSetting = 'auto';
    /** @var string normalized route mode */
    public $mode;
    /** @var int|null */
    public $senderWarehouseId;
    /** @var int|null */
    public $receiverWarehouseId;
    /** @var int|null issuing client (plentyId) */
    public $plentyId;
    /** @var int|null receiving company as customer */
    public $contactId;
    /** @var int */
    public $placeholderItemId;
    /** @var int|null */
    public $placeholderVariationId;
    /** @var int|null */
    public $salesPriceId;
    /** @var string "YYYY-MM-DD", transfers booked before are never billed (spec 5.9) */
    public $billFrom;
    /** @var int|null (from v0.2) */
    public $paymentMethodId;
    /** @var string[] */
    public $mailTo = [];
    /** @var string[] */
    public $mailCc = [];
    /** @var string */
    public $issuer = '';
    /** @var string */
    public $recipient = '';
    /** @var string "Fleeky an Augenmanufaktur" */
    public $label = '';
    /** @var string[] field => problem; any entry makes the route CONFIG_INVALID */
    public $problems = [];
    /** @var string[] field => "default" for each value taken from SystemDefaults */
    public $defaultsUsed = [];

    public function toLogArray(): array
    {
        return [
            'slot' => $this->slot,
            'code' => $this->code,
            'active' => $this->active,
            'activeSetting' => $this->activeSetting,
            'mode' => $this->mode,
            'senderWarehouseId' => $this->senderWarehouseId,
            'receiverWarehouseId' => $this->receiverWarehouseId,
            'plentyId' => $this->plentyId,
            'contactId' => $this->contactId,
            'placeholderItemId' => $this->placeholderItemId,
            'placeholderVariationId' => $this->placeholderVariationId,
            'salesPriceId' => $this->salesPriceId,
            'billFrom' => $this->billFrom,
            'paymentMethodId' => $this->paymentMethodId,
            'mailTo' => ConfigValue::maskEmails($this->mailTo),
            'mailCc' => ConfigValue::maskEmails($this->mailCc),
            'issuer' => $this->issuer,
            'recipient' => $this->recipient,
            'defaultsUsed' => array_keys($this->defaultsUsed),
            'problems' => $this->problems,
        ];
    }

    /** Warehouse pair "107>105" (unique among active routes, spec 7.2). */
    public function pairKey(): string
    {
        return (string)$this->senderWarehouseId . '>' . (string)$this->receiverWarehouseId;
    }
}
