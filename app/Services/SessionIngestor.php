<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Db;
use App\Services\Collector\Support;

/**
 * 场次入库器：把采集层产出的归一化载荷（INTERFACES.md §1）落库。
 *
 * 设计要点
 * - 事务化：直播间/场次/分钟事实/聚合在同一个事务内完成，任一失败全部回滚；
 * - 幂等：以 (room_id, started_at) 唯一定位场次，重复导入复用 live_session.id，
 *         先删 metric_fact / metric_processed 再写，保证「重复上传行数不增」（AC-ING-02）；
 * - 补零：分钟序列按 minute_idx 覆盖 0..max 的连续区间，缺失分钟补 0 并标 is_filled=1；
 * - 任务审计：每次导入写一条 ingest_job（running → done/failed），含 rows_total/rows_ok/rows_fail/message；
 * - 聚合：peak/avg 由分钟序列计算，conversion_rate = order_count / uv，
 *         click_rate = click_count / uv，uv 为 0 时两个比率都记为 0（禁止除零）。
 */
final class SessionIngestor
{
    /** 单场最大分钟数（SMALLINT 容量与业务合理上限的折中） */
    public const MAX_MINUTES = 1440;

    /** 计数类字段上限（防止脏数据把 UNSIGNED 撑爆） */
    private const COUNT_MAX = 100000000;

    /** metric_fact.gmv 上限 DECIMAL(12,2) */
    private const FACT_MONEY_MAX = 9999999999.99;

    /** live_session 金额上限 DECIMAL(14,2) */
    private const SESSION_MONEY_MAX = 999999999999.99;

    /** DECIMAL(8,4) 比率上限 */
    private const RATE_MAX = 9999.9999;

    /**
     * 入库存档。
     *
     * @param array  $payload §1.1 归一化载荷
     * @param string $source  manual|csv|douyin_api|kuaishou_api|browser|mock|api
     * @param array  $meta    data_source_id / raw / note 等附加信息
     *
     * @return array{session_id:int,room_id:int,rows:int,created:bool,job_id:int,message:string}
     */
    public static function ingest(array $payload, string $source = 'manual', array $meta = []): array
    {
        $t0 = microtime(true);
        $source = self::source($source);
        $jobId = 0;
        $rowsOk = 0;
        $rowsFail = 0;
        $rowsTotal = 0;
        $errors = [];
        $sessionId = 0;
        $roomPk = 0;
        $created = false;
        $filled = 0;

        try {
            // 1) 任务先落一条 running（在事务之外，校验失败也能留下审计痕迹）
            $jobId = self::startJob($source, 0, $meta);

            // 2) 纯内存校验，坏载荷不进事务、不产生半截数据
            $prep = self::prepare($payload, $source, $meta);
            $rowsTotal = $prep['rows_total'];
            $errors = $prep['errors'];
            $rowsFail = count($errors);
            if ($rowsTotal > 0 || $jobId > 0) {
                Db::update('ingest_job', ['rows_total' => $rowsTotal], 'id = ?', [$jobId]);
            }

            Db::begin();

            // 3) 直播间 upsert / 场次幂等定位
            $roomPk = self::upsertRoom($prep['room'], $meta);
            [$sessionId, $created] = self::upsertSession($roomPk, $prep);

            // 4) 幂等重写分钟事实
            Db::exec('DELETE FROM metric_fact WHERE session_id = ?', [$sessionId]);
            Db::exec('DELETE FROM metric_processed WHERE session_id = ?', [$sessionId]);
            $rowsOk = self::writeFacts($sessionId, $prep['rows']);
            $filled = $prep['filled'];
            // 任务里 rows_ok 统计的是「源数据行里成功入库的行」= 写入行数 - 补零行数，
            // 这样 rows_ok + rows_fail = rows_total（文件数据行数），审计口径自洽。
            $rowsSourceOk = max(0, $rowsOk - $filled);

            // 5) 由分钟序列回写场次聚合
            $agg = self::recomputeAggregates($sessionId);

            Db::commit();

            // 任务状态在提交之后写，避免「事务提交失败但任务已标记 done」
            self::finishJob($jobId, 'done', $sessionId, $rowsSourceOk, $rowsFail, sprintf(
                '导入成功：写入 %d 分钟数据（补零 %d 分钟，跳过 %d 行），峰值在线 %d / 平均在线 %d，转化率 %.2f%%，点击率 %.2f%%',
                $rowsOk,
                $filled,
                $rowsFail,
                (int) $agg['peak_online'],
                (int) $agg['avg_online'],
                ((float) $agg['conversion_rate']) * 100,
                ((float) $agg['click_rate']) * 100
            ), $errors, $t0);

            $message = sprintf(
                '导入成功：场次 #%d（%s），%d 分钟数据（补零 %d），峰值在线 %d / 平均在线 %d，转化率 %.2f%%',
                $sessionId,
                $created ? '新建' : '幂等覆盖',
                $rowsOk,
                $filled,
                (int) $agg['peak_online'],
                (int) $agg['avg_online'],
                ((float) $agg['conversion_rate']) * 100
            );
            if ($rowsFail > 0) {
                $message .= '；' . $rowsFail . ' 行数据无效已跳过';
            }

            return [
                'session_id' => $sessionId,
                'room_id'    => $roomPk,
                'rows'       => $rowsOk,
                'created'    => $created,
                'job_id'     => $jobId,
                'message'    => $message,
                'room_code'  => $prep['room']['room_id'],
                'filled'     => $filled,
                'rows_fail'  => $rowsFail,
                'errors'     => $errors,
                'aggregates' => $agg,
            ];
        } catch (\Throwable $e) {
            Db::rollback();
            // 失败任务也要落库（事务外，保证回滚不影响审计）
            if ($jobId > 0) {
                self::finishJob($jobId, 'failed', $sessionId, max(0, $rowsOk - $filled), $rowsFail, $e->getMessage(), $errors, $t0);
            }
            throw $e;
        }
    }

