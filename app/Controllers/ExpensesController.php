<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Models\ExpensesModel;
use InvalidArgumentException;
use SDL\Framework\Controller;
use SDL\Framework\Database;
use SDL\Framework\Request;
use SDL\Framework\Response;
use Throwable;

final class ExpensesController extends Controller
{
    public function index(Request $request): Response
    {
        $employeeId = $this->employeeId($request); //$request->attribute('authenticated_employee_id');
        if (!is_int($employeeId) || $employeeId <= 0) {
            return $this->failure('Authentication is required.', 401, 'unauthorized');
        }

        try {
            $expenses = (new ExpensesModel(Database::fromEnvironment()))
                ->currentAndLastThreeMonths($employeeId);
        } catch (Throwable $exception) {
            error_log('[SDL PSR API] Expenses lookup failed: ' . get_class($exception));
            return $this->failure(
                'Expenses are temporarily unavailable.',
                503,
                'expenses_unavailable'
            );
        }

        return $this->success($expenses, 'Expenses returned.');
    }

    public function save(Request $request): Response
    {
        $employeeId = $this->employeeId($request);
        if ($employeeId === null) {
            return $this->failure('Authentication is required.', 401, 'unauthorized');
        }
        
        try {
            $data = (new ExpensesModel(Database::fromEnvironment()))
                ->saveDaily($employeeId, $this->loginId($request), $request->body());
        } catch (InvalidArgumentException $exception) {
            return $this->failure($exception->getMessage(), 422, 'validation_failed');
        } catch (Throwable $exception) {
            error_log('[SDL PSR API] Daily expense save failed: ' . get_class($exception));
            return $this->failure('The daily expense could not be saved.', 503, 'expense_save_failed');
        }
        return $this->success($data, 'Daily expense submitted for authorization.', 201);
    }

    public function sendMonthlyAuthorization(Request $request): Response
    {
        $employeeId = $this->employeeId($request);
        if ($employeeId === null) {
            return $this->failure('Authentication is required.', 401, 'unauthorized');
        }
        try {
            $data = (new ExpensesModel(Database::fromEnvironment()))
                ->sendMonthlyAuthorization($employeeId, $this->loginId($request), $request->body());
        } catch (InvalidArgumentException $exception) {
            return $this->failure($exception->getMessage(), 422, 'validation_failed');
        } catch (Throwable $exception) {
            error_log('[SDL PSR API] Monthly expense authorization failed: ' . get_class($exception));
            return $this->failure('The monthly expense could not be submitted.', 503, 'monthly_expense_authorization_failed');
        }
        return $this->success($data, 'Monthly expense submitted for authorization.');
    }

    private function employeeId(Request $request): ?int
    {
        $employeeId = $request->attribute('authenticated_employee_id');
        return is_int($employeeId) && $employeeId > 0 ? $employeeId : null;
    }

    private function loginId(Request $request): string
    {
        return trim((string) ($request->attribute('authenticated_employee')['login_id'] ?? ''));
    }
}
