<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Models\EmployeeAuthModel;
use App\Models\LeaderboardModel;
use SDL\Framework\Controller;
use SDL\Framework\Database;
use SDL\Framework\Request;
use SDL\Framework\Response;
use Throwable;

final class LeaderboardController extends Controller
{
    public function index(Request $request): Response
    {
        $debugLog = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'logs' . DIRECTORY_SEPARATOR . 'leaderboard-debug.log';
        $employeeId = $request->attribute('authenticated_employee_id');
        if (!is_int($employeeId) || $employeeId <= 0) return $this->failure('Authentication is required.', 401, 'unauthorized');

        $scope = strtolower((string) ($request->query()['scope'] ?? 'geo'));
        if (!in_array($scope, ['geo', 'division', 'hq'], true)) return $this->failure('scope must be geo, division, or hq.', 422, 'validation_failed');
        $period = strtolower((string) ($request->query()['period'] ?? 'yearly'));
        if (!in_array($period, ['monthly', 'quarterly', 'cycle', 'yearly'], true)) return $this->failure('period must be monthly, quarterly, cycle, or yearly.', 422, 'validation_failed');
        $periodValue = trim((string) ($request->query()['period_value'] ?? ''));
        $validPeriodValue = match ($period) {
            'monthly' => preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $periodValue) === 1,
            'quarterly' => preg_match('/^\d{4}-Q[1-4]$/', strtoupper($periodValue)) === 1,
            'cycle' => preg_match('/^\d{4}-C[1-6]$/', strtoupper($periodValue)) === 1,
            default => preg_match('/^\d{4}$/', $periodValue) === 1,
        };
        if (!$validPeriodValue) return $this->failure('period_value is invalid for the selected period.', 422, 'validation_failed');
        $periodValue = strtoupper($periodValue);
        @file_put_contents($debugLog, sprintf("[%s] request scope=%s period=%s period_value=%s employee_id=%s\n", date(DATE_ATOM), $scope, $period, $periodValue, (string) $employeeId), FILE_APPEND);

        try {
            $db = Database::fromEnvironment();
            $data = (new LeaderboardModel($db, new EmployeeAuthModel($db)))->findForEmployee($employeeId, $scope, $period, $periodValue);
        } catch (Throwable $exception) {
            error_log('[SDL PSR API] Leaderboard lookup failed: ' . get_class($exception));
            @file_put_contents($debugLog, sprintf("[%s] error=%s\n", date(DATE_ATOM), $exception->getMessage()), FILE_APPEND);
            $message = strtolower((string) getenv('APP_ENV')) === 'local'
                ? 'Leaderboard lookup failed: ' . $exception->getMessage()
                : 'The leaderboard is temporarily unavailable.';
            return $this->failure($message, 503, 'leaderboard_unavailable');
        }

        // Future role-based access:
        // if ($data === null) return $this->failure('The leaderboard is available to managers and above.', 403, 'leaderboard_forbidden');
        if ($data === null) return $this->failure('Leaderboard data was not found.', 404, 'leaderboard_not_found');
        return $this->success($data, 'Leaderboard returned.');
    }
}
