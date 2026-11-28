<?php
/**
 * 场次列表（增强版）
 * 变量：$sessions,$rooms,$total,$page,$pages,$filters,$agg
 *
 * 说明：
 * - 表格被 `<form method="get" action="/compare">` 包住，首列 checkbox name="ids[]"，
 *   勾选 2–20 场后点「对比选中」提交到多场对比页；
 * - 表头全选使用 data-compare="all" 钩子：Content-Security-Policy 为 script-src 'self'，
 *   页面内联 <script> 会被浏览器拦截，因此这里只输出钩子与 aria 属性，勾选逻辑需前端脚本支持
 *   （app.js 或 page_script），未支持时逐行勾选同样可用；
 * - 来源筛选 / 列排序参数（source / sort / dir）由 SessionController::index 决定是否生效，
 *   本视图只负责渲染与保留参数。
 */
$f = (array) $filters;
// source / sort / dir 目前 SessionController::index 尚未接收，直接回落到查询串，
// 保证筛选与排序控件在 URL 上「记得住」自己的状态（服务端生效需 lead 补参数）。
$q2 = static fn (string $k, string $d = ''): string => (string) (\App\Core\Request::query($k, $d) ?? $d);
$curPlatform = (string) ($f['platform'] ?? '');
$curSource = (string) ($f['source'] ?? $q2('source'));
$curRoom = (int) ($f['roomId'] ?? 0);
$curQ = (string) ($f['q'] ?? '');
$curFrom = (string) ($f['from'] ?? '');
$curTo = (string) ($f['to'] ?? '');
$curSort = (string) ($f['sort'] ?? $q2('sort', 'started_at'));
$curDir = strtolower((string) ($f['dir'] ?? $q2('dir', 'desc'))) === 'asc' ? 'asc' : 'desc';

$qs = static function (array $patch = []) use ($curPlatform, $curSource, $curRoom, $curQ, $curFrom, $curTo, $curSort, $curDir): string {
    $base = [
        'platform' => $curPlatform,
        'source' => $curSource,
        'room_id' => $curRoom ?: '',
        'q' => $curQ,
        'from' => $curFrom,
        'to' => $curTo,
        'sort' => $curSort,
        'dir' => $curDir,
    ];
    $merged = array_filter(array_merge($base, $patch), static fn ($v) => $v !== '' && $v !== null && $v !== 0);
    return $merged ? ('?' . http_build_query($merged)) : '';
};

/** 排序链接：同列再点切换 asc/desc，并回到第 1 页 */
$sortUrl = static function (string $key) use ($qs, $curSort, $curDir): string {
    $dir = ($curSort === $key && $curDir === 'desc') ? 'asc' : 'desc';
    return url('/sessions') . $qs(['sort' => $key, 'dir' => $dir, 'page' => '']);
};
/** 排序指示符 */
$sortMark = static function (string $key) use ($curSort, $curDir): string {
    if ($curSort !== $key) {
        return '';
    }
    return $curDir === 'asc' ? ' ↑' : ' ↓';
};
$ariaSort = static function (string $key) use ($curSort, $curDir): string {
    if ($curSort !== $key) {
        return 'none';
    }
    return $curDir === 'asc' ? 'ascending' : 'descending';
};

$sourceOptions = ['csv', 'douyin_api', 'kuaishou_api', 'browser', 'manual'];
$hasFilter = ($curPlatform !== '' || $curSource !== '' || $curRoom > 0 || $curQ !== '' || $curFrom !== '' || $curTo !== '');
?>
<div class="grid g4 mb16">
  <div class="kpi"><div class="label">筛选结果场次</div><div class="value"><?= fmt_int((int) $total) ?><small>场</small></div></div>
  <div class="kpi"><div class="label">累计 GMV</div><div class="value"><?= fmt_money_short((float) ($agg['gmv'] ?? 0)) ?></div></div>
  <div class="kpi"><div class="label">场均峰值在线</div><div class="value"><?= num_short((int) round((float) ($agg['peak'] ?? 0))) ?></div></div>
  <div class="kpi"><div class="label">平均转化率</div><div class="value"><?= fmt_pct((float) ($agg['cvr'] ?? 0)) ?></div></div>
</div>

