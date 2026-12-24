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
    private const DEFAULT_MANAGER_IDS = ['00575', '01803', '8083'];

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
            error_log('[SDL PSR API] GPS location event save failed: ' . get_class($exception) . ': ' . $exception->getMessage());
            return $this->failure('The GPS location event could not be saved.', 503, 'gps_event_save_failed');
        }
        return $this->success($data, 'GPS location event saved.', 201);
    }

    public function overview(Request $request): Response
    {
        $managerId = $this->authenticatedEmployeeId($request);
        $managerLoginId = $this->authenticatedLoginId($request);
        $employeeCode = $this->employeeCode($request->routeParam('employeeId'));
        if ($managerId === null) return $this->failure('Authentication is required.', 401, 'unauthorized');
        if ($employeeCode === null) return $this->failure('employee_id must be a valid employee code.', 422, 'validation_failed');
        if (!$this->isManager($managerLoginId)) return $this->failure('GPS tracking manager access is required.', 403, 'gps_manager_forbidden');
        $date = trim((string) ($request->query()['date'] ?? ''));
        if ($date !== '') {
            $parsedDate = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
            if (!$parsedDate || $parsedDate->format('Y-m-d') !== $date) {
                return $this->failure('date must use YYYY-MM-DD format.', 422, 'validation_failed');
            }
        }

        try {
            $data = (new GpsLocationEventModel(Database::fromEnvironment()))->overview($employeeCode, $date === '' ? null : $date);
        } catch (InvalidArgumentException $exception) {
            return $this->failure($exception->getMessage(), 422, 'validation_failed');
        } catch (Throwable $exception) {
            error_log('[SDL PSR API] GPS location overview failed: ' . get_class($exception) . ': ' . $exception->getMessage());
            return $this->failure('The GPS location overview is temporarily unavailable.', 503, 'gps_overview_unavailable');
        }
        return $this->success($data, 'GPS location overview returned.');
    }

    public function requestRefresh(Request $request): Response
    {
        $managerId = $this->authenticatedEmployeeId($request);
        $managerLoginId = $this->authenticatedLoginId($request);
        $employeeCode = $this->employeeCode($request->body()['employee_id'] ?? null);
        if ($managerId === null) return $this->failure('Authentication is required.', 401, 'unauthorized');
        if ($employeeCode === null) return $this->failure('employee_id must be a valid employee code.', 422, 'validation_failed');
        if (!$this->isManager($managerLoginId)) return $this->failure('GPS tracking manager access is required.', 403, 'gps_manager_forbidden');

        try {
            $data = (new GpsLocationEventModel(Database::fromEnvironment()))->requestRefresh($employeeCode, $managerId);
        } catch (Throwable $exception) {
            error_log('[SDL PSR API] GPS refresh request failed: ' . get_class($exception) . ': ' . $exception->getMessage());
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
            error_log('[SDL PSR API] GPS refresh request lookup failed: ' . get_class($exception) . ': ' . $exception->getMessage());
            return $this->failure('GPS refresh requests are temporarily unavailable.', 503, 'gps_refresh_requests_unavailable');
        }
        return $this->success($data, 'GPS refresh requests returned.');
    }

    public function config(Request $request): Response
    {
        $employeeId = $this->authenticatedEmployeeId($request);
        if ($employeeId === null) return $this->failure('Authentication is required.', 401, 'unauthorized');

        try {
            $interval = (new GpsLocationEventModel(Database::fromEnvironment()))->syncIntervalMinutes();
        } catch (Throwable $exception) {
            error_log('[SDL PSR API] GPS config lookup failed: ' . get_class($exception) . ': ' . $exception->getMessage());
            return $this->failure('GPS configuration is temporarily unavailable.', 503, 'gps_config_unavailable');
        }
        return $this->success(['sync_interval_minutes' => $interval], 'GPS configuration returned.');
    }

    private function authenticatedEmployeeId(Request $request): ?int
    {
        $id = $request->attribute('authenticated_employee_id');
        return is_int($id) && $id > 0 ? $id : null;
    }

    private function authenticatedLoginId(Request $request): string
    {
        return trim((string) ($request->attribute('authenticated_employee')['login_id'] ?? ''));
    }

    private function isManager(string $loginId): bool
    {
        $configured = trim((string) getenv('GPS_TRACKING_MANAGER_IDS'));
        $ids = $configured === ''
            ? self::DEFAULT_MANAGER_IDS
            : array_values(array_filter(array_map('trim', preg_split('/\s*,\s*/', $configured) ?: [])));
        return in_array($loginId, $ids, true);
    }

    private function positiveId(mixed $value): ?int
    {
        if ($value === null || $value === '') return null;
        $text = (string) $value;
        return ctype_digit($text) && (int) $text > 0 ? (int) $text : null;
    }

    private function employeeCode(mixed $value): ?string
    {
        if ($value === null) return null;
        $code = trim((string) $value);
        return $code !== '' && strlen($code) <= 10 && ctype_digit($code) ? $code : null;
    }
}
