<?php
/**
 * 指标口径字典 /metrics
 * 变量：$groups（MetricsController::groups()）
 */
use App\Core\Auth;

$groups = is_array($groups ?? null) ? $groups : [];
$total = 0;
foreach ($groups as $g) {
    $total += count($g['items'] ?? []);
}

$anchorOf = static fn (string $key): string => '#metric-' . $key;

/** 「在哪看」入口（与侧栏实际页面一致） */
$whereToSee = [
    'overview' => ['label' => '总览', 'path' => '/overview'],
    'sessions' => ['label' => '单场复盘', 'path' => '/sessions'],
    'compare'  => ['label' => '多场对比', 'path' => '/compare'],
];
?>
<nav class="tabs mb16" aria-label="指标分组">
  <?php foreach ($groups as $gk => $g): ?>
    <a href="#group-<?= e((string) $gk) ?>"><?= e((string) $g['title']) ?><span class="muted"> · <?= e((string) count($g['items'])) ?></span></a>
  <?php endforeach; ?>
  <a href="#conventions">口径约定</a>
</nav>

<div class="hint mb16">
  共 <b><?= e((string) $total) ?></b> 个指标。每项固定给出 <b>定义 / 计算公式 / 数据来源字段 / 粒度 / 是否派生 / 可比性提示</b> 六个属性，
  数值与 <span class="mono">analysis_run</span>（清洗、分层、相关、预测）的计算结果一一对应。
  <span class="muted">本页不带写操作；口径变更必须同时改代码与本页，否则会出现「同名指标两个数」。</span>
</div>

<?php foreach ($groups as $gk => $g): ?>
  <section class="card mt16" id="group-<?= e((string) $gk) ?>">
    <div class="card-h">
      <h3><?= e((string) $g['title']) ?></h3>
      <div class="sub"><?= e((string) $g['sub']) ?> · <?= e((string) count($g['items'])) ?> 个指标</div>
    </div>
    <div class="card-b tight">
      <?php foreach ($g['items'] as $i => $it): ?>
        <?php
          $isDerived = mb_strpos((string) $it['derived'], '是') === 0;
          $alias = (string) ($it['alias'] ?? '');
        ?>
        <?php if ($i > 0): ?><hr class="hr"><?php endif; ?>
        <div id="metric-<?= e((string) $it['key']) ?>">
          <div class="flex between items-center gap8 wrap mb8">
            <div>
              <b><?= e((string) $it['name']) ?></b>
              <?php if ($alias !== ''): ?>
                <span class="badge muted mono" style="margin-left:8px"><?= e($alias) ?></span>
              <?php endif; ?>
            </div>
            <div class="pill-row">
              <span class="badge info">粒度：<?= e((string) $it['grain']) ?></span>
              <?php if ($isDerived): ?>
                <span class="badge warn">派生指标</span>
              <?php else: ?>
                <span class="badge good">原始指标</span>
              <?php endif; ?>
            </div>
          </div>

          <div class="rows">
            <div class="row">
              <div class="t1" style="flex:0 0 62px">定义</div>
              <div class="grow small" style="white-space:normal"><?= e((string) $it['def']) ?></div>
            </div>
            <div class="row">
              <div class="t1" style="flex:0 0 62px">公式</div>
              <div class="grow mono small" style="white-space:normal"><?= e((string) $it['formula']) ?></div>
            </div>
            <div class="row">
              <div class="t1" style="flex:0 0 62px">来源</div>
              <div class="grow small" style="white-space:normal"><?= e((string) $it['source']) ?></div>
            </div>
            <div class="row">
              <div class="t1" style="flex:0 0 62px">粒度</div>
              <div class="grow small" style="white-space:normal"><?= e((string) $it['grain']) ?></div>
            </div>
            <div class="row">
              <div class="t1" style="flex:0 0 62px">派生</div>
              <div class="grow small" style="white-space:normal"><?= e((string) $it['derived']) ?></div>
            </div>
            <div class="row">
              <div class="t1" style="flex:0 0 62px">可比性</div>
              <div class="grow small" style="white-space:normal"><?= e((string) $it['note']) ?></div>
            </div>
          </div>

          <div class="small muted mt8">
            在哪看：
            <a href="<?= e(url($whereToSee['overview']['path'])) ?>">总览</a> ·
            <a href="<?= e(url($whereToSee['sessions']['path'])) ?>">单场复盘</a> ·
            <a href="<?= e(url($whereToSee['compare']['path'])) ?>">多场对比</a>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
  </section>
<?php endforeach; ?>

<section class="card mt16" id="conventions">
  <div class="card-h">
    <h3>口径约定</h3>
    <div class="sub">读数字前先看这 5 条，能避开大部分「两个页面数字对不上」</div>
  </div>
  <div class="card-b">
    <div class="rows">
      <div class="row">
        <div class="t1 nowrap">率类分母</div>
        <div class="grow small" style="white-space:normal">所有「率」类指标（转化率、点击率、互动率、RPM）的分母统一是 <b>UV</b>（去重观众），不是峰值在线、也不是累计观看人次；分母换一次，数字可能差 5–20 倍。</div>
      </div>
      <div class="row">
        <div class="t1 nowrap">跳出率</div>
        <div class="grow small" style="white-space:normal">平台不提供跳出率，本系统任何页面都不展示跳出率；需要「人来了就走」的信号时看 <b>人均停留</b> 与 <b>短停留占比</b>，后者是 10 分钟基准的估算值，只用于同平台纵向比较。</div>
      </div>
      <div class="row">
        <div class="t1 nowrap">时段分层</div>
        <div class="grow small" style="white-space:normal">时段价值分层借用 R/F/M 三个维度，但 <b>不是真正的 RFM</b>：R 是相对开播分钟而非购买近因。它只是「按 10 分钟桶排序后分三档」的替代口径，跨平台不可比。</div>
      </div>
      <div class="row">
        <div class="t1 nowrap">预测模型</div>
        <div class="grow small" style="white-space:normal">当前实现是 <b>AR(5) 自回归</b>（列标准化 + 岭回归），不是需求文档里的「指数平滑/Holt」；样本不足 6 场会自动降级为近 3 场加权移动平均，并在卡片上提示。看预测时请同时看 MAPE 与基线 MAPE（基线更小说明模型没跑赢「抄上一场」）。</div>
      </div>
      <div class="row">
        <div class="t1 nowrap">两个分数</div>
        <div class="grow small" style="white-space:normal"><b>数据质量分</b>（0–100，Cleaner 计算）评价「数据本身是否完整可用」；<b>AI 健康分</b>（0–100）评价「本场经营表现」。两者不可互换、也不可直接相加。</div>
      </div>
    </div>
    <div class="hint mt12">
      权限说明：本页只读。指标数值的写操作（重算分析、写入复盘结论）都在单场复盘页完成，需要 <span class="mono">session.write</span> 权限
      （<?= e(implode(' / ', ['系统管理员', '操盘手主管', '直播运营'])) ?>）；当前账号角色：<b><?= e(Auth::roleLabel()) ?></b>。
    </div>
  </div>
</section>
