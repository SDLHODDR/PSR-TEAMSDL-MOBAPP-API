<?php

declare(strict_types=1);

namespace App\Models;

use SDL\Framework\Database;
use SDL\Framework\Model;

final class LeaderboardModel extends Model
{
    public function __construct(Database $db, private readonly EmployeeAuthModel $employeeAuthModel)
    {
        parent::__construct($db);
    }

    public function findForEmployee(int $employeeId, string $scope, string $period = 'yearly', string $periodValue = ''): ?array
    {
        $employee = $this->employeeAuthModel->findEmployeeContextById($employeeId);
        // Future role-based access:
        // $level = (int) ($employee['emp_level'] ?? 99);
        // if ($employee === null || $level > 2) return null;
        if ($employee === null) return null;
        $divisionIds = array_values(array_filter($employee['divisions'] ?? [], static fn ($id): bool => $id !== null && $id !== ''));
        if ($divisionIds === []) return ['scope' => $scope, 'period' => $period, 'period_value' => $periodValue, 'me' => null, 'rows' => []];
        $isHq = $scope === 'hq';
        $salesTable = $isHq ? 'CMF02_GEO_TGTSALES_V' : 'NEW_GEO_TGTSALES';
        $monthlyLastYear = $isHq ? 'SUM(s.LY_CM_CTP_VALUE)' : 'SUM(s.LY1_CM_CTP_VALUE)';
        $yearlyLastYear = $isHq ? 'SUM(s.LY_CUM_CTP_VALUE)' : 'SUM(s.LY1_CUM_CTP_VALUE)';

        $periodSql = match ($period) {
            'monthly' => [
                'target' => 'SUM(s.TG_CM_CTP_VALUE)',
                'sale' => 'SUM(s.CY_CM_CTP_VALUE)',
                'last_year' => $monthlyLastYear,
                'filter' => "TRUNC(s.MNTH, 'MM') = TO_DATE(:period_month, 'YYYY-MM')",
            ],
            'quarterly' => [
                'target' => 'SUM(s.TG_CM_CTP_VALUE)',
                'sale' => 'SUM(s.CY_CM_CTP_VALUE)',
                'last_year' => $monthlyLastYear,
                'filter' => "TRUNC(s.MNTH, 'MM') >= TO_DATE(:period_quarter_start, 'YYYY-MM') AND TRUNC(s.MNTH, 'MM') < ADD_MONTHS(TO_DATE(:period_quarter_start, 'YYYY-MM'), 3)",
            ],
            'cycle' => [
                'target' => 'SUM(s.TG_CM_CTP_VALUE)',
                'sale' => 'SUM(s.CY_CM_CTP_VALUE)',
                'last_year' => $monthlyLastYear,
                'filter' => "TRUNC(s.MNTH, 'MM') >= TO_DATE(:period_cycle_start, 'YYYY-MM') AND TRUNC(s.MNTH, 'MM') < ADD_MONTHS(TO_DATE(:period_cycle_start, 'YYYY-MM'), 2)",
            ],
            default => [
                'target' => 'SUM(s.TG_CM_CTP_VALUE)',
                'sale' => 'SUM(s.CY_CM_CTP_VALUE)',
                'last_year' => $monthlyLastYear,
                'filter' => "EXTRACT(YEAR FROM s.MNTH) = TO_NUMBER(:period_year)",
            ],
        };

        $group = match ($scope) {
            'geo' => 's.GEO_LABEL, m.GEO_DESC',
            'hq' => 's.HQ_LABEL',
            'division' => 's.DIVSN_ID, d.DIVSN_DESC',
        };
        $label = match ($scope) {
            'geo' => 's.GEO_LABEL',
            'hq' => 's.HQ_LABEL',
            'division' => 'TO_CHAR(s.DIVSN_ID)',
        };
        $name = match ($scope) {
            'geo' => 'NVL(m.GEO_DESC, s.GEO_LABEL)',
            'hq' => 's.HQ_LABEL',
            default => 'd.DIVSN_DESC',
        };
        $divisionPlaceholders = [];
        $params = [];
        foreach ($divisionIds as $index => $divisionId) {
            $key = 'division_' . $index;
            $divisionPlaceholders[] = ':' . $key;
            $params[$key] = $divisionId;
        }
        $divisionSql = implode(', ', $divisionPlaceholders);
        if ($period === 'monthly') {
            $params['period_month'] = $periodValue;
        } elseif ($period === 'quarterly') {
            $quarterStartMonth = ((int) substr($periodValue, -1) - 1) * 3 + 1;
            $params['period_quarter_start'] = sprintf('%s-%02d', substr($periodValue, 0, 4), $quarterStartMonth);
        } elseif ($period === 'cycle') {
            $cycleStartMonth = 4 + ((int) substr($periodValue, -1) - 1) * 2;
            $cycleYear = (int) substr($periodValue, 0, 4) + intdiv($cycleStartMonth - 1, 12);
            $params['period_cycle_start'] = sprintf('%d-%02d', $cycleYear, (($cycleStartMonth - 1) % 12) + 1);
        } else {
            $params['period_year'] = substr($periodValue, 0, 4);
        }
        $geoJoin = $scope === 'geo'
            ? "LEFT JOIN (SELECT GEO_LABEL, GEO_DESC FROM (SELECT GEO_LABEL, GEO_DESC, ROW_NUMBER() OVER (PARTITION BY GEO_LABEL ORDER BY EFFEC_FROM DESC, ID DESC) AS MAP_RANK FROM NEW_GEO_MAPPING WHERE TRUNC(SYSDATE) BETWEEN TRUNC(EFFEC_FROM) AND NVL(TRUNC(EFFEC_TO), DATE '3000-01-01')) WHERE MAP_RANK = 1) m ON m.GEO_LABEL = s.GEO_LABEL"
            : '';

        $sql = $scope === 'geo' && $period === 'yearly' ? <<<SQL
            WITH employee_divisions AS (
                SELECT d.DIVSN_ID
                FROM SFM_EMP_DIVISIONS d
                WHERE d.EMP_ID = :employee_id
                  AND TRUNC(SYSDATE) BETWEEN TRUNC(d.EFFEC_FROM)
                      AND NVL(TRUNC(d.EFFEC_TO), DATE '3000-01-01')
            ),
            selected_finyear AS (
                SELECT
                    LABEL,
                    FROM_DT,
                    LEAST(
                        TO_DATE,
                        LAST_DAY(ADD_MONTHS(TRUNC(SYSDATE), -1))
                    ) AS FY_TO_DATE
                FROM SFM_FINYEAR
                WHERE LABEL = :finyear_label
            ),
            my_geo AS (
                SELECT GEO_LABEL
                FROM (
                    SELECT
                        GEO_LABEL,
                        GEO_ID,
                        GEO_LVL
                    FROM TABLE(
                        GEOEMP.LIST_DOWN(:employee_id, NULL, TRUNC(SYSDATE))
                    )
                    WHERE EMP_ID = :employee_id
                      AND GEO_LVL = 100
                    ORDER BY GEO_ID
                )
                WHERE ROWNUM = 1
            ),
            scored AS (
                SELECT {$label} AS SCOPE_ID,
                       m.GEO_DESC AS SCOPE_NAME,
                       NVL(SUM(s.TG_CM_CTP_VALUE), 0) AS TARGET,
                       NVL(SUM(s.CY_CM_CTP_VALUE), 0) AS SALE,
                       NVL(SUM(s.LY1_CM_CTP_VALUE), 0) AS LAST_YEAR_SALE
                FROM NEW_GEO_TGTSALES s
                CROSS JOIN selected_finyear fy
                INNER JOIN SFM_DIVISIONS d
                    ON d.DIVSN_ID = s.DIVSN_ID
                INNER JOIN (
                    SELECT GEO_LABEL, GEO_DESC, DIVSN_ID
                    FROM (
                        SELECT GEO_LABEL, GEO_DESC, DIVSN_ID,
                               ROW_NUMBER() OVER (
                                   PARTITION BY GEO_LABEL
                                   ORDER BY EFFEC_FROM DESC, ID DESC
                               ) AS MAP_RANK
                        FROM NEW_GEO_MAPPING
                        WHERE GEO_LVL = 100
                          AND TRUNC(SYSDATE) BETWEEN TRUNC(EFFEC_FROM)
                              AND NVL(TRUNC(EFFEC_TO), DATE '3000-01-01')
                    )
                    WHERE MAP_RANK = 1
                ) m
                    ON m.GEO_LABEL = s.GEO_LABEL
                   AND m.DIVSN_ID = s.DIVSN_ID
                WHERE s.DIVSN_ID IN (SELECT DIVSN_ID FROM employee_divisions)
                  AND s.MNTH >= TRUNC(fy.FROM_DT)
                  AND s.MNTH < TRUNC(fy.FY_TO_DATE) + 1
                GROUP BY s.GEO_LABEL, m.GEO_DESC
            ),
            ranked AS (
                SELECT SCOPE_ID, SCOPE_NAME, TARGET, SALE, LAST_YEAR_SALE,
                       CASE WHEN TARGET = 0 THEN 0 ELSE ROUND(SALE * 100 / TARGET, 2) END AS ACHIEVEMENT,
                       CASE WHEN LAST_YEAR_SALE = 0 THEN 0 ELSE ROUND((SALE * 100 / LAST_YEAR_SALE) - 100, 2) END AS GROWTH,
                       ROW_NUMBER() OVER (ORDER BY SALE DESC, SCOPE_NAME ASC) AS RANK
                FROM scored
                WHERE SALE > 0 OR TARGET > 0
            )
            SELECT CASE
                       WHEN r.SCOPE_ID = g.GEO_LABEL THEN 'MY_RANK'
                       WHEN r.RANK <= 3 THEN 'TOP_PERFORMER'
                   END AS RESULT_TYPE,
                   r.RANK,
                   r.SCOPE_ID AS GEO_LABEL,
                   r.SCOPE_NAME AS GEO_NAME,
                   r.TARGET,
                   r.SALE,
                   r.LAST_YEAR_SALE,
                   r.ACHIEVEMENT,
                   r.GROWTH
            FROM ranked r
            CROSS JOIN my_geo g
            WHERE r.RANK <= 3
               OR r.SCOPE_ID = g.GEO_LABEL
            ORDER BY r.RANK
            SQL : <<<SQL
            WITH scored AS (
                SELECT {$label} AS SCOPE_ID,
                       {$name} AS SCOPE_NAME,
                       NVL({$periodSql['target']}, 0) AS TARGET,
                       NVL({$periodSql['sale']}, 0) AS SALE,
                       NVL({$periodSql['last_year']}, 0) AS LAST_YEAR_SALE
                FROM {$salesTable} s
                LEFT JOIN SFM_DIVISIONS d ON d.DIVSN_ID = s.DIVSN_ID
                {$geoJoin}
                WHERE s.DIVSN_ID IN ({$divisionSql})
                  AND {$periodSql['filter']}
                GROUP BY {$group}
            )
            SELECT *
            FROM (
                SELECT SCOPE_ID, SCOPE_NAME, TARGET, SALE, LAST_YEAR_SALE,
                       CASE WHEN TARGET = 0 THEN 0 ELSE ROUND(SALE * 100 / TARGET, 2) END AS ACHIEVEMENT,
                       CASE WHEN LAST_YEAR_SALE = 0 THEN 0 ELSE ROUND((SALE * 100 / LAST_YEAR_SALE) - 100, 2) END AS GROWTH,
                       ROW_NUMBER() OVER (ORDER BY SALE DESC, SCOPE_NAME) AS RANK
                FROM scored
                WHERE SALE > 0 OR TARGET > 0
            )
            SQL;
        if ($scope === 'geo' && $period === 'yearly') {
            $financialYearStart = (int) substr($periodValue, 0, 4);
            $finyearLabel = 'F' . (($financialYearStart % 100 + 1) % 100);
            $params = [
                'employee_id' => $employeeId,
                'finyear_label' => $finyearLabel,
            ];
        }
        error_log('[SDL PSR API] Leaderboard SQL scope=' . $scope . ' employee_id=' . $employeeId . ' ' . preg_replace('/\s+/', ' ', trim($sql)));
        @file_put_contents(
            dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'logs' . DIRECTORY_SEPARATOR . 'leaderboard-debug.log',
            sprintf("[%s] sql scope=%s employee_id=%d %s\n", date(DATE_ATOM), $scope, $employeeId, preg_replace('/\s+/', ' ', trim($sql))),
            FILE_APPEND
        );
        $rows = $this->fetchAll($sql, $params);

        $mappedRows = array_map(static fn (array $row): array => [
            'result_type' => $row['RESULT_TYPE'] ?? null,
            'rank' => (int) $row['RANK'],
            'id' => $row['SCOPE_ID'] ?? $row['GEO_LABEL'] ?? null,
            'name' => trim((string) ($row['SCOPE_NAME'] ?? $row['GEO_NAME'] ?? '')) ?: 'Unassigned',
            'target' => (float) $row['TARGET'],
            'sale' => (float) $row['SALE'],
            'last_year_sale' => (float) $row['LAST_YEAR_SALE'],
            'achievement' => (float) $row['ACHIEVEMENT'],
            'growth' => (float) $row['GROWTH'],
        ], $rows);
        $personalScopeId = $scope === 'division'
            ? ($divisionIds[0] ?? null)
            : ($employee['geography']['geo_label'] ?? $employee['geography']['hq_label'] ?? null);
        $me = null;
        foreach ($mappedRows as $row) {
            if ($row['result_type'] === 'MY_RANK' || ($personalScopeId !== null && (string) $row['id'] === (string) $personalScopeId)) {
                $me = [
                    'rank' => $row['rank'],
                    'scope_id' => $row['id'],
                    'scope_name' => $row['name'],
                    'target' => $row['target'],
                    'sale' => $row['sale'],
                    'achievement' => $row['achievement'],
                    'growth' => $row['growth'],
                ];
                break;
            }
        }

        return [
            'scope' => $scope,
            'period' => $period,
            'period_value' => $periodValue,
            'me' => $me,
            'rows' => $mappedRows,
        ];
    }
}
