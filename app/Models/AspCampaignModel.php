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

    public function orders(int $employeeId, int $refId = 46): array
    {
        $this->assertCampaignAccess($employeeId, $refId);
        $rows = $this->fetchAll(<<<'SQL'
            SELECT o.ID, o.CUST_ID, c.CUST_NAME, o.CUST_ID_ORDER,
                   NVL(p.PARTY_NAME, TO_CHAR(o.CUST_ID_ORDER)) AS ORDER_TO,
                   TO_CHAR(o.DAY_DATE, 'DD-Mon-YYYY') AS ORDER_DATE,
                   TO_CHAR(o.DAY_DATE, 'YYYY-MM-DD') AS ORDER_DATE_KEY,
                   o.TOT_POBAMT, o.PROCESS_FLAG, o.STATUS,
                   (SELECT COUNT(*) FROM SFM_CUST_POB_ORDERDOC d
                    WHERE d.ORDER_ID = o.ID AND d.DOC_TYPE = 'INV') AS INVOICE_COUNT
            FROM SFM_CUST_POB_ORDER o
            INNER JOIN SFM_CUSTOMER_INFO c ON c.ID = o.CUST_ID
            LEFT JOIN SFM_PARTY_MASTER p ON p.ID = o.CUST_ID_ORDER
            WHERE o.EMP_ID = :employee_id AND o.REF_ID = :ref_id
            ORDER BY o.DAY_DATE, o.ID
            SQL, ['employee_id' => $employeeId, 'ref_id' => $refId]);

        return array_map(static fn (array $row): array => [
            'order_id' => (int) $row['ID'],
            'customer_id' => (int) $row['CUST_ID'],
            'customer' => (string) $row['CUST_NAME'],
            'order_to' => (string) ($row['ORDER_TO'] ?? ''),
            'date' => (string) $row['ORDER_DATE'],
            'date_key' => (string) $row['ORDER_DATE_KEY'],
            'report_url' => 'https://teamsdl.in/mobapp/report.php?flag=S&id=' . (int) $row['ID'] . '&CUST_ID=' . rawurlencode(base64_encode((string) $row['CUST_ID'])) . '&directurl=1',
            'amount' => (float) ($row['TOT_POBAMT'] ?? 0),
            'process_flag' => (string) ($row['PROCESS_FLAG'] ?? ''),
            'status' => (string) ($row['STATUS'] ?? ''),
            'invoice_count' => (int) ($row['INVOICE_COUNT'] ?? 0),
        ], $rows);
    }

    public function order(int $employeeId, int $orderId, int $refId = 46): ?array
    {
        $this->assertCampaignAccess($employeeId, $refId);
        $order = $this->fetchOne(<<<'SQL'
            SELECT o.ID, o.CUST_ID, c.CUST_NAME, o.CUST_ID_ORDER,
                   NVL(p.PARTY_NAME, TO_CHAR(o.CUST_ID_ORDER)) AS ORDER_TO,
                   TO_CHAR(o.DAY_DATE, 'DD-Mon-YYYY') AS ORDER_DATE,
                   o.TOT_POBAMT, o.PROCESS_FLAG, o.STATUS, o.DOC_PATH
            FROM SFM_CUST_POB_ORDER o
            INNER JOIN SFM_CUSTOMER_INFO c ON c.ID = o.CUST_ID
            LEFT JOIN SFM_PARTY_MASTER p ON p.ID = o.CUST_ID_ORDER
            WHERE o.ID = :order_id AND o.EMP_ID = :employee_id AND o.REF_ID = :ref_id
            SQL, ['order_id' => $orderId, 'employee_id' => $employeeId, 'ref_id' => $refId]);
        if ($order === null) return null;

        $items = $this->fetchAll(<<<'SQL'
            SELECT d.ITEM_ID, i.DESCR, d.RATE, d.QTY, d.FREE_QTY, d.POBAMT
            FROM SFM_CUST_POB_ORDERDET d
            INNER JOIN SFM_ITEM_MASTER i ON i.ID = d.ITEM_ID
            WHERE d.ORDER_ID = :order_id
            ORDER BY i.DESCR
            SQL, ['order_id' => $orderId]);

        $documents = $this->fetchAll(<<<'SQL'
            SELECT d.DOC_TYPE, d.DOC_PATH
            FROM SFM_CUST_POB_ORDERDOC d
            WHERE d.ORDER_ID = :order_id
              AND d.DOC_PATH IS NOT NULL
            ORDER BY d.DOC_PATH
            SQL, ['order_id' => $orderId]);

        if (!empty($order['DOC_PATH'])) {
            array_unshift($documents, [
                'DOC_TYPE' => 'PRESCRIPTION',
                'DOC_PATH' => $order['DOC_PATH'],
            ]);
        }

        return [
            'order_id' => (int) $order['ID'],
            'customer_id' => (int) $order['CUST_ID'],
            'customer' => (string) $order['CUST_NAME'],
            'order_to' => (string) ($order['ORDER_TO'] ?? ''),
            'date' => (string) $order['ORDER_DATE'],
            'report_url' => 'https://teamsdl.in/mobapp/report.php?flag=S&id=' . (int) $order['ID'] . '&CUST_ID=' . rawurlencode(base64_encode((string) $order['CUST_ID'])) . '&directurl=1',
            'amount' => (float) ($order['TOT_POBAMT'] ?? 0),
            'process_flag' => (string) ($order['PROCESS_FLAG'] ?? ''),
            'status' => (string) ($order['STATUS'] ?? ''),
            'documents' => array_values(array_filter(array_map(static function (array $document): ?array {
                $path = trim((string) ($document['DOC_PATH'] ?? ''));
                if ($path === '') return null;
                return [
                    'type' => (string) ($document['DOC_TYPE'] ?? 'DOCUMENT'),
                    'path' => $path,
                    'url' => 'https://teamsdl.in/mobapp/download.php?doc_url=' . rawurlencode($path),
                ];
            }, $documents))),
            'items' => array_map(static fn (array $item): array => [
                'product_id' => (int) $item['ITEM_ID'],
                'name' => (string) $item['DESCR'],
                'rate' => (float) ($item['RATE'] ?? 0),
                'quantity' => (float) ($item['QTY'] ?? 0),
                'free_quantity' => (float) ($item['FREE_QTY'] ?? 0),
                'amount' => (float) ($item['POBAMT'] ?? 0),
            ], $items),
        ];
    }

    /**
     * Return the campaign exposed by the legacy mobile application for this employee.
     * Division 11 is the 1226 OVD division; all other campaign-enabled divisions use ASP.
     */
    public function access(int $employeeId): array
    {
        $divisions = ($this->employeeAuthModel ?? new EmployeeAuthModel($this->db))->getEmpDivisions($employeeId);
        $isOvd = in_array(11, array_map('intval', $divisions), true);

        return [
            'variant' => $isOvd ? 'ovd' : 'asp',
            'title' => $isOvd ? '1226 OVD' : 'ASP Sanjeevani',
            'ref_id' => $isOvd ? 47 : 46,
            'divisions' => array_values(array_map('intval', $divisions)),
        ];
    }

    public function options(int $employeeId, int $refId = 46): array
    {
        $this->assertCampaignAccess($employeeId, $refId);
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
              AND (:ref_id = 47 OR g.GRP_DESC = 'ASP') AND d.DIVSN_ID = :division_id
              AND TRUNC(SYSDATE) BETWEEN TRUNC(d.EFFEC_FROM) AND NVL(TRUNC(d.EFFEC_TO), DATE '3000-01-01')
              AND TRUNC(SYSDATE) BETWEEN TRUNC(r.EFFEC_FROM) AND NVL(TRUNC(r.EFFEC_TO), DATE '3000-01-01')
            ORDER BY i.DESCR
            SQL, ['division_id' => $divisionId, 'ref_id' => $refId]);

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

    public function save(int $employeeId, string $loginId, array $input, int $refId = 46): array
    {
        $this->assertCampaignAccess($employeeId, $refId);
        $customerId = $this->positiveId($input['customer_id'] ?? null, 'customer_id');
        $orderToId = $this->positiveId($input['order_to_id'] ?? null, 'order_to_id');
        $items = $input['items'] ?? null;
        if (!is_array($items) || $items === []) throw new InvalidArgumentException('At least one product is required.');
        $options = $this->options($employeeId, $refId);
        $products = [];
        foreach ($options['products'] as $product) $products[(int) $product['id']] = $product;
        $lines = [];
        foreach ($items as $item) {
            if (!is_array($item)) throw new InvalidArgumentException('Invalid product line.');
            $id = $this->positiveId($item['product_id'] ?? null, 'product_id');
            $qty = (float) ($item['quantity'] ?? 0);
            $freeQuantity = (float) ($item['free_quantity'] ?? 0);
            $validQuantity = $refId === 46
                ? in_array($qty, [50.0, 75.0, 100.0], true)
                : $qty > 0 && $freeQuantity >= 0;
            if (!isset($products[$id]) || !$validQuantity) {
                throw new InvalidArgumentException($refId === 46
                    ? 'ASP quantity must be 50, 75, or 100 only.'
                    : 'OVD quantity must be greater than zero.');
            }
            $lines[] = [$id, $qty, $refId === 46 ? $qty / 50 * 10 : $freeQuantity, (float) $products[$id]['rate'] * $qty];
        }
        $divisions = ($this->employeeAuthModel ?? new EmployeeAuthModel($this->db))->getEmpDivisions($employeeId);
        if ($divisions === []) throw new RuntimeException('No employee division is configured.');
        $geo = $this->employeeGeo($employeeId);
        $total = array_sum(array_map(static fn (array $line): float => $line[3], $lines));
        $orderId = (int) $this->executeReturning(<<<'SQL'
            INSERT INTO SFM_CUST_POB_ORDER
                (ID, EMP_ID, GEO_ID, DIVSN_ID, DAY_DATE, CUST_ID, CUST_ID_ORDER, TOT_POBAMT, REF_ID, CHG_ON, CHG_BY)
            VALUES (NULL, :employee_id, :geo_id, :division_id, TRUNC(SYSDATE), :customer_id, :order_to_id, :amount, :ref_id, SYSDATE, :login_id)
            RETURNING ID INTO :return_id
            SQL, [
                    'employee_id' => $employeeId, 'geo_id' => (int) $geo['GEO_ID'],
                'division_id' => $divisions[0], 'customer_id' => $customerId,
                    'order_to_id' => $orderToId, 'amount' => $total, 'ref_id' => $refId, 'login_id' => $loginId,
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

    private function assertCampaignAccess(int $employeeId, int $refId): void
    {
        $divisions = ($this->employeeAuthModel ?? new EmployeeAuthModel($this->db))->getEmpDivisions($employeeId);
        $hasOvdDivision = in_array(11, array_map('intval', $divisions), true);
        if ($refId === 47 && !$hasOvdDivision) {
            throw new InvalidArgumentException('OVD campaign access is not available for this employee.');
        }
        if ($refId === 46 && $hasOvdDivision) {
            throw new InvalidArgumentException('ASP campaign access is not available for this employee.');
        }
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
