<?php
/**
 * 场次复盘详情（升级版：结论置顶 / 锚点目录 / 异常点展开 / 复盘结论 / 软删除提示）
 * 变量：$session,$facts,$anomalies,$peaks,$valleys,$segments,$funnel,$corr,$forecast,$quality,$aiLatest,$metrics,$charts
 *       +$grade,$isDeleted,$reviewNote,$reviewedAt,$reviewedBy,$dataCutoff,$anomalyContext
 */
$q = (float) $session['quality_score'];
$qLevel = $quality['level'] ?? ($q >= 85 ? '优' : ($q >= 70 ? '良' : ($q >= 55 ? '一般' : '警示')));
$canWrite = \App\Core\Auth::can('session.write');
$canAnalyze = \App\Core\Auth::can('analytics');

$aj = $aiLatest ? (json_decode((string) $aiLatest['content_json'], true) ?: []) : [];
$healthScore = isset($aj['health']['score']) ? (float) $aj['health']['score'] : $q;
$healthLevel = (string) ($aj['health']['level'] ?? $qLevel);
$headline = trim((string) ($aj['headline'] ?? ''));
if ($headline === '') {
    $headline = '本场质量分 ' . round($q) . '，峰值在线 ' . num_short((int) $session['peak_online']) . '，GMV ' . fmt_money_short((float) $session['gmv']);
}
$suggestions = is_array($aj) ? ($aj['suggestions'] ?? $aj['recommendations'] ?? []) : [];
$suggestions = array_slice(is_array($suggestions) ? $suggestions : [], 0, 3);

$gradeMap = ['A' => '平台接口', 'B' => '人工或第三方导入', 'C' => '演示或模拟'];
$gradeTone = ['A' => 'good', 'B' => 'info', 'C' => 'warn'];
$grade = in_array($grade, ['A', 'B', 'C'], true) ? $grade : 'B';

$funnelSteps = [];
if (is_array($funnel)) {
    $funnelSteps = $funnel['steps'] ?? ($funnel['funnel'] ?? []);
}
$corrLabels = is_array($corr) ? ($corr['labels'] ?? []) : [];
$corrMatrix = is_array($corr) ? ($corr['matrix'] ?? []) : [];
$strong = is_array($corr) ? ($corr['strong'] ?? []) : [];
$metricNames = ['online' => '在线人数', 'entering' => '进入', 'clicks' => '商品点击', 'orders' => '下单', 'gmv' => 'GMV', 'comments' => '评论', 'likes' => '点赞', 'shares' => '分享'];

$startTs = strtotime((string) $session['started_at']) ?: 0;
$wall = static function (int $minute) use ($startTs): string {
    return $startTs > 0 ? date('H:i', $startTs + $minute * 60) : '—';
};
$dict = static fn (string $key): string => url('/metrics#metric-' . $key);
?>
<?php if ($isDeleted): ?>
<div class="notice mb16">
  本场已于 <?= e(fmt_dt((string) $session['deleted_at'], 'Y-m-d H:i')) ?> 删除：不再出现在场次列表与总览统计中；
  分钟数据、分析结果与 AI 总结仍保留在库中，可在数据库里清空 <span class="mono">deleted_at / deleted_by</span> 恢复。
</div>
<?php endif; ?>

