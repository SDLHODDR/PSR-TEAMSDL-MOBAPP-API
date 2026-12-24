<?php

declare(strict_types=1);

use App\Controllers\AuthController;
use App\Controllers\AspCampaignController;
use App\Controllers\DatabaseHealthController;
use App\Controllers\DayPlanController;
use App\Controllers\DashboardController;
use App\Controllers\ExpensesController;
use App\Controllers\GpsLocationEventController;
use App\Controllers\LeaveController;
use App\Controllers\LeaderboardController;
use App\Controllers\ExampleController;
use App\Controllers\HealthController;
use App\Controllers\NonFieldActivityController;
use App\Controllers\PobSobController;
use App\Controllers\PriceListController;
use App\Controllers\ReportsController;
use App\Controllers\RouteController;
use App\Controllers\SmsTestController;
use App\Controllers\TourPlanController;
use App\Middleware\AuthenticationMiddleware;
use App\Middleware\EmployeeAccessMiddleware;
use SDL\Framework\RequestIdMiddleware;

/** @var \SDL\Framework\Router $router */
$router->middleware(new RequestIdMiddleware());

$router->get('/api/v1/health', [HealthController::class, 'show']);
if (filter_var(getenv('APP_HEALTH_DB_ENABLED') ?: 'false', FILTER_VALIDATE_BOOL)) {
    $router->get('/api/v1/health/db', [DatabaseHealthController::class, 'show']);
}
$router->post('/api/v1/auth/login', [AuthController::class, 'login']);
$router->post('/api/v1/auth/logout', [AuthController::class, 'logout'], [new AuthenticationMiddleware()]);
$router->get('/api/v1/auth/me', [AuthController::class, 'me'], [new AuthenticationMiddleware()]);
$router->post('/api/v1/gps/location-events', [GpsLocationEventController::class, 'store'], [new AuthenticationMiddleware()]);
$router->get('/api/v1/gps/employees/{employeeId}/overview', [GpsLocationEventController::class, 'overview'], [new AuthenticationMiddleware()]);
$router->get('/api/v1/gps/config', [GpsLocationEventController::class, 'config'], [new AuthenticationMiddleware()]);
$router->post('/api/v1/gps/location-requests', [GpsLocationEventController::class, 'requestRefresh'], [new AuthenticationMiddleware()]);
$router->get('/api/v1/gps/location-requests', [GpsLocationEventController::class, 'pendingRequests'], [new AuthenticationMiddleware()]);

$businessMiddleware = [new AuthenticationMiddleware(), new EmployeeAccessMiddleware()];