    /**
     * 由 metric_fact 重算场次聚合并回写 live_session。
     * 无分钟数据时保留场次级原始值（直接调用采集器/手工录入的场次也能用）。
     */
    public static function recomputeAggregates(int $sessionId): array
    {
        $session = Db::one('SELECT * FROM live_session WHERE id = ?', [$sessionId]);
        if ($session === null) {
            throw new \InvalidArgumentException('场次不存在：id=' . $sessionId);
        }

        $facts = Db::all(
            'SELECT minute_idx, ts, online_viewers, entering, leaving, product_clicks, orders, gmv,'
            . ' comments, likes, shares, followers_added, is_filled'
            . ' FROM metric_fact WHERE session_id = ? ORDER BY minute_idx ASC',
            [$sessionId]
        );

        if ($facts === []) {
            // 纯场次级导入：比率仍按 order/uv、click/uv 派生（uv=0 记 0，禁止除零）
            $uv = (int) $session['uv'];
            $orders = (int) $session['order_count'];
            $clicks = (int) $session['click_count'];
            $cvr = $uv > 0 ? min(self::RATE_MAX, round($orders / $uv, 4)) : 0.0;
            $ctr = $uv > 0 ? min(self::RATE_MAX, round($clicks / $uv, 4)) : 0.0;

            // 没有分钟行，也要把「时长」与「数据质量分」补齐，否则详情页会显示 0 分钟 / 质量 0
            $duration = (int) ($session['duration_sec'] ?? 0);
            if ($duration <= 0 && (string) ($session['ended_at'] ?? '') !== '') {
                $duration = Support::diffSeconds((string) $session['started_at'], (string) $session['ended_at']);
            }
            $quality = self::completenessScore($session);

            $needUpdate = abs((float) $session['conversion_rate'] - $cvr) > 0.00005
                || abs((float) $session['click_rate'] - $ctr) > 0.00005
                || (int) ($session['duration_sec'] ?? 0) !== $duration
                || (int) ($session['quality_score'] ?? 0) !== $quality;
            if ($needUpdate) {
                Db::update('live_session', [
                    'conversion_rate' => $cvr,
                    'click_rate'      => $ctr,
                    'duration_sec'    => $duration,
                    'quality_score'   => $quality,
                ], 'id = ?', [$sessionId]);
            }
            return [
                'session_id'      => $sessionId,
                'rows'            => 0,
                'peak_online'     => (int) $session['peak_online'],
                'avg_online'      => (int) $session['avg_online'],
                'viewers_total'   => (int) $session['viewers_total'],
                'click_count'     => $clicks,
                'order_count'     => $orders,
                'gmv'             => (float) $session['gmv'],
                'conversion_rate' => $cvr,
                'click_rate'      => $ctr,
                'duration_sec'    => $duration,
                'quality_score'   => $quality,
                'filled'          => 0,
                'notice'          => '无分钟级数据：保留场次级数据（session 级导入）',
            ];
        }

        $n = count($facts);
        $sum = static function (string $key) use ($facts): float {
            $t = 0.0;
            foreach ($facts as $f) {
                $t += (float) $f[$key];
            }
            return $t;
        };

        $onlineSum = 0;
        $onlinePeak = 0;
        $filled = 0;
        $jumps = 0;
        $prevOnline = null;
        foreach ($facts as $f) {
            $o = (int) $f['online_viewers'];
            $onlineSum += $o;
            if ($o > $onlinePeak) {
                $onlinePeak = $o;
            }
            if ((int) $f['is_filled'] === 1) {
                $filled++;
            }
            if ($prevOnline !== null && $prevOnline > 0 && abs($o - $prevOnline) > 0.6 * $prevOnline) {
                $jumps++;
            }
            $prevOnline = $o;
        }

        $hadPeak = (int) ($session['peak_online'] ?? 0) > 0;
        $hadAvg = (int) ($session['avg_online'] ?? 0) > 0;
        $peak = $onlinePeak;
        $avg = (int) round($onlineSum / $n);
        if (!$hadPeak && $peak === 0) {
            $peak = (int) $session['peak_online'];
        }
        if (!$hadAvg && $avg === 0) {
            $avg = (int) $session['avg_online'];
        }

        // 观看人次：进入人数累加 + 首分钟在线（首分钟进场之前已在场的人）
        $viewers = (int) round($sum('entering') + (int) $facts[0]['online_viewers']);
        if ($viewers <= 0) {
            $viewers = (int) $session['viewers_total'];
        }

        // uv=0 时**不臆造** uv（契约：uv 为 0 则比率记 0），只给出提示
        $uv = (int) $session['uv'];
        $uvNotice = '';
        if ($uv <= 0) {
            $uvNotice = 'UV 缺失或为 0：转化率/点击率按 0 记录（禁止除零）';
        }

        $clicks = (int) round($sum('product_clicks'));
        $orders = (int) round($sum('orders'));
        $gmv = round($sum('gmv'), 2);

        // 比率：uv 为 0 时记 0，禁止除零；同时限制在 DECIMAL(8,4) 范围内
        $conversionRate = $uv > 0 ? min(self::RATE_MAX, round($orders / $uv, 4)) : 0.0;
        $clickRate = $uv > 0 ? min(self::RATE_MAX, round($clicks / $uv, 4)) : 0.0;

        $lastTs = (string) $facts[$n - 1]['ts'];
        $endedAt = (string) ($session['ended_at'] ?? '');
        $lastEnd = Support::addMinutes($lastTs, 1);
        if ($endedAt === '' || strtotime($endedAt) < strtotime($lastEnd)) {
            $endedAt = $lastEnd;
        }
        $durationSec = Support::diffSeconds((string) $session['started_at'], $endedAt);

        // 数据质量：补零越多、突变越多，分数越低（60~100）
        $fillPenalty = $n > 0 ? ($filled / $n) * 30 : 0;
        $jumpPenalty = $n > 0 ? ($jumps / $n) * 25 : 0;
        $quality = (int) round(max(60.0, min(100.0, 100 - $fillPenalty - $jumpPenalty)));

        $data = [
            'ended_at'        => $endedAt,
            'duration_sec'    => $durationSec,
            'viewers_total'   => self::count($viewers),
            'uv'              => self::count($uv),
            'peak_online'     => self::count($peak),
            'avg_online'      => self::count($avg),
            'new_followers'   => self::count($sum('followers_added')),
            'likes'           => self::count($sum('likes')),
            'comments'        => self::count($sum('comments')),
            'shares'          => self::count($sum('shares')),
            'order_count'     => self::count($orders),
            'click_count'     => self::count($clicks),
            'gmv'             => self::money($gmv, self::SESSION_MONEY_MAX),
            'conversion_rate' => $conversionRate,
            'click_rate'      => $clickRate,
            'quality_score'   => $quality,
            'status'          => 'ready',
        ];
        Db::update('live_session', $data, 'id = ?', [$sessionId]);

        return [
            'session_id'      => $sessionId,
            'rows'            => $n,
            'peak_online'     => $data['peak_online'],
            'avg_online'      => $data['avg_online'],
            'viewers_total'   => $data['viewers_total'],
            'uv'              => $data['uv'],
            'click_count'     => $data['click_count'],
            'order_count'     => $data['order_count'],
            'gmv'             => $data['gmv'],
            'conversion_rate' => $data['conversion_rate'],
            'click_rate'      => $data['click_rate'],
            'duration_sec'    => $durationSec,
            'filled'          => $filled,
            'quality_score'   => $quality,
            'notice'          => $uvNotice === '' ? '已由分钟序列重算' : ('已由分钟序列重算；' . $uvNotice),
        ];
    }