<!-- 首屏置顶：一句话结论 + 健康分环 + 3 条建议 + 数据等级 + 数据截止 -->
<div class="card mb16" id="conclusion">
  <div class="card-h">
    <h3>一句话结论</h3>
    <span class="sub">AI 结论优先；未生成时按质量分兜底</span>
    <div class="right">
      <span class="badge <?= e($gradeTone[$grade]) ?>">数据等级 <?= e($grade) ?> · <?= e($gradeMap[$grade]) ?></span>
      <span class="badge muted">数据截止 <?= $dataCutoff ? e(fmt_dt((string) $dataCutoff, 'm-d H:i')) : '暂无分钟明细' ?></span>
    </div>
  </div>
  <div class="card-b">
    <div class="flex between items-start wrap gap12">
      <div class="grow">
        <div class="ai-headline"><?= e($headline) ?></div>
        <div class="rows mt12">
          <?php if ($suggestions): ?>
            <?php foreach ($suggestions as $i => $s): ?>
              <?php
              $act = is_array($s) ? (string) ($s['action'] ?? '') : (string) $s;
              $why = is_array($s) ? (string) ($s['reason'] ?? '') : '';
              $owner = is_array($s) ? (string) ($s['owner'] ?? '') : '';
              if (trim($act) === '') {
                  continue;
              }
              ?>
              <div class="row">
                <div class="grow">
                  <div class="t1"><?= (int) $i + 1 ?>. <?= e($act) ?></div>
                  <?php if ($why !== ''): ?><div class="t2"><?= e($why) ?></div><?php endif; ?>
                </div>
                <?php if ($owner !== ''): ?><span class="badge muted"><?= e($owner) ?></span><?php endif; ?>
              </div>
            <?php endforeach; ?>
          <?php else: ?>
            <div class="tiny muted">AI 复盘尚未生成建议，可在页面底部「AI 直播总结」卡片里生成。</div>
          <?php endif; ?>
        </div>
        <div class="tiny muted mt12">
          数据等级说明：
          <span class="<?= $grade === 'A' ? 'risk-lo' : 'muted' ?>">A 平台接口</span> /
          <span class="<?= $grade === 'B' ? 'risk-mid' : 'muted' ?>">B 人工或第三方导入</span> /
          <span class="<?= $grade === 'C' ? 'risk-hi' : 'muted' ?>">C 演示或模拟</span>
          · 口径见 <a href="<?= e($dict('quality-score')) ?>">指标口径字典</a>
        </div>
      </div>
      <div class="score">
        <div class="ring" style="--p:<?= max(0, min(100, $healthScore)) ?>"><span><?= round($healthScore) ?></span></div>
        <div class="meta">健康分 · <?= e($healthLevel) ?></div>
        <div class="tiny muted center mt8"><?= $aiLatest ? '来自最近一次 AI 复盘' : '暂无 AI 结论，用质量分代替' ?></div>
      </div>
    </div>
  </div>
</div>

<!-- 页面内锚点目录 -->
<div class="tabs mb16" style="position:sticky;top:0;z-index:6">
  <a href="#conclusion">结论</a>
  <a href="#curves">曲线</a>
  <a href="#anomalies">异常</a>
  <a href="#funnel">漏斗与相关</a>
  <a href="#segments">分层</a>
  <a href="#forecast">预测</a>
  <a href="#review">复盘结论</a>
</div>

<div class="card mb16">
  <div class="card-b">
    <div class="flex between items-center wrap gap12">
      <div>
        <div class="flex items-center gap8 wrap">
          <span class="badge brand"><?= e(platform_label((string) $session['platform'])) ?></span>
          <span class="badge muted"><?= e((string) $session['room_name']) ?></span>
          <?php if ($session['anchor_name']): ?><span class="badge muted">主播 <?= e((string) $session['anchor_name']) ?></span><?php endif; ?>
          <span class="badge <?= $q >= 85 ? 'good' : ($q >= 60 ? 'info' : 'warn') ?>">质量 <?= round($q) ?> · <?= e((string) $qLevel) ?></span>
          <span class="badge <?= e($gradeTone[$grade]) ?>">等级 <?= e($grade) ?></span>
          <span class="badge muted"><?= e(source_label((string) $session['source'])) ?></span>
        </div>
        <div class="stat-inline mt12">
          <span>开播 <b><?= fmt_dt((string) $session['started_at'], 'Y-m-d H:i') ?></b></span>
          <span>时长 <b><?= fmt_duration((int) $session['duration_sec']) ?></b></span>
          <span>分钟级数据 <b><?= (int) $metrics['rows'] ?> 条</b></span>
          <span>第 <b><?= (int) $session['session_no'] ?></b> 场</span>
          <span>数据截止 <b><?= $dataCutoff ? fmt_dt((string) $dataCutoff, 'm-d H:i') : '—' ?></b></span>
        </div>
      </div>
      <div class="btn-row">
        <a class="btn" href="<?= e(url('/sessions/' . (int) $session['id'] . '/ai')) ?>">🤖 AI 复盘</a>
        <a class="btn ghost" href="<?= e(url('/reports?session_id=' . (int) $session['id'])) ?>">导出</a>
        <?php if ($canAnalyze): ?>
          <form method="post" action="<?= e(url('/sessions/' . (int) $session['id'] . '/analyze')) ?>">
            <?= \App\Core\Csrf::field() ?>
            <button class="btn primary" type="submit">重算全部分析</button>
          </form>
        <?php endif; ?>
        <?php if ($canWrite): ?>
          <form method="post" action="<?= e(url('/sessions/' . (int) $session['id'] . '/delete')) ?>" data-confirm="将删除本场复盘（分钟数据与分析结果保留，可在数据库恢复）。确认删除场次 #<?= (int) $session['id'] ?>？">
            <?= \App\Core\Csrf::field() ?>
            <button class="btn danger" type="submit">删除</button>
          </form>
        <?php endif; ?>
      </div>
    </div>
    <?php if ($canWrite): ?>
      <div class="tiny muted mt12">
        删除为软删除：场次从列表与统计中隐藏，分钟数据、分析结果、AI 总结仍保留在库中，可数据库恢复（清空 deleted_at / deleted_by）。影响面：场次复盘列表、总览 KPI、多场对比、报告导出将不再包含本场。
      </div>
    <?php endif; ?>
  </div>
