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
        } else {
            $params['period_year'] = substr($periodValue, 0, 4);
        }
        $geoJoin = $scope === 'geo'
            ? "LEFT JOIN (SELECT GEO_LABEL, GEO_DESC FROM (SELECT GEO_LABEL, GEO_DESC, ROW_NUMBER() OVER (PARTITION BY GEO_LABEL ORDER BY EFFEC_FROM DESC, ID DESC) AS MAP_RANK FROM NEW_GEO_MAPPING WHERE TRUNC(SYSDATE) BETWEEN TRUNC(EFFEC_FROM) AND NVL(TRUNC(EFFEC_TO), DATE '3000-01-01')) WHERE MAP_RANK = 1) m ON m.GEO_LABEL = s.GEO_LABEL"
            : '';

        $sql = <<<SQL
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
        error_log('[SDL PSR API] Leaderboard SQL scope=' . $scope . ' employee_id=' . $employeeId . ' ' . preg_replace('/\s+/', ' ', trim($sql)));
        @file_put_contents(
            dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'logs' . DIRECTORY_SEPARATOR . 'leaderboard-debug.log',
            sprintf("[%s] sql scope=%s employee_id=%d %s\n", date(DATE_ATOM), $scope, $employeeId, preg_replace('/\s+/', ' ', trim($sql))),
            FILE_APPEND
        );
        $rows = $this->fetchAll($sql, $params);

        $mappedRows = array_map(static fn (array $row): array => [
            'rank' => (int) $row['RANK'],
            'id' => $row['SCOPE_ID'],
            'name' => trim((string) ($row['SCOPE_NAME'] ?? '')) ?: 'Unassigned',
            'target' => (float) $row['TARGET'],
            'sale' => (float) $row['SALE'],
            'last_year_sale' => (float) $row['LAST_YEAR_SALE'],
            'achievement' => (float) $row['ACHIEVEMENT'],
            'growth' => (float) $row['GROWTH'],
        ], $rows);
        $personalScopeId = $scope === 'division'
            ? ($divisionIds[0] ?? null)
            : ($employee['geography']['hq_label'] ?? null);
        $me = null;
        foreach ($mappedRows as $row) {
            if ($personalScopeId !== null && (string) $row['id'] === (string) $personalScopeId) {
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