<div class="card mb16">
  <div class="card-b tight">
    <form method="get" action="<?= e(url('/sessions')) ?>" class="filters">
      <div class="field">
        <label>关键词</label>
        <input type="text" name="q" value="<?= e($curQ) ?>" placeholder="场次标题 / 直播间 / 主播">
      </div>
      <div class="field">
        <label>平台</label>
        <select name="platform">
          <option value="">全部平台</option>
          <option value="douyin" <?= $curPlatform === 'douyin' ? 'selected' : '' ?>>抖音</option>
          <option value="kuaishou" <?= $curPlatform === 'kuaishou' ? 'selected' : '' ?>>快手</option>
          <option value="other" <?= $curPlatform === 'other' ? 'selected' : '' ?>>其他</option>
        </select>
      </div>
      <div class="field">
        <label>来源</label>
        <select name="source">
          <option value="">全部来源</option>
          <?php foreach ($sourceOptions as $opt): ?>
            <option value="<?= e($opt) ?>" <?= $curSource === $opt ? 'selected' : '' ?>><?= e(source_label($opt)) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="field">
        <label>直播间</label>
        <select name="room_id">
          <option value="">全部直播间</option>
          <?php foreach ($rooms as $r): ?>
            <option value="<?= (int) $r['id'] ?>" <?= $curRoom === (int) $r['id'] ? 'selected' : '' ?>>
              <?= e(platform_label((string) $r['platform']) . ' · ' . $r['room_name']) ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="field"><label>开始日期</label><input type="date" name="from" value="<?= e($curFrom) ?>"></div>
      <div class="field"><label>结束日期</label><input type="date" name="to" value="<?= e($curTo) ?>"></div>
      <div class="btn-row">
        <button class="btn primary" type="submit">筛选</button>
        <a class="btn ghost" href="<?= e(url('/sessions')) ?>">重置</a>
      </div>
    </form>
  </div>
</div>

