<?php

namespace FleekyTransferBilling\Tests\Unit\Support;

use FleekyTransferBilling\Services\Unguarded;
use Plenty\Modules\Authorization\Services\AuthHelper;

/** An Unguarded whose processUnguarded() simply runs the closure (as the live system does, T1-08). */
class Unguard
{
    public static function make(): Unguarded
    {
        $auth = new class extends AuthHelper {
            public function processUnguarded(callable $callable)
            {
                return $callable();
            }
        };
        return new Unguarded($auth);
    }
}
