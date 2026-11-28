<?php
/**
 * 监控告警：事件列表（筛选 / 分页 / 批量确认） + 规则管理（范围 / 试运行）
 * 变量：$events,$rules,$counts,$rooms,$pager,$filters,$metrics,$ops,$levelLabels,$statusLabels
 *
 * 约定：
 *  - CSP script-src 'self' —— 本页不写内联 <script> / onclick。
 *  - 批量确认用「独立 form + checkbox 的 form 属性」，避免表单嵌套非法。
 *  - 「试运行」按钮只输出 data-rule-test / data-form / data-rule-test-result 钩子，
 *    由 lead 在 public/assets/app.js 里绑定（POST /alerts/rule/test 返回 JSON）。
 */
use App\Core\Csrf;

$levelTones = ['critical' => 'bad', 'warn' => 'warn', 'info' => 'info'];
$qs = static function (array $override = []) use ($filters): string {
    $q = [
        'status' => (string) ($override['status'] ?? $filters['status'] ?? ''),
        'level' => (string) ($override['level'] ?? $filters['level'] ?? ''),
        'room' => (int) ($override['room'] ?? $filters['room'] ?? 0),
        'page' => (int) ($override['page'] ?? 1),
    ];
    $q = array_filter($q, static fn ($v) => $v !== '' && $v !== 0);
    return $q ? '?' . http_build_query($q) : '';
};
$tabs = [
    ['status' => '', 'level' => '', 'label' => '全部'],
    ['status' => 'open', 'level' => '', 'label' => '待处理'],
    ['status' => 'ack', 'level' => '', 'label' => '已确认'],
    ['status' => '', 'level' => 'critical', 'label' => '严重'],
];
$pageNow = (int) ($pager['page'] ?? 1);
$pagesTotal = (int) ($pager['pages'] ?? 1);
$totalEvents = (int) ($pager['total'] ?? 0);
?>
<div class="kpi-grid mb16">
  <div class="kpi"><div class="label">待处理</div><div class="value"><?= num_short((int) $counts['open']) ?></div><div class="delta <?= (int) $counts['open'] > 0 ? 'down' : 'flat' ?>">待处理事件</div></div>
  <div class="kpi"><div class="label">严重告警</div><div class="value"><?= num_short((int) $counts['critical']) ?></div><div class="delta <?= (int) $counts['critical'] > 0 ? 'down' : 'flat' ?>">严重 · 待处理</div></div>
  <div class="kpi"><div class="label">今日新增</div><div class="value"><?= num_short((int) $counts['today']) ?></div><div class="delta flat">今日 00:00 起</div></div>
  <div class="kpi"><div class="label">已确认</div><div class="value"><?= num_short((int) $counts['ack']) ?></div><div class="delta flat">已确认事件</div></div>
  <div class="kpi"><div class="label">启用规则</div><div class="value"><?= count(array_filter($rules, static fn ($r) => (int) $r['enabled'] === 1)) ?></div><div class="delta flat">共 <?= count($rules) ?> 条规则</div></div>
</div>

<form class="filters mb12" method="get" action="<?= e(url('/alerts')) ?>">
  <div class="field">
    <label>状态</label>
    <select name="status">
      <option value="">全部状态</option>
      <?php foreach ($statusLabels as $k => $label): ?>
        <option value="<?= e((string) $k) ?>" <?= (string) $filters['status'] === (string) $k ? 'selected' : '' ?>><?= e((string) $label) ?></option>
      <?php endforeach; ?>
    </select>
  </div>
  <div class="field">
    <label>级别</label>
    <select name="level">
      <option value="">全部级别</option>
      <?php foreach ($levelLabels as $k => $label): ?>
        <option value="<?= e((string) $k) ?>" <?= (string) $filters['level'] === (string) $k ? 'selected' : '' ?>><?= e((string) $label) ?></option>
      <?php endforeach; ?>
    </select>
  </div>
  <div class="field">
    <label>直播间</label>
    <select name="room">
      <option value="0">全部直播间</option>
      <?php foreach ($rooms as $rm): ?>
        <option value="<?= (int) $rm['id'] ?>" <?= (int) $filters['room'] === (int) $rm['id'] ? 'selected' : '' ?>>
          <?= e(platform_label((string) $rm['platform'])) ?> · <?= e((string) $rm['room_name']) ?>
        </option>
      <?php endforeach; ?>
    </select>
  </div>
  <div class="field">
    <button class="btn primary sm" type="submit">筛选</button>
    <a class="btn ghost sm" href="<?= e(url('/alerts')) ?>">重置</a>
  </div>
</form>