    /**
     * 删除某个直播间下的全部场次与分钟事实（仅用于测试/重置，按 room_id 前缀校验以防误删）。
     */
    public static function purgeRooms(string $roomIdPrefix): int
    {
        if ($roomIdPrefix === '') {
            return 0;
        }
        $rooms = Db::all('SELECT id FROM live_room WHERE room_id LIKE ?', [$roomIdPrefix . '%']);
        $n = 0;
        foreach ($rooms as $r) {
            $sessions = Db::all('SELECT id FROM live_session WHERE room_id = ?', [(int) $r['id']]);
            foreach ($sessions as $s) {
                $sid = (int) $s['id'];
                Db::exec('DELETE FROM metric_fact WHERE session_id = ?', [$sid]);
                Db::exec('DELETE FROM metric_processed WHERE session_id = ?', [$sid]);
                Db::exec('DELETE FROM ingest_job WHERE session_id = ?', [$sid]);
                Db::exec('DELETE FROM live_session WHERE id = ?', [$sid]);
                $n++;
            }
            Db::exec('DELETE FROM live_room WHERE id = ?', [(int) $r['id']]);
        }
        return $n;
    }

    // ------------------------------------------------------------------ 校验与归一化

    /**
     * 把载荷校验并整理成可直接入库的结构。任何结构性问题在这里抛出，不产生部分数据。
     *
     * @return array{room:array,session:array,rows:array,rows_total:int,errors:array,filled:int,raw:?string}
     */
    private static function prepare(array $payload, string $source, array $meta): array
    {
        $norm = Support::normalizePayload($payload, $source);
        $room = $norm['room'];
        $sess = $norm['session'];

        $roomCode = trim((string) ($room['room_id'] ?? ''));
        if ($roomCode === '') {
            throw new \InvalidArgumentException('缺少直播间编号（room.room_id），无法把场次挂到直播间');
        }
        if (mb_strlen($roomCode) > 96) {
            $roomCode = mb_substr($roomCode, 0, 96);
        }

        $startedRaw = $sess['started_at'] ?? '';
        $startedAt = Support::parseDateTime($startedRaw);
        if ($startedAt === null) {
            $shown = (is_scalar($startedRaw) && trim((string) $startedRaw) !== '') ? (string) $startedRaw : '(空)';
            throw new \InvalidArgumentException(
                '开播时间 session.started_at 缺失或格式不合法：' . $shown . '；要求 Y-m-d H:i:s（例：2026-11-10 20:00:00）'
            );
        }

        $endedAt = Support::parseDateTime($sess['ended_at'] ?? null);
        if ($endedAt !== null && strtotime($endedAt) < strtotime($startedAt)) {
            throw new \InvalidArgumentException(
                '结束时间早于开播时间：started_at=' . $startedAt . '，ended_at=' . $endedAt
            );
        }

        $roomData = [
            'platform'     => Support::platform((string) ($room['platform'] ?? 'douyin')),
            'room_id'      => $roomCode,
            'room_name'    => self::text((string) ($room['room_name'] ?? ''), 191),
            'anchor_name'  => self::text((string) ($room['anchor_name'] ?? ''), 96),
            'category'     => self::text((string) ($room['category'] ?? ''), 64),
            'follow_count' => self::count((float) ($room['follow_count'] ?? 0)),
        ];

        $sessionData = [
            'title'         => self::text((string) ($sess['title'] ?? ''), 191),
            'started_at'    => $startedAt,
            'ended_at'      => $endedAt,
            // 纯场次级导入（官方后台报表 / 手工录入）没有分钟行可推导时长，这里按起止时间算；
            // 有时长字段时（payload.session.duration_sec）优先用它，避免报表时长与时间戳不一致。
            'duration_sec'  => self::durationValue($sess['duration_sec'] ?? null, $startedAt, $endedAt),
            'viewers_total' => self::count((float) ($sess['viewers_total'] ?? 0)),
            'uv'            => self::count((float) ($sess['uv'] ?? 0)),
            'peak_online'   => self::count((float) ($sess['peak_online'] ?? 0)),
            'avg_online'    => self::count((float) ($sess['avg_online'] ?? 0)),
            'avg_stay_sec'  => self::count((float) ($sess['avg_stay_sec'] ?? 0)),
            'new_followers' => self::count((float) ($sess['new_followers'] ?? 0)),
            'likes'         => self::count((float) ($sess['likes'] ?? 0)),
            'comments'      => self::count((float) ($sess['comments'] ?? 0)),
            'shares'        => self::count((float) ($sess['shares'] ?? 0)),
            'gift_value'    => self::money((float) ($sess['gift_value'] ?? 0), self::SESSION_MONEY_MAX),
            'order_count'   => self::count((float) ($sess['order_count'] ?? 0)),
            'gmv'           => self::money((float) ($sess['gmv'] ?? 0), self::SESSION_MONEY_MAX),
            'click_count'   => self::count((float) ($sess['click_count'] ?? 0)),
            'source'        => $source,
            'source_ref'    => self::text((string) ($sess['source_ref'] ?? ''), 191),
        ];

        // ---- 分钟行逐行校验（错误进 errors，不中断整批）
        $rawRows = isset($payload['metrics']) && is_array($payload['metrics']) ? $payload['metrics'] : [];
        $rowsTotal = count($rawRows);
        $errors = [];
        $byIdx = [];
        $line = 0;
        foreach ($rawRows as $raw) {
            $line++;
            try {
                $row = self::factRow($raw, $startedAt, $line);
                $byIdx[$row['minute_idx']] = $row;
            } catch (\Throwable $e) {
                $errors[] = '第 ' . $line . ' 行：' . $e->getMessage();
            }
        }

        // 采集器可在 payload.report 里带回「原始文件行数 + 解析期被拒的行」，
        // 以便 ingest_job 记录 rows_total（= 文件数据行数）与 rows_fail（含解析期错误）。
        $report = (isset($payload['report']) && is_array($payload['report'])) ? $payload['report'] : [];
        if ($report !== []) {
            $reportErrors = [];
            foreach ((array) ($report['errors'] ?? []) as $err) {
                if (is_array($err) && isset($err['line'])) {
                    $reportErrors[] = '第 ' . (int) $err['line'] . ' 行：' . (string) ($err['reason'] ?? '格式错误');
                } elseif (is_string($err) && $err !== '') {
                    $reportErrors[] = $err;
                }
            }
            if ($reportErrors !== []) {
                $errors = array_merge($reportErrors, $errors);
            }
            if (isset($report['rows_total'])) {
                $rowsTotal = max($rowsTotal, (int) $report['rows_total']);
            }
        }

        if (count($rawRows) > 0 && $byIdx === []) {
            throw new \InvalidArgumentException(
                '全部 ' . $rowsTotal . ' 行分钟数据均无效，首条错误：' . ($errors[0] ?? '未知原因')
            );
        }
        ksort($byIdx);

        // ---- 补零：覆盖 0..max(minute_idx)，必要时延伸到 ended_at 对应的分钟数
        $maxIdx = $byIdx === [] ? -1 : (int) max(array_keys($byIdx));
        if ($byIdx === []) {
            // 完全没有分钟级数据（纯场次级导入）：不合成任何分钟行，
            // 否则会凭空补出成百上千行全 0 指标并污染聚合结果。
            $expected = 0;
        } else {
            $expected = $maxIdx + 1;
            if ($endedAt !== null) {
                $expected = max($expected, (int) ceil(Support::diffSeconds($startedAt, $endedAt) / 60));
            }
            $expected = min(self::MAX_MINUTES, max($expected, $maxIdx + 1));
        }

        $rows = [];
        $filled = 0;
        for ($i = 0; $i < $expected; $i++) {
            if (isset($byIdx[$i])) {
                $rows[] = $byIdx[$i];
                continue;
            }
            $rows[] = [
                'minute_idx'      => $i,
                'ts'              => Support::addMinutes($startedAt, $i),
                'online_viewers'  => 0,
                'entering'        => 0,
                'leaving'         => 0,
                'product_clicks'  => 0,
                'orders'          => 0,
                'gmv'             => 0.0,
                'comments'        => 0,
                'likes'           => 0,
                'shares'          => 0,
                'followers_added' => 0,
                'is_filled'       => 1,
            ];
            $filled++;
        }

        // 原始 JSON（供审计与回溯，超过 4MB 不存，避免 MEDIUMTEXT 撑爆）
        $rawJson = null;
        $candidate = $payload['session']['raw'] ?? ($payload['raw'] ?? null);
        if ($candidate !== null) {
            $encoded = is_string($candidate) ? $candidate : json_encode($candidate, JSON_UNESCAPED_UNICODE);
            if (is_string($encoded) && $encoded !== '' && strlen($encoded) <= 4000000) {
                $rawJson = $encoded;
            }
        }

        return [
            'room'        => $roomData,
            'session'     => $sessionData,
            'rows'        => $rows,
            'rows_total'  => $rowsTotal,
            'errors'      => $errors,
            'filled'      => $filled,
            'raw'         => $rawJson,
        ];
    }

