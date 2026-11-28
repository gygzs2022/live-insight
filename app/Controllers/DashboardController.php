<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Db;
use App\Core\View;

final class DashboardController
{
    public function index(array $params): void
    {
        Auth::requireLogin();

        $since = date('Y-m-d H:i:s', strtotime('-30 days'));
        $prevSince = date('Y-m-d H:i:s', strtotime('-60 days'));

        $cur = Db::one(
            'SELECT COUNT(*) AS c, COALESCE(SUM(gmv),0) AS gmv, COALESCE(AVG(peak_online),0) AS peak,
                    COALESCE(AVG(avg_stay_sec),0) AS stay, COALESCE(SUM(viewers_total),0) AS viewers,
                    COALESCE(AVG(conversion_rate),0) AS cvr, COALESCE(AVG(quality_score),0) AS quality
             FROM live_session WHERE started_at >= ?', [$since]
        ) ?: [];
        $prev = Db::one(
            'SELECT COUNT(*) AS c, COALESCE(SUM(gmv),0) AS gmv, COALESCE(AVG(peak_online),0) AS peak,
                    COALESCE(AVG(avg_stay_sec),0) AS stay, COALESCE(SUM(viewers_total),0) AS viewers,
                    COALESCE(AVG(conversion_rate),0) AS cvr
             FROM live_session WHERE started_at >= ? AND started_at < ?', [$prevSince, $since]
        ) ?: [];

        $sessions = Db::all(
            'SELECT s.id, s.title, s.started_at, s.duration_sec, s.peak_online, s.avg_online, s.viewers_total,
                    s.gmv, s.order_count, s.conversion_rate, s.avg_stay_sec, s.quality_score, s.source, s.status,
                    r.platform, r.room_name, r.anchor_name
             FROM live_session s JOIN live_room r ON r.id = s.room_id
             ORDER BY s.started_at DESC LIMIT 14'
        );
        $recent = array_slice($sessions, 0, 8);
        $trendRows = array_reverse($sessions);

        $platforms = Db::all(
            'SELECT r.platform, COUNT(*) AS n, COALESCE(SUM(s.gmv),0) AS gmv
             FROM live_session s JOIN live_room r ON r.id = s.room_id
             WHERE s.started_at >= ? GROUP BY r.platform ORDER BY n DESC', [$since]
        );

        $rooms = Db::all(
            'SELECT r.id, r.room_name, r.platform, r.anchor_name, COUNT(*) AS n,
                    COALESCE(SUM(s.gmv),0) AS gmv, COALESCE(AVG(s.peak_online),0) AS peak
             FROM live_session s JOIN live_room r ON r.id = s.room_id
             WHERE s.started_at >= ? GROUP BY r.id, r.room_name, r.platform, r.anchor_name
             ORDER BY gmv DESC LIMIT 5', [$since]
        );

        $alerts = Db::all(
            'SELECT e.id, e.metric, e.level, e.message, e.status, e.created_at, e.session_id
             FROM alert_event e ORDER BY e.id DESC LIMIT 6'
        );
        $alertCount = (int) Db::value('SELECT COUNT(*) FROM alert_event WHERE status = "open"');

        // 趋势图数据
        $labels = [];
        $peakSeries = [];
        $avgSeries = [];
        $gmvSeries = [];
        foreach ($trendRows as $s) {
            $labels[] = date('m-d', strtotime((string) $s['started_at']));
            $peakSeries[] = (int) $s['peak_online'];
            $avgSeries[] = (int) $s['avg_online'];
            $gmvSeries[] = round((float) $s['gmv'], 2);
        }

        $charts = [
            'trend' => [
                'labels' => $labels,
                'series' => [
                    ['name' => '峰值在线', 'color' => '#4c7bff', 'data' => $peakSeries],
                    ['name' => '平均在线', 'color' => '#22d3ee', 'data' => $avgSeries, 'area' => false],
                ],
            ],
            'gmv' => [
                'labels' => $labels,
                'values' => $gmvSeries,
                'color' => '#8b5cf6',
            ],
            'platform' => [
                'items' => array_map(static fn ($p) => [
                    'name' => platform_label((string) $p['platform']),
                    'value' => (int) $p['n'],
                ], $platforms),
                'centerLabel' => '场次',
            ],
        ];

        View::render('overview', [
            'title' => '总览',
            'crumb' => '最近 30 天经营视图 · ' . date('Y-m-d'),
            'cur' => $cur,
            'prev' => $prev,
            'recent' => $recent,
            'trendCount' => count($trendRows),
            'platforms' => $platforms,
            'rooms' => $rooms,
            'alerts' => $alerts,
            'openAlerts' => $alertCount,
            'charts' => $charts,
            'hasData' => count($sessions) > 0,
        ]);
    }
}
