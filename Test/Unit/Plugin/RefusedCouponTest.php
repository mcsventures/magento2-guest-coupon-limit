<?php
declare(strict_types=1);

namespace Mconnect\GuestCouponLimit\Test\Unit\Plugin;

use Magento\Framework\App\CacheInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Quote\Model\Quote;
use Magento\Quote\Model\Quote\Address;
use Magento\Quote\Model\QuoteManagement;
use Magento\SalesRule\Model\Rule;
use Magento\SalesRule\Model\Utility;
use Mconnect\GuestCouponLimit\Model\Config;
use Mconnect\GuestCouponLimit\Model\Identity;
use Mconnect\GuestCouponLimit\Model\LimitChecker;
use Mconnect\GuestCouponLimit\Model\ResourceModel\Usage;
use Mconnect\GuestCouponLimit\Plugin\QuoteManagementPlugin;
use Mconnect\GuestCouponLimit\Plugin\UtilityPlugin;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Every step uses new objects, like separate requests. Only the cache is shared.
 */
class RefusedCouponTest extends TestCase
{
    /** @var array<string,string> */
    private $cached = [];

    public function testOrderStopsOnceAfterTheCouponWasDropped(): void
    {
        $this->assertFalse($this->validateCoupon('used@example.com'));
        try {
            $this->submit('');
            $this->fail('The first Place Order must stop.');
        } catch (LocalizedException $e) {
            $this->assertSame('refused', $e->getMessage());
        }
        $this->assertSame('order', $this->submit(''));
    }

    public function testOrderGoesThroughWhenTheCouponWasAcceptedAfterwards(): void
    {
        $this->assertFalse($this->validateCoupon('used@example.com'));
        $this->assertTrue($this->validateCoupon('new@example.com'));
        $this->assertSame('order', $this->submit('WELCOME10'));
    }

    private function validateCoupon(string $email): bool
    {
        $quote = $this->quote('WELCOME10', $email);
        $address = $this->getMockBuilder(Address::class)->disableOriginalConstructor()->onlyMethods(['getQuote'])->getMock();
        $address->method('getQuote')->willReturn($quote);
        $rule = $this->getMockBuilder(Rule::class)->disableOriginalConstructor()
            ->onlyMethods(['setIsValidForAddress', 'getId'])->getMock();
        $rule->setData(['rule_id' => 5, 'uses_per_customer' => 1, 'coupon_type' => Rule::COUPON_TYPE_SPECIFIC]);
        $plugin = new UtilityPlugin($this->config(), $this->checker());
        return $plugin->afterCanProcessRule($this->createMock(Utility::class), true, $rule, $address);
    }

    private function submit(string $coupon): string
    {
        $plugin = new QuoteManagementPlugin($this->config(), $this->checker());
        return $plugin->aroundSubmit($this->createMock(QuoteManagement::class), static function () {
            return 'order';
        }, $this->quote($coupon, 'new@example.com'));
    }

    private function quote(string $coupon, string $email): Quote
    {
        $quote = $this->getMockBuilder(Quote::class)->disableOriginalConstructor()
            ->onlyMethods(['getId', 'getStoreId', 'getBillingAddress', 'isVirtual'])->getMock();
        $quote->method('getId')->willReturn(77);
        $quote->method('getStoreId')->willReturn(1);
        $quote->method('isVirtual')->willReturn(true);
        $quote->setData(['coupon_code' => $coupon, 'customer_email' => $email]);
        $quote->setOrigData('coupon_code', $coupon);
        return $quote;
    }

    private function config(): Config
    {
        $config = $this->createMock(Config::class);
        $config->method('isEnabled')->willReturn(true);
        $config->method('isMatchEmail')->willReturn(true);
        $config->method('isCheckAtOrder')->willReturn(true);
        $config->method('getMessage')->willReturn('refused');
        return $config;
    }

    private function checker(): LimitChecker
    {
        $usage = $this->createMock(Usage::class);
        $usage->method('findOrderIds')->willReturnCallback(static function ($ruleId, $column, $hash) {
            return $hash === hash('sha256', 'used@example.com') ? [100] : [];
        });
        $usage->method('countActiveOrders')->willReturnCallback('count');
        $cache = $this->createMock(CacheInterface::class);
        $cache->method('save')->willReturnCallback(function ($value, $key) {
            $this->cached[$key] = $value;
            return true;
        });
        $cache->method('load')->willReturnCallback(function ($key) {
            return $this->cached[$key] ?? false;
        });
        $cache->method('remove')->willReturnCallback(function ($key) {
            unset($this->cached[$key]);
            return true;
        });
        return new LimitChecker($this->config(), new Identity(), $usage, new NullLogger(), $cache);
    }
}