</div>

<div class="kpi-grid mb16">
  <div class="kpi"><div class="label">峰值在线</div><div class="value"><?= num_short((int) $session['peak_online']) ?></div><div class="delta flat">平均 <?= num_short((int) $session['avg_online']) ?></div></div>
  <div class="kpi"><div class="label">累计观看</div><div class="value"><?= num_short((int) $session['viewers_total']) ?><small>人次</small></div><div class="delta flat">UV <?= num_short((int) $session['uv']) ?></div></div>
  <div class="kpi"><div class="label">GMV</div><div class="value"><?= fmt_money_short((float) $session['gmv']) ?></div><div class="delta flat">订单 <?= fmt_int((int) $session['order_count']) ?></div></div>
  <div class="kpi"><div class="label">转化率</div><div class="value"><?= fmt_pct((float) $session['conversion_rate']) ?></div><div class="delta flat">点击率 <?= fmt_pct((float) $session['click_rate']) ?></div></div>
  <div class="kpi"><div class="label">人均停留</div><div class="value"><?= fmt_duration((int) $session['avg_stay_sec']) ?></div><div class="delta flat">短停留占比 <?= fmt_pct($metrics['short_stay']) ?></div></div>
</div>

<div class="card mb16" id="curves">
  <div class="card-h">
    <h3><a href="<?= e($dict('peak-online')) ?>">在线人数走势（分钟级）</a></h3>
    <span class="sub">平滑曲线 + 异常点标记</span>
    <div class="right">
      <span class="badge info">异常 <?= count($anomalies) ?> 个</span>
      <span class="badge muted">峰值 <?= num_short((int) $session['peak_online']) ?></span>
    </div>
  </div>
  <div class="card-b">
    <?php if (!$facts): ?>
      <div class="empty"><span class="big">📉</span>该场次没有分钟级数据，只能做场次级复盘。可在「数据接入」补充分钟明细后重算。</div>
    <?php else: ?>
      <div class="chart tall" data-chart="line" data-src="chart-online"></div>
      <div class="legend mt8">
        <span><i style="background:var(--ch-s1)"></i>原始在线</span>
        <span><i style="background:var(--ch-s3)"></i>5 点平滑</span>
        <span><i style="background:var(--ch-s5)"></i>异常点（橙=突增 / 红=骤降）</span>
      </div>
    <?php endif; ?>
  </div>
</div>

