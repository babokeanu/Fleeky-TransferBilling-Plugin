<?php

namespace FleekyTransferBilling\Providers;

use FleekyTransferBilling\Crons\MonthlyBillingCron;
use FleekyTransferBilling\Services\CounterpartClient;
use FleekyTransferBilling\Services\SalesPriceService;
use FleekyTransferBilling\Services\StateStore;
use FleekyTransferBilling\Services\TransferService;
use FleekyTransferBilling\Services\Unguarded;
use Plenty\Modules\Cron\Services\CronContainer;
use Plenty\Plugin\ServiceProvider;

class FleekyTransferBillingServiceProvider extends ServiceProvider
{
    public function register()
    {
        // One instance per request: Unguarded counts all repository calls of a run; StateStore holds the lock owner,
        // so every service of a run must use the same instance; the read services share their per-run caches.
        $this->getApplication()->singleton(Unguarded::class);
        $this->getApplication()->singleton(StateStore::class);
        $this->getApplication()->singleton(TransferService::class);
        $this->getApplication()->singleton(SalesPriceService::class);
        $this->getApplication()->singleton(CounterpartClient::class);
    }

    /**
     * Hourly instead of daily: the time of day of DAILY is undocumented, and a manual run token should not wait up to
     * 24 hours (Douglas plugin, docs/stub-checks.md). TransferRunner throttles itself.
     */
    public function boot(CronContainer $cronContainer)
    {
        $cronContainer->add(CronContainer::HOURLY, MonthlyBillingCron::class);
    }
}
