<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Models\AspCampaignModel;
use InvalidArgumentException;
use SDL\Framework\Controller;
use SDL\Framework\Database;
use SDL\Framework\Request;
use SDL\Framework\Response;
use Throwable;

final class AspCampaignController extends Controller
{
    public function index(Request $request): Response
    {
        $employeeId = $this->employeeId($request);
        if ($employeeId === null) return $this->failure('Authentication is required.', 401, 'unauthorized');
        try {
            $data = [
                'orders' => (new AspCampaignModel(Database::fromEnvironment()))->orders($employeeId),
            ];
        } catch (Throwable $exception) {
            error_log('[SDL PSR API] ASP campaign lookup failed: ' . get_class($exception));
            return $this->failure('ASP campaign orders are temporarily unavailable.', 503, 'asp_campaign_unavailable');
        }
        return $this->success($data, 'ASP campaign orders returned.');
    }

    public function options(Request $request): Response
    {
        $employeeId = $this->employeeId($request);
        if ($employeeId === null) return $this->failure('Authentication is required.', 401, 'unauthorized');
        try {
            $data = (new AspCampaignModel(Database::fromEnvironment()))->options($employeeId);
        } catch (Throwable $exception) {
            error_log('[SDL PSR API] ASP campaign options lookup failed: ' . get_class($exception));
            return $this->failure('ASP campaign options are temporarily unavailable.', 503, 'asp_campaign_options_unavailable');
        }
        return $this->success($data, 'ASP campaign options returned.');
    }

    public function save(Request $request): Response
    {
        $employeeId = $this->employeeId($request);
        if ($employeeId === null) return $this->failure('Authentication is required.', 401, 'unauthorized');
        try {
            $data = (new AspCampaignModel(Database::fromEnvironment()))->save(
                $employeeId,
                (string) ($request->attribute('authenticated_employee')['login_id'] ?? ''),
                $request->body()
            );
        } catch (InvalidArgumentException $exception) {
            return $this->failure($exception->getMessage(), 422, 'validation_failed');
        } catch (Throwable $exception) {
            error_log('[SDL PSR API] ASP campaign save failed: ' . get_class($exception));
            return $this->failure('The ASP campaign order could not be saved.', 503, 'asp_campaign_save_failed');
        }
        return $this->success($data, 'ASP campaign order saved.');
    }

    private function employeeId(Request $request): ?int
    {
        $value = $request->attribute('authenticated_employee_id');
        return is_int($value) && $value > 0 ? $value : null;
    }
}
