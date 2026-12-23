<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Models\LeaveModel;
use InvalidArgumentException;
use SDL\Framework\Controller;
use SDL\Framework\Database;
use SDL\Framework\Request;
use SDL\Framework\Response;
use Throwable;

final class LeaveController extends Controller
{
    public function index(Request $request): Response
    {
        $employeeCode = $this->employeeCode($request);
        if ($employeeCode === '') return $this->failure('Authentication is required.', 401, 'unauthorized');
        try {
            $month = trim((string) ($request->query()['month'] ?? date('Y-m')));
            $data = (new LeaveModel(Database::fromEnvironment('eportal')))
                ->forEmployee($employeeCode, $month);
        } catch (Throwable $exception) {
            error_log('[SDL PSR API] Leave lookup failed: ' . get_class($exception) . ': ' . $exception->getMessage());
            return $this->failure('Leave information is temporarily unavailable.', 503, 'leaves_unavailable');
        }
        return $this->success($data, 'Leave information returned.');
    }

    public function options(Request $request): Response
    {
        $employeeCode = $this->employeeCode($request);
        if ($employeeCode === '') return $this->failure('Authentication is required.', 401, 'unauthorized');
        try {
            $data = (new LeaveModel(Database::fromEnvironment('eportal')))->options($employeeCode);
        } catch (Throwable $exception) {
            error_log('[SDL PSR API] Leave options failed: ' . get_class($exception) . ': ' . $exception->getMessage());
            return $this->failure('Leave options are temporarily unavailable.', 503, 'leave_options_unavailable');
        }
        return $this->success($data, 'Leave options returned.');
    }

    public function save(Request $request): Response
    {
        $employeeCode = $this->employeeCode($request);
        if ($employeeCode === '') return $this->failure('Authentication is required.', 401, 'unauthorized');
        try {
            $data = (new LeaveModel(Database::fromEnvironment('eportal')))->save(
                $employeeCode,
                trim((string) ($request->attribute('authenticated_employee')['login_id'] ?? '')),
                $request->body()
            );
        } catch (InvalidArgumentException $exception) {
            return $this->failure($exception->getMessage(), 422, 'validation_failed');
        } catch (Throwable $exception) {
            error_log('[SDL PSR API] Leave save failed: ' . get_class($exception) . ': ' . $exception->getMessage());
            return $this->failure('The leave could not be submitted.', 503, 'leave_save_failed');
        }
        return $this->success($data, 'Leave sent for authorisation.', 201);
    }

    private function employeeCode(Request $request): string
    {
        return trim((string) ($request->attribute('authenticated_employee')['login_id'] ?? ''));
    }
}
