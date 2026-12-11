<?php

namespace FleekyTransferBilling\Crons;

use FleekyTransferBilling\Helpers\PeriodHelper;
use FleekyTransferBilling\Services\TransferRunner;
use Plenty\Modules\Cron\Contracts\CronHandler;
use Plenty\Plugin\Log\Loggable;

/**
 * Registered hourly (as in the Douglas plugin, spec 7.0). TransferRunner decides itself what is due: the daily capture
 * once per day, the monthly diagnosis on the run days or after a new run token. Crons only run if the plugin set is
 * linked to the standard client (Einrichtung » Mandant).
 */
class MonthlyBillingCron extends CronHandler
{
    use Loggable;

    /**
     * The runner is resolved here instead of by method injection, so a failure while Plenty builds its services is
     * caught and logged like any other error.
     */
    public function handle()
    {
        $stage = 'resolve';
        try {
            $runner = pluginApp(TransferRunner::class);
            $stage = 'run';
            $runner->run(PeriodHelper::now());
        } catch (\Throwable $e) {
            $this->getLogger(__METHOD__)->error('FleekyTransferBilling::Log.unexpectedError', [
                'stage' => $stage,
                'exception' => get_class($e),
                'message' => $e->getMessage(),
                'file' => basename($e->getFile()) . ':' . $e->getLine(),
            ]);
        }
    }
}
