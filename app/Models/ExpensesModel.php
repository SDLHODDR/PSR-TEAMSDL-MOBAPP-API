<?php

declare(strict_types=1);

namespace App\Models;

use InvalidArgumentException;
use SDL\Framework\Database;
use SDL\Framework\Model;

final class ExpensesModel extends Model
{
    public function __construct(Database $db)
    {
        parent::__construct($db);
    }

    public function currentAndLastThreeMonths(int $employeeId): array
    {
        $rows = $this->fetchAll(<<<'SQL'
            WITH periods AS (
                SELECT ADD_MONTHS(TRUNC(SYSDATE, 'MM'), 1 - LEVEL) AS MONTH_START
                FROM DUAL
                CONNECT BY LEVEL <= 4
            ),
            expense_headers AS (
                SELECT h.ID AS EXPENSE_ID,
                       h.STATUS,
                       TRUNC(h.ASON_DATE, 'MM') AS MONTH_START,
                       ROW_NUMBER() OVER (
                           PARTITION BY TRUNC(h.ASON_DATE, 'MM')
                           ORDER BY h.ASON_DATE DESC, h.ID DESC
                       ) AS PERIOD_RANK
                FROM SFM_MONTHLY_EXPENSE h
                WHERE h.EMP_ID = :employee_id
                  AND h.ASON_DATE >= ADD_MONTHS(TRUNC(SYSDATE, 'MM'), -3)
                  AND h.ASON_DATE < ADD_MONTHS(TRUNC(SYSDATE, 'MM'), 1)
            ),
            monthly_items AS (
                SELECT h.MONTH_START,
                       TRIM(d.ALLOW_NAME) AS ITEM_TYPE,
                       SUM(NVL(d.EXP_AMT, 0)) AS ITEM_AMOUNT,
                       CAST(NULL AS VARCHAR2(4000)) AS ITEM_REMARK,
                       CAST(NULL AS NUMBER) AS ITEM_EXPENSE_ID,
                       CAST(NULL AS DATE) AS ITEM_DATE,
                       1 AS ITEM_SOURCE,
                       MIN(d.ID) AS ITEM_ID
                FROM expense_headers h
                INNER JOIN SFM_MONTHLY_EXPENSE_DET d
                    ON d.EXPENSE_ID = h.EXPENSE_ID
                WHERE h.PERIOD_RANK = 1
                  AND d.ALLOW_NAME IS NOT NULL
                GROUP BY h.MONTH_START, TRIM(d.ALLOW_NAME)
            ),
            daily_items AS (
                SELECT TRUNC(a.ASON_DATE, 'MM') AS MONTH_START,
                       TRIM(e.EXP_DESC) AS ITEM_TYPE,
                       NVL(a.EXP_AMT, 0) AS ITEM_AMOUNT,
                       a.REMARK AS ITEM_REMARK,
                       a.EXP_ID AS ITEM_EXPENSE_ID,
                       TRUNC(a.ASON_DATE) AS ITEM_DATE,
                       2 AS ITEM_SOURCE,
                       a.ID AS ITEM_ID
                FROM SFM_DAILY_EXPENSE a
                INNER JOIN SFM_EXPENSE e ON e.EXP_ID = a.EXP_ID
                WHERE a.EMP_ID = :daily_employee_id
                  AND a.ASON_DATE >= ADD_MONTHS(TRUNC(SYSDATE, 'MM'), -3)
                  AND a.ASON_DATE < ADD_MONTHS(TRUNC(SYSDATE, 'MM'), 1)
            ),
            expense_items AS (
                SELECT MONTH_START, ITEM_TYPE, ITEM_AMOUNT, ITEM_REMARK, ITEM_EXPENSE_ID, ITEM_DATE,
                       ITEM_SOURCE, ITEM_ID
                FROM monthly_items
                UNION ALL
                SELECT MONTH_START, ITEM_TYPE, ITEM_AMOUNT, ITEM_REMARK, ITEM_EXPENSE_ID, ITEM_DATE,
                       ITEM_SOURCE, ITEM_ID
                FROM daily_items
            )
            SELECT TO_CHAR(p.MONTH_START, 'YYYY-MM') AS MONTH,
                   TO_CHAR(
                       p.MONTH_START,
                       'Mon-YYYY',
                       'NLS_DATE_LANGUAGE=English'
                   ) AS MONTH_LABEL,
                   CASE
                       WHEN p.MONTH_START = TRUNC(SYSDATE, 'MM') THEN 1
                       ELSE 0
                   END AS IS_CURRENT,
                   h.EXPENSE_ID,
                   h.STATUS AS STATUS_CODE,
                   i.ITEM_TYPE,
                   i.ITEM_AMOUNT,
                   i.ITEM_REMARK,
                   i.ITEM_EXPENSE_ID,
                   i.ITEM_DATE,
                   i.ITEM_SOURCE,
                   i.ITEM_ID
            FROM periods p
            LEFT JOIN expense_headers h
                ON h.MONTH_START = p.MONTH_START
               AND h.PERIOD_RANK = 1
            LEFT JOIN expense_items i ON i.MONTH_START = p.MONTH_START
            ORDER BY p.MONTH_START DESC, i.ITEM_SOURCE, i.ITEM_ID
            SQL, [
                'employee_id' => $employeeId,
                'daily_employee_id' => $employeeId,
            ]);

        $months = [];
        foreach ($rows as $row) {
            $month = (string) $row['MONTH'];
            if (!isset($months[$month])) {
                $statusCode = $row['STATUS_CODE'] === null
                    ? null
                    : strtoupper(trim((string) $row['STATUS_CODE']));
                $months[$month] = [
                    'month' => $month,
                    'label' => (string) $row['MONTH_LABEL'],
                    'is_current' => (int) $row['IS_CURRENT'] === 1,
                    'monthly_expense_id' => $row['EXPENSE_ID'] === null ? null : (int) $row['EXPENSE_ID'],
                    'status' => $this->status($statusCode),
                    'status_code' => $statusCode,
                    'total' => 0.0,
                    'items' => [],
                    'available_dates' => [],
                ];
            }

            $type = trim((string) ($row['ITEM_TYPE'] ?? ''));
            if ($type === '') {
                continue;
            }

            $amount = (float) ($row['ITEM_AMOUNT'] ?? 0);
            $months[$month]['items'][] = [
                'id' => $row['ITEM_ID'] === null ? null : (int) $row['ITEM_ID'],
                'expense_id' => $row['ITEM_EXPENSE_ID'] === null ? null : (string) $row['ITEM_EXPENSE_ID'],
                'type' => $type,
                'amount' => $amount,
                'remark' => (string) ($row['ITEM_REMARK'] ?? ''),
                'date' => $row['ITEM_DATE'] === null ? null : date('Y-m-d', strtotime((string) $row['ITEM_DATE'])),
                'source' => (int) $row['ITEM_SOURCE'] === 2 ? 'daily' : 'monthly',
            ];
            $months[$month]['total'] += $amount;
        }

        foreach ($months as &$monthData) {
            $start = new \DateTimeImmutable($monthData['month'] . '-01');
            $end = $start->modify('last day of this month');
            $firstSelectable = $monthData['is_current'] ? $start : $end->modify('-6 days');
            $usedDates = [];
            foreach ($monthData['items'] as $item) {
                if ($item['source'] === 'daily' && $item['date']) $usedDates[$item['date']] = true;
            }
            for ($date = $firstSelectable; $date <= $end; $date = $date->modify('+1 day')) {
                $dateKey = $date->format('Y-m-d');
                if (!isset($usedDates[$dateKey]) && ($monthData['is_current'] ? $dateKey <= date('Y-m-d') : true)) {
                    $monthData['available_dates'][] = $dateKey;
                }
            }
        }
        unset($monthData);

        return [
            'months' => array_values($months),
            'expense_types' => $this->expenseTypes(),
        ];
    }

