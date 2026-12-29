<?php
declare(strict_types=1);

namespace Mconnect\GuestCouponLimit\Plugin;

use Magento\Framework\Exception\LocalizedException;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\QuoteManagement;
use Mconnect\GuestCouponLimit\Model\Config;
use Mconnect\GuestCouponLimit\Model\LimitChecker;

/**
 * Stops a guest order whose coupon was refused after the shopper saw the discounted total:
 * - email in the same request as Place Order (REST payment-information): core's CouponUsagesIncrement plugin
 *   (sortOrder 20) would stop the order with its own text before sales_model_service_quote_submit_before;
 * - email in an earlier request that does not refresh the totals (Luma set-payment-information): core would
 *   place the order at the higher total without a word.
 * This plugin runs first and stops the order once with the configured message. The coupon is already removed
 * from the cart, so the next Place Order goes through at the full price.
 */
class QuoteManagementPlugin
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
     * @param QuoteManagement $subject
     * @param \Closure $proceed
     * @param Quote $quote
     * @param array $orderData
     * @return mixed
     * @throws LocalizedException
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function aroundSubmit(QuoteManagement $subject, \Closure $proceed, Quote $quote, $orderData = [])
    {
        if (!$quote->getCustomerId()
            && $this->checker->wasRefused((int)$quote->getId())
            && $this->config->isCheckAtOrder($quote->getStoreId())
        ) {
            $this->checker->clearRefused((int)$quote->getId());
            // Core empties the coupon of a refused cart. A coupon on it now was accepted later (other email or code).
            if ((string)$quote->getCouponCode() === '') {
                throw new LocalizedException(__($this->config->getMessage($quote->getStoreId())));
            }
        }
        return $proceed($quote, $orderData);
    }
}
