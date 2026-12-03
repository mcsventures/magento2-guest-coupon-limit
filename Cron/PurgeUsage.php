<?php
declare(strict_types=1);

namespace Mconnect\GuestCouponLimit\Cron;

use Mconnect\GuestCouponLimit\Model\Config;
use Mconnect\GuestCouponLimit\Model\ResourceModel\Usage as UsageResource;
use Psr\Log\LoggerInterface;

/**
 * Daily: deletes coupon use rows older than the retention setting, 1,000 rows per statement, at most 50,000 per run.
 * Runs even when recording is off, so old rows still expire.
 */
class PurgeUsage
{
    /** @var Config */
    private $config;

    /** @var UsageResource */
    private $usage;

    /** @var LoggerInterface */
    private $logger;

    public function __construct(Config $config, UsageResource $usage, LoggerInterface $logger)
    {
        $this->config = $config;
        $this->usage = $usage;
        $this->logger = $logger;
    }

    public function execute(): void
    {
        try {
            $beforeUtc = gmdate('Y-m-d H:i:s', time() - $this->config->getRetentionDays() * 86400);
            $deleted = $this->usage->deleteOlderThan($beforeUtc);
            if ($deleted > 0) {
                $this->logger->info('Old coupon use rows removed', ['rows' => $deleted, 'before_utc' => $beforeUtc]);
            }
        } catch (\Throwable $e) {
            $this->logger->error('Coupon use cleanup failed: ' . $e->getMessage());
        }
    }
}
