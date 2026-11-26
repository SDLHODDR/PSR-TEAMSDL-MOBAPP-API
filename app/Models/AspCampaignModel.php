<?php

declare(strict_types=1);

namespace App\Models;

use InvalidArgumentException;
use RuntimeException;
use SDL\Framework\Database;
use SDL\Framework\Model;

final class AspCampaignModel extends Model
{
    public function __construct(
        Database $db,
        private readonly ?EmployeeAuthModel $employeeAuthModel = null
    ) {
        parent::__construct($db);
    }

    public function orders(int $employeeId): array
    {
        $rows = $this->fetchAll(<<<'SQL'
            SELECT o.ID, o.CUST_ID, c.CUST_NAME, o.CUST_ID_ORDER,
                   NVL(p.PARTY_NAME, TO_CHAR(o.CUST_ID_ORDER)) AS ORDER_TO,
                   o.DAY_DATE, o.TOT_POBAMT, o.PROCESS_FLAG, o.STATUS,
                   (SELECT COUNT(*) FROM SFM_CUST_POB_ORDERDOC d
                    WHERE d.ORDER_ID = o.ID AND d.DOC_TYPE = 'INV') AS INVOICE_COUNT
            FROM SFM_CUST_POB_ORDER o
            INNER JOIN SFM_CUSTOMER_INFO c ON c.ID = o.CUST_ID
            LEFT JOIN SFM_PARTY_MASTER p ON p.ID = o.CUST_ID_ORDER
            WHERE o.EMP_ID = :employee_id AND o.REF_ID = 46
            ORDER BY o.DAY_DATE, o.ID
            SQL, ['employee_id' => $employeeId]);

        return array_map(static fn (array $row): array => [
            'order_id' => (int) $row['ID'],
            'customer_id' => (int) $row['CUST_ID'],
            'customer' => (string) $row['CUST_NAME'],
            'order_to' => (string) ($row['ORDER_TO'] ?? ''),
            'date' => (string) $row['DAY_DATE'],
            'amount' => (float) ($row['TOT_POBAMT'] ?? 0),
            'process_flag' => (string) ($row['PROCESS_FLAG'] ?? ''),
            'status' => (string) ($row['STATUS'] ?? ''),
            'invoice_count' => (int) ($row['INVOICE_COUNT'] ?? 0),
        ], $rows);
    }

    public function options(int $employeeId): array
    {
        $divisions = ($this->employeeAuthModel ?? new EmployeeAuthModel($this->db))->getEmpDivisions($employeeId);
        if ($divisions === []) {
            throw new RuntimeException('No employee division is configured.');
        }
        $divisionId = $divisions[0];
        $geo = $this->employeeGeo($employeeId);
        $customers = $this->fetchAll(<<<'SQL'
            SELECT DISTINCT c.ID, c.CUST_NAME
            FROM SFM_ROUTE_PLANS_DET d
            INNER JOIN SFM_ROUTE_PLANS r ON r.ID = d.ROUTE_ID
            INNER JOIN SFM_CUSTOMER_INFO c ON c.ID = d.CUST_ID
            WHERE r.HQ_ID = :geo_id AND r.DIVSN_ID = :division_id
              AND d.STATUS = 'A' AND r.STATUS = 'A'
              AND TRUNC(SYSDATE) BETWEEN TRUNC(d.EFFEC_FROM)
                  AND NVL(TRUNC(d.EFFEC_TO), DATE '3000-01-01')
            ORDER BY c.CUST_NAME
            SQL, ['geo_id' => $geo['GEO_ID'], 'division_id' => $divisionId]);
        $orderTo = $this->fetchAll(<<<'SQL'
            SELECT DISTINCT p.ID, p.PARTY_NAME
            FROM SFM_PARTY_HQ_DIVISION d
            INNER JOIN SFM_PARTY_MASTER p ON p.ID = d.PARTY_ID
            WHERE d.DIVSN_ID = :division_id AND d.KYC_FLAG = 'Y'
              AND p.PARTY_FLAG NOT IN ('OS', 'SS')
              AND TRUNC(SYSDATE) BETWEEN TRUNC(d.EFFEC_FROM)
                  AND NVL(TRUNC(d.EFFEC_TO), DATE '3000-01-01')
            ORDER BY p.PARTY_NAME
            SQL, ['division_id' => $divisionId]);
        $products = $this->fetchAll(<<<'SQL'
            SELECT DISTINCT i.ID, i.DESCR, g.GRP_DESC, r.RATE
            FROM SFM_ITEM_MASTER i
            INNER JOIN SFM_ITEM_DIVISIONS d ON d.ITEM_ID = i.ID
            INNER JOIN SFM_ITEM_RATES r ON r.ITEM_ID = i.ID AND r.DIVSN_ID = d.DIVSN_ID
            INNER JOIN SFM_ITEM_GROUP_MAP m ON m.ITEM_ID = i.ID
            INNER JOIN SFM_ITEM_GROUPS g ON g.GRP_ID = m.GRP_ID
            WHERE i.ITEM_TYPE = 'Sellable Product' AND i.STATUS = 'A'
              AND g.GRP_DESC = 'ASP' AND d.DIVSN_ID = :division_id
              AND TRUNC(SYSDATE) BETWEEN TRUNC(d.EFFEC_FROM) AND NVL(TRUNC(d.EFFEC_TO), DATE '3000-01-01')
              AND TRUNC(SYSDATE) BETWEEN TRUNC(r.EFFEC_FROM) AND NVL(TRUNC(r.EFFEC_TO), DATE '3000-01-01')
            ORDER BY i.DESCR
            SQL, ['division_id' => $divisionId]);

        return [
            'customers' => array_map(static fn (array $row): array => [
                'id' => (int) $row['ID'], 'name' => (string) $row['CUST_NAME'],
            ], $customers),
            'order_to' => array_map(static fn (array $row): array => [
                'id' => (int) $row['ID'], 'name' => (string) $row['PARTY_NAME'],
            ], $orderTo),
            'products' => array_map(static fn (array $row): array => [
                'id' => (int) $row['ID'], 'name' => (string) $row['DESCR'],
                'category' => (string) $row['GRP_DESC'], 'rate' => (float) $row['RATE'],
            ], $products),
        ];
    }