<div class="card mb16">
  <div class="card-h">
    <h3>告警事件</h3>
    <span class="sub">共 <?= (int) $totalEvents ?> 条 · 第 <?= $pageNow ?>/<?= $pagesTotal ?> 页 · 每页 <?= (int) $pager['per_page'] ?> 条</span>
    <div class="right tabs">
      <?php foreach ($tabs as $t): ?>
        <?php $active = (string) $filters['status'] === $t['status'] && (string) $filters['level'] === $t['level']; ?>
        <a class="tab <?= $active ? 'active' : '' ?>" href="<?= e(url('/alerts' . $qs(['status' => $t['status'], 'level' => $t['level']]))) ?>"><?= e($t['label']) ?></a>
      <?php endforeach; ?>
    </div>
  </div>
  <div class="card-b tight">
    <?php if (!$events): ?>
      <div class="empty big">
        🔔 当前没有符合条件的告警。
        <div class="small muted mt8">
          还没有任何规则？先去下方「告警规则」创建第一条规则；
          <a href="#rules">去 /alerts 创建第一条规则</a>
        </div>
      </div>
    <?php else: ?>
      <form id="bulk-ack" class="flex items-center gap8 wrap mb12" method="post" action="<?= e(url('/alerts/ack-bulk')) ?>" data-once>
        <?= Csrf::field() ?>
        <input type="text" name="note" maxlength="200" placeholder="批量备注（可选，≤200 字）" style="flex:1;min-width:180px">
        <button class="btn sm" type="submit">批量确认选中</button>
        <span class="tiny muted">勾选左侧复选框后批量确认；单条确认在行内「确认」中填写备注。</span>
      </form>
      <div class="table-wrap">
        <table class="table">
          <thead>
            <tr>
              <th style="width:32px"><input type="checkbox" disabled title="请在每行勾选"></th>
              <th>时间</th><th>级别</th><th>规则</th><th>内容</th><th>场次</th><th>状态</th><th>操作</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($events as $ev): ?>
              <tr>
                <td>
                  <input type="checkbox" name="ids[]" value="<?= (int) $ev['id'] ?>" form="bulk-ack">
                </td>
                <td class="small nowrap"><?= e(fmt_dt((string) $ev['created_at'], 'm-d H:i')) ?></td>
                <td><span class="badge <?= e((string) ($ev['level_tone'] ?? 'muted')) ?>"><?= e((string) $ev['level_label']) ?></span></td>
                <td class="small"><?= e((string) ($ev['rule_name'] ?? '—')) ?></td>
                <td class="small"><?= e((string) $ev['message']) ?></td>
                <td class="small">
                  <?php if (!empty($ev['session_id'])): ?>
                    <a href="<?= e(url('/sessions/' . (int) $ev['session_id'] . ($ev['minute_idx'] !== null ? '#minute-' . (int) $ev['minute_idx'] : ''))) ?>">
                      <?= e((string) ($ev['platform'] ?? '') !== '' ? platform_label((string) $ev['platform']) : '场次') ?> · <?= e(mb_substr((string) ($ev['room_name'] ?? '场次'), 0, 10)) ?>
                    </a>
                    <?php if ($ev['minute_idx'] !== null): ?>
                      <div class="tiny muted">第 <?= (int) $ev['minute_idx'] ?> 分钟</div>
                    <?php endif; ?>
                    <?php if (!empty($ev['session_started_at'])): ?>
                      <div class="tiny muted"><?= e(fmt_dt((string) $ev['session_started_at'], 'm-d H:i')) ?> 开播</div>
                    <?php endif; ?>
                  <?php else: ?>
                    <span class="muted">—</span>
                  <?php endif; ?>
                </td>
                <td>
                  <span class="badge <?= (string) $ev['status'] === 'open' ? 'warn' : 'good' ?>"><?= e((string) $ev['status_label']) ?></span>
                  <?php if ((string) $ev['status'] !== 'open' && (string) ($ev['ack_note'] ?? '') !== ''): ?>
                    <div class="tiny muted">备注：<?= e((string) $ev['ack_note']) ?></div>
                  <?php endif; ?>
                </td>
                <td>
                  <?php if ((string) $ev['status'] === 'open'): ?>
                    <details>
                      <summary class="btn ghost sm">确认</summary>
                      <form method="post" action="<?= e(url('/alerts/ack')) ?>" class="mt8" data-once>
                        <?= Csrf::field() ?>
                        <input type="hidden" name="id" value="<?= (int) $ev['id'] ?>">
                        <input type="text" name="note" maxlength="200" placeholder="处置备注（可选，≤200 字）" style="width:100%;margin-bottom:6px">
                        <button class="btn sm" type="submit">提交确认</button>
                      </form>
                    </details>
                  <?php else: ?>
                    <span class="tiny muted"><?= e(fmt_dt((string) ($ev['ack_at'] ?? ''), 'm-d H:i')) ?></span>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php if ($pagesTotal > 1): ?>
        <div class="btn-row mt12">
          <?php if ($pageNow > 1): ?>
            <a class="btn ghost sm" href="<?= e(url('/alerts' . $qs(['page' => $pageNow - 1]))) ?>">上一页</a>
          <?php endif; ?>
          <span class="small muted">第 <?= $pageNow ?> / <?= $pagesTotal ?> 页</span>
          <?php if ($pageNow < $pagesTotal): ?>
            <a class="btn ghost sm" href="<?= e(url('/alerts' . $qs(['page' => $pageNow + 1]))) ?>">下一页</a>
          <?php endif; ?>
        </div>
      <?php endif; ?>
    <?php endif; ?>
  </div>
