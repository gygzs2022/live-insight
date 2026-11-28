<?php
declare(strict_types=1);

namespace App\Services\Collector;

/**
 * 模拟采集器（演示/压测/回归用）。
 *
 * 真实感设计（全部由 seed 决定，同 seed 结果逐字节可复现）：
 * 1. 晚会高峰双峰曲线：开播后 22%~32% 第一峰（进场高峰），62%~75% 第二峰（转化高峰）；
 * 2. 3~5 个活动爆点（秒杀/福袋），2~5 分钟尖峰后回落；
 * 3. 少量掉线（1~2 次，在线人数瞬间跌 25%~45% 后缓慢恢复）；
 * 4. GMV / 订单相对在线人数滞后 1~2 分钟（先有人、后成交）；
 * 5. 开播前 3 分钟为暖场，成交几乎为 0。
 *
 * 分钟间的守恒关系成立：online[i] = online[i-1] + entering[i] - leaving[i]。
 */
final class MockCollector implements Collector
{
    /**
     * 是否允许在生产界面出现。
     *
     * 默认关闭：模拟通道只服务开发/回归测试（tests/collector_test.php 直接调用本类，
     * 不经过注册表与界面）。要临时放开可设 config('collect.enable_mock')=true，
     * 或安装器加 --demo 参数（安装器只在 CLI 内部使用本类生成演示数据，不会打开界面入口）。
     */
    public static function enabled(): bool
    {
        return (bool) config('collect.mock_enabled', false);
    }

    public static function code(): string
    {
        return 'mock';
    }

    public static function label(): string
    {
        return '模拟数据';
    }

    public static function description(): string
    {
        return '无需任何平台授权，按 seed 生成一场真实感的 40~240 分钟直播数据，用于演示与压测。';
    }

    public static function configFields(): array
    {
        return [
            ['key' => 'platform', 'label' => '平台', 'type' => 'select', 'required' => true,
                'options' => Support::platformOptions(), 'default' => 'douyin',
                'help' => '用于区分直播间所属平台'],
            ['key' => 'room_id', 'label' => '直播间ID', 'type' => 'text', 'required' => true,
                'placeholder' => 'mock-001', 'help' => '演示可用任意字符串；建议以 mock- 开头便于清理'],
            ['key' => 'room_name', 'label' => '直播间名称', 'type' => 'text', 'required' => false,
                'placeholder' => '服饰内衣旗舰店', 'default' => '演示直播间'],
            ['key' => 'anchor', 'label' => '主播昵称', 'type' => 'text', 'required' => false,
                'placeholder' => '小美', 'default' => '演示主播'],
            ['key' => 'category', 'label' => '品类', 'type' => 'text', 'required' => false,
                'placeholder' => '服饰内衣', 'default' => '服饰内衣'],
            ['key' => 'seed', 'label' => '随机种子', 'type' => 'number', 'required' => false,
                'placeholder' => '20261111', 'default' => 20261111,
                'help' => '相同种子生成完全相同的数据，便于复现与回归测试'],
            ['key' => 'date', 'label' => '开播日期', 'type' => 'text', 'required' => false,
                'placeholder' => '2026-11-10', 'help' => '格式 YYYY-MM-DD，默认今天'],
            ['key' => 'start_time', 'label' => '开播时间', 'type' => 'text', 'required' => false,
                'placeholder' => '20:00', 'default' => '20:00',
                'help' => '晚间 19~22 点开播会生成更高的在线峰值'],
            ['key' => 'duration', 'label' => '时长（分钟）', 'type' => 'number', 'required' => false,
                'placeholder' => '120', 'default' => 120, 'help' => '允许 40~240，超出会自动收敛到边界'],
            ['key' => 'title', 'label' => '场次标题', 'type' => 'text', 'required' => false,
                'placeholder' => '双11 预热场'],
        ];
    }

    public static function sampleConfig(): array
    {
        return [
            'platform'   => 'douyin',
            'room_id'    => 'mock-001',
            'room_name'  => '演示直播间',
            'anchor'     => '演示主播',
            'category'   => '服饰内衣',
            'seed'       => 20261111,
            'date'       => date('Y-m-d'),
            'start_time' => '20:00',
            'duration'   => 120,
            'title'      => '演示场次',
        ];
    }