<div class="split mb16">
  <div class="card">
    <div class="card-h"><h3><a href="<?= e($dict('gmv')) ?>">成交与互动节奏</a></h3><span class="sub">分钟 GMV / 评论 / 点击</span></div>
    <div class="card-b">
      <?php if ($facts): ?>
        <div class="flex between items-center mb8">
          <span class="small">每分钟成交额</span>
          <span class="axis-note">单位：元</span>
        </div>
        <div class="chart short" data-chart="line" data-src="chart-gmv"></div>
        <hr class="hr">
        <div class="flex between items-center mb8 mt12">
          <span class="small">评论 / 商品点击</span>
          <span class="axis-note">单位：条 / 次</span>
        </div>
        <div class="chart short" data-chart="line" data-src="chart-engage"></div>
      <?php else: ?>
        <div class="empty">无分钟级数据</div>
      <?php endif; ?>
    </div>
  </div>

  <div class="card">
    <div class="card-h"><h3><a href="<?= e($dict('interaction-rate')) ?>">派生指标</a></h3><span class="sub">口径见指标字典</span></div>
    <div class="card-b">
      <div class="kv">
        <div class="k">互动率（评+赞+分享）/ UV</div><div class="v"><?= fmt_pct($metrics['interaction_rate']) ?></div>
        <div class="k">千次观看成交额 RPM</div><div class="v"><?= fmt_money($metrics['rpm']) ?></div>
        <div class="k">人均产值 GMV/UV</div><div class="v"><?= fmt_money($metrics['gmv_per_capita']) ?></div>
        <div class="k">涨粉率</div><div class="v"><?= fmt_pct($metrics['follow_rate']) ?></div>
        <div class="k">礼物价值</div><div class="v"><?= fmt_money((float) $session['gift_value']) ?></div>
        <div class="k">评论 / 点赞 / 分享</div><div class="v"><?= fmt_int((int) $session['comments']) ?> / <?= fmt_int((int) $session['likes']) ?> / <?= fmt_int((int) $session['shares']) ?></div>
      </div>
      <hr class="hr">
      <div class="small mb8"><a href="<?= e($dict('quality-score')) ?>">数据质量</a></div>
      <?php if (is_array($quality)): ?>
        <div class="flex items-center gap12">
          <div class="score">
            <div class="ring" style="--p:<?= max(0, min(100, (float) ($quality['score'] ?? 0))) ?>"><span><?= round((float) ($quality['score'] ?? 0)) ?></span></div>
            <div class="meta"><?= e((string) ($quality['level'] ?? '')) ?></div>
          </div>
        </div>
        <?php foreach (($quality['flags'] ?? []) as $flag): ?>
          <div class="tiny muted mt8">· <?= e((string) ($flag['label'] ?? $flag['code'] ?? '')) ?>：<?= e((string) ($flag['detail'] ?? '')) ?>（<?= (int) ($flag['count'] ?? 0) ?> 处）</div>
        <?php endforeach; ?>
      <?php else: ?>
        <div class="tiny muted">暂无清洗记录，点击「重算全部分析」生成。</div>
      <?php endif; ?>
    </div>
  </div>
</div>

<?php if (!empty($shopStats['enabled']) && (int) $shopStats['count'] > 0): ?>
<div class="card mb16" id="shop-orders">
  <div class="card-h">
    <h3>订单明细（抖店订单归因）</h3>
    <span class="sub">按支付时间落在本场区间归因 · 与平台上报的 GMV 并列，不覆盖</span>
  </div>
  <div class="card-b">
    <div class="kpi-grid">
      <div class="kpi"><div class="label">归因订单</div><div class="value"><?= fmt_int((int) $shopStats['count']) ?></div><div class="delta flat">笔</div></div>
      <div class="kpi"><div class="label">归因成交额</div><div class="value"><?= fmt_money((float) $shopStats['gmv']) ?></div><div class="delta flat">订单级汇总</div></div>
      <div class="kpi"><div class="label">场次上报 GMV</div><div class="value"><?= fmt_money((float) $session['gmv']) ?></div><div class="delta flat">平台/导入值</div></div>
      <div class="kpi"><div class="label">最近归因时间</div><div class="value small"><?= $shopStats['attributed_at'] ? e(fmt_dt((string) $shopStats['attributed_at'], 'm-d H:i')) : '—' ?></div><div class="delta flat">自动</div></div>
    </div>
    <div class="table-wrap mt12">
      <table class="table">
        <thead><tr><th>支付时间</th><th class="right">金额</th><th>状态</th><th>商品</th><th class="mono-cell">订单号</th></tr></thead>
        <tbody>
        <?php foreach ($shopOrders as $o): ?>
          <tr>
            <td class="nowrap"><?= e(fmt_dt((string) $o['pay_time'], 'm-d H:i:s')) ?></td>
            <td class="num right"><?= fmt_money((float) $o['pay_amount']) ?></td>
            <td class="nowrap small"><?= e((string) $o['order_status']) ?></td>
            <td class="small"><?= e((string) ($o['product_name'] !== '' ? $o['product_name'] : '—')) ?></td>
            <td class="mono-cell tiny"><?= e((string) $o['order_id']) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php if ((int) $shopStats['count'] > count($shopOrders)): ?>
      <div class="tiny muted mt8">仅显示最近 <?= count($shopOrders) ?> 笔，共 <?= fmt_int((int) $shopStats['count']) ?> 笔。完整明细导出见「报告导出」。</div>
    <?php endif; ?>
  </div>
