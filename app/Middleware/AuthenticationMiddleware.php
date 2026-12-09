<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Services\TokenService;
use SDL\Framework\MiddlewareInterface;
use SDL\Framework\Request;
use SDL\Framework\Response;
use Throwable;

final class AuthenticationMiddleware implements MiddlewareInterface
{
    public function process(Request $request, callable $next): Response
    {
        $header = trim((string) $request->header('authorization', ''));
        if ($header === '' || !preg_match('/^Bearer\s+(.+)$/i', $header, $matches)) {
            return $this->unauthorized('A valid bearer access token is required.');
        }
        $rawToken = $matches[1];

        try {
            $verified = (new TokenService())->verifyAccessToken($rawToken);
            $claims = $verified['claims'];
            $employeeId = (int) $claims['sub'];
        } catch (Throwable $exception) {
            $message = strtolower((string) getenv('APP_ENV')) === 'local'
                ? 'The access token is invalid or expired: ' . $exception->getMessage()
                : 'The access token is invalid or expired.';
            error_log('[SDL PSR API] Authentication failed for ' . $request->path() . ': ' . $exception->getMessage());
            return $this->unauthorized($message);
        }

        $request->setAttribute('authenticated_employee_id', $employeeId);
        $request->setAttribute('authenticated_employee', [
            'login_id' => $claims['login_id'] ?? null,
            'emp_id' => $employeeId,
        ]);
        return $next($request);
    }

    private function unauthorized(string $message): Response
    {
        return Response::json([
            'success' => false, 'message' => $message,
            'error' => ['code' => 'unauthorized'], 'meta' => ['version' => 'v1'],
        ], 401, ['WWW-Authenticate' => 'Bearer realm="sdl-psr-api"']);
    }
}
