<?php
declare(strict_types=1);

namespace AvivaRide\Core;

final class Request
{
    private string $method;
    private string $path;
    private array $query;
    private array $body;
    private ?string $bearerToken;

    public function __construct(
        string $method,
        string $path,
        array $query = [],
        array $body = [],
        ?string $bearerToken = null
    ) {
        $this->method = strtoupper($method);
        $this->path = $path;
        $this->query = $query;
        $this->body = $body;
        $this->bearerToken = $bearerToken;
    }

    public static function fromGlobals(): self
    {
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        $uri = $_SERVER['REQUEST_URI'] ?? '/';
        $parsedPath = parse_url($uri, PHP_URL_PATH) ?: '/';

        // Normalise /api prefix regardless of subdirectory deployment
        $apiPos = strpos($parsedPath, '/api');
        if ($apiPos !== false) {
            $path = substr($parsedPath, $apiPos + 4);
        } else {
            $path = $parsedPath;
        }
        $path = '/' . trim($path, '/');
        if ($path === '//') {
            $path = '/';
        }

        $rawBody = file_get_contents('php://input');
        $body = [];
        if ($rawBody !== false && trim($rawBody) !== '') {
            $decoded = json_decode($rawBody, true);
            if (!is_array($decoded)) {
                throw new AppException('INVALID_JSON', 'Corps de requête JSON invalide.', 400);
            }
            $body = $decoded;
        }

        $authHeader = $_SERVER['HTTP_AUTHORIZATION']
            ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
            ?? null;
        if ($authHeader === null && function_exists('apache_request_headers')) {
            $headers = apache_request_headers();
            foreach ($headers as $k => $v) {
                if (strtolower((string)$k) === 'authorization') {
                    $authHeader = $v;
                    break;
                }
            }
        }

        $token = null;
        if (is_string($authHeader) && preg_match('/^Bearer\s+(.+)$/i', trim($authHeader), $m)) {
            $token = trim($m[1]);
        }

        return new self($method, $path, $_GET, $body, $token);
    }

    public function getMethod(): string
    {
        return $this->method;
    }

    public function getPath(): string
    {
        return $this->path;
    }

    public function getQuery(string $key, $default = null)
    {
        return $this->query[$key] ?? $default;
    }

    public function getAllQuery(): array
    {
        return $this->query;
    }

    public function getBody(): array
    {
        return $this->body;
    }

    public function input(string $key, $default = null)
    {
        return $this->body[$key] ?? $default;
    }

    public function getBearerToken(): ?string
    {
        return $this->bearerToken;
    }
}
