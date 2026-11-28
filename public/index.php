<?php
declare(strict_types=1);

/**
 * 单一入口。Web 服务器把文档根指向 public/ 目录（Apache/Nginx），
 * 开发环境可用 php -S 127.0.0.1:8181 -t public public/index.php 之外的路由回退脚本。
 */

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Csrf;
use App\Core\Request;
use App\Core\Router;

$router = new Router();
require APP_PATH . '/routes.php';

// 表单/页面 POST 校验 CSRF；API 走 Token 鉴权，不校验 CSRF。
if (Request::isPost() && !Request::isApi()) {
    Csrf::verifyOrFail();
}

$router->fallback(function (): void {
    if (Request::isApi()) {
        \App\Core\Response::json(['ok' => false, 'error' => '接口不存在', 'code' => 404], 404);
    }
    abort(404, '页面不存在');
});

$router->dispatch(Request::method(), Request::path());
