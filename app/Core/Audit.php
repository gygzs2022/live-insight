<?php
declare(strict_types=1);

namespace App\Core;

final class Audit
{
    public static function log(string $action, string $targetType = '', ?string $targetId = '', array $detail = []): void
    {
        try {
            Db::insert('audit_log', [
                'user_id'     => Auth::id(),
                'action'      => $action,
                'target_type' => $targetType,
                'target_id'   => (string) ($targetId ?? ''),
                'detail'      => $detail ? json_encode($detail, JSON_UNESCAPED_UNICODE) : null,
                'ip'          => Request::ip(),
                'created_at'  => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            Log::warn('审计日志写入失败', ['error' => $e->getMessage()]);
        }
    }
}
