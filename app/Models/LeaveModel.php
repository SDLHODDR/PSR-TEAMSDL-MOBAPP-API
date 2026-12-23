<?php

declare(strict_types=1);

namespace App\Models;

use DateTimeImmutable;
use DateTimeInterface;
use InvalidArgumentException;
use SDL\Framework\Database;
use SDL\Framework\Model;

final class LeaveModel extends Model
{
    public function __construct(Database $db) { parent::__construct($db); }

    public function options(string $employeeCode): array
    {
        $rows = $this->fetchAll(<<<'SQL'
            SELECT TRIM(l.LVE_CODE) AS LEAVE_CODE, TRIM(l.LVE_DESC) AS LEAVE_DESCRIPTION
            FROM BCS_LEAVES@EPPLIVE_LINK l
            WHERE TRIM(l.LVE_CODE) IN (
                SELECT TRIM(b.LVE_CODE) FROM BCS_LEAVE_BALANCE@EPPLIVE_LINK b
                WHERE b.EMP_CODE = :employee_code AND b.STATUS = 'A'
                  AND TRUNC(SYSDATE) BETWEEN b.EFF_DATE AND b.UPTO_DATE + 1
                  AND NOT EXISTS (
                      SELECT 1 FROM BCS_EMP_LEAVES_TEMP@EPPLIVE_LINK t
                      WHERE t.EMP_CODE = b.EMP_CODE AND TRIM(t.LVE_CODE) = TRIM(b.LVE_CODE)
                        AND t.LVE_CODE = 'PL' AND t.STATUS = 'T'
                  )
            )
            UNION ALL SELECT 'LWP', 'LEAVE WITHOUT PAY' FROM DUAL
            ORDER BY 1
            SQL, ['employee_code' => $employeeCode]);
        return ['codes' => array_map(static fn (array $row): array => [
            'code' => (string) $row['LEAVE_CODE'], 'label' => (string) $row['LEAVE_DESCRIPTION'],
        ], $rows)];
    }

    public function forEmployee(string $employeeCode, string $month): array
    {
        $month = $this->month($month);
        $balances = $this->fetchAll(<<<'SQL'
            SELECT TRIM(b.LVE_CODE) AS LEAVE_CODE, b.AVAIL_DAYS, b.BAL_DAYS,
                   NVL((SELECT SUM(t.TOTAL_DAYS) FROM BCS_EMP_LEAVES_TEMP t
                        WHERE t.EMP_CODE = b.EMP_CODE AND TRIM(t.LVE_CODE) = TRIM(b.LVE_CODE)
                          AND t.STATUS = 'T'), 0) AS UNAPPROVED
            FROM BCS_LEAVE_BALANCE b
            WHERE b.EMP_CODE = :employee_code AND b.STATUS = 'A'
              AND TRUNC(SYSDATE) BETWEEN b.EFF_DATE AND b.UPTO_DATE
            ORDER BY b.LVE_CODE
            SQL, ['employee_code' => $employeeCode]);
        $requests = $this->fetchAll(<<<'SQL'
            SELECT ID, TRIM(LVE_CODE) AS LEAVE_CODE, LVE_DATE_FR, LVE_DATE_TO,
                   NO_DAYS AS DAYS, REMARKS AS REASON, STATUS
            FROM BCS_EMP_LEAVES
            WHERE EMP_CODE = :employee_code AND STATUS IN ('A', 'N')
              AND LVE_DATE_TO >= ADD_MONTHS(TRUNC(SYSDATE), -12)
            UNION ALL
            SELECT ID, TRIM(LVE_CODE), LVE_DATE_FR, LVE_DATE_TO, TOTAL_DAYS, REASON, STATUS
            FROM BCS_EMP_LEAVES_TEMP
            WHERE EMP_CODE = :employee_code_temp AND STATUS IN ('T', 'R')
              AND LVE_DATE_TO >= ADD_MONTHS(TRUNC(SYSDATE), -12)
            ORDER BY LVE_DATE_FR DESC, ID DESC
            SQL, ['employee_code' => $employeeCode, 'employee_code_temp' => $employeeCode]);
        $calendar = $this->calendar($employeeCode, $month);
        return [
            'balances' => array_map(static fn (array $row): array => [
                'code' => (string) $row['LEAVE_CODE'], 'label' => (string) $row['LEAVE_CODE'],
                'allotted' => (float) $row['AVAIL_DAYS'],
                'available' => (float) $row['BAL_DAYS'], 'unapproved' => (float) $row['UNAPPROVED'],
            ], $balances),
            'requests' => array_map(fn (array $row): array => $this->request($row), $requests),
            'calendar' => $calendar,
        ];
    }

