<?php
/**
 * 多场对比
 * 变量：$sessions（按 ids 顺序的可对比场次）, $ids, $count, $allSessions（最近 60 场）, $facts, $rows
 */
$sessions = $sessions ?? [];
$ids = $ids ?? [];
$count = (int) ($count ?? count($sessions));
$allSessions = $allSessions ?? [];
$rows = $rows ?? [];
$idsParam = implode(',', array_map('intval', $ids));
$missing = max(0, count($ids) - $count);

/** 单元格文本（数值按指标类型格式化） */
$cell = static function (string $fmt, $v): string {
    switch ($fmt) {
        case 'dt':
            return fmt_dt((string) $v);
        case 'dur':
            return fmt_duration((int) $v);
        case 'int':
            return fmt_int((int) $v);
        case 'short':
            return num_short((int) $v);
        case 'money':
            return fmt_money_short((float) $v);
        case 'pct':
            return fmt_pct((float) $v);
        case 'score':
        case 'num1':
            return number_format((float) $v, 1);
        default:
            return (string) $v;
    }
};
$gradeCls = static function (string $g): string {
    $g = strtoupper($g);
    return $g === 'A' ? 'good' : ($g === 'B' ? 'info' : 'muted');
};
?>
<div class="card mb16">
  <div class="card-h">
    <h3>选择场次</h3>
    <span class="sub">2–20 场并排比较 · 按开播时间倒序</span>
    <div class="right">
      <span class="tiny muted">当前已选 <?= $count ?> 场</span>
    </div>
  </div>
  <div class="card-b">
    <form method="get" action="<?= e(url('/compare')) ?>" class="form-grid">
      <div class="field full">
        <label>场次（多选，最多 20 场）</label>
        <?php if (!$allSessions): ?>
          <div class="hint">还没有可选场次，先去 <a href="<?= e(url('/ingest')) ?>">数据接入</a> 导入数据。</div>
        <?php else: ?>
          <select name="ids[]" multiple size="12">
            <?php foreach ($allSessions as $s): ?>
              <?php
              $g = (string) (($s['data_grade'] ?? '') !== '' ? $s['data_grade'] : 'B');
              $selected = in_array((int) $s['id'], array_map('intval', $ids), true);
              ?>
              <option value="<?= (int) $s['id'] ?>" <?= $selected ? 'selected' : '' ?>>
                <?= e(fmt_dt((string) $s['started_at'], 'm-d H:i')) ?> ·
                <?= e(platform_label((string) $s['platform'])) ?> · <?= e((string) $s['room_name']) ?>
                · GMV <?= fmt_money_short((float) $s['gmv']) ?> · <?= e($g) ?> 级
              </option>
            <?php endforeach; ?>
          </select>
          <div class="hint">按住 Ctrl（Windows）/ ⌘（macOS）可多选；也可以用 <a href="<?= e(url('/sessions')) ?>">场次列表</a> 勾选后一键对比。最多 20 场，超出部分自动忽略。</div>
        <?php endif; ?>
      </div>
      <div class="field full">
        <button class="btn primary" type="submit">开始对比</button>
        <?php if ($count >= 2): ?>
          <a class="btn ghost" href="<?= e(url('/compare/export') . '?ids=' . rawurlencode($idsParam)) ?>">导出 CSV</a>
        <?php endif; ?>
        <a class="btn ghost" href="<?= e(url('/sessions')) ?>">去场次列表勾选</a>
      </div>
    </form>
  </div>
</div>

<?php if ($count < 2): ?>
  <div class="card">
    <div class="card-b">
      <div class="empty big">
        <span class="big">📊</span>
        <?php if (!empty($ids)): ?>
          至少选择 2 场才能对比（当前有效场次 <?= $count ?> 场<?= $missing > 0 ? '，另有 ' . (int) $missing . ' 场不存在或已删除' : '' ?>）
        <?php else: ?>
          还没有选择场次
        <?php endif; ?>
        <div class="muted small mt8">对比会把各场的峰值、平均在线、GMV、转化率、停留、质量分等指标并排列出，并标注相对最优 / 最差。</div>
        <div class="btn-row mt16">
          <a class="btn primary" href="<?= e(url('/sessions')) ?>">先去 /sessions 勾选 2 场以上</a>
          <a class="btn ghost" href="<?= e(url('/ingest')) ?>">补充数据</a>
        </div>
      </div>
    </div>
  </div>
