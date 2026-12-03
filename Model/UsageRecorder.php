<?php
declare(strict_types=1);

namespace Mconnect\GuestCouponLimit\Model;

use Magento\Sales\Model\Order;
use Mconnect\GuestCouponLimit\Model\ResourceModel\Usage as UsageResource;

/**
 * Writes one mconnect_guest_coupon_usage row per order and coupon rule.
 */
class UsageRecorder
{
    /** @var Identity */
    private $identity;

    /** @var LimitChecker */
    private $checker;

    /** @var UsageResource */
    private $usage;

    public function __construct(
        Identity $identity,
        LimitChecker $checker,
        UsageResource $usage
    ) {
        $this->identity = $identity;
        $this->checker = $checker;
        $this->usage = $usage;
    }

    public function recordOrder(Order $order): int
    {
        $orderId = (int)$order->getId();
        $ruleIds = (string)$order->getAppliedRuleIds();
        if ($orderId <= 0 || $ruleIds === '') {
            return 0;
        }
        $rules = $this->usage->getCouponRules(explode(',', $ruleIds));
        if (!$rules) {
            return 0;
        }
        list($email, $addressHash) = $this->checker->orderIdentity($order);
        $rows = $this->buildRows(
            array_keys($rules),
            $orderId,
            $order->getCouponCode(),
            $email,
            $addressHash,
            !$order->getCustomerId() || (int)$order->getCustomerIsGuest() === 1,
            null
        );
        return $this->usage->insertRows($rows);
    }

    /**
     * Backfill from existing orders. Returns [orders scanned, rows written, last entity_id].
     *
     * @return int[]
     */
    public function backfillBatch(int $afterEntityId, string $sinceUtc, int $batchSize, array &$ruleCache): array
    {
        $orders = $this->usage->fetchOrdersForBackfill($afterEntityId, $sinceUtc, $batchSize);
        if (!$orders) {
            return [0, 0, $afterEntityId];
        }
        $orderIds = [];
        $unknown = [];
        foreach ($orders as $row) {
            $orderIds[] = (int)$row['entity_id'];
            foreach (explode(',', (string)$row['applied_rule_ids']) as $id) {
                $id = (int)$id;
                if ($id > 0 && !array_key_exists($id, $ruleCache)) {
                    $unknown[$id] = $id;
                }
            }
        }
        if ($unknown) {
            $found = $this->usage->getCouponRules(array_values($unknown));
            foreach ($unknown as $id) {
                $ruleCache[$id] = isset($found[$id]);
            }
        }
        $addresses = $this->usage->fetchOrderAddresses($orderIds);
        $rows = [];
        $lastId = $afterEntityId;
        foreach ($orders as $row) {
            $orderId = (int)$row['entity_id'];
            $lastId = max($lastId, $orderId);
            $couponRules = [];
            foreach (explode(',', (string)$row['applied_rule_ids']) as $id) {
                $id = (int)$id;
                if ($id > 0 && !empty($ruleCache[$id])) {
                    $couponRules[] = $id;
                }
            }
            if (!$couponRules) {
                continue;
            }
            $address = null;
            if (empty($row['is_virtual']) && isset($addresses[$orderId]['shipping'])) {
                $address = $addresses[$orderId]['shipping'];
            } elseif (isset($addresses[$orderId]['billing'])) {
                $address = $addresses[$orderId]['billing'];
            }
            $addressHash = $address
                ? $this->identity->addressHash((string)$address['street'], $address['postcode'], $address['country_id'])
                : null;
            $rows = array_merge($rows, $this->buildRows(
                $couponRules,
                $orderId,
                $row['coupon_code'],
                (string)$row['customer_email'],
                $addressHash,
                (int)$row['customer_is_guest'] === 1,
                (string)$row['created_at']
            ));
        }
        $written = $this->usage->insertRows($rows);
        return [count($orders), $written, $lastId];
    }

    /**
     * @param int[] $ruleIds
     * @return array<int,array<string,mixed>>
     */
    private function buildRows(
        array $ruleIds,
        int $orderId,
        ?string $couponCode,
        string $email,
        ?string $addressHash,
        bool $isGuest,
        ?string $createdAt
    ): array {
        $emailHash = $this->identity->emailHash($email);
        $normHash = $this->identity->normalizedEmailHash($email);
        if ($emailHash === '' && $addressHash === null) {
            return [];
        }
        $rows = [];
        foreach ($ruleIds as $ruleId) {
            $row = [
                'rule_id' => (int)$ruleId,
                'order_id' => $orderId,
                'coupon_code' => $couponCode !== null && $couponCode !== '' ? substr($couponCode, 0, 255) : null,
                'email_hash' => $emailHash,
                'email_norm_hash' => $normHash,
                'address_hash' => $addressHash,
                'is_guest' => $isGuest ? 1 : 0,
            ];
            if ($createdAt !== null && $createdAt !== '') {
                $row['created_at'] = $createdAt;
            } else {
                $row['created_at'] = gmdate('Y-m-d H:i:s');
            }
            $rows[] = $row;
        }
        return $rows;
    }
}