    /**
     * 单行分钟数据校验。
     *
     * @return array 归一化后的 metric_fact 行
     */
    private static function factRow($raw, string $startedAt, int $line): array
    {
        if (!is_array($raw)) {
            throw new \InvalidArgumentException('不是对象/数组');
        }

        $idxRaw = $raw['minute_idx'] ?? null;
        $ts = Support::parseDateTime($raw['ts'] ?? null);

        $idx = null;
        if ($idxRaw !== null && $idxRaw !== '') {
            $p = Support::parseNumber($idxRaw);
            if ($p['kind'] === 'invalid') {
                throw new \InvalidArgumentException('minute_idx 不是数字：' . (is_scalar($idxRaw) ? (string) $idxRaw : gettype($idxRaw)));
            }
            if ($p['value'] !== null) {
                $idx = (int) $p['value'];
            }
        } elseif ($ts !== null) {
            $idx = (int) round(Support::diffSeconds($startedAt, $ts) / 60);
        }
        if ($idx === null) {
            throw new \InvalidArgumentException('缺少 minute_idx 且无法从 ts 推导');
        }
        if ($idx < 0 || $idx >= self::MAX_MINUTES) {
            throw new \InvalidArgumentException('minute_idx 超出范围 0~' . (self::MAX_MINUTES - 1) . '：' . $idx);
        }

        if ($ts === null) {
            $ts = Support::addMinutes($startedAt, $idx);
        }

        return [
            'minute_idx'      => $idx,
            'ts'              => $ts,
            'online_viewers'  => self::count(self::num($raw, 'online_viewers', 0)),
            'entering'        => self::count(self::num($raw, 'entering', 0)),
            'leaving'         => self::count(self::num($raw, 'leaving', 0)),
            'product_clicks'  => self::count(self::num($raw, 'product_clicks', 0)),
            'orders'          => self::count(self::num($raw, 'orders', 0)),
            'gmv'             => self::money(self::num($raw, 'gmv', 0), self::FACT_MONEY_MAX, 'gmv'),
            'comments'        => self::count(self::num($raw, 'comments', 0)),
            'likes'           => self::count(self::num($raw, 'likes', 0)),
            'shares'          => self::count(self::num($raw, 'shares', 0)),
            'followers_added' => self::count(self::num($raw, 'followers_added', 0)),
            'is_filled'       => 0,
        ];
    }

