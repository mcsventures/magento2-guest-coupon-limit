<?php
declare(strict_types=1);

namespace Mconnect\GuestCouponLimit\Model;

use Magento\Framework\App\CacheInterface;
use Magento\Quote\Model\Quote;
use Magento\Sales\Model\Order;
use Mconnect\GuestCouponLimit\Model\ResourceModel\Usage as UsageResource;
use Psr\Log\LoggerInterface;

/**
 * Counts earlier orders that used a cart price rule with the same email and/or shipping address.
 */
class LimitChecker
{
    /** @var Config */
    private $config;

    /** @var Identity */
    private $identity;

    /** @var UsageResource */
    private $usage;

    /** @var LoggerInterface */
    private $logger;

    /** @var array<string,int> */
    private $memo = [];

    /** @var array<string,bool> */
    private $logged = [];

    /** @var array<int,bool> */
    private $refusedQuotes = [];

    /** @var CacheInterface */
    private $cache;

    private const REFUSED_CACHE_PREFIX = 'mconnect_gcl_refused_';
    private const REFUSED_CACHE_LIFETIME = 3600;

    public function __construct(
        Config $config,
        Identity $identity,
        UsageResource $usage,
        LoggerInterface $logger,
        CacheInterface $cache
    ) {
        $this->config = $config;
        $this->identity = $identity;
        $this->usage = $usage;
        $this->logger = $logger;
        $this->cache = $cache;
    }

    /**
     * Remember that a coupon rule was refused for this quote during the current request.
     * Used at order placement: when the email arrives in the same request as Place Order
     * (payment-information), the totals drop the coupon silently, and the order must not go
     * through at a higher price than the shopper saw.
     */
    public function markRefused(int $quoteId, bool $persist = false): void
    {
        if ($quoteId <= 0) {
            return;
        }
        $this->refusedQuotes[$quoteId] = true;
        if ($persist) {
            // The coupon was already on the saved cart and is dropped in a request that does not place the order
            // (Luma sends the guest email with set-payment-information when the payment method is chosen).
            // Remember it for the next Place Order of this cart.
            try {
                $this->cache->save('1', self::REFUSED_CACHE_PREFIX . $quoteId, [], self::REFUSED_CACHE_LIFETIME);
            } catch (\Throwable $e) {
                $this->logger->error('Could not remember refused coupon: ' . $e->getMessage());
            }
        }
    }

    public function wasRefused(int $quoteId): bool
    {
        if ($quoteId <= 0) {
            return false;
        }
        if (isset($this->refusedQuotes[$quoteId])) {
            return true;
        }
        try {
            return (bool)$this->cache->load(self::REFUSED_CACHE_PREFIX . $quoteId);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Forget the refusal once the order was stopped, so the next Place Order goes through without the coupon.
     */
    public function clearRefused(int $quoteId): void
    {
        unset($this->refusedQuotes[$quoteId]);
        try {
            $this->cache->remove(self::REFUSED_CACHE_PREFIX . $quoteId);
        } catch (\Throwable $e) {
            $this->logger->error('Could not clear refused coupon mark: ' . $e->getMessage());
        }
    }

    /**
     * Email and address hash of a guest quote. The email can be empty when the guest has not entered it yet.
     *
     * @return array{0:string,1:?string}
     */
    public function quoteIdentity(Quote $quote): array
    {
        $email = (string)$quote->getCustomerEmail();
        $billing = $quote->getBillingAddress();
        $shipping = $quote->isVirtual() ? null : $quote->getShippingAddress();
        if ($email === '' && $billing) {
            $email = (string)$billing->getEmail();
        }
        if ($email === '' && $shipping) {
            $email = (string)$shipping->getEmail();
        }
        $address = $shipping ?: $billing;
        $addressHash = $address
            ? $this->identity->addressHash($address->getStreet(), $address->getPostcode(), $address->getCountryId())
            : null;
        return [$email, $addressHash];
    }

    /**
     * @return array{0:string,1:?string}
     */
    public function orderIdentity(Order $order): array
    {
        $address = $order->getIsVirtual() ? null : $order->getShippingAddress();
        if (!$address) {
            $address = $order->getBillingAddress();
        }
        $addressHash = $address
            ? $this->identity->addressHash($address->getStreet(), $address->getPostcode(), $address->getCountryId())
            : null;
        return [(string)$order->getCustomerEmail(), $addressHash];
    }

    /**
     * Number of earlier, not canceled orders that used the rule with this email (and address when that option is on).
     *
     * @param int|string|null $storeId
     */
    public function getUsedCount(int $ruleId, string $email, ?string $addressHash, $storeId): int
    {
        $emailColumn = '';
        $emailHash = '';
        if ($this->config->isMatchEmail($storeId)) {
            if ($this->config->isNormalizeEmail($storeId)) {
                $emailColumn = 'email_norm_hash';
                $emailHash = $this->identity->normalizedEmailHash($email);
            } else {
                $emailColumn = 'email_hash';
                $emailHash = $this->identity->emailHash($email);
            }
        }
        $useAddress = $this->config->isMatchAddress($storeId) && $addressHash !== null && $addressHash !== '';
        if ($emailHash === '' && !$useAddress) {
            return 0;
        }

        $key = $ruleId . '|' . $emailColumn . ':' . $emailHash . '|' . ($useAddress ? $addressHash : '');
        if (isset($this->memo[$key])) {
            return $this->memo[$key];
        }

        $orderIds = [];
        if ($emailHash !== '') {
            $orderIds = $this->usage->findOrderIds($ruleId, $emailColumn, $emailHash);
        }
        if ($useAddress) {
            $orderIds = array_merge($orderIds, $this->usage->findOrderIds($ruleId, 'address_hash', (string)$addressHash));
        }
        $count = $this->usage->countActiveOrders($orderIds);
        $this->memo[$key] = $count;
        return $count;
    }

    /**
     * True when the guest reached the rule's Uses per Customer. Any error is logged and treated as "not reached".
     *
     * @param int|string|null $storeId
     */
    public function isLimitReached(
        int $ruleId,
        int $usesPerCustomer,
        string $email,
        ?string $addressHash,
        $storeId,
        string $couponCode,
        string $stage
    ): bool {
        if ($ruleId <= 0 || $usesPerCustomer <= 0) {
            return false;
        }
        try {
            $count = $this->getUsedCount($ruleId, $email, $addressHash, $storeId);
        } catch (\Throwable $e) {
            $this->logger->error('Guest coupon limit check failed, coupon allowed: ' . $e->getMessage());
            return false;
        }
        if ($count < $usesPerCustomer) {
            return false;
        }
        if ($this->config->isLogBlocked($storeId)) {
            $logKey = $stage . '|' . $ruleId . '|' . $couponCode . '|' . $count;
            if (!isset($this->logged[$logKey])) {
                $this->logged[$logKey] = true;
                $this->logger->info('Guest coupon refused', [
                    'stage' => $stage,
                    'rule_id' => $ruleId,
                    'coupon_code' => $couponCode,
                    'orders_found' => $count,
                    'uses_per_customer' => $usesPerCustomer,
                    'store_id' => $storeId,
                ]);
            }
        }
        return true;
    }
}