    public function saveDaily(int $employeeId, string $loginId, array $input): array
    {
        $dailyExpenseInput = $input['daily_expense_id'] ?? $input['id'] ?? null;
        $dailyExpenseId = $dailyExpenseInput === null || $dailyExpenseInput === ''
            ? null
            : filter_var($dailyExpenseInput, FILTER_VALIDATE_INT);
        $expenseId = trim((string) ($input['expense_id'] ?? ''));
        $amount = $input['amount'] ?? null;
        $remark = trim((string) ($input['remark'] ?? ''));
        $asonDate = trim((string) ($input['ason_date'] ?? $input['date'] ?? ''));
        $isUpdate = $dailyExpenseId !== null;
        if ($dailyExpenseId === false || ($dailyExpenseId !== null && $dailyExpenseId <= 0)) throw new InvalidArgumentException('daily_expense_id must be a positive integer.');
        if ($expenseId === '') throw new InvalidArgumentException('expense_id is required.');
        if ($asonDate === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $asonDate)) throw new InvalidArgumentException('ason_date must be a valid date in YYYY-MM-DD format.');
        if (!is_numeric($amount) || (float) $amount <= 0) throw new InvalidArgumentException('amount must be greater than zero.');
        if (strlen($remark) > 99) throw new InvalidArgumentException('remark must be no longer than 99 characters.');

