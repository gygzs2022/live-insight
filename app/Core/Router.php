<?php
declare(strict_types=1);

namespace App\Core;

/**
 * 极简路由：支持 {param} 占位符，处理器签名 function (array $params): void
 */
final class Router
{
    /** @var array<int, array{method:string, pattern:string, regex:string, handler:callable}> */
    private array $routes = [];
    private $fallback = null;

    /** 把 [Controller::class, 'method'] 归一化为可调用对象 */
    private function normalize($handler): callable
    {
        if (is_array($handler) && isset($handler[0], $handler[1]) && is_string($handler[0]) && class_exists($handler[0])) {
            $instance = new $handler[0]();
            if (!is_callable([$instance, $handler[1]])) {
                throw new \RuntimeException('控制器方法不存在：' . $handler[0] . '::' . $handler[1]);
            }
            return [$instance, $handler[1]];
        }
        if (!is_callable($handler)) {
            throw new \RuntimeException('路由处理器不可调用');
        }
        return $handler;
    }

    public function get(string $pattern, $handler): void
    {
        $this->add('GET', $pattern, $handler);
    }

    public function post(string $pattern, $handler): void
    {
        $this->add('POST', $pattern, $handler);
    }

    public function any(string $pattern, $handler): void
    {
        $this->add('GET', $pattern, $handler);
        $this->add('POST', $pattern, $handler);
    }

    public function add(string $method, string $pattern, $handler): void
    {
        $this->routes[] = [
            'method'  => strtoupper($method),
            'pattern' => $pattern,
            'regex'   => $this->compile($pattern),
            'handler' => $this->normalize($handler),
        ];
    }

    public function fallback($handler): void
    {
        $this->fallback = $handler === null ? null : $this->normalize($handler);
    }

    private function compile(string $pattern): string
    {
        $regex = preg_replace_callback('/\{([a-zA-Z_][a-zA-Z0-9_]*)\}/', function (array $m): string {
            return '(?P<' . $m[1] . '>[^/]+)';
        }, $pattern);
        return '#^' . $regex . '$#u';
    }

    public function dispatch(string $method, string $path): void
    {
        $method = strtoupper($method);
        $path = $path === '' ? '/' : $path;
        $pathMatched = false;

        foreach ($this->routes as $route) {
            if (!preg_match($route['regex'], $path, $m)) {
                continue;
            }
            $pathMatched = true;
            if ($route['method'] !== $method) {
                continue;
            }
            $params = [];
            foreach ($m as $k => $v) {
                if (is_string($k)) {
                    $params[$k] = $v;
                }
            }
            ($route['handler'])($params);
            return;
        }

        if ($pathMatched) {
            abort(405, '请求方法不被允许');
        }

        if ($this->fallback !== null) {
            ($this->fallback)([]);
            return;
        }
        abort(404, '页面不存在');
    }
}