<?php else: ?>
  <div class="card">
    <div class="card-h">
      <h3>对比结果</h3>
      <span class="sub">共 <?= $count ?> 场 · <span class="badge good">最优</span> / <span class="badge bad">最差</span> 为同指标相对值，灰色指标不参与评级</span>
      <div class="right">
        <a class="btn ghost sm" href="<?= e(url('/compare/export') . '?ids=' . rawurlencode($idsParam)) ?>">导出 CSV</a>
      </div>
    </div>
    <div class="table-wrap">
      <table class="table">
        <thead>
          <tr>
            <th>指标</th>
            <?php foreach ($sessions as $sid => $s): ?>
              <th class="num">
                <a class="name" href="<?= e(url('/sessions/' . (int) $s['id'])) ?>"><?= e((string) ($s['room_name'] !== '' ? $s['room_name'] : '场次#' . (int) $s['id'])) ?></a>
                <div class="muted small"><?= e(platform_label((string) $s['platform'])) ?> · <?= fmt_dt((string) $s['started_at'], 'm-d H:i') ?></div>
                <div class="tiny muted">#<?= (int) $s['id'] ?> · <?= e((string) ($s['data_grade'] !== '' ? $s['data_grade'] : 'B')) ?> 级</div>
              </th>
            <?php endforeach; ?>
          </tr>
        </thead>
        <tbody>
          <?php $grouped = false; ?>
          <?php foreach ($rows as $row): ?>
            <?php if (!$grouped && $row['label'] === '分钟数据行数'): $grouped = true; ?>
              <tr>
                <td class="muted small" colspan="<?= $count + 1 ?>">分钟级校验（metric_fact 聚合，用于验证场次聚合是否自洽）</td>
              </tr>
            <?php endif; ?>
            <tr>
              <td>
                <div class="nowrap"><?= e((string) $row['label']) ?></div>
                <?php if (!empty($row['hint'])): ?><div class="tiny muted"><?= e((string) $row['hint']) ?></div><?php endif; ?>
              </td>
              <?php foreach ($sessions as $sid => $s): ?>
                <?php
                $v = $row['values'][(int) $sid] ?? null;
                $isNum = is_int($v) || is_float($v);
                $badge = '';
                if ($isNum && $row['best'] !== null && round((float) $v, 4) === round((float) $row['best'], 4)) {
                    $badge = '<span class="badge good">最优</span>';
                } elseif ($isNum && $row['worst'] !== null && round((float) $v, 4) === round((float) $row['worst'], 4)) {
                    $badge = '<span class="badge bad">最差</span>';
                }
                ?>
                <td class="num nowrap">
                  <?php if ($row['label'] === '数据等级'): ?>
                    <span class="badge <?= $gradeCls((string) $v) ?>"><?= e((string) $v) ?></span>
                  <?php else: ?>
                    <?= e($cell((string) $row['fmt'], $v)) ?>
                  <?php endif; ?>
                  <?= $badge ?>
                </td>
              <?php endforeach; ?>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php if ($missing > 0): ?>
      <div class="card-b tight">
        <div class="hint">有 <?= (int) $missing ?> 个场次 ID 不存在或已删除，已从对比中剔除（共请求 <?= count($ids) ?> 场）。</div>
      </div>
    <?php endif; ?>
  </div>

  <div class="notice mt16">
    · <b>口径</b>：峰值在线 = 整场同时在线最高点；平均在线 / 人均停留 / 转化率 / 质量分取场次聚合值；互动率 =（评论 + 点赞 + 分享）/ UV；人均 GMV = GMV / UV。<br>
    · <b>分钟级校验</b>：minutes 行由 metric_fact 单独聚合（AVG(online_viewers) / SUM(gmv) / SUM(comments+likes+shares)），若与场次聚合差异较大，说明聚合值来自平台回传或导入口径不同。<br>
    · <b>数据等级</b>：A 实时/准实时、B 离线 T+1、C 手工录入；等级越低，指标参考价值越弱。<br>
    · 已软删场次不参与对比与导出；最多 20 场，导出 CSV 也遵循同一口径。
  </div>
<?php endif; ?>