    public static function collect(array $config): array
    {
        $roomId = Support::str($config, 'room_id');
        if ($roomId === '') {
            throw new \RuntimeException('模拟采集缺少「直播间ID」（room_id）：请填写任意字符串，如 mock-001');
        }

        $duration = Support::clampInt(Support::float($config, 'duration', 120), 40, 240);
        $seed     = Support::int($config, 'seed', 20261111);
        if ($seed === 0) {
            $seed = 20261111;
        }
        $rng = self::rng($seed);

        $date = Support::str($config, 'date', date('Y-m-d'));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            throw new \RuntimeException('模拟采集的「开播日期」格式应为 YYYY-MM-DD，收到：' . $date);
        }
        $startTime = Support::str($config, 'start_time', '20:00');
        if (!preg_match('/^\d{1,2}:\d{2}(:\d{2})?$/', $startTime)) {
            throw new \RuntimeException('模拟采集的「开播时间」格式应为 HH:MM，收到：' . $startTime);
        }
        $startedAtRaw = Support::parseDateTime($date . ' ' . $startTime);
        if ($startedAtRaw === null) {
            throw new \RuntimeException('模拟采集无法解析开播时间：' . $date . ' ' . $startTime);
        }
        $startedAt = $startedAtRaw;
        $hour = (int) date('G', (int) strtotime($startedAt));

        // ---------------- 基础流量量级（按开播时段）
        if ($hour >= 19 || $hour <= 1) {
            $base = $rng->uniform(3800, 9200);       // 晚高峰
        } elseif ($hour >= 12 && $hour <= 14) {
            $base = $rng->uniform(1600, 3800);       // 午休
        } elseif ($hour >= 8 && $hour <= 11) {
            $base = $rng->uniform(900, 2200);        // 上午
        } else {
            $base = $rng->uniform(500, 1600);        // 凌晨/下午低谷
        }

        // ---------------- 双峰 + 基线漂移
        $h1Center = (int) round($duration * $rng->uniform(0.22, 0.32));
        $h1Sigma  = $duration * $rng->uniform(0.10, 0.14);
        $h1Amp    = $base * $rng->uniform(0.50, 0.85);
        $h2Center = (int) round($duration * $rng->uniform(0.62, 0.75));
        $h2Sigma  = $duration * $rng->uniform(0.08, 0.12);
        $h2Amp    = $base * $rng->uniform(0.75, 1.15);
        $drift    = $base * $rng->uniform(0.30, 0.55);
        $trend    = $rng->uniform(0.10, 0.30);       // 整体缓慢抬升

        // ---------------- 活动爆点（3~5 个）
        $spikeCount = $rng->int(3, 5);
        $spikes = [];
        for ($k = 0; $k < $spikeCount; $k++) {
            $at = $rng->int(6, max(7, $duration - 7));
            $spikes[] = [
                'at'   => $at,
                'amp'  => $base * $rng->uniform(0.22, 0.55),
                'sig'  => max(1.2, $rng->uniform(1.2, 2.6)),
            ];
        }

        // ---------------- 掉线事件（1~2 次，短场次可能没有）
        $dipCount = $duration >= 70 ? $rng->int(1, 2) : $rng->int(0, 1);
        $dips = [];
        for ($k = 0; $k < $dipCount; $k++) {
            $dips[] = [
                'at'    => $rng->int(5, max(6, $duration - 5)),
                'width' => $rng->int(1, 2),
                'depth' => $rng->uniform(0.25, 0.45),
            ];
        }

        // ---------------- 目标在线曲线
        $target = [];
        for ($i = 0; $i < $duration; $i++) {
            $v = $drift * (1 + $trend * $i / $duration);
            $v += $h1Amp * exp(-(($i - $h1Center) ** 2) / (2 * $h1Sigma ** 2));
            $v += $h2Amp * exp(-(($i - $h2Center) ** 2) / (2 * $h2Sigma ** 2));
            foreach ($spikes as $sp) {
                $v += $sp['amp'] * exp(-(($i - $sp['at']) ** 2) / (2 * $sp['sig'] ** 2));
            }
            foreach ($dips as $dp) {
                if ($i >= $dp['at'] && $i < $dp['at'] + $dp['width']) {
                    $v *= (1 - $dp['depth']);
                }
            }
            $v *= 1 + $rng->gauss(0, 0.035);      // ±3.5% 噪点
            $target[$i] = max(30.0, $v);
        }

