<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Services\SmsGatewayService;
use RuntimeException;
use SDL\Framework\Controller;
use SDL\Framework\Request;
use SDL\Framework\Response;

final class SmsTestController extends Controller
{
    public function send(Request $request): Response
    {
        $body = $request->body();
        $mobile = preg_replace('/\D+/', '', (string) ($body['mobile'] ?? ''));
        $otp = trim((string) ($body['otp'] ?? ''));

        if ($mobile === null || !preg_match('/^\d{10,15}$/', $mobile)) {
            return $this->failure('mobile must contain 10 to 15 digits.', 422, 'validation_failed');
        }
        if (!preg_match('/^\d{4,6}$/', $otp)) {
            return $this->failure('otp must contain 4 to 6 digits.', 422, 'validation_failed');
        }

        try {
            $result = (new SmsGatewayService())->sendTestSms($mobile, $otp);
        } catch (RuntimeException $exception) {
            error_log('[SDL PSR API] SMS test delivery failed: ' . $exception->getMessage());
            return $this->failure('The SMS test request failed.', 503, 'sms_test_failed');
        }

        return $this->success([
            'mobile' => substr($mobile, 0, 2) . str_repeat('*', max(0, strlen($mobile) - 4)) . substr($mobile, -2),
            'gateway' => $result,
        ], 'Test SMS sent.');
    }
}