    public function save(int $employeeId, string $loginId, array $input): array
    {
        $customerId = $this->positiveId($input['customer_id'] ?? null, 'customer_id');
        $orderToId = $this->positiveId($input['order_to_id'] ?? null, 'order_to_id');
        $items = $input['items'] ?? null;
        if (!is_array($items) || $items === []) throw new InvalidArgumentException('At least one product is required.');
        $options = $this->options($employeeId);
        $products = [];
        foreach ($options['products'] as $product) $products[(int) $product['id']] = $product;
        $lines = [];
        foreach ($items as $item) {
            if (!is_array($item)) throw new InvalidArgumentException('Invalid product line.');
            $id = $this->positiveId($item['product_id'] ?? null, 'product_id');
            $qty = (float) ($item['quantity'] ?? 0);
            if (!isset($products[$id]) || $qty <= 0 || fmod($qty, 50.0) !== 0.0) {
                throw new InvalidArgumentException('ASP quantity must be a positive multiple of 50.');
            }
            $lines[] = [$id, $qty, $qty / 50 * 10, (float) $products[$id]['rate'] * $qty];
        }
        $divisions = ($this->employeeAuthModel ?? new EmployeeAuthModel($this->db))->getEmpDivisions($employeeId);
        if ($divisions === []) throw new RuntimeException('No employee division is configured.');
        $geo = $this->employeeGeo($employeeId);
        $total = array_sum(array_map(static fn (array $line): float => $line[3], $lines));
        $orderId = (int) $this->executeReturning(<<<'SQL'
            INSERT INTO SFM_CUST_POB_ORDER
                (ID, EMP_ID, GEO_ID, DIVSN_ID, DAY_DATE, CUST_ID, CUST_ID_ORDER, TOT_POBAMT, REF_ID, CHG_ON, CHG_BY)
            VALUES (NULL, :employee_id, :geo_id, :division_id, TRUNC(SYSDATE), :customer_id, :order_to_id, :amount, 46, SYSDATE, :login_id)
            RETURNING ID INTO :return_id
            SQL, [
                'employee_id' => $employeeId, 'geo_id' => (int) $geo['GEO_ID'],
                'division_id' => $divisions[0], 'customer_id' => $customerId,
                'order_to_id' => $orderToId, 'amount' => $total, 'login_id' => $loginId,
            ], ':return_id');
        foreach ($lines as [$id, $qty, $free, $amount]) {
            $this->execute(<<<'SQL'
                INSERT INTO SFM_CUST_POB_ORDERDET
                    (ID, ORDER_ID, ITEM_ID, QTY, RATE, FREE_QTY, POBAMT, CHG_ON, CHG_BY)
                VALUES (NULL, :order_id, :item_id, :qty, :rate, :free_qty, :amount, SYSDATE, :login_id)
                SQL, [
                    'order_id' => $orderId, 'item_id' => $id, 'qty' => $qty,
                    'rate' => $amount / $qty, 'free_qty' => $free, 'amount' => $amount, 'login_id' => $loginId,
                ]);
        }
        return ['order_id' => $orderId, 'amount' => $total];
    }

    private function positiveId(mixed $value, string $field): int
    {
        $id = filter_var($value, FILTER_VALIDATE_INT);
        if ($id === false || $id <= 0) throw new InvalidArgumentException($field . ' must be a positive integer.');
        return $id;
    }

    private function employeeGeo(int $employeeId): array
    {
        $geo = $this->fetchOne(<<<'SQL'
            SELECT GEO_ID FROM (
                SELECT g.GEO_ID
                FROM TABLE(GEOEMP.LIST_DOWN(:employee_id, NULL, TRUNC(SYSDATE))) g
                WHERE g.EMP_ID = :employee_id
            ) WHERE ROWNUM = 1
            SQL, ['employee_id' => $employeeId]);
        if ($geo === null || empty($geo['GEO_ID'])) {
            throw new RuntimeException('No active geography is configured for this employee.');
        }
        return $geo;
    }
}