</div>

<div class="card" id="rules">
  <div class="card-h">
    <h3>告警规则</h3>
    <span class="sub">窗口回落按分钟明细计算；试运行用最近 30 场回测命中情况</span>
    <div class="right tiny muted">阈值：回落百分比 0–100；窗口 1–60 分钟</div>
  </div>
  <div class="card-b tight">
    <?php if (!$rules): ?>
      <div class="empty">还没有告警规则，先在下方创建第一条。</div>
    <?php else: ?>
      <div class="table-wrap">
        <table class="table">
          <thead>
            <tr><th>规则</th><th>条件</th><th class="num">阈值</th><th class="num">窗口</th><th>级别</th><th>适用范围</th><th>状态</th><th>操作</th></tr>
          </thead>
          <tbody>
            <?php foreach ($rules as $r): ?>
              <?php
              $rid = (int) $r['id'];
              $isDrop = (string) $r['op'] === 'drop_pct';
              $thresholdText = $isDrop
                  ? rtrim(rtrim(number_format((float) $r['threshold'], 2, '.', ''), '0'), '.') . '%'
                  : rtrim(rtrim(number_format((float) $r['threshold'], 2, '.', ''), '0'), '.');
              ?>
              <tr>
                <td>
                  <div class="t1"><?= e((string) $r['name']) ?></div>
                  <div class="t2 tiny muted mono">#<?= $rid ?></div>
                </td>
                <td class="small">
                  <?= e((string) ($metrics[(string) $r['metric']] ?? $r['metric'])) ?>
                  · <?= e((string) ($ops[(string) $r['op']] ?? $r['op'])) ?>
                </td>
                <td class="num small"><?= e($thresholdText) ?></td>
                <td class="num small"><?= (int) $r['window_min'] ?> 分钟</td>
                <td><span class="badge <?= e($levelTones[(string) ($r['level_canonical'] ?? 'warn')] ?? 'muted') ?>"><?= e((string) ($r['level_label'] ?? $r['level'])) ?></span></td>
                <td class="small">
                  <?php if (!empty($r['room_id']) && !empty($r['room_name'])): ?>
                    <?= e(mb_substr((string) $r['room_name'], 0, 12)) ?>
                  <?php else: ?>
                    <span class="muted">全部直播间</span>
                  <?php endif; ?>
                </td>
                <td>
                  <span class="badge <?= (int) $r['enabled'] === 1 ? 'good' : 'muted' ?>"><?= (int) $r['enabled'] === 1 ? '启用' : '停用' ?></span>
                </td>
                <td>
                  <details>
                    <summary class="btn ghost sm">编辑</summary>
                    <form id="rule-form-<?= $rid ?>" method="post" action="<?= e(url('/alerts/rule/save')) ?>" class="mt8" data-once style="min-width:280px">
                      <?= Csrf::field() ?>
                      <input type="hidden" name="id" value="<?= $rid ?>">
                      <div class="field full mb8"><label>名称</label><input type="text" name="name" value="<?= e((string) $r['name']) ?>" required></div>
                      <div class="field full mb8">
                        <label>指标</label>
                        <select name="metric">
                          <?php foreach ($metrics as $mk => $ml): ?>
                            <option value="<?= e((string) $mk) ?>" <?= (string) $r['metric'] === (string) $mk ? 'selected' : '' ?>><?= e((string) $ml) ?></option>
                          <?php endforeach; ?>
                        </select>
                      </div>
                      <div class="field full mb8">
                        <label>比较方式</label>
                        <select name="op">
                          <?php foreach ($ops as $ok => $ol): ?>
                            <option value="<?= e((string) $ok) ?>" <?= (string) $r['op'] === (string) $ok ? 'selected' : '' ?>><?= e((string) $ol) ?></option>
                          <?php endforeach; ?>
                        </select>
                      </div>
                      <div class="field full mb8"><label>阈值</label><input type="number" name="threshold" step="0.01" value="<?= e((string) $r['threshold']) ?>" required></div>
                      <div class="field full mb8"><label>窗口（分钟，1–60）</label><input type="number" name="window_min" min="1" max="60" value="<?= (int) $r['window_min'] ?>" required></div>
                      <div class="field full mb8">
                        <label>级别</label>
                        <select name="level">
                          <?php foreach ($levelLabels as $lk => $ll): ?>
                            <option value="<?= e((string) $lk) ?>" <?= (string) ($r['level_canonical'] ?? '') === (string) $lk ? 'selected' : '' ?>><?= e((string) $ll) ?></option>
                          <?php endforeach; ?>
                        </select>
                      </div>
                      <div class="field full mb8">
                        <label>适用范围</label>
                        <select name="room_id">
                          <option value="0" <?= empty($r['room_id']) ? 'selected' : '' ?>>全部直播间</option>
                          <?php foreach ($rooms as $rm): ?>
                            <option value="<?= (int) $rm['id'] ?>" <?= (int) ($r['room_id'] ?? 0) === (int) $rm['id'] ? 'selected' : '' ?>>
                              <?= e(platform_label((string) $rm['platform'])) ?> · <?= e((string) $rm['room_name']) ?>
                            </option>
                          <?php endforeach; ?>
                        </select>
                      </div>
                      <div class="field full mb8">
                        <label class="check"><input type="checkbox" name="enabled" value="1" <?= (int) $r['enabled'] === 1 ? 'checked' : '' ?>> 启用该规则</label>
                      </div>
                      <div class="btn-row">
                        <button class="btn sm" type="submit">保存</button>
                        <button class="btn ghost sm" type="button" data-rule-test data-form="#rule-form-<?= $rid ?>">试运行</button>
                      </div>
                      <div class="hint mt8" data-rule-test-result></div>
                    </form>
                    <form method="post" action="<?= e(url('/alerts/rule/delete')) ?>" class="mt8" data-confirm="确认删除该规则？历史告警会保留。">
                      <?= Csrf::field() ?>
                      <input type="hidden" name="id" value="<?= $rid ?>">
                      <button class="btn danger sm" type="submit">删除</button>
                    </form>
                  </details>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>

    <details class="mt16" <?= $rules ? '' : 'open' ?>>
      <summary class="small muted">＋ 新建告警规则</summary>
      <form id="rule-form-new" method="post" action="<?= e(url('/alerts/rule/save')) ?>" class="form-grid mt12" data-once>
        <?= Csrf::field() ?>
        <div class="field">
          <label>规则名称 *</label>
          <input type="text" name="name" required placeholder="如 在线人数 5 分钟回落 30%">
        </div>
        <div class="field">
          <label>指标</label>
          <select name="metric">
            <?php foreach ($metrics as $mk => $ml): ?>
              <option value="<?= e((string) $mk) ?>" <?= (string) $mk === 'online_viewers' ? 'selected' : '' ?>><?= e((string) $ml) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="field">
          <label>比较方式</label>
          <select name="op">
            <?php foreach ($ops as $ok => $ol): ?>
              <option value="<?= e((string) $ok) ?>" <?= (string) $ok === 'drop_pct' ? 'selected' : '' ?>><?= e((string) $ol) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="field">
          <label>阈值 *</label>
          <input type="number" name="threshold" step="0.01" value="30" required>
          <div class="help">回落百分比按 % 填（1–100）；高于/低于阈值按指标原始单位填。</div>
        </div>
        <div class="field">
          <label>窗口（分钟，1–60）*</label>
          <input type="number" name="window_min" min="1" max="60" value="5" required>
        </div>
        <div class="field">
          <label>级别</label>
          <select name="level">
            <?php foreach ($levelLabels as $lk => $ll): ?>
              <option value="<?= e((string) $lk) ?>" <?= (string) $lk === 'warn' ? 'selected' : '' ?>><?= e((string) $ll) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="field">
          <label>适用范围</label>
          <select name="room_id">
            <option value="0" selected>全部直播间</option>
            <?php foreach ($rooms as $rm): ?>
              <option value="<?= (int) $rm['id'] ?>"><?= e(platform_label((string) $rm['platform'])) ?> · <?= e((string) $rm['room_name']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="field">
          <label class="check"><input type="checkbox" name="enabled" value="1" checked> 立即启用</label>
        </div>
        <div class="field full">
          <div class="btn-row">
            <button class="btn primary" type="submit">创建规则</button>
            <button class="btn ghost" type="button" data-rule-test data-form="#rule-form-new">试运行（不改动规则）</button>
          </div>
          <div class="hint mt8" data-rule-test-result></div>
        </div>
      </form>
    </details>

    <div class="tiny muted mt16">
      历史场次可批量补算：<span class="mono">php bin\alerts.php backfill</span>
      （新建规则只对之后的场次与新导入数据生效，回测可先用「试运行」验证命中情况）。
    </div>
  </div>
</div>
