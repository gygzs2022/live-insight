<?php
declare(strict_types=1);

namespace App\Core;

/**
 * 视图渲染：视图文件 + 可选布局。
 */
final class View
{
    public static function render(string $view, array $data = [], ?string $layout = 'layout'): void
    {
        $file = APP_PATH . '/Views/' . str_replace('.', '/', $view) . '.php';
        if (!is_file($file)) {
            throw new \RuntimeException('视图不存在：' . $view);
        }
        extract($data, EXTR_SKIP);
        ob_start();
        include $file;
        $content = ob_get_clean();

        if ($layout === null) {
            echo $content;
            return;
        }
        $layoutFile = APP_PATH . '/Views/' . $layout . '.php';
        if (!is_file($layoutFile)) {
            echo $content;
            return;
        }
        include $layoutFile;
    }

    /** 渲染局部视图并返回字符串 */
    public static function partial(string $view, array $data = []): string
    {
        $file = APP_PATH . '/Views/' . str_replace('.', '/', $view) . '.php';
        if (!is_file($file)) {
            return '';
        }
        extract($data, EXTR_SKIP);
        ob_start();
        include $file;
        return (string) ob_get_clean();
    }

    public static function exists(string $view): bool
    {
        return is_file(APP_PATH . '/Views/' . str_replace('.', '/', $view) . '.php');
    }
}