    /** 读取一个数值字段并校验（空→默认值，非法/负数/超限→抛异常） */
    private static function num(array $raw, string $key, float $default): float
    {
        if (!array_key_exists($key, $raw) || $raw[$key] === null || $raw[$key] === '') {
            return $default;
        }
        $p = Support::parseNumber($raw[$key]);
        if ($p['kind'] === 'invalid') {
            throw new \InvalidArgumentException(
                $key . ' 不是合法数值：' . (is_scalar($raw[$key]) ? (string) $raw[$key] : gettype($raw[$key]))
            );
        }
        if ($p['value'] === null) {
            return $default;
        }
        if ($p['value'] < 0) {
            throw new \InvalidArgumentException($key . ' 不能为负数：' . $p['value']);
        }
        if ($p['value'] > self::SESSION_MONEY_MAX) {
            throw new \InvalidArgumentException($key . ' 超出合理范围：' . $p['value']);
        }
        return $p['value'];
    }

    // ------------------------------------------------------------------ 落库细节

    /** 直播间存在则轻量更新名称等信息，不存在则创建 */
    private static function upsertRoom(array $room, array $meta): int
    {
        $existing = Db::one(
            'SELECT id, room_name, anchor_name, category, follow_count FROM live_room WHERE platform = ? AND room_id = ? LIMIT 1',
            [$room['platform'], $room['room_id']]
        );
        if ($existing !== null) {
            $patch = [];
            if ($room['room_name'] !== '') {
                $patch['room_name'] = $room['room_name'];
            }
            if ($room['anchor_name'] !== '') {
                $patch['anchor_name'] = $room['anchor_name'];
            }
            if ($room['category'] !== '') {
                $patch['category'] = $room['category'];
            }
            if ((int) $room['follow_count'] > (int) $existing['follow_count']) {
                $patch['follow_count'] = $room['follow_count'];
            }
            if ($patch !== []) {
                Db::update('live_room', $patch, 'id = ?', [(int) $existing['id']]);
            }
            return (int) $existing['id'];
        }

        try {
            return Db::insert('live_room', [
                'platform'     => $room['platform'],
                'room_id'      => $room['room_id'],
                'room_name'    => $room['room_name'],
                'anchor_name'  => $room['anchor_name'],
                'category'     => $room['category'],
                'follow_count' => $room['follow_count'],
                'note'         => self::text((string) ($meta['note'] ?? ''), 255),
            ]);
        } catch (\PDOException $e) {
            // 并发下可能刚好被别人插入，回查一次
            if ((string) $e->getCode() === '23000') {
                $id = Db::value(
                    'SELECT id FROM live_room WHERE platform = ? AND room_id = ?',
                    [$room['platform'], $room['room_id']]
                );
                if ($id !== null) {
                    return (int) $id;
                }
            }
            throw $e;
        }
    }

