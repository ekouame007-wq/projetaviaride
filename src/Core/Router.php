<?php
declare(strict_types=1);

namespace AvivaRide\Core;

use AvivaRide\Config\Env;
use Throwable;

final class Router
{
    private array $routes = [];

    public function add(string $method, string $pattern, callable $handler): void
    {
        $regex = preg_replace('/\{([a-zA-Z0-9_]+)\}/', '(?P<$1>[^/]+)', $pattern);
        $this->routes[] = [
            'method'  => strtoupper($method),
            'pattern' => '#^' . $regex . '$#',
            'handler' => $handler,
        ];
    }

    public function dispatch(Request $request): void
    {
        if ($request->getMethod() === 'OPTIONS') {
            Response::applyCorsHeaders();
            http_response_code(204);
            return;
        }

        try {
            $method = $request->getMethod();
            $path = $request->getPath();

            foreach ($this->routes as $route) {
                if ($route['method'] !== $method) {
                    continue;
                }
                if (preg_match($route['pattern'], $path, $matches)) {
                    $params = [];
                    foreach ($matches as $key => $val) {
                        if (is_string($key)) {
                            $params[$key] = $val;
                        }
                    }
                    ($route['handler'])($request, $params);
                    return;
                }
            }

            Response::error('ROUTE_NOT_FOUND', 'Point d\'accès API introuvable.', 404, [
                'method' => $method,
                'path'   => $path,
            ]);
        } catch (AppException $e) {
            Response::error($e->getErrorCode(), $e->getMessage(), $e->getStatusCode(), $e->getDetails());
        } catch (Throwable $e) {
            $details = Env::get('APP_ENV', 'production') === 'development'
                ? ['exception' => get_class($e), 'message' => $e->getMessage()]
                : [];
            Response::error('INTERNAL_ERROR', 'Une erreur interne est survenue.', 500, $details);
        }
    }
}