        $expense = $this->fetchOne(
            'SELECT EXP_ID, EXP_DESC FROM SFM_EXPENSE WHERE EXP_ID = :expense_id AND STATUS = \'A\'',
            ['expense_id' => $expenseId]
        );
        if ($expense === null) throw new InvalidArgumentException('The selected expense is not available.');

        $manager = $this->fetchOne(<<<'SQL'
            SELECT MANAGER_ID
            FROM (
                SELECT MANAGER_ID
                FROM SFM_EMP_MGR
                WHERE EMP_ID = :employee_id
                AND TRUNC(SYSDATE) BETWEEN EFFEC_FROM
                    AND NVL(EFFEC_TO, TO_DATE('01-Jan-3000', 'DD-Mon-YYYY'))
                ORDER BY EFFEC_FROM DESC
            )
            WHERE ROWNUM = 1
            SQL, ['employee_id' => $employeeId]);
        if ($manager === null || empty($manager['MANAGER_ID'])) throw new InvalidArgumentException('No active manager is configured for this employee.');

        $employee = $this->fetchOne(
            "SELECT TRIM(FNAME || ' ' || LNAME) AS EMP_NAME FROM SFM_EMPLOYEE_INFO WHERE ID = :employee_id AND STATUS = 'A'",
            ['employee_id' => $employeeId]
        );
        if ($employee === null || trim((string) $employee['EMP_NAME']) === '') throw new InvalidArgumentException('The employee name could not be loaded for the authorization task.');