    private function calendar(string $employeeCode, string $month): array
    {
        $rows = $this->fetchAll(<<<'SQL'
            SELECT TO_CHAR(h.HOL_DATE, 'YYYY-MM-DD') AS EVENT_DATE,
                   INITCAP(h.DESCR) AS EVENT_TITLE,
                   CASE WHEN h.HOL_TYPE = 'O' THEN 'optional_holiday' ELSE 'holiday' END AS EVENT_TYPE
            FROM BCS_HOLIDAYS@EPPLIVE_LINK h
            WHERE h.HOL_GRP = (
                SELECT HOL_TBLNO FROM BCS_EMPLOYEE@EPPLIVE_LINK
                WHERE EMP_CODE = :employee_code_holiday
            )
              AND h.HOL_DATE >= TO_DATE(:month_start, 'YYYY-MM')
              AND h.HOL_DATE < ADD_MONTHS(TO_DATE(:month_end, 'YYYY-MM'), 1)

            UNION ALL

            SELECT TO_CHAR(t.TOUR_DATE, 'YYYY-MM-DD') AS EVENT_DATE,
                   a.ACT_DESC || ' : ' ||
                   DECODE(t.ROUTE_ID, NULL, t.REMARK,
                          t.ROUTE_ID || ' - ' || t.TOWN) AS EVENT_TITLE,
                   'tour_plan' AS EVENT_TYPE
            FROM SFM_TOUR_PLANS_DET@teamsdl_link t
            INNER JOIN SFM_TOUR_PLANS@teamsdl_link p ON p.ID = t.TOUR_ID
            INNER JOIN SFM_ACTIVITY_TYPE@teamsdl_link a ON a.ACT_TYPE = t.ACT_TYPE
            INNER JOIN SFM_EMPLOYEE_INFO@teamsdl_link e ON e.ID = p.EMP_ID
            WHERE e.EMP_CODE = :employee_code_tour
              AND t.TOUR_DATE >= TO_DATE(:month_start_tour, 'YYYY-MM')
              AND t.TOUR_DATE < ADD_MONTHS(TO_DATE(:month_end_tour, 'YYYY-MM'), 1)
              AND a.ACT_TYPE NOT IN ('H', 'S')
            ORDER BY EVENT_DATE
            SQL, [
                'employee_code_holiday' => $employeeCode,
                'month_start' => $month,
                'month_end' => $month,
                'employee_code_tour' => $employeeCode,
                'month_start_tour' => $month,
                'month_end_tour' => $month,
            ]);

        return array_map(static fn (array $row): array => [
            'date' => (string) $row['EVENT_DATE'],
            'title' => trim((string) $row['EVENT_TITLE']),
            'type' => (string) $row['EVENT_TYPE'],
        ], $rows);
    }