    /**
     * 幂等定位场次：同 (room_id, started_at) 复用 id 并更新字段。
     *
     * @return array{0:int,1:bool} [session_id, created]
     */
    private static function upsertSession(int $roomPk, array $prep): array
    {
        $sess = $prep['session'];
        $existing = Db::one(
            'SELECT id, session_no, raw_json FROM live_session WHERE room_id = ? AND started_at = ? LIMIT 1',
            [$roomPk, $sess['started_at']]
        );

        $data = $sess;
        if ($prep['raw'] !== null) {
            $data['raw_json'] = $prep['raw'];
        }

        if ($existing !== null) {
            $id = (int) $existing['id'];
            Db::update('live_session', $data, 'id = ?', [$id]);
            return [$id, false];
        }

        $lastNo = (int) Db::value('SELECT MAX(session_no) FROM live_session WHERE room_id = ?', [$roomPk], 0);
        $data['room_id'] = $roomPk;
        $data['session_no'] = $lastNo + 1;
        $data['status'] = 'ready';

        try {
            return [Db::insert('live_session', $data), true];
        } catch (\PDOException $e) {
            if ((string) $e->getCode() === '23000') {
                $id = Db::value(
                    'SELECT id FROM live_session WHERE room_id = ? AND started_at = ?',
                    [$roomPk, $sess['started_at']]
                );
                if ($id !== null) {
                    Db::update('live_session', $data, 'id = ?', [(int) $id]);
                    return [(int) $id, false];
                }
            }
            throw $e;
        }
    }