$router->get('/api/v1/dashboard', [DashboardController::class, 'index'], $businessMiddleware);
$router->get('/api/v1/leaderboard', [LeaderboardController::class, 'index'], $businessMiddleware);
$router->get('/api/v1/expenses', [ExpensesController::class, 'index'], $businessMiddleware);
$router->post('/api/v1/expenses', [ExpensesController::class, 'save'], $businessMiddleware);
$router->post('/api/v1/expenses/monthly-authorization', [ExpensesController::class, 'sendMonthlyAuthorization'], $businessMiddleware);
$router->get('/api/v1/leaves', [LeaveController::class, 'index'], $businessMiddleware);
$router->get('/api/v1/leaves/options', [LeaveController::class, 'options'], $businessMiddleware);
$router->post('/api/v1/leaves', [LeaveController::class, 'save'], $businessMiddleware);
$router->get('/api/v1/reports/monthly', [ReportsController::class, 'monthly'], $businessMiddleware);
$router->get('/api/v1/reports/daily', [ReportsController::class, 'daily'], $businessMiddleware);
$router->get('/api/v1/pob-sob', [PobSobController::class, 'index'], $businessMiddleware);
$router->get('/api/v1/campaigns/access', [AspCampaignController::class, 'access'], $businessMiddleware);
$router->get('/api/v1/asp-campaign', [AspCampaignController::class, 'index'], $businessMiddleware);
$router->get('/api/v1/asp-campaign/orders/{orderId}', [AspCampaignController::class, 'order'], $businessMiddleware);
$router->get('/api/v1/asp-campaign/options', [AspCampaignController::class, 'options'], $businessMiddleware);
$router->post('/api/v1/asp-campaign/orders', [AspCampaignController::class, 'save'], $businessMiddleware);
$router->get('/api/v1/ovd-campaign', [AspCampaignController::class, 'ovdIndex'], $businessMiddleware);
$router->get('/api/v1/ovd-campaign/orders/{orderId}', [AspCampaignController::class, 'ovdOrder'], $businessMiddleware);
$router->get('/api/v1/ovd-campaign/options', [AspCampaignController::class, 'ovdOptions'], $businessMiddleware);
$router->post('/api/v1/ovd-campaign/orders', [AspCampaignController::class, 'ovdSave'], $businessMiddleware);
$router->get('/api/v1/pob-sob/options', [PobSobController::class, 'options'], $businessMiddleware);
$router->get('/api/v1/pob-sob/orders/{orderId}', [PobSobController::class, 'order'], $businessMiddleware);
$router->post('/api/v1/pob-sob/orders', [PobSobController::class, 'save'], $businessMiddleware);
$router->post('/api/v1/pob-sob/orders/{orderId}/confirm', [PobSobController::class, 'confirm'], $businessMiddleware);
$router->get('/api/v1/tour-plans/activities', [TourPlanController::class, 'activities'], $businessMiddleware);
$router->get('/api/v1/tour-plans/routes', [TourPlanController::class, 'routes'], $businessMiddleware);
$router->get('/api/v1/tour-plans', [TourPlanController::class, 'index'], $businessMiddleware);
$router->post('/api/v1/tour-plans/draft', [TourPlanController::class, 'draft'], $businessMiddleware);
$router->post('/api/v1/tour-plans/submit', [TourPlanController::class, 'submit'], $businessMiddleware);
$router->get('/api/v1/price-list', [PriceListController::class, 'index'], $businessMiddleware);
$router->get('/api/v1/non-field-activities/options', [NonFieldActivityController::class, 'options'], $businessMiddleware);
$router->get('/api/v1/non-field-activities', [NonFieldActivityController::class, 'index'], $businessMiddleware);
$router->post('/api/v1/non-field-activities', [NonFieldActivityController::class, 'save'], $businessMiddleware);
$router->get('/api/v1/day-plans/{planId}/activities', [DayPlanController::class, 'customerActivity'], $businessMiddleware);
$router->get('/api/v1/day-plans/options', [DayPlanController::class, 'options'], $businessMiddleware);
$router->get('/api/v1/day-plans/{planId}/routes/{routeId}/customers', [DayPlanController::class, 'routeCustomers'], $businessMiddleware);
$router->get('/api/v1/day-plans/{planId}/unlisted-customers', [DayPlanController::class, 'unlistedCustomers'], $businessMiddleware);
$router->delete('/api/v1/day-plans/{planId}/customers/{customerId}', [DayPlanController::class, 'deleteListedCustomer'], $businessMiddleware);
$router->get('/api/v1/day-plans', [DayPlanController::class, 'index'], $businessMiddleware);
$router->post('/api/v1/day-plans/draft', [DayPlanController::class, 'saveDraft'], $businessMiddleware);
$router->post('/api/v1/day-plans/open-requests', [DayPlanController::class, 'saveOpenRequest'], $businessMiddleware);
$router->get('/api/v1/day-plans/open-requests', [DayPlanController::class, 'openRequests'], $businessMiddleware);
$router->post('/api/v1/day-plans/visits', [DayPlanController::class, 'addListedCustomers'], $businessMiddleware);
$router->post('/api/v1/day-plans/unlisted-customers', [DayPlanController::class, 'addUnlistedCustomer'], $businessMiddleware);
$router->post('/api/v1/day-plans/activities', [DayPlanController::class, 'saveCustomerActivity'], $businessMiddleware);
$router->post('/api/v1/day-plans/submit', [DayPlanController::class, 'submit'], $businessMiddleware);
$router->get('/api/v1/routes', [RouteController::class, 'index'], $businessMiddleware);
$router->get('/api/v1/routes/{routeId}/customers', [RouteController::class, 'customers'], $businessMiddleware);
$router->get('/api/v1/routes/{routeId}/customers/{customerId}', [RouteController::class, 'customer'], $businessMiddleware);
$router->put('/api/v1/routes/{routeId}/customers/{customerId}', [RouteController::class, 'updateCustomer'], $businessMiddleware);
$router->post('/api/v1/routes/{routeId}/customers/{customerId}/consent/otp', [RouteController::class, 'requestConsentOtp'], $businessMiddleware);
$router->post('/api/v1/routes/{routeId}/customers/{customerId}/consent/verify', [RouteController::class, 'verifyConsentOtp'], $businessMiddleware);
$router->post('/api/v1/test/sms', [SmsTestController::class, 'send'], $businessMiddleware);
$router->get('/api/v1/examples', [ExampleController::class, 'index']);
$router->get('/api/v1/examples/{id}', [ExampleController::class, 'show']);
$router->post('/api/v1/examples', [ExampleController::class, 'echoJson']);
