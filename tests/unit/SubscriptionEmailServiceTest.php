<?php

use App\Services\SubscriptionEmailService;
use CodeIgniter\Test\CIUnitTestCase;

final class SubscriptionEmailServiceTest extends CIUnitTestCase
{
    public function testResolveNoticeStagePrioritizesBlockedThenOverdueThenWarning(): void
    {
        $service = new SubscriptionEmailService();

        $this->assertSame('blocked', $service->resolveNoticeStage([
            'blocked' => true,
            'days_overdue' => 6,
            'warning' => true,
        ]));

        $this->assertSame('overdue', $service->resolveNoticeStage([
            'blocked' => false,
            'days_overdue' => 2,
            'warning' => true,
        ]));

        $this->assertSame('warning', $service->resolveNoticeStage([
            'blocked' => false,
            'days_overdue' => 0,
            'warning' => true,
        ]));

        $this->assertNull($service->resolveNoticeStage([
            'blocked' => false,
            'days_overdue' => 0,
            'warning' => false,
        ]));
    }
}
