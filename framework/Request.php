<?php

declare(strict_types=1);

namespace SDL\Framework;

final class Request
{
    private array $routeParams = [];
    private array $attributes = [];

    public function __construct(
        private readonly string $method,
        private readonly string $path,
        private readonly array $query = [],
        private readonly array $headers = [],
        private readonly array $body = [],
        private readonly array $server = []
    ) {
    }

    public static function fromGlobals(): self
    {
        $contentLength = filter_var($_SERVER['CONTENT_LENGTH'] ?? null, FILTER_VALIDATE_INT);
        $maxBodyBytes = filter_var(getenv('REQUEST_MAX_BODY_BYTES') ?: '1048576', FILTER_VALIDATE_INT);
        if ($maxBodyBytes === false || $maxBodyBytes < 1024 || $maxBodyBytes > 52428800) {
            $maxBodyBytes = 1048576;
        }
        if ($contentLength !== false && $contentLength > $maxBodyBytes) {
            throw new HttpException(413, 'Request body is too large.', 'request_too_large');
        }

        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        $uri = $_SERVER['REQUEST_URI'] ?? '/';
        $path = parse_url($uri, PHP_URL_PATH);
        $path = is_string($path) && $path !== '' ? $path : '/';
        $path = '/' . trim($path, '/');
        if ($path === '//') {
            $path = '/';
        }

        // When deployed below a shared Apache path such as
        // /myspace/sfm_mobapp, remove that prefix before route matching.
        // Requests deployed at the domain root remain unchanged.
        $basePath = rtrim((string) (getenv('APP_BASE_PATH') ?: ''), '/');
        if (
            $basePath !== ''
            && ($path === $basePath || str_starts_with($path, $basePath . '/'))
        ) {
            $path = substr($path, strlen($basePath)) ?: '/';
        }

        $headers = function_exists('getallheaders') ? getallheaders() : [];
        foreach ($_SERVER as $key => $value) {
            if (str_starts_with($key, 'HTTP_')) {
                $name = str_replace(' ', '-', ucwords(strtolower(str_replace('_', ' ', substr($key, 5)))));
                $headers[$name] ??= $value;
            }
        }

        $raw = file_get_contents('php://input');
        $body = [];
        if (is_string($raw) && trim($raw) !== '') {
            $contentType = strtolower((string) ($headers['Content-Type'] ?? $headers['content-type'] ?? ''));
            if (str_contains($contentType, 'application/json')) {
                try {
                    $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
                } catch (\JsonException $exception) {
                    throw new HttpException(400, 'Malformed JSON request body', 'invalid_json');
                }

                if (!is_array($decoded)) {
                    throw new HttpException(400, 'JSON body must be an object or array', 'invalid_json_shape');
                }
                $body = $decoded;
            } else {
                $body = $_POST;
            }
        } else {
            $body = $_POST;
        }

        return new self($method, $path, $_GET, self::normalizeHeaders($headers), $body, $_SERVER);
    }

    private static function normalizeHeaders(array $headers): array
    {
        $normalized = [];
        foreach ($headers as $name => $value) {
            $normalized[strtolower((string) $name)] = is_array($value) ? implode(', ', $value) : (string) $value;
        }
        return $normalized;
    }

    public function method(): string { return $this->method; }
    public function path(): string { return $this->path; }
    public function query(): array { return $this->query; }
    public function body(): array { return $this->body; }
    public function all(): array { return array_merge($this->query, $this->body); }
    public function header(string $name, ?string $default = null): ?string
    {
        return $this->headers[strtolower($name)] ?? $default;
    }
    public function routeParam(string $name, mixed $default = null): mixed
    {
        return $this->routeParams[$name] ?? $default;
    }
    public function routeParams(): array { return $this->routeParams; }
    public function setRouteParams(array $params): void { $this->routeParams = $params; }
    public function setAttribute(string $name, mixed $value): void { $this->attributes[$name] = $value; }
    public function attribute(string $name, mixed $default = null): mixed { return $this->attributes[$name] ?? $default; }
    public function ip(): string { return (string) ($this->server['REMOTE_ADDR'] ?? 'unknown'); }
}