        return $this->transaction(function () use ($dailyExpenseId, $isUpdate, $employeeId, $loginId, $expenseId, $amount, $remark, $asonDate, $manager, $employee): array {
            if ($dailyExpenseId !== null) {
                $existing = $this->fetchOne(
                    'SELECT ID FROM SFM_DAILY_EXPENSE WHERE ID = :id AND EMP_ID = :employee_id FOR UPDATE',
                    ['id' => $dailyExpenseId, 'employee_id' => $employeeId]
                );
                if ($existing === null) throw new InvalidArgumentException('The daily expense was not found.');

                $this->execute(<<<'SQL'
                    UPDATE SFM_DAILY_EXPENSE
                    SET EXP_ID = :expense_id,
                        EXP_AMT = :amount,
                        ASON_DATE = TO_DATE(:ason_date, 'YYYY-MM-DD'),
                        STATUS = 'N',
                        REMARK = :remark,
                        CHG_ON = SYSDATE,
                        CHG_BY = :login_id
                    WHERE ID = :id
                      AND EMP_ID = :employee_id
                    SQL, [
                        'expense_id' => $expenseId,
                        'amount' => (float) $amount,
                        'ason_date' => $asonDate,
                        'remark' => $remark,
                        'login_id' => $loginId,
                        'id' => $dailyExpenseId,
                        'employee_id' => $employeeId,
                    ]);
            } else {
                $dailyExpenseId = (int) $this->executeReturning(<<<'SQL'
                INSERT INTO SFM_DAILY_EXPENSE (
                    ID, EMP_ID, ASON_DATE, EXP_ID, EXP_AMT, STATUS,
                    TASK_ID, AUTH_ON, AUTH_BY, REMARK, CHG_ON, CHG_BY
                ) VALUES (
                    NULL, :employee_id, TO_DATE(:ason_date, 'YYYY-MM-DD'), :expense_id, :amount, 'N',
                    NULL, NULL, NULL, :remark, SYSDATE, :login_id
                )
                RETURNING ID INTO :return_id
                SQL, [
                    'employee_id' => $employeeId,
                    'expense_id' => $expenseId,
                    'amount' => (float) $amount,
                    'ason_date' => $asonDate,
                    'remark' => $remark,
                    'login_id' => $loginId,
                ], ':return_id');
            }

            $taskId = $this->createTask(
                'DailyExpAuth',
                (int) $dailyExpenseId,
                'Daily Expense Authorisation for ' . trim((string) $employee['EMP_NAME']),
                $employeeId,
                (int) $manager['MANAGER_ID'],
                'O'
            );

            return [
                'daily_expense_id' => $dailyExpenseId,
                'task_id' => $taskId,
                'status_code' => 'N',
                'status' => 'submitted',
                'updated' => $isUpdate,
            ];
        });
    }

    private function createTask(
        string $taskGroup,
        int $transactionId,
        string $transactionDescription,
        int $employeeId,
        int $employeeIdFor,
        string $status
    ): int {
        $existing = $this->fetchOne(<<<'SQL'
            SELECT ID
            FROM (
                SELECT ID
                FROM SFM_USER_TASKS
                WHERE TASK_GROUP = :task_group
                AND TRAN_ID = :transaction_id
                AND EMP_ID = :employee_id
                AND STATUS = :status
                AND EMP_ID_FOR = :employee_id_for
            )
            WHERE ROWNUM = 1
            SQL, [
                    'task_group' => $taskGroup,
                    'transaction_id' => $transactionId,
                    'employee_id' => $employeeId,
                    'status' => $status,
                    'employee_id_for' => $employeeIdFor,
        ]);
        if ($existing !== null && !empty($existing['ID'])) {
            return (int) $existing['ID'];
        }

        return (int) $this->executeReturning(<<<'SQL'
            INSERT INTO SFM_USER_TASKS (
                ID, TASK_DATE, EXPIRY_DATE, TASK_GROUP, TRAN_ID, TRAN_DESC,
                EMP_ID, EMP_ID_FOR, STATUS, AUTH_ON, AUTH_BY, REMARKS
            ) VALUES (
                NULL, SYSDATE, SYSDATE + 2, :task_group, :transaction_id,
                :description, :employee_id, :employee_id_for, :status, NULL, NULL, NULL
            )
            RETURNING ID INTO :return_id
            SQL, [
                'task_group' => $taskGroup,
                'transaction_id' => $transactionId,
                'description' => $transactionDescription,
                'employee_id' => $employeeId,
                'employee_id_for' => $employeeIdFor,
                'status' => $status,
            ], ':return_id');
    }

    public function sendMonthlyAuthorization(int $employeeId, string $loginId, array $input): array
    {
        $monthlyExpenseId = filter_var($input['monthly_expense_id'] ?? null, FILTER_VALIDATE_INT);
        $month = trim((string) ($input['month'] ?? ''));
        if ($monthlyExpenseId === false || $monthlyExpenseId <= 0) throw new InvalidArgumentException('monthly_expense_id must be a positive integer.');
        if (!preg_match('/^\d{4}-\d{2}$/', $month)) throw new InvalidArgumentException('month must use YYYY-MM format.');

        $pending = $this->fetchOne(<<<'SQL'
            SELECT COUNT(1) AS CNT
            FROM SFM_DAILY_EXPENSE
            WHERE EMP_ID = :employee_id
              AND ASON_DATE >= TO_DATE(:month, 'YYYY-MM')
              AND ASON_DATE < ADD_MONTHS(TO_DATE(:month, 'YYYY-MM'), 1)
              AND STATUS = 'N'
            SQL, ['employee_id' => $employeeId, 'month' => $month]);
        if ((int) ($pending['CNT'] ?? 0) !== 0) throw new InvalidArgumentException('Authorize all daily expenses before submitting the month.');

        $manager = $this->fetchOne(<<<'SQL'
            SELECT MANAGER_ID
            FROM (
                SELECT MANAGER_ID
                FROM SFM_EMP_MGR
                WHERE EMP_ID = :employee_id
                AND TRUNC(SYSDATE) BETWEEN EFFEC_FROM
                    AND NVL(EFFEC_TO, TO_DATE('01-Jan-3000', 'DD-Mon-YYYY'))
                ORDER BY EFFEC_FROM DESC
            )
            WHERE ROWNUM = 1
            SQL, ['employee_id' => $employeeId]);
        if ($manager === null || empty($manager['MANAGER_ID'])) throw new InvalidArgumentException('No active manager is configured for this employee.');

        $employee = $this->fetchOne(
            "SELECT TRIM(FNAME || ' ' || LNAME) AS EMP_NAME FROM SFM_EMPLOYEE_INFO WHERE ID = :employee_id AND STATUS = 'A'",
            ['employee_id' => $employeeId]
        );
        if ($employee === null || trim((string) $employee['EMP_NAME']) === '') throw new InvalidArgumentException('The employee name could not be loaded for the authorization task.');

        return $this->transaction(function () use ($employeeId, $loginId, $monthlyExpenseId, $employee, $manager): array {
            $header = $this->fetchOne('SELECT ID, STATUS FROM SFM_MONTHLY_EXPENSE WHERE ID = :id AND EMP_ID = :employee_id FOR UPDATE', ['id' => $monthlyExpenseId, 'employee_id' => $employeeId]);
            if ($header === null) throw new InvalidArgumentException('The monthly expense was not found.');
            if ((string) $header['STATUS'] === 'A') throw new InvalidArgumentException('This monthly expense is already authorized.');

            $taskId = (int) $this->executeReturning(<<<'SQL'
                INSERT INTO SFM_USER_TASKS (
                    ID, TASK_DATE, EXPIRY_DATE, TASK_GROUP, TRAN_ID, TRAN_DESC,
                    EMP_ID, EMP_ID_FOR, STATUS, AUTH_ON, AUTH_BY, REMARKS
                ) VALUES (
                    NULL, SYSDATE, SYSDATE + 2, 'MonthlyExpAuth', :expense_id,
                    :description, :employee_id, :manager_id, 'O', NULL, NULL, NULL
                )
                RETURNING ID INTO :return_id
                SQL, [
                    'expense_id' => $monthlyExpenseId,
                    'description' => 'Monthly Expense Authorisation for ' . trim((string) $employee['EMP_NAME']),
                    'employee_id' => $employeeId,
                    'manager_id' => (int) $manager['MANAGER_ID'],
                ], ':return_id');
            $this->execute('UPDATE SFM_MONTHLY_EXPENSE SET STATUS = \'N\', TASK_ID = :task_id, CHG_ON = SYSDATE, CHG_BY = :login_id WHERE ID = :id AND EMP_ID = :employee_id', ['task_id' => $taskId, 'login_id' => $loginId, 'id' => $monthlyExpenseId, 'employee_id' => $employeeId]);
            return ['monthly_expense_id' => $monthlyExpenseId, 'task_id' => $taskId, 'status_code' => 'N', 'status' => 'submitted'];
        });
    }

    private function expenseTypes(): array
    {
        $rows = $this->fetchAll('SELECT EXP_ID, EXP_DESC FROM SFM_EXPENSE WHERE STATUS = \'A\' ORDER BY EXP_DESC');
        return array_map(static fn (array $row): array => ['id' => (string) $row['EXP_ID'], 'name' => trim((string) $row['EXP_DESC'])], $rows);
    }

    private function status(?string $statusCode): string
    {
        return match ($statusCode) {
            null, '' => 'notSubmitted',
            'A', 'N' => 'submitted',
            'X' => 'draft',
            default => 'draft',
        };
    }
}
