<?php

namespace FleekyTransferBilling\Services;

use Plenty\Modules\Authorization\Services\AuthHelper;

/**
 * Runs repository calls without a back-end user (cron context, spec 7.3).
 *
 * Plenty's Build 2 code check forbids calling a closure held in a variable (docs/stub-checks.md 5 (ao)), so
 * Unguarded never calls the closure itself; only processUnguarded() does. The stub declares no return type for
 * processUnguarded() and docs-raw says void, while plugin-io uses the return value. The closure therefore
 * assigns its result to a variable it captures by reference, and the caller passes that same variable:
 *
 *     $rows = null;
 *     $this->unguarded->run(function () use (&$rows) {
 *         $rows = $this->repository->find();
 *         return $rows;
 *     }, $rows);
 */
class Unguarded
{
    /** @var AuthHelper */
    private $authHelper;

    /** @var array how processUnguarded() behaved (diagnose log, UNVERIFIED T1-08) */
    private $observations = ['calls' => 0, 'returnedValue' => 0, 'returnedNull' => 0, 'returnedOther' => 0];

    public function __construct(AuthHelper $authHelper)
    {
        $this->authHelper = $authHelper;
    }

    /**
     * @param \Closure $closure assigns its result to the variable passed as $result
     * @param mixed $result the variable the closure captures by reference (omit if there is no result)
     * @return mixed the closure's result
     */
    public function run($closure, &$result = null)
    {
        $result = null;
        $returned = $this->authHelper->processUnguarded($closure);
        $this->observations['calls']++;
        if ($result !== null) {
            if ($returned === $result) {
                $this->observations['returnedValue']++;
            } elseif ($returned === null) {
                $this->observations['returnedNull']++;
            } else {
                $this->observations['returnedOther']++;
            }
        }
        return $result;
    }

    public function observations(): array
    {
        return $this->observations;
    }
}
