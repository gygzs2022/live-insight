<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Audit;
use App\Core\Crypto;
use App\Core\Db;
use App\Core\Log;

/**
 * 数据源同步：把「已配置凭据的官方接口通道」变成零手工的定时拉取。
 *
 * 同一个入口被三处复用：
 *   1) 页面「数据接入 / 数据源」上的「同步一次」「同步全部」按钮
 *   2) bin/sync.php 定时任务（cron / Windows 任务计划）
 *   3) 未来接入 Webhook 时直接调 syncSource()
 *
 * 所有同步都会写 ingest_job（running → done/failed），并把结果回写到
 * data_source.last_run_at / last_status / last_error，便于页面与监控查看。
 */
final class SourceSync
{
    /** 官方接口通道（真正会发起网络请求的），与 CSV/手工/模拟区分开 */
    public const NETWORK_CODES = ['douyin_api', 'kuaishou_api', 'douyin_shop'];

    /**
     * 同步单个数据源。
     *
     * @param array $source data_source 行（需含 id/name/type/config_enc/enabled）
     * @param bool  $force  已停用的数据源是否也允许被定时任务拉取
     * @param int   $days   覆盖配置里的日期窗口（0 = 用配置里的 start_date/end_date）
     * @return array{ok:bool,source_id:int,code:string,label:string,session_id:int,rows:int,message:string,error:string,job_id:int}
     */
    public static function syncSource(array $source, bool $force = false, int $days = 0): array
    {
        $id = (int) ($source['id'] ?? 0);
        $code = (string) ($source['type'] ?? '');
        $label = (string) ($source['name'] ?? $code);
        $out = [
            'ok' => false,
            'source_id' => $id,
            'code' => $code,
            'label' => $label,
            'session_id' => 0,
            'rows' => 0,
            'message' => '',
            'error' => '',
            'job_id' => 0,
        ];

        if ($id <= 0 || $code === '') {
            $out['error'] = '数据源记录不完整';
            return $out;
        }
        if (!$force && (int) ($source['enabled'] ?? 0) !== 1) {
            $out['error'] = '数据源已停用，跳过（在「数据源」页启用后才会同步）';
            return $out;
        }

        $class = self::collectorClass($code);
        if ($class === null) {
            $out['error'] = '未找到采集器：' . $code;
            return $out;
        }

        try {
            $cfg = json_decode(Crypto::decrypt((string) ($source['config_enc'] ?? '')), true) ?: [];
        } catch (\Throwable $e) {
            $out['error'] = '数据源配置解密失败，请重新保存配置';
            return $out;
        }

        if ($days > 0) {
            $cfg['start_date'] = date('Y-m-d', time() - $days * 86400);
            $cfg['end_date'] = date('Y-m-d');
        }

        // 抖店订单归因通道：不产出「场次载荷」，走订单同步 + 归因
        if ($code === Shop\ShopOrderSync::CODE) {
            return self::syncShopOrders($source, $cfg, $out, $days);
        }

        $jobId = (int) Db::insert('ingest_job', [
            'data_source_id' => $id,
            'source' => $code,
            'status' => 'running',
            'message' => '开始同步：' . $label,
            'started_at' => date('Y-m-d H:i:s'),
        ]);
        $out['job_id'] = $jobId;

        try {
            $payload = $class::collect($cfg);
            $res = (new SessionIngestor())->ingest($payload, $code, ['note' => '数据源同步 #' . $id, 'job_id' => $jobId]);

            $rows = (int) ($res['rows'] ?? 0);
            $message = (string) ($res['message'] ?? '');
            Db::update('data_source', [
                'last_run_at' => date('Y-m-d H:i:s'),
                'last_status' => 'ok',
                'last_error' => '',
            ], 'id = ?', [$id]);
            Db::exec(
                'UPDATE ingest_job SET status = "done", session_id = ?, rows_total = ?, rows_ok = ?, message = ?, finished_at = ? WHERE id = ?',
                [(int) ($res['session_id'] ?? 0), $rows, $rows, mb_substr($message, 0, 500), date('Y-m-d H:i:s'), $jobId]
            );
            Audit::log('ingest.sync', 'data_source', (string) $id, ['session' => (int) ($res['session_id'] ?? 0)]);

            $out['ok'] = true;
            $out['session_id'] = (int) ($res['session_id'] ?? 0);
            $out['rows'] = $rows;
            $out['message'] = $message;
            return $out;
        } catch (\Throwable $e) {
            Log::error('source sync failed: ' . $e->getMessage(), ['source' => $id]);
            $err = mb_substr($e->getMessage(), 0, 500);
            Db::exec('UPDATE ingest_job SET status = "failed", message = ?, finished_at = ? WHERE id = ?', [$err, date('Y-m-d H:i:s'), $jobId]);
            Db::update('data_source', [
                'last_run_at' => date('Y-m-d H:i:s'),
                'last_status' => 'failed',
                'last_error' => $err,
            ], 'id = ?', [$id]);
            $out['error'] = $e->getMessage();
            return $out;
        }
    }

