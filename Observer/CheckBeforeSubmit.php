<?php
declare(strict_types=1);

namespace Mconnect\GuestCouponLimit\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Quote\Model\Quote;
use Magento\Sales\Model\Order;
use Mconnect\GuestCouponLimit\Model\Config;
use Mconnect\GuestCouponLimit\Model\LimitChecker;
use Mconnect\GuestCouponLimit\Model\ResourceModel\Usage as UsageResource;
use Psr\Log\LoggerInterface;

/**
 * sales_model_service_quote_submit_before (storefront, REST, SOAP and GraphQL areas only).
 * The guest email is often entered after the coupon, so the limit is checked again here.
 * Throws only when the feature is on and the limit is reached; any other error lets the order through.
 */
class CheckBeforeSubmit implements ObserverInterface
{
    /** @var Config */
    private $config;

    /** @var LimitChecker */
    private $checker;

    /** @var UsageResource */
    private $usage;

    /** @var LoggerInterface */
    private $logger;

    public function __construct(
        Config $config,
        LimitChecker $checker,
        UsageResource $usage,
        LoggerInterface $logger
    ) {
        $this->config = $config;
        $this->checker = $checker;
        $this->usage = $usage;
        $this->logger = $logger;
    }

    public function execute(Observer $observer)
    {
        $order = $observer->getEvent()->getData('order');
        $quote = $observer->getEvent()->getData('quote');
        if (!$order instanceof Order || !$quote instanceof Quote) {
            return;
        }
        $storeId = $quote->getStoreId();
        if (!$this->config->isCheckAtOrder($storeId) || $quote->getCustomerId() || $order->getCustomerId()) {
            return;
        }

        // The coupon was refused earlier in this same request (the email came with Place Order),
        // so core already removed the discount. Stop the order instead of charging more than the shopper saw.
        $blocked = $this->checker->wasRefused((int)$quote->getId());
        try {
            $ruleIds = (string)($order->getAppliedRuleIds() ?: $quote->getAppliedRuleIds());
            $rules = (!$blocked && $ruleIds !== '') ? $this->usage->getCouponRules(explode(',', $ruleIds)) : [];
            list($email, $addressHash) = $this->checker->orderIdentity($order);
            $couponCode = (string)($order->getCouponCode() ?: $quote->getCouponCode());
            foreach ($rules as $ruleId => $usesPerCustomer) {
                if ($this->checker->isLimitReached(
                    (int)$ruleId,
                    (int)$usesPerCustomer,
                    $email,
                    $addressHash,
                    $storeId,
                    $couponCode,
                    'order'
                )) {
                    $blocked = true;
                    break;
                }
            }
        } catch (\Throwable $e) {
            $this->logger->error('Guest coupon check at order placement failed: ' . $e->getMessage());
            if (!$blocked) {
                return;
            }
        }

        if ($blocked) {
            throw new LocalizedException(__($this->config->getMessage($storeId)));
        }
    }
}
