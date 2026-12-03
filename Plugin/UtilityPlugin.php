<?php
declare(strict_types=1);

namespace Mconnect\GuestCouponLimit\Plugin;

use Magento\Quote\Model\Quote\Address;
use Magento\SalesRule\Model\Rule;
use Magento\SalesRule\Model\Utility;
use Mconnect\GuestCouponLimit\Model\Config;
use Mconnect\GuestCouponLimit\Model\LimitChecker;

/**
 * Core checks Uses per Customer only for logged-in customers (Utility::canProcessRule loads
 * salesrule_customer by customer ID). This plugin adds the same check for guest quotes.
 * When it returns false, core drops the coupon and shows its own "coupon code isn't valid" message.
 */
class UtilityPlugin
{
    /** @var Config */
    private $config;

    /** @var LimitChecker */
    private $checker;

    public function __construct(Config $config, LimitChecker $checker)
    {
        $this->config = $config;
        $this->checker = $checker;
    }

    /**
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function afterCanProcessRule(Utility $subject, $result, Rule $rule, Address $address)
    {
        if (!$result) {
            return $result;
        }
        $usesPerCustomer = (int)$rule->getUsesPerCustomer();
        if ($usesPerCustomer <= 0 || (int)$rule->getCouponType() === Rule::COUPON_TYPE_NO_COUPON) {
            return $result;
        }
        $quote = $address->getQuote();
        if (!$quote || $quote->getCustomerId()) {
            return $result;
        }
        $couponCode = trim((string)$quote->getCouponCode());
        if ($couponCode === '') {
            return $result;
        }
        $storeId = $quote->getStoreId();
        if (!$this->config->isEnabled($storeId)) {
            return $result;
        }

        list($email, $addressHash) = $this->checker->quoteIdentity($quote);
        $ruleId = (int)($rule->getRuleId() ?: $rule->getId());
        if ($this->checker->isLimitReached($ruleId, $usesPerCustomer, $email, $addressHash, $storeId, $couponCode, 'apply')) {
            $rule->setIsValidForAddress($address, false);
            $savedCoupon = trim((string)$quote->getOrigData('coupon_code'));
            $this->checker->markRefused(
                (int)$quote->getId(),
                $savedCoupon !== '' && strcasecmp($savedCoupon, $couponCode) === 0
            );
            return false;
        }
        return $result;
    }
}
