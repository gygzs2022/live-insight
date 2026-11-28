<?php
/**
 * 设置页 · 审计与运行日志（仅 settings.audit 可见，由 settings/index.php include）
 *
 * 变量：$audits（最近 30 条审计）、$aiLogs（已打码的运行日志尾部）
 * 依赖：fmt_dt() / ago() / e() / url()
 */

// 审计动作 → 中文短语。未知动作原样显示（下方同时保留原始英文动作，便于排查）
$actLabels = [
    'auth.login'          => '登录成功',
    'auth.login_failed'   => '登录失败',
    'auth.login_blocked'  => '登录被限流',
    'auth.logout'         => '退出登录',
    'auth.password_change' => '修改口令',

    'user.create'          => '新建账号',
    'user.update'          => '修改账号',
    'user.reset_password'  => '重置口令',

    'session.delete'  => '删除场次',
    'session.note'    => '编辑场次备注',
    'session.analyze' => '生成 AI 复盘',

    'ingest.csv'    => 'CSV 导入',
    'ingest.manual' => '手工录入',
    'ingest.mock'   => '写入模拟数据',
    'ingest.run'    => '执行采集',
    'ingest.sync'   => '数据源同步导入',

    'source.save'   => '保存数据源',
    'source.test'   => '测试数据源',
    'source.delete' => '删除数据源',

    'alert.ack'        => '确认告警',
    'alert.ack_bulk'   => '批量确认告警',
    'alert.rule.save'  => '保存告警规则',
    'alert.rule.delete' => '删除告警规则',
    'alert.rule.test'  => '测试告警规则',

    'report.export'   => '导出单场报告',
    'report.generate' => '生成复盘报告',
    'report.period'   => '导出周期对比',
    'compare.export'  => '导出多场对比',

    'api.token_expired' => '令牌过期失效',

    'settings.ai.save'                  => '保存 AI 配置',
    'settings.ai.test'                  => '测试 AI 连通',
    'settings.general.save'             => '保存通用设置',
    'settings.token.create'             => '签发 API 令牌',
    'settings.token.toggle'             => '启停 API 令牌',
    'settings.maintenance.rebackfill'   => '运维：回填告警',
    'settings.maintenance.cleanup'      => '运维：清理导出',
    'settings.maintenance.optimize'     => '运维：优化表',
    'settings.logs.download'            => '下载运行日志',
];

// 审计对象类型 → 中文
$targetLabels = [
    'user'          => '账号',
    'api_token'     => 'API 令牌',
    'token'         => 'API 令牌',
    'session'       => '场次',
    'live_session'  => '场次',
    'live_room'     => '直播间',
    'report_file'   => '导出文件',
    'alert_rule'    => '告警规则',
    'alert_event'   => '告警事件',
    'data_source'   => '数据源',
    'app_setting'   => '系统设置',
];

$auditTail = array_slice(array_values((array) $aiLogs), -30);
?>
<div class="card mb16" id="audit">
  <div class="card-h">
    <h3>审计日志</h3>
    <span class="sub">最近 30 条 · 仅管理员可见</span>
  </div>
  <div class="card-b tight">
    <?php if (!$audits): ?>
      <div class="empty">暂无审计记录</div>
    <?php else: ?>
      <div class="table-wrap">
        <table class="table">
          <thead>
            <tr>
              <th>时间</th>
              <th>操作人</th>
              <th>动作</th>
              <th>对象</th>
              <th>IP</th>
              <th>详情</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($audits as $a): ?>
              <?php
              $action  = (string) ($a['action'] ?? '');
              $label   = $actLabels[$action] ?? $action;
              $type    = (string) ($a['target_type'] ?? '');
              $tid     = (string) ($a['target_id'] ?? '');
              $target  = $type !== '' ? ($targetLabels[$type] ?? $type) : '';
              $target .= $tid !== '' ? ' #' . $tid : '';
              $who     = (string) ($a['username'] ?? '');
              $detail  = trim((string) ($a['detail'] ?? ''));
              $detailShort = $detail === '' ? '' : (
                  mb_strlen($detail, 'UTF-8') > 120
                      ? mb_substr($detail, 0, 120, 'UTF-8') . '…'
                      : $detail
              );
              ?>
              <tr>
                <td class="tiny muted nowrap"<?= !empty($a['created_at'])
                    ? ' title="' . e(fmt_dt((string) $a['created_at'], 'Y-m-d H:i:s')) . '"'
                    : '' ?>>
                  <?= e(fmt_dt((string) ($a['created_at'] ?? ''), 'm-d H:i:s')) ?>
                </td>
                <td class="small nowrap"><?= $who !== '' ? e($who) : '系统' ?></td>
                <td class="small">
                  <?= e($label) ?>
                  <?php if ($label !== $action): ?>
                    <div class="tiny muted mono"><?= e($action) ?></div>
                  <?php endif; ?>
                </td>
                <td class="tiny muted"><?= $target !== '' ? e($target) : '—' ?></td>
                <td class="tiny mono muted nowrap"><?= e((string) ($a['ip'] ?? '')) ?></td>
                <td class="tiny muted"<?= $detail !== '' ? ' title="' . e($detail) . '"' : '' ?>>
                  <?= $detailShort !== '' ? e($detailShort) : '—' ?>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </div>
  <div class="card-b">
    <div class="btn-row mb12">
      <a class="btn ghost sm" href="<?= e(url('/settings/logs/download')) ?>">下载完整日志</a>
      <span class="tiny muted">每次都记审计；超过 2 MB 只给最后 2 MB。</span>
    </div>

    <details>
      <summary class="small muted">运行日志（最近 30 行 · 已打码）</summary>
      <div class="code-block mt8"><?= $auditTail !== []
          ? e(implode("\n", array_map('strval', $auditTail)))
          : '（暂无日志）' ?></div>
      <div class="tiny muted mt8">
        日志不含 API Key 与完整 prompt；仅记录字符数、session_id 与耗时。完整日志请用上方「下载完整日志」。
      </div>
    </details>
  </div>
</div>
