<?php
/**
 * 总览
 * 变量：$cur,$prev,$recent,$trendCount,$platforms,$rooms,$alerts,$openAlerts,$charts,$hasData
 */
if (!function_exists('delta_of')) {
    function delta_of($now, $before): array
    {
        $now = (float) $now;
        $before = (float) $before;
        if ($before <= 0) {
            return ['', 'flat'];
        }
        $d = ($now - $before) / $before * 100;
        $sign = $d > 0 ? '+' : '';
        return [$sign . number_format($d, 1) . '% 环比', $d > 1 ? 'up' : ($d < -1 ? 'down' : 'flat')];
    }
}
[$gmvD, $gmvT] = delta_of($cur['gmv'] ?? 0, $prev['gmv'] ?? 0);
[$peakD, $peakT] = delta_of($cur['peak'] ?? 0, $prev['peak'] ?? 0);
[$stayD, $stayT] = delta_of($cur['stay'] ?? 0, $prev['stay'] ?? 0);
[$vicD, $vicT] = delta_of($cur['viewers'] ?? 0, $prev['viewers'] ?? 0);
$quality = round((float) ($cur['quality'] ?? 0), 1);
$badgeLevel = $quality >= 85 ? 'good' : ($quality >= 70 ? 'info' : ($quality >= 55 ? 'warn' : 'bad'));
?>
<?php if (!$hasData): ?>
  <div class="card">
    <div class="card-b">
      <div class="empty empty-cta">
        <span class="big">📥</span>
        <div><b>还没有任何直播场次数据</b></div>
        <div class="small muted">系统不采集模拟数据。请在「数据源」页配置抖音 / 快手开放平台凭据并同步，或从平台后台导出 CSV 上传；也可先手工录入一场。</div>
        <div class="btn-row mt8">
          <a class="btn primary" href="<?= e(url('/ingest')) ?>">去接入数据</a>
          <a class="btn" href="<?= e(url('/sources')) ?>">配置平台接口</a>
        </div>
      </div>
    </div>
  </div>
<?php else: ?>

<div class="kpi-grid">
  <div class="kpi">
    <div class="label">近 30 天场次</div>
    <div class="value"><?= fmt_int((int) ($cur['c'] ?? 0)) ?><small>场</small></div>
    <div class="delta flat">累计观看 <?= num_short((int) ($cur['viewers'] ?? 0)) ?> 人次</div>
  </div>
  <div class="kpi">
    <div class="label">累计成交金额 GMV</div>
    <div class="value"><?= fmt_money_short((float) ($cur['gmv'] ?? 0)) ?></div>
    <div class="delta <?= $gmvT ?>"><?= e($gmvD ?: '较上周期无对比') ?></div>
  </div>
  <div class="kpi">
    <div class="label">场均峰值在线</div>
    <div class="value"><?= num_short((int) round((float) ($cur['peak'] ?? 0))) ?></div>
    <div class="delta <?= $peakT ?>"><?= e($peakD ?: '较上周期无对比') ?></div>
  </div>
  <div class="kpi">
    <div class="label">人均停留时长</div>
    <div class="value"><?= fmt_duration((int) round((float) ($cur['stay'] ?? 0))) ?></div>
    <div class="delta <?= $stayT ?>"><?= e($stayD ?: '平台口径') ?></div>
  </div>
  <div class="kpi">
    <div class="label">待处理告警</div>
    <div class="value"><?= fmt_int($openAlerts) ?><small>条</small></div>
    <div class="delta flat"><a href="<?= e(url('/alerts')) ?>">查看告警中心 →</a></div>
  </div>
</div>

<div class="split mt16">
  <div class="card">
    <div class="card-h">
      <h3>流量走势</h3>
      <span class="sub">最近 <?= (int) $trendCount ?> 场 · 分钟级聚合成场次</span>
      <div class="right">
        <span class="legend tiny"><span><i style="background:var(--ch-s1)"></i>峰值在线</span><span><i style="background:var(--ch-s2)"></i>平均在线</span></span>
        <span class="badge muted"><?= e(source_label((string) ($recent[0]['source'] ?? 'manual'))) ?> 数据</span>
      </div>
    </div>
    <div class="card-b">
      <div class="chart tall" data-chart="line" data-src="chart-trend"></div>
      <hr class="hr">
      <div class="flex between items-center mb8">
        <div class="small">每场 GMV</div>
        <div class="axis-note">柱高为当场 GMV（元）</div>
      </div>
      <div class="chart short" data-chart="bars" data-src="chart-gmv"></div>
    </div>
  </div>

  <div class="card">
    <div class="card-h"><h3>结构与质量</h3><span class="sub">近 30 天</span></div>
    <div class="card-b">
      <?php if ($charts['platform']['items']): ?>
        <div class="flex between items-center">
          <div style="width:170px;height:170px" data-chart="donut" data-src="chart-platform"></div>
          <div class="rows" style="flex:1">
            <?php foreach ($platforms as $p): ?>
              <div class="row">
                <div class="grow">
                  <div class="t1"><?= e(platform_label((string) $p['platform'])) ?></div>
                  <div class="t2"><?= fmt_money_short((float) $p['gmv']) ?> GMV</div>
                </div>
                <div class="num"><?= (int) $p['n'] ?> 场</div>
              </div>
            <?php endforeach; ?>
          </div>
        </div>
      <?php else: ?>
        <div class="empty">近 30 天没有场次</div>
      <?php endif; ?>

      <hr class="hr">
      <div class="flex between items-center mb8">
        <div class="small">数据质量分（清洗后）</div>
        <span class="badge <?= $badgeLevel ?>"><?= $quality ?> 分</span>
      </div>
      <div class="bar"><i style="width:<?= max(2, min(100, $quality)) ?>%"></i></div>
      <div class="tiny muted mt8">质量分综合缺失率、裁剪率、异常密度；低于 60 分的场次建议补齐分钟级数据后再用于预测。</div>

      <hr class="hr">
      <div class="small mb8">GMV 贡献 Top 直播间</div>
      <div class="meter-list">
        <?php $gmvTop = max(1, (float) ($rooms[0]['gmv'] ?? 1)); foreach ($rooms as $r): ?>
          <div class="meter">
            <span class="truncate" title="<?= e((string) $r['room_name']) ?>"><?= e(mb_substr((string) $r['room_name'], 0, 8)) ?></span>
            <span class="bar"><i style="width:<?= round((float) $r['gmv'] / $gmvTop * 100) ?>%"></i></span>
            <span class="v"><?= fmt_money_short((float) $r['gmv']) ?></span>
          </div>
        <?php endforeach; ?>
        <?php if (!$rooms): ?><div class="tiny muted">暂无数据</div><?php endif; ?>
      </div>
    </div>
  </div>
