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
    public function access(Request $request): Response
    {
        $employeeId = $this->employeeId($request);
        if ($employeeId === null) return $this->failure('Authentication is required.', 401, 'unauthorized');

        try {
            $data = (new AspCampaignModel(Database::fromEnvironment()))->access($employeeId);
        } catch (Throwable $exception) {
            error_log('[SDL PSR API] Campaign access lookup failed: ' . get_class($exception));
            return $this->failure('Campaign access is temporarily unavailable.', 503, 'campaign_access_unavailable');
        }

        return $this->success($data, 'Campaign access returned.');
    }

    public function index(Request $request): Response
    {
        $employeeId = $this->employeeId($request);
        if ($employeeId === null) return $this->failure('Authentication is required.', 401, 'unauthorized');
        try {
            $data = [
                'orders' => (new AspCampaignModel(Database::fromEnvironment()))->orders($employeeId),
            ];
        } catch (InvalidArgumentException $exception) {
            return $this->failure($exception->getMessage(), 403, 'forbidden');
        } catch (Throwable $exception) {
            error_log('[SDL PSR API] ASP campaign lookup failed: ' . get_class($exception));
            return $this->failure('ASP campaign orders are temporarily unavailable.', 503, 'asp_campaign_unavailable');
        }
        return $this->success($data, 'ASP campaign orders returned.');
    }

    public function order(Request $request): Response
    {
        $employeeId = $this->employeeId($request);
        $orderId = filter_var($request->routeParam('orderId'), FILTER_VALIDATE_INT);
        if ($employeeId === null) return $this->failure('Authentication is required.', 401, 'unauthorized');
        if ($orderId === false || $orderId <= 0) return $this->failure('orderId must be a positive integer.', 422, 'validation_failed');
        try {
            $data = (new AspCampaignModel(Database::fromEnvironment()))->order($employeeId, $orderId);
        } catch (InvalidArgumentException $exception) {
            return $this->failure($exception->getMessage(), 403, 'forbidden');
        } catch (Throwable $exception) {
            error_log('[SDL PSR API] ASP campaign order lookup failed: ' . get_class($exception));
            return $this->failure('The campaign order is temporarily unavailable.', 503, 'campaign_order_unavailable');
        }
        return $data === null
            ? $this->failure('The campaign order was not found.', 404, 'campaign_order_not_found')
            : $this->success($data, 'Campaign order returned.');
    }

    public function ovdOrder(Request $request): Response
    {
        $employeeId = $this->employeeId($request);
        $orderId = filter_var($request->routeParam('orderId'), FILTER_VALIDATE_INT);
        if ($employeeId === null) return $this->failure('Authentication is required.', 401, 'unauthorized');
        if ($orderId === false || $orderId <= 0) return $this->failure('orderId must be a positive integer.', 422, 'validation_failed');
        try {
            $data = (new AspCampaignModel(Database::fromEnvironment()))->order($employeeId, $orderId, 47);
        } catch (InvalidArgumentException $exception) {
            return $this->failure($exception->getMessage(), 403, 'forbidden');
        } catch (Throwable $exception) {
            error_log('[SDL PSR API] OVD campaign order lookup failed: ' . get_class($exception));
            return $this->failure('The OVD order is temporarily unavailable.', 503, 'ovd_order_unavailable');
        }
        return $data === null
            ? $this->failure('The OVD order was not found.', 404, 'campaign_order_not_found')
            : $this->success($data, 'OVD order returned.');
    }

    public function ovdIndex(Request $request): Response
    {
        $employeeId = $this->employeeId($request);
        if ($employeeId === null) return $this->failure('Authentication is required.', 401, 'unauthorized');
        try {
            $data = ['orders' => (new AspCampaignModel(Database::fromEnvironment()))->orders($employeeId, 47)];
        } catch (InvalidArgumentException $exception) {
            return $this->failure($exception->getMessage(), 403, 'forbidden');
        } catch (Throwable $exception) {
            error_log('[SDL PSR API] OVD campaign lookup failed: ' . get_class($exception));
            return $this->failure('OVD campaign orders are temporarily unavailable.', 503, 'ovd_campaign_unavailable');
        }
        return $this->success($data, 'OVD campaign orders returned.');
    }

    public function options(Request $request): Response
    {
        $employeeId = $this->employeeId($request);
        if ($employeeId === null) return $this->failure('Authentication is required.', 401, 'unauthorized');
        try {
            $data = (new AspCampaignModel(Database::fromEnvironment()))->options($employeeId);
        } catch (InvalidArgumentException $exception) {
            return $this->failure($exception->getMessage(), 403, 'forbidden');
        } catch (Throwable $exception) {
            error_log('[SDL PSR API] ASP campaign options lookup failed: ' . get_class($exception));
            return $this->failure('ASP campaign options are temporarily unavailable.', 503, 'asp_campaign_options_unavailable');
        }
        return $this->success($data, 'ASP campaign options returned.');
    }

    public function ovdOptions(Request $request): Response
    {
        $employeeId = $this->employeeId($request);
        if ($employeeId === null) return $this->failure('Authentication is required.', 401, 'unauthorized');
        try {
            $data = (new AspCampaignModel(Database::fromEnvironment()))->options($employeeId, 47);
        } catch (InvalidArgumentException $exception) {
            return $this->failure($exception->getMessage(), 403, 'forbidden');
        } catch (Throwable $exception) {
            error_log('[SDL PSR API] OVD campaign options lookup failed: ' . get_class($exception));
            return $this->failure('OVD campaign options are temporarily unavailable.', 503, 'ovd_campaign_options_unavailable');
        }
        return $this->success($data, 'OVD campaign options returned.');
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

    public function ovdSave(Request $request): Response
    {
        $employeeId = $this->employeeId($request);
        if ($employeeId === null) return $this->failure('Authentication is required.', 401, 'unauthorized');
        try {
            $data = (new AspCampaignModel(Database::fromEnvironment()))->save(
                $employeeId,
                (string) ($request->attribute('authenticated_employee')['login_id'] ?? ''),
                $request->body(),
                47
            );
        } catch (InvalidArgumentException $exception) {
            return $this->failure($exception->getMessage(), 422, 'validation_failed');
        } catch (Throwable $exception) {
            error_log('[SDL PSR API] OVD campaign save failed: ' . get_class($exception));
            return $this->failure('The OVD campaign order could not be saved.', 503, 'ovd_campaign_save_failed');
        }
        return $this->success($data, 'OVD campaign order saved.');
    }

    private function employeeId(Request $request): ?int
    {
        $value = $request->attribute('authenticated_employee_id');
        return is_int($value) && $value > 0 ? $value : null;
    }
}