        // ---------------- 由目标曲线推导 entering / leaving（守恒）
        $churn = $rng->uniform(0.020, 0.055);     // 每分钟自然流失率
        $online = [];
        $entering = [];
        $leaving = [];
        $prev = (int) round($target[0] * 0.55);
        for ($i = 0; $i < $duration; $i++) {
            $want = (int) round($target[$i]);
            $leave = (int) round($prev * $churn + $rng->gauss(0, max(2, $prev * 0.01)));
            $leave = max(0, $leave);
            $enter = max(0, $want - $prev + $leave);
            $cur = max(0, $prev + $enter - $leave);
            $online[$i] = $cur;
            $entering[$i] = $enter;
            $leaving[$i] = $leave;
            $prev = $cur;
        }

        // ---------------- 带货链路（转化滞后 1~2 分钟）
        $lag        = $rng->int(1, 2);
        $clickRatio = $rng->uniform(0.15, 0.35);  // 新进场观众 → 商品点击
        $orderRatio = $rng->uniform(0.18, 0.32);  // 点击 → 下单
        $aov        = $rng->uniform(79, 259);     // 客单价
        $maxOnline  = max(1, max($online));

        // 先算点击序列，再按 lag 偏移算订单，实现「GMV 滞后于在线人数」
        // 点击按「进场流量」而不是「在线存量」计算，避免累计点击超过 UV（点击率 > 100% 的失真）
        $clicks = [];
        $heat = [];
        for ($i = 0; $i < $duration; $i++) {
            $heat[$i] = $online[$i] / $maxOnline;     // 0~1 热度
            $clickRaw = $entering[$i] * $clickRatio * (0.55 + 0.85 * $heat[$i]) + $rng->gauss(0, 0.8);
            $clicks[$i] = max(0, (int) round($clickRaw));
        }

        $metrics = [];
        for ($i = 0; $i < $duration; $i++) {
            $src = max(0, $i - $lag);
            $pace = $i < 3 ? 0.12 : 1.0;          // 前 3 分钟暖场
            $orderRaw = $clicks[$src] * $orderRatio * $pace * (0.75 + 0.5 * $heat[$i]);
            $orderRaw += max(0, $rng->gauss(0, 0.5));
            $orders = max(0, (int) round($orderRaw));

            $gmv = round($orders * $aov * (1 + $rng->gauss(0, 0.08)), 2);

            $comments = max(0, (int) round($online[$i] * $rng->uniform(0.004, 0.012) + $rng->gauss(0, 1.2)));
            $likes    = max(0, (int) round($online[$i] * $rng->uniform(0.030, 0.090) + $rng->gauss(0, 3)));
            $shares   = max(0, (int) round($likes * $rng->uniform(0.030, 0.080)));
            $follows  = max(0, (int) round($entering[$i] * $rng->uniform(0.010, 0.040) + $rng->gauss(0, 0.8)));

            $metrics[] = [
                'minute_idx'      => $i,
                'ts'              => Support::addMinutes($startedAt, $i),
                'online_viewers'  => $online[$i],
                'entering'        => $entering[$i],
                'leaving'         => $leaving[$i],
                'product_clicks'  => $clicks[$i],
                'orders'          => $orders,
                'gmv'             => $gmv,
                'comments'        => $comments,
                'likes'           => $likes,
                'shares'          => $shares,
                'followers_added' => $follows,
            ];
        }

        // ---------------- 场次级聚合（与分钟序列严格一致）
        $sum = static function (string $k) use ($metrics): float {
            $t = 0.0;
            foreach ($metrics as $m) {
                $t += (float) $m[$k];
            }
            return $t;
        };
        $viewersTotal = (int) round($sum('entering') + $online[0]);
        $uv = max(1, (int) round($viewersTotal * $rng->uniform(0.72, 0.90)));
        $peak = max($online);
        $avg = (int) round(array_sum($online) / $duration);
        $avgStay = Support::clampInt(90 + $duration * $rng->uniform(0.6, 1.6), 30, 3600);
        $gmvTotal = round($sum('gmv'), 2);

        $roomName = Support::str($config, 'room_name', '演示直播间');
        $anchor   = Support::str($config, 'anchor', '演示主播');
        $title    = Support::str($config, 'title', $roomName . ' ' . $date . ' 场');