</div>
<?php endif; ?>

<div class="grid g2 mb16">
  <div class="card">
    <div class="card-h"><h3>掉人点 Top 5</h3><span class="sub">连续 3 分钟净流出</span></div>
    <div class="card-b">
      <?php if (!$metrics['drops']): ?>
        <div class="empty">全程未出现持续掉人，流量承接稳定</div>
      <?php else: ?>
        <div class="timeline">
          <?php foreach ($metrics['drops'] as $d): ?>
            <div class="tl-item bad">
              <div class="rail"></div>
              <div class="stage"><?= date('H:i', strtotime((string) $d['ts'])) ?></div>
              <div class="txt">在线 <?= num_short((int) $d['online']) ?>，连续 <?= (int) $d['streak'] ?> 分钟净流出，最后一分钟净变化 <b class="risk-hi"><?= (int) $d['net'] ?></b></div>
            </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </div>
  </div>

  <div class="card" id="anomalies">
    <div class="card-h">
      <h3>异常事件</h3>
      <span class="sub">滚动 20 分钟 · 2.5σ · 可展开前后 10 分钟</span>
      <div class="right"><a class="btn ghost sm" href="<?= e(url('/sessions/' . (int) $session['id'] . '/ai')) ?>">AI 解读</a></div>
    </div>
    <div class="table-wrap">
      <table class="table">
        <thead><tr><th>时间</th><th>指标</th><th class="num">当前值</th><th class="num">基线</th><th class="num">Z</th><th>方向</th><th class="right">对比</th></tr></thead>
        <tbody>
        <?php if (!$anomalies): ?>
          <tr><td colspan="7"><div class="empty">无显著异常</div></td></tr>
        <?php endif; ?>
        <?php foreach ($anomalies as $a): ?>
          <?php $aMinute = (int) $a['minute_idx']; ?>
          <tr>
            <td class="nowrap"><?= date('H:i', strtotime((string) $a['ts'])) ?></td>
            <td><?= e((string) ($metricNames[(string) $a['metric']] ?? $a['metric'])) ?></td>
            <td class="num"><?= fmt_int((int) $a['value']) ?></td>
            <td class="num"><?= fmt_int((int) $a['baseline']) ?></td>
            <td class="num"><?= number_format((float) $a['z_score'], 1) ?></td>
            <td><span class="badge <?= $a['direction'] === 'up' ? 'warn' : 'bad' ?>"><?= $a['direction'] === 'up' ? '突增' : '骤降' ?></span></td>
            <td class="right nowrap">
              <button type="button" class="btn ghost sm" data-anomaly="<?= $aMinute ?>">展开 ±10 分钟</button>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>

<div class="grid g2 mb16" id="funnel">
  <div class="card">
    <div class="card-h"><h3><a href="<?= e($dict('conversion')) ?>">转化漏斗</a></h3><span class="sub">曝光 → 进入 → 点击 → 下单 → 成交</span></div>
    <div class="card-b">
      <?php if ($funnelSteps): ?>
        <div class="chart" data-chart="funnel" data-src="chart-funnel"></div>
      <?php else: ?>
        <div class="empty">暂无漏斗数据（可能缺少曝光/点击字段），可在数据接入补充后重算</div>
      <?php endif; ?>
    </div>
  </div>

  <div class="card" id="correlation">
    <div class="card-h"><h3><a href="<?= e($dict('correlation')) ?>">指标相关性</a></h3><span class="sub">Pearson |r| ≥ 0.6 标为强相关</span></div>
    <div class="card-b">
      <?php if ($corrLabels): ?>
        <div class="chart" style="height:400px" data-chart="heatmap" data-src="chart-corr"></div>
        <?php if ($strong): ?>
          <div class="tag-list mt8">
            <?php foreach (array_slice($strong, 0, 4) as $s): ?>
              <span class="badge info"><?= e((string) ($metricNames[(string) $s['a']] ?? $s['a'])) ?> ↔ <?= e((string) ($metricNames[(string) $s['b']] ?? $s['b'])) ?> r=<?= number_format((float) $s['r'], 2) ?></span>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      <?php else: ?>
        <div class="empty">暂无相关性结果</div>
      <?php endif; ?>
    </div>
  </div>
</div>