    /**
     * 抖店订单通道：拉订单 → 落 shop_order → 归因到场次（写 live_session.order_attr_*）。
     *
     * @param array $source data_source 行
     * @param array $cfg    解密后的配置
     * @param array $out    syncSource 的返回骨架（原地补充）
     * @return array{ok:bool,source_id:int,code:string,label:string,session_id:int,rows:int,message:string,error:string,job_id:int}
     */
    private static function syncShopOrders(array $source, array $cfg, array $out, int $days = 0): array
    {
        $id = (int) ($source['id'] ?? 0);
        $label = (string) ($source['name'] ?? Shop\ShopOrderSync::CODE);
        $jobId = (int) Db::insert('ingest_job', [
            'data_source_id' => $id,
            'source' => Shop\ShopOrderSync::CODE,
            'status' => 'running',
            'message' => '开始同步订单：' . $label,
            'started_at' => date('Y-m-d H:i:s'),
        ]);
        $out['job_id'] = $jobId;

        try {
            $res = Shop\ShopOrderSync::sync($source, $days);
            if (empty($res['ok'])) {
                throw new \RuntimeException((string) ($res['error'] ?? '订单同步失败'));
            }
            $message = (string) ($res['message'] ?? '订单同步完成');
            Db::update('data_source', [
                'last_run_at' => date('Y-m-d H:i:s'),
                'last_ok_at' => date('Y-m-d H:i:s'),
                'last_status' => 'ok',
                'last_error' => '',
            ], 'id = ?', [$id]);
            Db::exec(
                'UPDATE ingest_job SET status = "done", rows_total = ?, rows_ok = ?, message = ?, finished_at = ? WHERE id = ?',
                [(int) $res['orders'], (int) $res['orders'], mb_substr($message, 0, 500), date('Y-m-d H:i:s'), $jobId]
            );
            Audit::log('ingest.sync.orders', 'data_source', (string) $id, [
                'orders' => (int) $res['orders'],
                'sessions' => (int) $res['sessions'],
            ]);
            $out['ok'] = true;
            $out['rows'] = (int) $res['orders'];
            $out['message'] = $message;
            return $out;
        } catch (\Throwable $e) {
            Log::error('shop order sync failed: ' . $e->getMessage(), ['source' => $id]);
            $err = mb_substr($e->getMessage(), 0, 500);
            Db::exec('UPDATE ingest_job SET status = "failed", message = ?, finished_at = ? WHERE id = ?', [$err, date('Y-m-d H:i:s'), $jobId]);
            Db::update('data_source', [
                'last_run_at' => date('Y-m-d H:i:s'),
                'last_status' => 'failed',
                'last_error' => $err,
            ], 'id = ?', [$id]);
            $out['error'] = $e->getMessage();
            return $out;
        }
    }

    /**
     * 批量同步。默认只同步「已启用」且属于官方接口通道的数据源。
     *
     * @param string[]|null $codes 只同步这些采集器 code；null = 官方接口通道
     * @param bool $includeDisabled 是否包含已停用的数据源（定时任务一般 false）
     * @param int  $limit 最多同步多少个数据源，防止误配后一次打爆配额
     * @return array{ok:bool,total:int,success:int,failed:int,skipped:int,results:array,rows:int}
     */
    public static function syncAll(?array $codes = null, bool $includeDisabled = false, int $limit = 20, int $days = 0): array
    {
        $codes = $codes ?: self::NETWORK_CODES;
        $codes = array_values(array_filter(array_map('strval', $codes)));
        if ($codes === []) {
            return ['ok' => true, 'total' => 0, 'success' => 0, 'failed' => 0, 'skipped' => 0, 'results' => [], 'rows' => 0];
        }

        $in = implode(',', array_fill(0, count($codes), '?'));
        $sql = 'SELECT * FROM data_source WHERE type IN (' . $in . ')';
        $params = $codes;
        if (!$includeDisabled) {
            $sql .= ' AND enabled = 1';
        }
        $sql .= ' ORDER BY id ASC LIMIT ' . max(1, min(200, $limit));

        $sources = Db::all($sql, $params);
        $results = [];
        $success = 0;
        $failed = 0;
        $skipped = 0;
        $rows = 0;
        foreach ($sources as $source) {
            $r = self::syncSource($source, $includeDisabled, $days);
            $results[] = $r;
            if ($r['ok']) {
                $success++;
                $rows += (int) $r['rows'];
            } elseif ($r['error'] !== '' && strpos($r['error'], '已停用') !== false) {
                $skipped++;
            } else {
                $failed++;
            }
        }

        return [
            'ok' => $failed === 0,
            'total' => count($sources),
            'success' => $success,
            'failed' => $failed,
            'skipped' => $skipped,
            'rows' => $rows,
            'results' => $results,
        ];
    }

    /** 采集器 code → 类名（走 CollectorRegistry，避免控制器里重复扫目录） */
    public static function collectorClass(string $code): ?string
    {
        try {
            if (Collector\CollectorRegistry::has($code)) {
                return Collector\CollectorRegistry::resolve($code)['class'];
            }
        } catch (\Throwable $e) {
            Log::warn('collector resolve failed: ' . $e->getMessage(), ['code' => $code]);
        }
        $class = 'App\\Services\\Collector\\' . ucfirst(str_replace('_', '', $code)) . 'Collector';
        return class_exists($class) ? $class : null;
    }

    /** 当前已启用、可定时同步的数据源（页面与命令行都用来提示「还差什么」） */
    public static function enabledNetworkSources(): array
    {
        $in = implode(',', array_fill(0, count(self::NETWORK_CODES), '?'));
        return Db::all('SELECT * FROM data_source WHERE type IN (' . $in . ') AND enabled = 1 ORDER BY id ASC', self::NETWORK_CODES);
    }
}