    public function save(string $employeeCode, string $loginId, array $input): array
    {
        $code = strtoupper(trim((string) ($input['leave_code'] ?? '')));
        $from = $this->date($input['from_date'] ?? null, 'from_date');
        $to = $this->date($input['to_date'] ?? null, 'to_date');
        $starts = strtoupper(trim((string) ($input['leave_starts'] ?? 'B')));
        $ends = strtoupper(trim((string) ($input['leave_ends'] ?? 'E')));
        $reason = trim((string) ($input['reason'] ?? ''));
        if ($code === '') throw new InvalidArgumentException('leave_code is required.');
        if ($to < $from) throw new InvalidArgumentException('to_date must be on or after from_date.');
        if (!in_array($starts, ['B', 'M'], true) || !in_array($ends, ['E', 'M'], true)) {
            throw new InvalidArgumentException('leave_starts or leave_ends is invalid.');
        }
        if ($reason === '') throw new InvalidArgumentException('reason is required.');
        if (strlen($reason) > 100) throw new InvalidArgumentException('reason must be no longer than 100 characters.');
        if ($code === 'PL') {
            $starts = 'B';
            $ends = 'E';
        }
        $days = $this->days($from, $to, $starts, $ends);
        if ($days <= 0) throw new InvalidArgumentException('The selected leave period is invalid.');
        if ($code === 'PL' && $days < 3) {
            throw new InvalidArgumentException('Planned leave must be at least 3 days.');
        }
        if ($code === 'CL' && $days > 2) {
            throw new InvalidArgumentException('Casual leave cannot be more than two days.');
        }
        if ($code === 'OL' && $days !== 1.0) {
            throw new InvalidArgumentException('Optional leave must be one day.');
        }
        if ($code === 'PL') {
            $plannedCount = $this->fetchOne(<<<'SQL'
                SELECT COUNT(1) AS CNT FROM (
                    SELECT ID FROM BCS_EMP_LEAVES
                    WHERE EMP_CODE = :employee_code AND LVE_CODE = 'PL' AND STATUS <> 'X'
                    UNION ALL
                    SELECT ID FROM BCS_EMP_LEAVES_TEMP
                    WHERE EMP_CODE = :employee_code_temp AND LVE_CODE = 'PL' AND STATUS NOT IN ('X', 'R')
                )
                SQL, ['employee_code' => $employeeCode, 'employee_code_temp' => $employeeCode]);
            if ((int) ($plannedCount['CNT'] ?? 0) >= 3) {
                throw new InvalidArgumentException('Planned leave can only be consumed three times in a year.');
            }
        }
        if ($code === 'OL') {
            $optionalHoliday = $this->fetchOne(<<<'SQL'
                SELECT FOUND
                FROM (
                    SELECT 1 AS FOUND
                    FROM BCS_HOLIDAYS@EPPLIVE_LINK h
                    WHERE h.HOL_TYPE = 'O'
                      AND TRUNC(h.HOL_DATE) = TO_DATE(:leave_date, 'YYYY-MM-DD')
                      AND h.HOL_GRP = (
                          SELECT HOL_TBLNO FROM BCS_EMPLOYEE@EPPLIVE_LINK
                          WHERE EMP_CODE = :employee_code
                      )
                )
                WHERE ROWNUM = 1
                SQL, ['leave_date' => $from->format('Y-m-d'), 'employee_code' => $employeeCode]);
            if ($optionalHoliday === null) {
                throw new InvalidArgumentException('Optional leave is not applicable on this date.');
            }
            if ($from <= new DateTimeImmutable('today +5 days')) {
                throw new InvalidArgumentException('Optional leave must be informed at least 6 days in advance.');
            }
        }

        $id = $this->transaction(function () use ($employeeCode, $loginId, $code, $from, $to, $starts, $ends, $reason, $days): string {
            $overlap = $this->fetchOne(<<<'SQL'
                SELECT FOUND
                FROM (
                    SELECT 1 AS FOUND FROM BCS_EMP_LEAVES_TEMP
                    WHERE EMP_CODE = :employee_code AND STATUS NOT IN ('X', 'R')
                      AND LVE_DATE_FR <= TO_DATE(:to_date, 'YYYY-MM-DD')
                      AND LVE_DATE_TO >= TO_DATE(:from_date, 'YYYY-MM-DD')
                    UNION ALL
                    SELECT 1 FROM BCS_EMP_LEAVES
                    WHERE EMP_CODE = :employee_code_approved AND STATUS <> 'X'
                      AND LVE_DATE_FR <= TO_DATE(:to_date_approved, 'YYYY-MM-DD')
                      AND LVE_DATE_TO >= TO_DATE(:from_date_approved, 'YYYY-MM-DD')
                )
                WHERE ROWNUM = 1
                SQL, [
                    'employee_code' => $employeeCode, 'to_date' => $to->format('Y-m-d'),
                    'from_date' => $from->format('Y-m-d'), 'employee_code_approved' => $employeeCode,
                    'to_date_approved' => $to->format('Y-m-d'), 'from_date_approved' => $from->format('Y-m-d'),
                ]);
            if ($overlap !== null) throw new InvalidArgumentException('Leave already available for this period.');
            if ($code !== 'LWP') {
                $balance = $this->fetchOne(<<<'SQL'
                    SELECT NET_BALANCE
                    FROM (
                        SELECT BAL_DAYS - NVL((SELECT SUM(TOTAL_DAYS) FROM BCS_EMP_LEAVES_TEMP t
                            WHERE t.EMP_CODE = b.EMP_CODE AND t.LVE_CODE = b.LVE_CODE AND t.STATUS = 'T'), 0) AS NET_BALANCE
                        FROM BCS_LEAVE_BALANCE b
                        WHERE b.EMP_CODE = :employee_code AND TRIM(b.LVE_CODE) = :leave_code
                          AND b.STATUS = 'A' AND TRUNC(SYSDATE) BETWEEN b.EFF_DATE AND b.UPTO_DATE
                    )
                    WHERE ROWNUM = 1
                    SQL, ['employee_code' => $employeeCode, 'leave_code' => $code]);
                if ($balance === null) throw new InvalidArgumentException('The selected leave code is not available.');
                if ((float) $balance['NET_BALANCE'] < $days) throw new InvalidArgumentException('Insufficient leave balance.');
            }
            $manager = $this->fetchOne(
                'SELECT hr_get_emp_mgr(:employee_code, SYSDATE) AS MANAGER FROM DUAL',
                ['employee_code' => $employeeCode]
            );
            return $this->executeReturning(<<<'SQL'
                INSERT INTO BCS_EMP_LEAVES_TEMP
                    (EMP_CODE, LVE_DATE_FR, LVE_DATE_TO, LVE_START_ON, LVE_END_ON,
                     LVE_CODE, TOTAL_DAYS, REASON, CHG_BY, CHG_ON, APRVR_ID, RAISED_BY, STATUS)
                VALUES (:employee_code, TO_DATE(:from_date, 'YYYY-MM-DD'), TO_DATE(:to_date, 'YYYY-MM-DD'),
                        :leave_starts, :leave_ends, :leave_code, :days, :reason, :login_id,
                        SYSDATE, :approver_id, :employee_code_raised, 'T')
                RETURNING ID INTO :return_id
                SQL, [
                    'employee_code' => $employeeCode, 'from_date' => $from->format('Y-m-d'),
                    'to_date' => $to->format('Y-m-d'), 'leave_starts' => $starts, 'leave_ends' => $ends,
                    'leave_code' => $code, 'days' => $days, 'reason' => $reason, 'login_id' => $loginId,
                    'approver_id' => (string) ($manager['MANAGER'] ?? ''), 'employee_code_raised' => $employeeCode,
                ], ':return_id');
        });
        return ['leave_id' => (int) $id, 'status' => 'T'];
    }