<div class="grid g2 mb16" id="segments">
  <div class="card">
    <div class="card-h"><h3><a href="<?= e($dict('segment')) ?>">时段价值分层</a></h3><span class="sub">按 10 分钟切桶 · 高/中/低价值</span></div>
    <div class="table-wrap">
      <table class="table">
        <thead><tr><th>时段</th><th>挂钟时间</th><th class="num">分钟区间</th><th class="num">平均在线</th><th class="num">平均 GMV</th><th>标签</th></tr></thead>
        <tbody>
        <?php if (!$segments): ?>
          <tr><td colspan="6"><div class="empty">暂无分层结果</div></td></tr>
        <?php endif; ?>
        <?php foreach ($segments as $seg): ?>
          <?php
          $segLabel = (string) $seg['label'];
          $segTone = strpos($segLabel, '高价值') === 0 ? 'good' : (strpos($segLabel, '中价值') === 0 ? 'info' : 'muted');
          ?>
          <tr>
            <td>第 <?= (int) $seg['segment_no'] ?> 段</td>
            <td class="nowrap"><?= $wall((int) $seg['minute_from']) ?>–<?= $wall((int) $seg['minute_to'] + 1) ?></td>
            <td class="num"><?= (int) $seg['minute_from'] ?>–<?= (int) $seg['minute_to'] ?> 分钟</td>
            <td class="num"><?= num_short((int) round((float) $seg['avg_online'])) ?></td>
            <td class="num"><?= fmt_money_short((float) $seg['avg_gmv']) ?></td>
            <td><span class="badge <?= $segTone ?>"><?= e($segLabel) ?></span></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>

  <div class="card" id="forecast">
    <div class="card-h"><h3><a href="<?= e($dict('forecast')) ?>">下一场流量预判</a></h3><span class="sub">同直播间历史序列 AR(5)，样本不足降级</span></div>
    <div class="card-b">
      <?php if ($forecast): ?>
        <div class="flex between items-center">
          <div>
            <div class="muted small">预测场均在线</div>
            <div style="font-size:30px;font-weight:740"><?= num_short((int) round((float) $forecast['pred_value'])) ?></div>
          </div>
          <div class="right small">
            <div>区间 <?= num_short((int) round((float) $forecast['lower_bound'])) ?> ~ <?= num_short((int) round((float) $forecast['upper_bound'])) ?></div>
            <div class="muted">MAPE <?= number_format((float) $forecast['mape'], 1) ?>% · 基线 <?= number_format((float) $forecast['baseline_mape'], 1) ?>%</div>
            <div class="muted">模型 <?= e((string) $forecast['model']) ?> · <?= ago((string) $forecast['created_at']) ?></div>
          </div>
        </div>
        <?php
        $fp = json_decode((string) ($forecast['params'] ?? '{}'), true) ?: [];
        $degraded = !empty($fp['degraded']) || (string) ($forecast['model'] ?? '') === 'wma';
        ?>
        <?php if ($degraded): ?>
          <div class="notice mt12">历史样本不足，已降级为加权移动平均（近 3 场 1:2:3 加权）；建议积累 6 场以上再接 AR(5) 预测。</div>
        <?php endif; ?>
        <div class="tiny muted mt8">
          样本 <?= (int) ($fp['samples'] ?? 0) ?> 场 ·
          评估 <?= e((string) ($fp['eval'] ?? 'insample')) ?> ·
          预测目标 <?= e((string) ($fp['metric'] ?? 'avg_online')) ?> ·
          <a href="<?= e($dict('forecast')) ?>">口径说明</a>
        </div>
      <?php else: ?>
        <div class="empty">暂无预测结果</div>
      <?php endif; ?>
      <hr class="hr">
      <div class="small mb8">峰值 / 谷值时刻</div>
      <div class="rows">
        <?php foreach (array_slice($peaks, 0, 3) as $p): ?>
          <div class="row"><div class="grow"><div class="t1">峰值 <?= date('H:i', strtotime((string) $p['ts'])) ?></div><div class="t2">突出度 <?= number_format((float) $p['prominence'], 1) ?></div></div><div class="num"><?= num_short((int) $p['value']) ?></div></div>
        <?php endforeach; ?>
        <?php foreach (array_slice($valleys, 0, 2) as $v): ?>
          <div class="row"><div class="grow"><div class="t1">谷值 <?= date('H:i', strtotime((string) $v['ts'])) ?></div><div class="t2">宽度 <?= (int) $v['width'] ?> 分钟</div></div><div class="num"><?= num_short((int) $v['value']) ?></div></div>
        <?php endforeach; ?>
        <?php if (!$peaks && !$valleys): ?><div class="tiny muted">暂无峰谷数据</div><?php endif; ?>
      </div>
    </div>
  </div>