        return Support::normalizePayload([
            'room'    => [
                'platform'     => Support::platform(Support::str($config, 'platform', 'douyin')),
                'room_id'      => $roomId,
                'room_name'    => $roomName,
                'anchor_name'  => $anchor,
                'category'     => Support::str($config, 'category', '服饰内衣'),
                'follow_count' => Support::int($config, 'follow_count', (int) round($rng->uniform(8000, 260000))),
            ],
            'session' => [
                'title'         => $title,
                'started_at'    => $startedAt,
                'ended_at'      => Support::addMinutes($startedAt, $duration),
                'viewers_total' => $viewersTotal,
                'uv'            => $uv,
                'peak_online'   => $peak,
                'avg_online'    => $avg,
                'avg_stay_sec'  => $avgStay,
                'new_followers' => (int) round($sum('followers_added')),
                'likes'         => (int) round($sum('likes')),
                'comments'      => (int) round($sum('comments')),
                'shares'        => (int) round($sum('shares')),
                'gift_value'    => round($gmvTotal * $rng->uniform(0.01, 0.04), 2),
                'order_count'   => (int) round($sum('orders')),
                'gmv'           => $gmvTotal,
                'click_count'   => (int) round($sum('product_clicks')),
                'source'        => 'mock',
                'source_ref'    => 'mock:seed=' . $seed . ':minutes=' . $duration,
            ],
            'metrics' => $metrics,
        ], 'mock');
    }

    public static function selfTest(array $config): array
    {
        $log = [];
        $roomId = Support::str($config, 'room_id');
        // 自检只是探活：未填 room_id 时用样例值，不视为通道故障
        if ($roomId === '') {
            $sample = self::sampleConfig();
            $config = array_merge($sample, $config);
            $log[] = '未填写 room_id，自检改用样例值 ' . $sample['room_id'] . '（正式采集需填写真实直播间ID）。';
        }
        $duration = Support::clampInt(Support::float($config, 'duration', 120), 40, 240);
        $seed = Support::int($config, 'seed', 20261111);
        $log[] = '模拟通道不需要任何平台授权，可直接生成数据。';
        $log[] = '时长将被限制在 40~240 分钟，当前配置：' . $duration . ' 分钟。';
        $log[] = '随机种子：' . $seed . '（相同种子生成完全相同的数据）。';
        try {
            $probe = self::collect(array_merge($config, ['duration' => 40]));
            $n = count($probe['metrics']);
            $log[] = '试生成 40 分钟样本：' . $n . ' 分钟数据，峰值在线 ' . $probe['session']['peak_online']
                . '，GMV ' . $probe['session']['gmv'];
            return ['ok' => true, 'message' => '模拟通道可用（无需授权）', 'log' => $log];
        } catch (\Throwable $e) {
            return ['ok' => false, 'message' => '模拟数据生成失败：' . $e->getMessage(), 'log' => $log];
        }
    }

    /**
     * 确定性随机源（xorshift32 + Box-Muller）。
     * 自实现而不依赖 mt_rand，保证跨 PHP 版本、跨机器完全可复现。
     */
    private static function rng(int $seed): object
    {
        return new class ($seed) {
            private int $state;

            public function __construct(int $seed)
            {
                $this->state = ($seed & 0x7fffffff) ?: 2463534242;
            }

            /** 下一 32 位无符号整数 */
            private function next(): int
            {
                $x = $this->state & 0xffffffff;
                $x ^= (($x << 13) & 0xffffffff);
                $x ^= ($x >> 17);
                $x ^= (($x << 5) & 0xffffffff);
                $this->state = $x & 0xffffffff;
                return $this->state;
            }

            /** [0,1) 均匀分布 */
            public function unit(): float
            {
                return $this->next() / 4294967296.0;
            }

            public function uniform(float $a, float $b): float
            {
                return $a + ($b - $a) * $this->unit();
            }

            /** [a,b] 闭区间整数 */
            public function int(int $a, int $b): int
            {
                if ($b <= $a) {
                    return $a;
                }
                return $a + (int) floor($this->unit() * ($b - $a + 1));
            }

            /** 正态分布（Box-Muller） */
            public function gauss(float $mean = 0.0, float $sd = 1.0): float
            {
                $u1 = max($this->unit(), 1e-9);
                $u2 = $this->unit();
                $z = sqrt(-2.0 * log($u1)) * cos(2.0 * M_PI * $u2);
                return $mean + $z * $sd;
            }
        };
    }
}