<div class="card">
  <form method="get" action="<?= e(url('/compare')) ?>" id="compare-form">
    <div class="card-h">
      <h3>场次列表</h3>
      <span class="sub">勾选 2–20 场做多场对比 · 最多每页 15 场</span>
      <div class="right">
        <button class="btn primary sm" type="submit">对比选中（2–20 场）</button>
        <a class="btn ghost sm" href="<?= e(url('/ingest')) ?>">＋ 接入新场次</a>
        <a class="btn ghost sm" href="<?= e(url('/reports')) ?>">导出报告</a>
      </div>
    </div>
    <div class="table-wrap">
      <table class="table">
        <thead>
          <tr>
            <th class="nowrap"><input type="checkbox" data-compare="all" aria-label="全选本页场次" title="全选本页（需前端脚本支持，未生效时可逐行勾选）"></th>
            <th aria-sort="<?= $ariaSort('started_at') ?>"><a href="<?= e($sortUrl('started_at')) ?>">场次<?= $sortMark('started_at') ?></a></th>
            <th>平台 / 直播间</th>
            <th class="num">时长</th>
            <th class="num" aria-sort="<?= $ariaSort('peak_online') ?>"><a href="<?= e($sortUrl('peak_online')) ?>">峰值 / 平均在线<?= $sortMark('peak_online') ?></a></th>
            <th class="num">观看人次</th>
            <th class="num" aria-sort="<?= $ariaSort('gmv') ?>"><a href="<?= e($sortUrl('gmv')) ?>">GMV<?= $sortMark('gmv') ?></a></th>
            <th class="num">转化率</th>
            <th class="num">停留</th>
            <th class="num">异常</th>
            <th class="num" aria-sort="<?= $ariaSort('quality_score') ?>"><a href="<?= e($sortUrl('quality_score')) ?>">质量分<?= $sortMark('quality_score') ?></a></th>
            <th>数据等级</th>
            <th>数据源</th>
            <th></th>
          </tr>
        </thead>
        <tbody>
        <?php if (!$sessions): ?>
          <tr>
            <td colspan="14">
              <div class="empty big">
                <span class="big">🗂</span>
                <?php if ($hasFilter): ?>
                  没有符合当前筛选条件的场次
                  <div class="btn-row mt12">
                    <a class="btn ghost sm" href="<?= e(url('/sessions')) ?>">清除筛选</a>
                    <a class="btn primary sm" href="<?= e(url('/ingest')) ?>">去接入数据</a>
                  </div>
                <?php else: ?>
                  还没有任何场次数据
                  <div class="btn-row mt12">
                    <a class="btn primary sm" href="<?= e(url('/ingest')) ?>">去接入数据</a>
                    <a class="btn ghost sm" href="<?= e(url('/ingest/template')) ?>">下载导入模板</a>
                  </div>
                <?php endif; ?>
              </div>
            </td>
          </tr>
        <?php endif; ?>
        <?php foreach ($sessions as $s): ?>
          <?php
          $grade = (string) (($s['data_grade'] ?? '') !== '' ? $s['data_grade'] : 'B');
          $gradeClass = $grade === 'A' ? 'good' : ($grade === 'B' ? 'info' : 'muted');
          $gradeTitle = $grade === 'A' ? 'A 实时/准实时（分钟数据缺失 < 2%）' : ($grade === 'B' ? 'B 离线 T+1（缺失 2%–10%）' : 'C 手工录入或缺失 > 10%');
          ?>
          <tr>
            <td class="nowrap">
              <input type="checkbox" name="ids[]" value="<?= (int) $s['id'] ?>" aria-label="选择场次 <?= (int) $s['id'] ?>">
            </td>
            <td>
              <a class="name" href="<?= e(url('/sessions/' . (int) $s['id'])) ?>"><?= e((string) ($s['title'] ?: '未命名场次')) ?></a>
              <div class="muted"><?= fmt_dt((string) $s['started_at'], 'Y-m-d H:i') ?> · 第 <?= (int) $s['session_no'] ?> 场</div>
            </td>
            <td>
              <div><?= e(platform_label((string) $s['platform'])) ?></div>
              <div class="muted"><?= e((string) $s['room_name']) ?><?= $s['anchor_name'] ? ' · ' . e((string) $s['anchor_name']) : '' ?></div>
            </td>
            <td class="num"><?= fmt_duration((int) $s['duration_sec']) ?></td>
            <td class="num"><?= num_short((int) $s['peak_online']) ?> / <?= num_short((int) $s['avg_online']) ?></td>
            <td class="num"><?= num_short((int) $s['viewers_total']) ?></td>
            <td class="num"><?= fmt_money_short((float) $s['gmv']) ?></td>
            <td class="num"><?= fmt_pct((float) $s['conversion_rate']) ?></td>
            <td class="num"><?= fmt_duration((int) $s['avg_stay_sec']) ?></td>
            <td class="num"><?= (int) $s['anomaly_count'] > 0 ? '<span class="badge warn">' . (int) $s['anomaly_count'] . '</span>' : '<span class="muted">—</span>' ?></td>
            <td class="num">
              <?php $q = (float) $s['quality_score']; ?>
              <span class="badge <?= $q >= 85 ? 'good' : ($q >= 60 ? 'info' : 'warn') ?>"><?= round($q) ?></span>
            </td>
            <td class="nowrap"><span class="badge <?= $gradeClass ?>" title="<?= e($gradeTitle) ?>"><?= e($grade) ?></span></td>
            <td class="muted nowrap"><?= e(source_label((string) $s['source'])) ?></td>
            <td class="right nowrap">
              <a class="btn ghost sm" href="<?= e(url('/sessions/' . (int) $s['id'])) ?>">复盘</a>
              <a class="btn ghost sm" href="<?= e(url('/sessions/' . (int) $s['id'] . '/ai')) ?>">AI</a>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </form>
  <?php if ((int) $total > 0): ?>
    <div class="card-b tight flex between items-center">
      <div class="tiny muted">第 <?= (int) max(1, $page) ?> / <?= (int) max(1, $pages) ?> 页 · 共 <?= fmt_int((int) $total) ?> 场 · 每页 15 场</div>
      <div class="btn-row">
        <?php if ($page <= 1): ?>
          <span class="btn ghost sm" aria-disabled="true">« 首页</span>
          <span class="btn ghost sm" aria-disabled="true">‹ 上一页</span>
        <?php else: ?>
          <a class="btn ghost sm" href="<?= e(url('/sessions') . $qs(['page' => 1])) ?>">« 首页</a>
          <a class="btn ghost sm" href="<?= e(url('/sessions') . $qs(['page' => max(1, $page - 1)])) ?>">‹ 上一页</a>
        <?php endif; ?>
        <?php if ($page >= $pages): ?>
          <span class="btn ghost sm" aria-disabled="true">下一页 ›</span>
          <span class="btn ghost sm" aria-disabled="true">末页 »</span>
        <?php else: ?>
          <a class="btn ghost sm" href="<?= e(url('/sessions') . $qs(['page' => min($pages, $page + 1)])) ?>">下一页 ›</a>
          <a class="btn ghost sm" href="<?= e(url('/sessions') . $qs(['page' => $pages])) ?>">末页 »</a>
        <?php endif; ?>
      </div>
    </div>
  <?php endif; ?>
</div>
