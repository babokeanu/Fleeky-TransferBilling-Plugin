<?php

namespace FleekyTransferBilling\Tests\Unit\Crons;

use FleekyTransferBilling\Crons\MonthlyBillingCron;
use FleekyTransferBilling\Services\TransferRunner;
use FleekyTransferBilling\Tests\TestContainer;
use PHPUnit\Framework\TestCase;
use Plenty\Log\Contracts\LoggerContract;
use Plenty\Plugin\Log\LoggerFactory;

class MonthlyBillingCronTest extends TestCase
{
    protected function tearDown(): void
    {
        TestContainer::reset();
    }

    public function testRunsTheRunner()
    {
        $runner = $this->getMockBuilder(TransferRunner::class)->disableOriginalConstructor()->getMock();
        $runner->expects($this->once())->method('run');
        TestContainer::bind(TransferRunner::class, $runner);
        (new MonthlyBillingCron())->handle();
    }

    public function testAFailureWhileBuildingTheRunnerIsLogged()
    {
        $logged = [];
        $logger = $this->getMockBuilder(LoggerContract::class)->getMock();
        $logger->method('error')->willReturnCallback(function ($code, $context) use (&$logged) {
            $logged[] = [$code, $context];
        });
        $factory = $this->createMock(LoggerFactory::class);
        $factory->method('getLogger')->willReturn($logger);
        TestContainer::bind(LoggerFactory::class, $factory);
        // No binding for TransferRunner: TestContainer::make() calls new TransferRunner() without arguments.
        (new MonthlyBillingCron())->handle();
        $this->assertSame('FleekyTransferBilling::Log.unexpectedError', $logged[0][0]);
        $this->assertSame('resolve', $logged[0][1]['stage']);
        $this->assertSame('ArgumentCountError', $logged[0][1]['exception']);
    }
}
