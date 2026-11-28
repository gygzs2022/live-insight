<?php
/**
 * 报告导出
 * 变量：$sessions（最近 40 场）,$files（最近 20 条导出记录）,$rooms,$today,$defaultFrom,$defaultTo,$maxSpan
 */
$sessions = $sessions ?? [];
$files = $files ?? [];
$rooms = $rooms ?? [];
$defaultFrom = (string) ($defaultFrom ?? date('Y-m-d', strtotime('-6 day')));
$defaultTo = (string) ($defaultTo ?? date('Y-m-d'));
$maxSpan = (int) ($maxSpan ?? 92);

$kindMap = [
    'csv' => ['label' => '场次 CSV', 'cls' => 'info'],
    'html' => ['label' => '单场报告', 'cls' => 'brand'],
    'period' => ['label' => '周期报告', 'cls' => 'good'],
    'compare' => ['label' => '对比 CSV', 'cls' => 'warn'],
];
$kindOf = static function (string $kind) use ($kindMap): array {
    return $kindMap[$kind] ?? ['label' => $kind !== '' ? $kind : '文件', 'cls' => 'muted'];
};
$sizeOf = static function (int $bytes): string {
    if ($bytes >= 1048576) {
        return number_format($bytes / 1048576, 2) . ' MB';
    }
    if ($bytes >= 1024) {
        return number_format($bytes / 1024, 1) . ' KB';
    }
    return $bytes . ' B';
};
?>
<div class="split">
  <div>
    <div class="card">
      <div class="card-h">
        <h3>单场报告</h3>
        <span class="sub">HTML 可直接打印为 PDF（A4 分页）；CSV 含分钟级明细与异常清单</span>
      </div>
      <div class="card-b">
        <?php if (!$sessions): ?>
          <div class="empty big"><span class="big">📄</span>还没有可导出的场次，先去 <a href="<?= e(url('/ingest')) ?>">数据接入</a> 导入一场数据。</div>
        <?php else: ?>
          <form method="post" action="<?= e(url('/reports/generate')) ?>" class="form-grid" data-once>
            <?= \App\Core\Csrf::field() ?>
            <div class="field full">
              <label>选择场次</label>
              <select name="session_id" required>
                <?php foreach ($sessions as $s): ?>
                  <?php $g = (string) (($s['data_grade'] ?? '') !== '' ? $s['data_grade'] : 'B'); ?>
                  <option value="<?= (int) $s['id'] ?>">
                    <?= e(fmt_dt((string) $s['started_at'], 'm-d H:i')) ?> ·
                    <?= e(platform_label((string) $s['platform'])) ?> · <?= e((string) $s['room_name']) ?>
                    · GMV <?= fmt_money_short((float) $s['gmv']) ?> · <?= e($g) ?> 级
                  </option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="field full">
              <button class="btn primary" type="submit">生成 HTML 报告</button>
              <span class="tiny muted">含结论/风险/建议/在线曲线（带纵轴刻度）/峰谷/异常/分层/预测/明细/数据等级声明</span>
            </div>
          </form>

          <div class="hr mt16"></div>
          <div class="flex between items-center mb8">
            <div class="small muted">场次明细 CSV（最近 <?= count(array_slice($sessions, 0, 12)) ?> 场，UTF-8 BOM，Excel 可直接打开）</div>
          </div>
          <div class="table-wrap">
            <table class="table">
              <thead>
                <tr><th>场次</th><th>直播间</th><th class="num">GMV</th><th class="num">峰值</th><th>等级</th><th class="right">导出</th></tr>
              </thead>
              <tbody>
                <?php foreach (array_slice($sessions, 0, 12) as $s): ?>
                  <?php
                  $g = (string) (($s['data_grade'] ?? '') !== '' ? $s['data_grade'] : 'B');
                  $gCls = $g === 'A' ? 'good' : ($g === 'B' ? 'info' : 'muted');
                  ?>
                  <tr>
                    <td class="small nowrap"><?= fmt_dt((string) $s['started_at'], 'm-d H:i') ?></td>
                    <td class="name"><?= e(platform_label((string) $s['platform'])) ?> · <?= e((string) $s['room_name']) ?></td>
                    <td class="num"><?= fmt_money_short((float) $s['gmv']) ?></td>
                    <td class="num"><?= num_short((int) $s['peak_online']) ?></td>
                    <td><span class="badge <?= $gCls ?>"><?= e($g) ?></span></td>
                    <td class="right"><a class="btn ghost sm" href="<?= e(url('/reports/export/' . (int) $s['id'])) ?>">CSV</a></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        <?php endif; ?>
      </div>
    </div>

    <div class="card mt16">
      <div class="card-h">
        <h3>周期报告</h3>
        <span class="sub">按直播间 + 日期区间聚合，最多 <?= $maxSpan ?> 天</span>
      </div>
      <div class="card-b">
        <form method="post" action="<?= e(url('/reports/generate-period')) ?>" class="form-grid" data-once>
          <?= \App\Core\Csrf::field() ?>
          <div class="field full">
            <label>直播间</label>
            <select name="room_id">
              <option value="0">全部直播间（区间内所有场次）</option>
              <?php foreach ($rooms as $r): ?>
                <option value="<?= (int) $r['id'] ?>">
                  <?= e(platform_label((string) $r['platform']) . ' · ' . (string) $r['room_name']) ?><?= !empty($r['session_count']) ? '（' . (int) $r['session_count'] . ' 场）' : '' ?>
                </option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="field">
            <label>开始日期</label>
            <input type="date" name="from" value="<?= e($defaultFrom) ?>" required>
          </div>
          <div class="field">
            <label>结束日期</label>
            <input type="date" name="to" value="<?= e($defaultTo) ?>" required>
          </div>
          <div class="field full">
            <button class="btn primary" type="submit">生成周期报告</button>
            <span class="tiny muted">默认近 7 天；含汇总 KPI 表、每日趋势、最强/最弱场、异常清单、缺失声明、场次明细与口径声明</span>
          </div>
        </form>
      </div>
    </div>
  </div>

  <div>
    <div class="card">
      <div class="card-h">
        <h3>最近导出</h3>
        <span class="sub">最近 20 条（含大小、时间、下载链接）</span>
      </div>
      <div class="card-b tight">
        <?php if (!$files): ?>
          <div class="empty">还没有导出文件</div>
        <?php else: ?>
          <div class="table-wrap">
            <table class="table">
              <thead>
                <tr><th>文件</th><th>类型</th><th class="num">大小</th><th>时间</th><th class="right"></th></tr>
              </thead>
              <tbody>
                <?php foreach ($files as $f): ?>
                  <?php $k = $kindOf((string) ($f['kind'] ?? '')); ?>
                  <tr>
                    <td>
                      <div class="t1 mono small"><?= e((string) $f['filename']) ?></div>
                      <div class="t2 tiny"><?= e(($f['display_name'] ?? '') ?: '系统') ?><?= !empty($f['session_id']) ? ' · 场次#' . (int) $f['session_id'] : '' ?><?= !empty($f['room_name']) ? ' · ' . e((string) $f['room_name']) : '' ?></div>
                    </td>
                    <td><span class="badge <?= e($k['cls']) ?>"><?= e($k['label']) ?></span></td>
                    <td class="num tiny"><?= e($sizeOf((int) $f['size_bytes'])) ?></td>
                    <td class="tiny muted nowrap"><?= fmt_dt((string) $f['created_at'], 'm-d H:i') ?></td>
                    <td class="right"><a class="btn ghost sm" href="<?= e(url('/reports/download/' . (int) $f['id'])) ?>">下载</a></td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        <?php endif; ?>
      </div>
    </div>
    <div class="notice mt16">
      · 报告与明细均写入 <span class="mono">storage/exports</span>，可在 <a href="<?= e(url('/settings')) ?>">系统设置</a> 查看存储占用。<br>
      · 导出记录用于审计追溯：谁在何时导出了哪一场、哪个区间、哪几场对比的数据。<br>
      · 周期报告按场次开播时间归属区间，所有统计均排除已软删场次。
    </div>
  </div>
</div>
