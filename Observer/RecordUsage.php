<?php
declare(strict_types=1);

namespace Mconnect\GuestCouponLimit\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Sales\Model\Order;
use Mconnect\GuestCouponLimit\Model\Config;
use Mconnect\GuestCouponLimit\Model\UsageRecorder;
use Psr\Log\LoggerInterface;

/**
 * sales_model_service_quote_submit_success: the order is saved, record which coupon rules it used.
 * Never throws; the order is already placed.
 */
class RecordUsage implements ObserverInterface
{
    /** @var Config */
    private $config;

    /** @var UsageRecorder */
    private $recorder;

    /** @var LoggerInterface */
    private $logger;

    public function __construct(Config $config, UsageRecorder $recorder, LoggerInterface $logger)
    {
        $this->config = $config;
        $this->recorder = $recorder;
        $this->logger = $logger;
    }

    public function execute(Observer $observer)
    {
        try {
            if (!$this->config->isRecordingEnabled()) {
                return;
            }
            $order = $observer->getEvent()->getData('order');
            if ($order instanceof Order && $order->getAppliedRuleIds()) {
                $this->recorder->recordOrder($order);
            }
        } catch (\Throwable $e) {
            $this->logger->error('Could not record coupon use: ' . $e->getMessage());
        }
    }
}
