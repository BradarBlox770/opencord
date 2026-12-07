<?php
declare(strict_types=1);

namespace opencord;

final class router
{
    /** @var array<string, array<int, array{pattern:string, handler:callable}>> */
    private array $routes = [];

    public function get(string $path, callable $handler): void { $this->add('GET', $path, $handler); }
    public function post(string $path, callable $handler): void { $this->add('POST', $path, $handler); }
    public function patch(string $path, callable $handler): void { $this->add('PATCH', $path, $handler); }
    public function put(string $path, callable $handler): void { $this->add('PUT', $path, $handler); }
    public function delete(string $path, callable $handler): void { $this->add('DELETE', $path, $handler); }

    private function add(string $method, string $path, callable $handler): void
    {
        $parts = preg_split('/(\\{[a-zA-Z_][a-zA-Z0-9_]*\\*?\\})/', $path, -1, PREG_SPLIT_DELIM_CAPTURE);
        $pattern = '';
        foreach ($parts as $part) {
            if (preg_match('/^\\{([a-zA-Z_][a-zA-Z0-9_]*)(\\*)?\\}$/', $part, $match)) {
                $pattern .= '(?P<' . $match[1] . '>' . (($match[2] ?? '') === '*' ? '.*' : '[^/]+') . ')';
            } else {
                $pattern .= preg_quote($part, '#');
            }
        }
        $literalPath = preg_replace('/\{[a-zA-Z_][a-zA-Z0-9_]*\*?\}/', '', $path) ?? $path;
        $this->routes[$method][] = [
            'pattern' => '#^' . $pattern . '$#D',
            'handler' => $handler,
            'specificity' => strlen($literalPath),
            'path_length' => strlen($path),
        ];
        // Fixed path segments must win over equivalent parameterized routes.
        // For example, /messages/search must not be captured by /messages/{id}.
        usort($this->routes[$method], static function (array $left, array $right): int {
            return ($right['specificity'] <=> $left['specificity'])
                ?: ($right['path_length'] <=> $left['path_length']);
        });
    }

    public function dispatch(): void
    {
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';

        foreach ($this->routes[$method] ?? [] as $route) {
            if (preg_match($route['pattern'], $path, $matches)) {
                $params = [];
                foreach ($matches as $key => $value) {
                    if (is_string($key)) {
                        $params[$key] = rawurldecode((string)$value);
                    }
                }
                ($route['handler'])($params);
                return;
            }
        }

        if (str_starts_with($path, '/api/')) {
            // Unknown route means the original client requested an API that OpenCord
            // has not registered for this HTTP method/path combination.
            $query = [];
            foreach ($_GET as $key => $value) {
                if (preg_match('/authorization|token|password|secret|cookie|email|session|code|key/i', (string)$key)) {
                    $query[$key] = '[REDACTED]';
                } else {
                    $query[$key] = is_scalar($value) ? mb_substr((string)$value, 0, 200) : '[complex]';
                }
            }
            error_log('[OpenCord API MISSING] ' . json_encode([
                'method' => $method,
                'path' => $path,
                'query' => $query,
                'content_type' => $_SERVER['CONTENT_TYPE'] ?? null,
            ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            response::json(['message' => 'Unknown API endpoint', 'code' => 0], 404);
        }

        http_response_code(404);
        header('Content-Type: text/html; charset=utf-8');
        $file = OPENCORD_ROOT . '/public/error/404.html';
        if (is_file($file)) {
            readfile($file);
        } else {
            echo 'Not Found';
        }
    }
}
