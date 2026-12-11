<?php

namespace FleekyTransferBilling\Models;

use FleekyTransferBilling\Helpers\ConfigValue;

/**
 * Global plugin configuration (tabs "Allgemein", "Anderes System", "E-Mail"), already parsed and normalized
 * (Services\PluginConfig). Secrets (REST password) are never part of toLogArray().
 */
class GlobalSettings
{
    /** 1st, 2nd and 3rd of the month, from 06:00 Berlin (as the Douglas plugin, spec 5.1). */
    const DEFAULT_EXECUTION_DAY = 1;

    /** @var string normalized mode (Mode::normalize) */
    public $mode;
    /** @var string "FL", "AM" or "" (not set: CONFIG_INCOMPLETE) */
    public $ownSystem = '';
    /** @var int */
    public $executionDay = self::DEFAULT_EXECUTION_DAY;
    /** @var string "" or "YYYY-MM" (validated by the runner) */
    public $forcePeriod = '';
    /** @var string */
    public $runToken = '';
    /** @var int VAT rate in percent (19) */
    public $taxPercent;
    /** @var int discount on the net sales price in percent (50) */
    public $discountPercent;
    /** @var string canonical minimum status, e.g. "19.6" */
    public $minStatus;
    /** @var int minimum status in hundredths (1960) */
    public $minStatusHundredths;
    /** @var int[] statuses (hundredths) that count as cancelled although >= the minimum, default 19.9 */
    public $cancelledStatuses = [];
    /** @var string[] the same as configured text, e.g. ["19.9"] */
    public $cancelledStatusTexts = [];
    /** @var bool the sales price is stored gross (spec 5.3) */
    public $salesPriceGross = true;
    /** @var int[] sales price IDs logged for comparison (2, 5) */
    public $compareSalesPriceIds = [];
    /** @var string */
    public $testAddress = '';
    /** @var int|null */
    public $testContactId;
    /** @var string https://pNNNNN.my.plentysystems.com of the other system */
    public $remoteBaseUrl = '';
    /** @var string */
    public $remoteUser = '';
    /** @var string never logged */
    public $remotePassword = '';
    /** @var string[] default To of all routes (tab E-Mail) */
    public $mailTo = [];
    /** @var string[] */
    public $mailCc = [];
    /** @var int|null Plenty e-mail template (from v0.4) */
    public $mailTemplateId;
    /** @var int[] supplier contact per foreign route code (inbound document, spec 7.2) */
    public $supplierContacts = [];
    /** @var string[] field => problem (warnings; the runner decides what stops) */
    public $problems = [];

    public function remoteConfigured(): bool
    {
        return $this->remoteBaseUrl !== '' && $this->remoteUser !== '' && $this->remotePassword !== '';
    }

    public function toLogArray(): array
    {
        return [
            'mode' => $this->mode,
            'ownSystem' => $this->ownSystem,
            'executionDay' => $this->executionDay,
            'forcePeriod' => $this->forcePeriod,
            'taxPercent' => $this->taxPercent,
            'discountPercent' => $this->discountPercent,
            'minStatus' => $this->minStatus,
            'cancelledStatuses' => $this->cancelledStatusTexts,
            'salesPriceGross' => $this->salesPriceGross,
            'compareSalesPriceIds' => $this->compareSalesPriceIds,
            'testAddressSet' => $this->testAddress !== '',
            'testContactId' => $this->testContactId,
            'remoteBaseUrl' => $this->remoteBaseUrl,
            'remoteUserSet' => $this->remoteUser !== '',
            'remotePasswordSet' => $this->remotePassword !== '',
            'mailTo' => ConfigValue::maskEmails($this->mailTo),
            'mailCc' => ConfigValue::maskEmails($this->mailCc),
            'mailTemplateId' => $this->mailTemplateId,
            'supplierContacts' => $this->supplierContacts,
            'problems' => $this->problems,
        ];
    }
}
