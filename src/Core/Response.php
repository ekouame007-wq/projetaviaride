<?php
declare(strict_types=1);

namespace AvivaRide\Core;

use AvivaRide\Config\Env;

final class Response
{
    public static function applyCorsHeaders(): void
    {
        $origin = Env::get('CORS_ORIGIN', '*');
        if (!headers_sent()) {
            header('Access-Control-Allow-Origin: ' . $origin);
            header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');
            header('Access-Control-Allow-Headers: Content-Type, Authorization');
            header('Content-Type: application/json; charset=utf-8');
        }
    }

    public static function json(array $payload, int $status = 200): void
    {
        self::applyCorsHeaders();
        http_response_code($status);
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public static function success($data, int $status = 200): void
    {
        self::json(['data' => $data], $status);
    }

    public static function error(string $code, string $message, int $status = 400, array $details = []): void
    {
        self::json([
            'error' => [
                'code'    => $code,
                'message' => $message,
                'details' => (object)$details,
            ],
        ], $status);
    }
}