    private function request(array $row): array
    {
        $status = (string) $row['STATUS'];
        return [
            'id' => (int) $row['ID'], 'code' => (string) $row['LEAVE_CODE'],
            'from' => $this->oracleDate($row['LVE_DATE_FR']), 'to' => $this->oracleDate($row['LVE_DATE_TO']),
            'days' => (float) ($row['DAYS'] ?? 0), 'reason' => (string) ($row['REASON'] ?? ''),
            'status' => match ($status) { 'A' => 'Approved', 'R' => 'Rejected', 'N' => 'Pending from Admin', default => 'In Process' },
        ];
    }

    private function month(string $value): string
    {
        $value = trim($value);
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value . '-01');
        if ($date === false || $date->format('Y-m') !== $value) {
            throw new InvalidArgumentException('month must use YYYY-MM format.');
        }
        return $value;
    }

    private function days(DateTimeImmutable $from, DateTimeImmutable $to, string $starts, string $ends): float
    {
        $days = (float) ($to->diff($from)->days + 1);
        if ($starts === 'M') $days -= 0.5;
        if ($ends === 'M') $days -= 0.5;
        return $days;
    }

    private function date(mixed $value, string $field): DateTimeImmutable
    {
        $text = trim((string) $value);
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $text);
        if ($date === false || $date->format('Y-m-d') !== $text) throw new InvalidArgumentException($field . ' must use YYYY-MM-DD format.');
        return $date;
    }

    private function oracleDate(mixed $value): string
    {
        if ($value instanceof DateTimeInterface) return $value->format('Y-m-d');
        return date('Y-m-d', strtotime((string) $value));
    }
}
