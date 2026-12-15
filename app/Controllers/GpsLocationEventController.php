<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Models\GpsLocationEventModel;
use InvalidArgumentException;
use SDL\Framework\Controller;
use SDL\Framework\Database;
use SDL\Framework\Request;
use SDL\Framework\Response;
use Throwable;

final class GpsLocationEventController extends Controller
{
    private const DEFAULT_MANAGER_IDS = [575, 1803];

    public function store(Request $request): Response
    {
        $employeeId = $this->authenticatedEmployeeId($request);
        if ($employeeId === null) return $this->failure('Authentication is required.', 401, 'unauthorized');

        $body = $request->body();
        if (isset($body['employee_id']) && (int) $body['employee_id'] !== $employeeId) {
            return $this->failure('employee_id must match the authenticated employee.', 403, 'employee_mismatch');
        }

        try {
            $data = (new GpsLocationEventModel(Database::fromEnvironment()))->save($employeeId, $body);
        } catch (InvalidArgumentException $exception) {
            return $this->failure($exception->getMessage(), 422, 'validation_failed');
        } catch (Throwable $exception) {
            error_log('[SDL PSR API] GPS location event save failed: ' . get_class($exception));
            return $this->failure('The GPS location event could not be saved.', 503, 'gps_event_save_failed');
        }
        return $this->success($data, 'GPS location event saved.', 201);
    }

    public function overview(Request $request): Response
    {
        $managerId = $this->authenticatedEmployeeId($request);
        $employeeId = $this->positiveId($request->routeParam('employeeId'));
        if ($managerId === null) return $this->failure('Authentication is required.', 401, 'unauthorized');
        if ($employeeId === null) return $this->failure('employee_id must be a positive integer.', 422, 'validation_failed');
        if (!$this->isManager($managerId)) return $this->failure('GPS tracking manager access is required.', 403, 'gps_manager_forbidden');

        try {
            $data = (new GpsLocationEventModel(Database::fromEnvironment()))->todayOverview($employeeId);
        } catch (Throwable $exception) {
            error_log('[SDL PSR API] GPS location overview failed: ' . get_class($exception));
            return $this->failure('The GPS location overview is temporarily unavailable.', 503, 'gps_overview_unavailable');
        }
        return $this->success($data, 'Today\'s GPS location overview returned.');
    }

    public function requestRefresh(Request $request): Response
    {
        $managerId = $this->authenticatedEmployeeId($request);
        $employeeId = $this->positiveId($request->body()['employee_id'] ?? null);
        if ($managerId === null) return $this->failure('Authentication is required.', 401, 'unauthorized');
        if ($employeeId === null) return $this->failure('employee_id must be a positive integer.', 422, 'validation_failed');
        if (!$this->isManager($managerId)) return $this->failure('GPS tracking manager access is required.', 403, 'gps_manager_forbidden');

        try {
            $data = (new GpsLocationEventModel(Database::fromEnvironment()))->requestRefresh($employeeId, $managerId);
        } catch (Throwable $exception) {
            error_log('[SDL PSR API] GPS refresh request failed: ' . get_class($exception));
            return $this->failure('The GPS refresh request could not be created.', 503, 'gps_refresh_request_failed');
        }
        return $this->success($data, 'GPS refresh request queued.', 202);
    }

    public function pendingRequests(Request $request): Response
    {
        $employeeId = $this->authenticatedEmployeeId($request);
        if ($employeeId === null) return $this->failure('Authentication is required.', 401, 'unauthorized');

        try {
            $data = (new GpsLocationEventModel(Database::fromEnvironment()))->pendingRefreshRequests($employeeId);
        } catch (Throwable $exception) {
            error_log('[SDL PSR API] GPS refresh request lookup failed: ' . get_class($exception));
            return $this->failure('GPS refresh requests are temporarily unavailable.', 503, 'gps_refresh_requests_unavailable');
        }
        return $this->success($data, 'GPS refresh requests returned.');
    }

    private function authenticatedEmployeeId(Request $request): ?int
    {
        $id = $request->attribute('authenticated_employee_id');
        return is_int($id) && $id > 0 ? $id : null;
    }

    private function isManager(int $employeeId): bool
    {
        $configured = trim((string) getenv('GPS_TRACKING_MANAGER_IDS'));
        $ids = $configured === ''
            ? self::DEFAULT_MANAGER_IDS
            : array_values(array_filter(array_map('intval', preg_split('/\s*,\s*/', $configured) ?: [])));
        return in_array($employeeId, $ids, true);
    }

    private function positiveId(mixed $value): ?int
    {
        if ($value === null || $value === '') return null;
        $text = (string) $value;
        return ctype_digit($text) && (int) $text > 0 ? (int) $text : null;
    }
}