</div>

<!-- 复盘结论 -->
<div class="card mb16" id="review">
  <div class="card-h">
    <h3>复盘结论</h3>
    <span class="sub">建议 3 行：现象 / 原因 / 下一步</span>
    <div class="right">
      <?php if ($reviewedAt): ?>
        <span class="badge good">已保存</span>
      <?php else: ?>
        <span class="badge muted">未填写</span>
      <?php endif; ?>
    </div>
  </div>
  <div class="card-b">
    <?php if ($reviewNote !== ''): ?>
      <div class="ai-markdown"><?= nl2br(e($reviewNote)) ?></div>
      <div class="tiny muted mt8">
        最后保存：<?= e($reviewedBy ?: '未知用户') ?> · <?= fmt_dt($reviewedAt ?: null) ?>
      </div>
    <?php else: ?>
      <div class="empty">
        还没有复盘结论<?= $canWrite ? '：在下面写 3 行，10 分钟内完成赛后复盘' : '（需要 session.write 权限才能填写）' ?>
      </div>
    <?php endif; ?>
    <?php if ($canWrite): ?>
      <hr class="hr">
      <form method="post" action="<?= e(url('/sessions/' . (int) $session['id'] . '/note')) ?>" class="form-grid">
        <?= \App\Core\Csrf::field() ?>
        <div class="field full">
          <label for="review-note">复盘结论</label>
          <textarea id="review-note" name="note" rows="5" maxlength="2000" placeholder="现象：第 32 分钟在线从 1.2 万掉到 6 千，GMV 同步下滑；&#10;原因：主播切品 + 投流暂停 8 分钟；&#10;下一步：下场提前 5 分钟预告切品，投流错峰续投。"><?= e($reviewNote) ?></textarea>
          <div class="help">≤2000 字；留空提交即清空结论。保存后回填本次操作人与时间。</div>
        </div>
        <div class="btn-row">
          <button class="btn primary" type="submit">保存结论</button>
        </div>
      </form>
    <?php else: ?>
      <div class="hint mt12">当前角色没有 session.write 权限，只能查看复盘结论。</div>
    <?php endif; ?>
  </div>
</div>

<div class="card">
  <div class="card-h">
    <h3>AI 直播总结</h3>
    <span class="sub">基于本场数据自动生成，可追问</span>
    <div class="right"><a class="btn primary sm" href="<?= e(url('/sessions/' . (int) $session['id'] . '/ai')) ?>">打开 AI 复盘 →</a></div>
  </div>
  <div class="card-b">
    <?php if ($aiLatest): ?>
      <?php if (!empty($aj['headline'])): ?>
        <div class="ai-headline mb12"><?= e((string) $aj['headline']) ?></div>
      <?php endif; ?>
      <details class="mt8">
        <summary class="small">展开 AI 复盘原文</summary>
        <div class="ai-markdown mt8" style="max-height:360px;overflow:auto"><?= \App\Core\View::partial('sessions/ai_preview', ['text' => (string) $aiLatest['content_text']]) ?></div>
      </details>
      <div class="tiny muted mt12">
        <?= e((string) $aiLatest['provider']) ?> · <?= e((string) $aiLatest['model']) ?> ·
        <?= fmt_dt((string) $aiLatest['created_at'], 'm-d H:i') ?> ·
        tokens <?= (int) $aiLatest['tokens_in'] ?>/<?= (int) $aiLatest['tokens_out'] ?>
      </div>
    <?php else: ?>
      <div class="empty empty-cta">
        <span class="big">🤖</span>
        <div>本场还没有 AI 总结</div>
        <a class="btn primary" href="<?= e(url('/sessions/' . (int) $session['id'] . '/ai')) ?>">去生成</a>
      </div>
    <?php endif; ?>
  </div>
</div>