    /** 批量写入分钟事实，返回写入行数 */
    private static function writeFacts(int $sessionId, array $rows): int
    {
        if ($rows === []) {
            return 0;
        }
        $cols = [
            'session_id', 'minute_idx', 'ts', 'online_viewers', 'entering', 'leaving',
            'product_clicks', 'orders', 'gmv', 'comments', 'likes', 'shares',
            'followers_added', 'is_filled',
        ];
        $chunkSize = 120;                     // 120 * 14 = 1680 占位符，远低于驱动上限
        $written = 0;
        foreach (array_chunk($rows, $chunkSize) as $chunk) {
            $values = [];
            $params = [];
            foreach ($chunk as $r) {
                $values[] = '(' . implode(',', array_fill(0, count($cols), '?')) . ')';
                $params[] = $sessionId;
                $params[] = $r['minute_idx'];
                $params[] = $r['ts'];
                $params[] = $r['online_viewers'];
                $params[] = $r['entering'];
                $params[] = $r['leaving'];
                $params[] = $r['product_clicks'];
                $params[] = $r['orders'];
                $params[] = $r['gmv'];
                $params[] = $r['comments'];
                $params[] = $r['likes'];
                $params[] = $r['shares'];
                $params[] = $r['followers_added'];
                $params[] = $r['is_filled'];
            }
            $sql = 'INSERT INTO metric_fact (`' . implode('`,`', $cols) . '`) VALUES ' . implode(',', $values);
            Db::exec($sql, $params);
            $written += count($chunk);
        }
        return $written;
    }

