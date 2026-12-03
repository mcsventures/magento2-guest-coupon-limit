<?php
declare(strict_types=1);

namespace Mconnect\GuestCouponLimit\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;

class Config
{
    private const PREFIX = 'mconnect_guest_coupon_limit/';
    public const DEFAULT_MESSAGE = "The coupon code isn't valid. Verify the code and try again.";

    /** @var ScopeConfigInterface */
    private $scopeConfig;

    public function __construct(ScopeConfigInterface $scopeConfig)
    {
        $this->scopeConfig = $scopeConfig;
    }

    /**
     * @param int|string|null $storeId
     */
    public function isEnabled($storeId = null): bool
    {
        return $this->flag('general/enabled', $storeId);
    }

    /**
     * @param int|string|null $storeId
     */
    public function isMatchEmail($storeId = null): bool
    {
        return $this->flag('general/match_email', $storeId);
    }

    /**
     * @param int|string|null $storeId
     */
    public function isNormalizeEmail($storeId = null): bool
    {
        return $this->flag('general/normalize_email', $storeId);
    }

    /**
     * @param int|string|null $storeId
     */
    public function isMatchAddress($storeId = null): bool
    {
        return $this->flag('general/match_address', $storeId);
    }

    /**
     * @param int|string|null $storeId
     */
    public function isCheckAtOrder($storeId = null): bool
    {
        return $this->isEnabled($storeId) && $this->flag('general/check_at_order', $storeId);
    }

    /**
     * @param int|string|null $storeId
     */
    public function isLogBlocked($storeId = null): bool
    {
        return $this->flag('general/log_blocked', $storeId);
    }

    /**
     * @param int|string|null $storeId
     */
    public function getMessage($storeId = null): string
    {
        $value = trim((string)$this->scopeConfig->getValue(
            self::PREFIX . 'general/message',
            ScopeInterface::SCOPE_STORE,
            $storeId
        ));
        return $value !== '' ? $value : self::DEFAULT_MESSAGE;
    }

    public function isRecordingEnabled(): bool
    {
        return $this->scopeConfig->isSetFlag(self::PREFIX . 'recording/enabled');
    }

    public function getRetentionDays(): int
    {
        $value = (int)$this->scopeConfig->getValue(self::PREFIX . 'recording/retention_days');
        return $value > 0 ? $value : 730;
    }

    /**
     * @param int|string|null $storeId
     */
    private function flag(string $path, $storeId): bool
    {
        return $this->scopeConfig->isSetFlag(self::PREFIX . $path, ScopeInterface::SCOPE_STORE, $storeId);
    }
}
