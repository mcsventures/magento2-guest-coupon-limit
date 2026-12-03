<?php
declare(strict_types=1);

namespace Mconnect\GuestCouponLimit\Model\ResourceModel;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Sql\Expression;

/**
 * Database access for mconnect_guest_coupon_usage plus read-only lookups in salesrule and sales_order.
 * sales_order is read through the "sales" connection and never joined with our table.
 */
class Usage
{
    public const TABLE = 'mconnect_guest_coupon_usage';
    private const COUPON_TYPE_NO_COUPON = 1;
    private const STATE_CANCELED = 'canceled';

    /** @var ResourceConnection */
    private $resource;

    public function __construct(ResourceConnection $resource)
    {
        $this->resource = $resource;
    }

    private function connection(): AdapterInterface
    {
        return $this->resource->getConnection();
    }

    private function salesConnection(): AdapterInterface
    {
        return $this->resource->getConnection('sales');
    }

    private function table(): string
    {
        return $this->resource->getTableName(self::TABLE);
    }

    /**
     * Rules from the list that need a coupon, with their Uses per Customer value.
     *
     * @param int[] $ruleIds
     * @return array<int,int> rule_id => uses_per_customer
     */
    public function getCouponRules(array $ruleIds): array
    {
        $ruleIds = array_values(array_unique(array_filter(array_map('intval', $ruleIds))));
        if (!$ruleIds) {
            return [];
        }
        $connection = $this->connection();
        $select = $connection->select()
            ->distinct()
            ->from($this->resource->getTableName('salesrule'), ['rule_id', 'uses_per_customer'])
            ->where('rule_id IN (?)', $ruleIds)
            ->where('coupon_type <> ?', self::COUPON_TYPE_NO_COUPON);
        $result = [];
        foreach ($connection->fetchAll($select) as $row) {
            $id = (int)$row['rule_id'];
            $result[$id] = max($result[$id] ?? 0, (int)$row['uses_per_customer']);
        }
        return $result;
    }

    public function getRuleIdByCouponCode(string $code): ?int
    {
        $connection = $this->connection();
        $select = $connection->select()
            ->from($this->resource->getTableName('salesrule_coupon'), ['rule_id'])
            ->where('code = ?', $code)
            ->limit(1);
        $ruleId = $connection->fetchOne($select);
        return $ruleId !== false && $ruleId !== null ? (int)$ruleId : null;
    }

    /**
     * @return int[]
     */
    public function findOrderIds(int $ruleId, string $column, string $hash, int $limit = 200): array
    {
        if (!in_array($column, ['email_hash', 'email_norm_hash', 'address_hash'], true) || $hash === '') {
            return [];
        }
        $connection = $this->connection();
        $select = $connection->select()
            ->from($this->table(), ['order_id'])
            ->where('rule_id = ?', $ruleId)
            ->where($column . ' = ?', $hash)
            ->limit($limit);
        return array_map('intval', $connection->fetchCol($select));
    }

    /**
     * Number of orders from the list that still exist and are not canceled.
     *
     * @param int[] $orderIds
     */
    public function countActiveOrders(array $orderIds): int
    {
        $orderIds = array_values(array_unique(array_filter(array_map('intval', $orderIds))));
        if (!$orderIds) {
            return 0;
        }
        $connection = $this->salesConnection();
        $select = $connection->select()
            ->from($this->resource->getTableName('sales_order', 'sales'), [new Expression('COUNT(*)')])
            ->where('entity_id IN (?)', $orderIds)
            ->where('state IS NULL OR state <> ?', self::STATE_CANCELED);
        return (int)$connection->fetchOne($select);
    }

    /**
     * @param array<int,array<string,mixed>> $rows
     */
    public function insertRows(array $rows): int
    {
        if (!$rows) {
            return 0;
        }
        return (int)$this->connection()->insertOnDuplicate(
            $this->table(),
            $rows,
            ['coupon_code', 'email_hash', 'email_norm_hash', 'address_hash', 'is_guest']
        );
    }

    /**
     * Deletes rows older than the given UTC time, in batches. Returns rows deleted.
     */
    public function deleteOlderThan(string $beforeUtc, int $batchSize = 1000, int $maxBatches = 50): int
    {
        $connection = $this->connection();
        $deleted = 0;
        for ($i = 0; $i < $maxBatches; $i++) {
            $ids = $connection->fetchCol(
                $connection->select()
                    ->from($this->table(), ['usage_id'])
                    ->where('created_at < ?', $beforeUtc)
                    ->order('usage_id ASC')
                    ->limit($batchSize)
            );
            if (!$ids) {
                break;
            }
            $deleted += (int)$connection->delete($this->table(), ['usage_id IN (?)' => $ids]);
            if (count($ids) < $batchSize) {
                break;
            }
        }
        return $deleted;
    }

    /**
     * Orders with applied cart price rules, for the backfill command.
     *
     * @return array<int,array<string,mixed>>
     */
    public function fetchOrdersForBackfill(int $afterEntityId, string $sinceUtc, int $limit): array
    {
        $connection = $this->salesConnection();
        $select = $connection->select()
            ->from(
                $this->resource->getTableName('sales_order', 'sales'),
                ['entity_id', 'coupon_code', 'applied_rule_ids', 'customer_email', 'customer_is_guest', 'is_virtual', 'created_at']
            )
            ->where('entity_id > ?', $afterEntityId)
            ->where('created_at >= ?', $sinceUtc)
            ->where('applied_rule_ids IS NOT NULL')
            ->where("applied_rule_ids <> ''")
            ->order('entity_id ASC')
            ->limit($limit);
        return $connection->fetchAll($select);
    }

    /**
     * Shipping and billing addresses for a set of orders.
     *
     * @param int[] $orderIds
     * @return array<int,array<string,array<string,mixed>>> parent_id => address_type => row
     */
    public function fetchOrderAddresses(array $orderIds): array
    {
        if (!$orderIds) {
            return [];
        }
        $connection = $this->salesConnection();
        $select = $connection->select()
            ->from(
                $this->resource->getTableName('sales_order_address', 'sales'),
                ['parent_id', 'address_type', 'street', 'postcode', 'country_id']
            )
            ->where('parent_id IN (?)', array_map('intval', $orderIds));
        $result = [];
        foreach ($connection->fetchAll($select) as $row) {
            $result[(int)$row['parent_id']][(string)$row['address_type']] = $row;
        }
        return $result;
    }

    public function countRows(): int
    {
        $connection = $this->connection();
        return (int)$connection->fetchOne(
            $connection->select()->from($this->table(), [new Expression('COUNT(*)')])
        );
    }
}