    // ------------------------------------------------------------------ 任务日志

    private static function startJob(string $source, int $rowsTotal, array $meta): int
    {
        return Db::insert('ingest_job', [
            'data_source_id' => (int) ($meta['data_source_id'] ?? 0),
            'session_id'     => 0,
            'source'         => $source,
            'status'         => 'running',
            'rows_total'     => $rowsTotal,
            'rows_ok'        => 0,
            'rows_fail'      => 0,
            'message'        => '导入中…',
        ]);
    }

    private static function finishJob(
        int $jobId,
        string $status,
        int $sessionId,
        int $rowsOk,
        int $rowsFail,
        string $message,
        array $errors,
        float $startedAt
    ): void {
        try {
            $detail = json_encode([
                'elapsed_ms' => (int) round((microtime(true) - $startedAt) * 1000),
                'errors'     => array_slice($errors, 0, 50),
                'error_count' => count($errors),
            ], JSON_UNESCAPED_UNICODE);
            Db::update('ingest_job', [
                'session_id'  => $sessionId,
                'status'      => $status,
                'rows_ok'     => $rowsOk,
                'rows_fail'   => $rowsFail,
                'message'     => self::text($message, 500),
                'detail'      => $detail === false ? null : $detail,
                'finished_at' => date('Y-m-d H:i:s'),
            ], 'id = ?', [$jobId]);
        } catch (\Throwable $e) {
            // 任务日志失败不能掩盖真正的业务异常
            if (class_exists('\\App\\Core\\Log')) {
                \App\Core\Log::warn('ingest_job 写入失败', ['job_id' => $jobId, 'error' => $e->getMessage()]);
            }
        }
    }

    // ------------------------------------------------------------------ 小工具

    private static function source(string $source): string
    {
        $s = strtolower(trim($source));
        $allowed = ['manual', 'csv', 'douyin_api', 'kuaishou_api', 'browser', 'mock', 'api'];
        if (!in_array($s, $allowed, true)) {
            $s = 'manual';
        }
        return $s;
    }

    /** UTF-8 安全截断到列宽 */
    private static function text(string $s, int $max): string
    {
        $s = trim($s);
        if ($s === '') {
            return '';
        }
        return mb_strlen($s) > $max ? mb_substr($s, 0, $max) : $s;
    }

    /** 计数类字段：截断到 [0, COUNT_MAX] */
    private static function count(float $v): int
    {
        if (!is_finite($v) || $v <= 0) {
            return 0;
        }
        return (int) min(self::COUNT_MAX, round($v));
    }

    /** 金额字段：保留 2 位、限制在 DECIMAL 范围内，负数归零 */
    private static function money(float $v, float $max, string $field = 'gmv'): float
    {
        if (!is_finite($v) || $v <= 0) {
            return 0.0;
        }
        return round(min($max, $v), 2);
    }

    /**
     * 场次时长（秒）：优先 payload.session.duration_sec，其次 started_at→ended_at 的差值。
     * 纯场次级导入（官方后台报表）没有分钟行，必须靠这里补齐，否则页面会显示 0 分钟。
     */
    private static function durationValue($raw, string $startedAt, ?string $endedAt): int
    {
        $given = is_numeric($raw) ? (int) $raw : 0;
        if ($given > 0) {
            return min(self::MAX_MINUTES * 60, $given);
        }
        if ($endedAt === null || $endedAt === '') {
            return 0;
        }

        return max(0, min(self::MAX_MINUTES * 60, Support::diffSeconds($startedAt, $endedAt)));
    }

    /**
     * 无分钟数据时的「数据完整性分」（0–100，落在 60–100 区间）。
     *
     * 说明：分钟级质量分看补零率与突变率；纯场次级导入没有这两项，
     * 因此改为看 9 个核心字段有多少个是有效值 —— 分数含义在页面上标注为「字段完整度」。
     */
    private static function completenessScore(array $session): int
    {
        $fields = ['viewers_total', 'uv', 'peak_online', 'avg_online', 'avg_stay_sec', 'click_count', 'order_count', 'gmv', 'new_followers'];
        $hits = 0;
        foreach ($fields as $field) {
            if ((float) ($session[$field] ?? 0) > 0) {
                $hits++;
            }
        }

        return (int) max(60, min(100, 60 + (int) round(40 * $hits / count($fields))));
    }
}