<script type="application/json" id="chart-online"><?= json_encode($charts['online'], JSON_UNESCAPED_UNICODE) ?></script>
<script type="application/json" id="chart-gmv"><?= json_encode($charts['gmv'], JSON_UNESCAPED_UNICODE) ?></script>
<script type="application/json" id="chart-engage"><?= json_encode($charts['engage'], JSON_UNESCAPED_UNICODE) ?></script>
<script type="application/json" id="chart-funnel"><?= json_encode(['steps' => $funnelSteps], JSON_UNESCAPED_UNICODE) ?></script>
<script type="application/json" id="chart-corr"><?= json_encode(['labels' => array_map(static fn ($l) => $metricNames[$l] ?? $l, $corrLabels), 'matrix' => $corrMatrix], JSON_UNESCAPED_UNICODE) ?></script>
<script type="application/json" id="anomaly-ctx"><?= json_encode($anomalyContext, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<script>
(function () {
  var el = document.getElementById('anomaly-ctx');
  if (!el) {
    return;
  }
  var data = {};
  try {
    var parsed = JSON.parse(el.textContent || '{}');
    if (parsed && typeof parsed === 'object' && !Array.isArray(parsed)) {
      data = parsed;
    }
  } catch (e) {
    data = {};
  }

  function nf(n) {
    return Number(n || 0).toLocaleString('zh-CN');
  }

  function money(n) {
    return '¥' + Number(n || 0).toLocaleString('zh-CN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  }

  function cell(text, cls) {
    var td = document.createElement('td');
    if (cls) {
      td.className = cls;
    }
    td.textContent = text;
    return td;
  }

  function build(minute, rows) {
    var box = document.createElement('div');
    var cap = document.createElement('div');
    cap.className = 'tiny muted mb8';
    cap.textContent = '异常分钟 #' + minute + ' 前后 ±10 分钟（高亮行为异常分钟），用于对比异常前后走势：';
    box.appendChild(cap);

    var wrap = document.createElement('div');
    wrap.className = 'table-wrap';
    var table = document.createElement('table');
    table.className = 'table';
    var thead = document.createElement('thead');
    var headRow = document.createElement('tr');
    ['相对分钟', '时间', '在线', '商品点击', '订单', 'GMV', '评论'].forEach(function (label, i) {
      var th = document.createElement('th');
      if (i >= 2) {
        th.className = 'num';
      }
      th.textContent = label;
      headRow.appendChild(th);
    });
    thead.appendChild(headRow);
    table.appendChild(thead);

    var tbody = document.createElement('tbody');
    if (!rows || !rows.length) {
      var emptyRow = document.createElement('tr');
      var emptyCell = document.createElement('td');
      emptyCell.colSpan = 7;
      emptyCell.className = 'muted';
      emptyCell.textContent = '该分钟附近没有分钟级数据';
      emptyRow.appendChild(emptyCell);
      tbody.appendChild(emptyRow);
    } else {
      rows.forEach(function (r) {
        var tr = document.createElement('tr');
        if (Number(r.minute_idx) === Number(minute)) {
          tr.style.background = 'rgba(245,165,36,.14)';
        }
        tr.appendChild(cell(String(r.minute_idx)));
        tr.appendChild(cell(String(r.ts || '')));
        tr.appendChild(cell(nf(r.online_viewers), 'num'));
        tr.appendChild(cell(nf(r.product_clicks), 'num'));
        tr.appendChild(cell(nf(r.orders), 'num'));
        tr.appendChild(cell(money(r.gmv), 'num'));
        tr.appendChild(cell(nf(r.comments), 'num'));
        tbody.appendChild(tr);
      });
    }
    table.appendChild(tbody);
    wrap.appendChild(table);
    box.appendChild(wrap);
    return box;
  }

  document.addEventListener('click', function (ev) {
    var btn = ev.target && ev.target.closest ? ev.target.closest('button[data-anomaly]') : null;
    if (!btn) {
      return;
    }
    var tr = btn.closest('tr');
    if (!tr) {
      return;
    }
    var next = tr.nextElementSibling;
    if (next && next.hasAttribute('data-anomaly-row')) {
      next.parentNode.removeChild(next);
      btn.textContent = '展开 ±10 分钟';
      return;
    }
    var minute = btn.getAttribute('data-anomaly') || '';
    var rows = data[minute] || data[Number(minute)] || [];
    var row = document.createElement('tr');
    row.setAttribute('data-anomaly-row', minute);
    var td = document.createElement('td');
    td.colSpan = 7;
    td.appendChild(build(Number(minute), rows));
    row.appendChild(td);
    tr.parentNode.insertBefore(row, tr.nextSibling);
    btn.textContent = '收起 ±10 分钟';
  });
})();
</script>