</div>

<div class="grid g2 mt16">
  <div class="card">
    <div class="card-h">
      <h3>最近场次</h3>
      <div class="right"><a class="btn ghost sm" href="<?= e(url('/sessions')) ?>">全部场次</a></div>
    </div>
    <div class="table-wrap">
      <table class="table">
        <thead>
          <tr>
            <th>直播间 / 场次</th><th class="num">峰值在线</th><th class="num">GMV</th><th class="num">转化率</th><th>质量</th><th></th>
          </tr>
        </thead>
        <tbody>
        <?php foreach ($recent as $s): ?>
          <tr>
            <td>
              <a class="name" href="<?= e(url('/sessions/' . (int) $s['id'])) ?>"><?= e((string) ($s['title'] ?: '未命名场次')) ?></a>
              <div class="muted"><?= e(platform_label((string) $s['platform'])) ?> · <?= e((string) $s['room_name']) ?> · <?= fmt_dt((string) $s['started_at'], 'm-d H:i') ?></div>
            </td>
            <td class="num"><?= num_short((int) $s['peak_online']) ?></td>
            <td class="num"><?= fmt_money_short((float) $s['gmv']) ?></td>
            <td class="num"><?= fmt_pct((float) $s['conversion_rate']) ?></td>
            <td>
              <?php $q = (float) $s['quality_score']; ?>
              <span class="badge <?= $q >= 85 ? 'good' : ($q >= 60 ? 'info' : 'warn') ?>"><?= round($q) ?></span>
            </td>
            <td class="right"><a class="btn ghost sm" href="<?= e(url('/sessions/' . (int) $s['id'])) ?>">复盘</a></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>

  <div class="card">
    <div class="card-h">
      <h3>最新告警</h3>
      <span class="sub">异常与阈值</span>
      <div class="right"><a class="btn ghost sm" href="<?= e(url('/alerts')) ?>">告警中心</a></div>
    </div>
    <div class="card-b">
      <?php if (!$alerts): ?>
        <div class="empty"><span class="big">✅</span>暂无告警，数据平稳</div>
      <?php else: ?>
        <div class="timeline">
          <?php foreach ($alerts as $a): ?>
            <?php $lv = $a['level'] === 'critical' ? 'bad' : ($a['level'] === 'warn' ? 'warn' : 'good'); ?>
            <div class="tl-item <?= $lv ?>">
              <div class="rail"></div>
              <div class="txt">
                <div><b><?= e((string) $a['message']) ?></b></div>
                <div class="tiny muted"><?= e((string) $a['metric']) ?> · <?= e($a['status'] === 'open' ? '待处理' : '已确认') ?> · <?= ago((string) $a['created_at']) ?></div>
              </div>
              <?php if ((int) $a['session_id'] > 0): ?>
                <a class="btn ghost sm" href="<?= e(url('/sessions/' . (int) $a['session_id'])) ?>">查看</a>
              <?php endif; ?>
            </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
      <div class="notice mt16">
        <b>盯盘建议：</b>告警来源于场内分钟级数据的滚动统计；播后复盘请优先看「掉人点」与「转化漏斗断裂处」。
      </div>
    </div>
  </div>
</div>

<script type="application/json" id="chart-trend"><?= json_encode($charts['trend'], JSON_UNESCAPED_UNICODE) ?></script>
<script type="application/json" id="chart-gmv"><?= json_encode($charts['gmv'], JSON_UNESCAPED_UNICODE) ?></script>
<script type="application/json" id="chart-platform"><?= json_encode($charts['platform'], JSON_UNESCAPED_UNICODE) ?></script>
<?php endif; ?>
