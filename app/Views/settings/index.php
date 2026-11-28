<?php
/**
 * 系统设置（按权限分层展示，非管理员看不到也点不到管理员动作）
 *
 * 权限点：
 *   settings.view        查看本页
 *   settings.write       保存 AI 配置 / 测试连通 / 通用设置
 *   settings.token       签发、启停 API 令牌
 *   settings.maintenance 运维动作（回填告警 / 清理导出 / 优化表）
 *   settings.audit       审计日志、运行日志、下载日志
 *
 * 变量（SettingsController::index）：$ai,$tokens,$newToken,$audits,$counts,
 *   $storageBytes,$phpVersion,$mysqlVersion,$appVersion,$aiLogs
 */
$canWrite = \App\Core\Auth::can('settings.write');
$canToken = \App\Core\Auth::can('settings.token');
$canOps   = \App\Core\Auth::can('settings.maintenance');
$canAudit = \App\Core\Auth::can('settings.audit');

$provider    = (string) ($ai['provider'] ?? 'openai_compatible');
$keySet      = !empty($ai['api_key_set']);
$aiEnabled   = !empty($ai['enabled']);
$offlineOnly = $provider === 'offline';
$online      = $keySet && $aiEnabled && !$offlineOnly;
$modeText    = $online
    ? '在线 —— 调用大模型生成深度总结与追问'
    : '离线规则 —— 不联网，按确定性规则生成结构化总结';

// 只读时字段禁用：disabled 的字段不会提交，避免误以为「点了保存就生效」
$ro        = $canWrite ? '' : ' disabled';
$storageMb = number_format(((float) ($storageBytes ?? 0)) / 1048576, 1) . ' MB';
$dbName    = (string) config('db.database', 'live_insight');
$timezone  = (string) (config('app.timezone') ?: date_default_timezone_get());
$appName   = (string) setting('app.name', config('app.name', '直播访客行为数据挖掘与趋势研判系统'));

$providers = [
    'openai_compatible' => 'OpenAI 兼容（自定义 Base URL）',
    'deepseek'          => 'DeepSeek（api.deepseek.com）',
    'offline'           => '仅离线规则引擎（不调用大模型）',
];
?>
<div class="kpi-grid mb16">
  <div class="kpi">
    <div class="label">场次数</div>
    <div class="value"><?= num_short((int) ($counts['sessions'] ?? 0)) ?></div>
    <div class="delta flat">已软删除的场次不计入</div>
  </div>
  <div class="kpi">
    <div class="label">分钟事实数</div>
    <div class="value"><?= num_short((int) ($counts['facts'] ?? 0)) ?></div>
    <div class="delta flat">metric_fact 明细行</div>
  </div>
  <div class="kpi">
    <div class="label">AI 总结数</div>
    <div class="value"><?= num_short((int) ($counts['summaries'] ?? 0)) ?></div>
    <div class="delta flat">含离线规则生成</div>
  </div>
  <div class="kpi">
    <div class="label">导出文件数</div>
    <div class="value"><?= num_short((int) ($counts['reports'] ?? 0)) ?></div>
    <div class="delta flat">存储占用 <?= e($storageMb) ?></div>
  </div>
</div>

<div class="tabs mb16">
  <a href="#ai">AI 接口</a>
  <a href="#token">API 令牌</a>
  <?php if ($canOps): ?><a href="#ops">运维</a><?php endif; ?>
  <?php if ($canAudit): ?><a href="#audit">审计</a><?php endif; ?>
  <a href="#about">关于</a>
</div>

<!-- ============================== AI 接口 ============================== -->
<div class="card mb16" id="ai">
  <div class="card-h">
    <h3>AI 接口</h3>
    <span class="sub">OpenAI 兼容协议；不配置 Key 也能用离线规则引擎</span>
    <span class="right">
      <?php if ($online): ?>
        <span class="badge good">已接入</span>
      <?php elseif ($keySet): ?>
        <span class="badge warn">Key 已配置 · 未启用</span>
      <?php else: ?>
        <span class="badge muted">离线规则</span>
      <?php endif; ?>
    </span>
  </div>
  <div class="card-b">
    <div class="small mb12">
      当前 API Key：
      <?php if ($keySet): ?>
        <span class="mono"><?= e((string) ($ai['api_key_mask'] ?? '')) ?></span>
        <span class="badge good">已配置</span>
      <?php else: ?>
        <span class="badge warn">未配置</span>
        <span class="muted">—— 当前为离线规则模式（不联网也能生成结构化总结）</span>
      <?php endif; ?>
    </div>

    <?php if (!$canWrite): ?>
      <div class="notice mb12">你只有查看权限，修改请找系统管理员。</div>
    <?php endif; ?>

    <form method="post" action="<?= e(url('/settings/ai')) ?>" class="form-grid">
      <?= \App\Core\Csrf::field() ?>

      <div class="field">
        <label for="set-provider">服务商 provider</label>
        <select name="provider" id="set-provider"<?= $ro ?>>
          <?php foreach ($providers as $pk => $pl): ?>
            <option value="<?= e($pk) ?>"<?= $provider === $pk ? ' selected' : '' ?>><?= e($pl) ?></option>
          <?php endforeach; ?>
        </select>
      </div>

      <div class="field">
        <label for="set-base-url">Base URL</label>
        <input type="text" name="base_url" id="set-base-url" value="<?= e((string) ($ai['base_url'] ?? '')) ?>"
               placeholder="https://api.deepseek.com/v1"<?= $ro ?>>
        <div class="help">末尾不要带 /chat/completions，只填到版本号。</div>
      </div>

      <div class="field">
        <label for="set-model">模型 model</label>
        <input type="text" name="model" id="set-model" value="<?= e((string) ($ai['model'] ?? '')) ?>"
               placeholder="deepseek-chat"<?= $ro ?>>
      </div>

      <div class="field">
        <label for="set-temp">温度 temperature</label>
        <input type="number" name="temperature" id="set-temp" value="<?= e((string) ($ai['temperature'] ?? '0.3')) ?>"
               step="0.1" min="0" max="2"<?= $ro ?>>
        <div class="help">0 = 稳定复述，1 以上更发散；复盘总结建议 0.2–0.5。</div>
      </div>

      <div class="field">
        <label for="set-max-tokens">最大输出 tokens</label>
        <input type="number" name="max_tokens" id="set-max-tokens" value="<?= e((string) ($ai['max_tokens'] ?? '2000')) ?>"
               min="256" max="8192" step="1"<?= $ro ?>>
      </div>

      <div class="field">
        <label>启用大模型</label>
        <label class="check">
          <input type="checkbox" name="enabled" value="1"<?= $aiEnabled ? ' checked' : '' ?><?= $ro ?>>
          调用大模型生成总结与追问
        </label>
        <div class="help">关闭后仍可用离线规则引擎，不产生任何外网请求。</div>
      </div>

      <div class="field">
        <label for="set-api-key">API Key</label>
        <input type="password" name="api_key" id="set-api-key" value="" autocomplete="new-password"
               placeholder="留空表示不修改"<?= $ro ?>>
        <div class="help">Key 以 AES-256-GCM 加密存储，页面只回显掩码，任何接口都不返回明文。</div>
      </div>

      <div class="field">
        <label>清除 Key</label>
        <label class="check">
          <input type="checkbox" name="clear_key" value="1"<?= $ro ?>>
          清除已保存的 Key
        </label>
        <div class="help">勾选并保存后立即回到离线规则模式。</div>
      </div>

      <?php if ($canWrite): ?>
        <div class="field full">
          <div class="btn-row">
            <button class="btn primary" type="submit">保存配置</button>
            <span class="tiny muted">保存会写入审计日志（只记录是否换 Key，不记录 Key 本身）。</span>
          </div>
        </div>
      <?php endif; ?>
    </form>

    <hr class="hr">

    <?php if ($canWrite): ?>
      <div class="btn-row mb12">
        <form method="post" action="<?= e(url('/settings/ai/test')) ?>">
          <?= \App\Core\Csrf::field() ?>
          <button class="btn ghost" type="submit">测试连通</button>
        </form>
        <span class="tiny muted">用<b>已保存</b>的配置发一次短请求（64 tokens），不读取上面未保存的输入。</span>
      </div>
    <?php endif; ?>

    <div class="notice">
      <b>当前模式：</b><?= e($modeText) ?>。
      <br>
      <b>隐私声明：</b>只向模型发送聚合指标（人数、转化、分钟曲线）与指标口径，不发送访客昵称、手机号、评论原文等个人信息；日志不记录 Key 与 prompt 全文。
    </div>
  </div>
</div>

<!-- ============================== API 令牌 ============================== -->
<div class="card mb16" id="token">
  <div class="card-h">
    <h3>API 令牌</h3>
    <span class="sub">供 AI 助手 / BI / 第三方只读拉取数据</span>
  </div>
  <div class="card-b">
    <div class="small mb12">
      请求头：<span class="mono">Authorization: Bearer lk_...</span>
      （也接受 <span class="mono">X-API-Key</span>）。服务端只存哈希，完整令牌<b>只显示一次</b>。
    </div>

    <div class="kv mb12">
      <div class="k mono">read</div>
      <div class="v">只读：场次、指标、AI 上下文</div>
      <div class="k mono">read,write</div>
      <div class="v">只读 + 写入：额外可导入数据</div>
      <div class="k mono">read,write,ai</div>
      <div class="v">全部：额外可触发 AI 总结与追问</div>
    </div>

    <?php if ($newToken): ?>
      <div class="notice mb12">
        <div class="small"><b>新令牌已生成，只显示这一次。</b>刷新或离开页面后无法再次查看，请立即复制保存。</div>
        <div class="btn-row mt8">
          <span class="mono"><?= e((string) $newToken['token']) ?></span>
          <button class="btn primary sm" type="button" data-copy="<?= e((string) $newToken['token']) ?>">复制</button>
        </div>
        <div class="tiny muted mt8">
          有效期：<?= ((int) $newToken['expires_days']) > 0 ? (int) $newToken['expires_days'] . ' 天' : '永久' ?>
          · 记录 #<?= (int) $newToken['id'] ?>
        </div>
      </div>
    <?php endif; ?>

    <?php if ($canToken): ?>
      <form method="post" action="<?= e(url('/settings/token/create')) ?>" class="form-grid mb12" data-once>
        <?= \App\Core\Csrf::field() ?>
        <div class="field">
          <label for="tk-name">令牌名称</label>
          <input type="text" name="name" id="tk-name" maxlength="96" placeholder="如 数据分析 Agent" required>
        </div>
        <div class="field">
          <label for="tk-scopes">权限范围 scopes</label>
          <select name="scopes" id="tk-scopes">
            <option value="read">read —— 只读</option>
            <option value="read,write">read,write —— 只读 + 写入</option>
            <option value="read,write,ai">read,write,ai —— 全部</option>
          </select>
        </div>
        <div class="field">
          <label for="tk-days">有效期</label>
          <select name="expires_days" id="tk-days">
            <option value="30">30 天</option>
            <option value="90" selected>90 天（默认）</option>
            <option value="180">180 天</option>
            <option value="365">365 天</option>
            <option value="0">永久（不推荐）</option>
          </select>
        </div>
        <div class="field">
          <label>&nbsp;</label>
          <div class="btn-row">
            <button class="btn primary" type="submit">创建令牌</button>
          </div>
        </div>
      </form>

      <div class="tiny muted mb8">只显示最近 50 条</div>

      <?php if (!$tokens): ?>
        <div class="empty">尚未创建令牌</div>
      <?php else: ?>
        <div class="table-wrap">
          <table class="table">
            <thead>
              <tr>
                <th>名称</th>
                <th>前缀</th>
                <th>权限</th>
                <th>状态</th>
                <th>到期</th>
                <th>最近使用</th>
                <th>创建人</th>
                <th class="right">操作</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($tokens as $t): ?>
                <?php
                $expRaw   = (string) ($t['expires_at'] ?? '');
                $expTs    = $expRaw !== '' ? (int) strtotime($expRaw) : 0;
                $isNever  = $expTs === 0;
                $expired  = $expTs > 0 && $expTs < time();
                $daysLeft = $expTs > 0 ? max(0, (int) ceil(($expTs - time()) / 86400)) : 0;
                $enabled  = (int) ($t['enabled'] ?? 0) === 1;
                $creator  = (string) ($t['creator'] ?? '');
                ?>
                <tr>
                  <td class="name"><?= e((string) $t['name']) ?></td>
                  <td class="mono small"><?= e((string) $t['token_prefix']) ?>…</td>
                  <td class="small mono"><?= e((string) $t['scopes']) ?></td>
                  <td>
                    <?php if ($expired): ?>
                      <span class="badge bad">已过期</span>
                    <?php elseif ($enabled): ?>
                      <span class="badge good">启用</span>
                    <?php else: ?>
                      <span class="badge muted">停用</span>
                    <?php endif; ?>
                  </td>
                  <td class="tiny muted nowrap">
                    <?php if ($isNever): ?>
                      永久
                    <?php elseif ($expired): ?>
                      <?= e(fmt_dt($expRaw)) ?>
                    <?php else: ?>
                      <?= e(fmt_dt($expRaw)) ?>（剩 <?= (int) $daysLeft ?> 天）
                    <?php endif; ?>
                  </td>
                  <td class="tiny muted nowrap">
                    <?= !empty($t['last_used_at']) ? e(ago((string) $t['last_used_at'])) : '从未' ?>
                  </td>
                  <td class="small"><?= $creator !== '' ? e($creator) : '—' ?></td>
                  <td class="right">
                    <?php if ($expired): ?>
                      <span class="tiny muted">已失效，请重新签发</span>
                    <?php else: ?>
                      <form method="post" action="<?= e(url('/settings/token/toggle')) ?>"
                            data-confirm="确认<?= $enabled ? '停用' : '启用' ?>该令牌？">
                        <?= \App\Core\Csrf::field() ?>
                        <input type="hidden" name="id" value="<?= (int) $t['id'] ?>">
                        <button class="btn ghost sm" type="submit"><?= $enabled ? '停用' : '启用' ?></button>
                      </form>
                    <?php endif; ?>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
    <?php else: ?>
      <div class="hint">你只有查看权限：令牌的列表、签发与启停需要管理员权限。</div>
    <?php endif; ?>
  </div>
</div>

<!-- ============================== 运维 ============================== -->
<?php if ($canOps): ?>
  <div class="card mb16" id="ops">
    <div class="card-h">
      <h3>运维</h3>
      <span class="sub">维护任务，全部写入审计日志</span>
    </div>
    <div class="card-b">
      <div class="small"><b>回填告警</b> <span class="badge info">重算规则</span></div>
      <div class="tiny muted mt8">
        按现有告警规则重扫最近 50 场直播，命中的事件追加到告警列表；不修改历史指标，不影响已确认事件。
      </div>
      <form method="post" action="<?= e(url('/settings/general')) ?>" class="mt8"
            data-confirm="确认按现有规则重新评估最近 50 场的告警？">
        <?= \App\Core\Csrf::field() ?>
        <button class="btn ghost" type="submit" name="action" value="rebackfill">重新评估最近 50 场</button>
      </form>

      <hr class="hr">

      <div class="small"><b>清理导出</b> <span class="badge warn">不可恢复</span></div>
      <div class="tiny muted mt8">
        删除 30 天前的导出文件与 report_file 记录（含 CSV / HTML 报告）。删除后无法恢复，请先确认没有长期留档需求。
      </div>
      <form method="post" action="<?= e(url('/settings/general')) ?>" class="mt8"
            data-confirm="确认删除 30 天前的导出文件与记录？该操作不可恢复。">
        <?= \App\Core\Csrf::field() ?>
        <button class="btn danger" type="submit" name="action" value="cleanup">清理 30 天前的导出</button>
      </form>

      <hr class="hr">

      <div class="small"><b>优化表</b> <span class="badge info">可能锁表</span></div>
      <div class="tiny muted mt8">
        对 metric_fact / metric_processed / anomaly_event / alert_event / ai_summary 执行 OPTIMIZE TABLE 回收碎片空间；
        执行期间可能短暂锁表，建议低峰期操作。
      </div>
      <form method="post" action="<?= e(url('/settings/general')) ?>" class="mt8"
            data-confirm="确认优化这 5 张数据表？执行期间可能短暂锁表。">
        <?= \App\Core\Csrf::field() ?>
        <button class="btn ghost" type="submit" name="action" value="optimize">优化数据表</button>
      </form>

      <div class="tiny muted mt12">
        存储目录 <span class="mono">storage/{exports,imports,logs}</span> · 当前 <?= e($storageMb) ?>
      </div>
    </div>
  </div>
<?php else: ?>
  <div class="hint mb16" id="ops">运维操作（回填告警 / 清理导出 / 优化表）需要管理员权限，当前角色不可用。</div>
<?php endif; ?>

<?php if ($canWrite): ?>
  <div class="card mb16" id="general">
    <div class="card-h">
      <h3>通用设置</h3>
      <span class="sub">应用名称显示在侧栏与页面标题</span>
    </div>
    <div class="card-b">
      <form method="post" action="<?= e(url('/settings/general')) ?>" class="form-grid">
        <?= \App\Core\Csrf::field() ?>
        <input type="hidden" name="action" value="general">
        <div class="field full">
          <label for="set-app-name">应用名称</label>
          <input type="text" name="app_name" id="set-app-name" maxlength="64" value="<?= e($appName) ?>">
          <div class="help">最多 64 个字符，保存后立即生效。</div>
        </div>
        <div class="field full">
          <button class="btn primary" type="submit">保存名称</button>
        </div>
      </form>
    </div>
  </div>
<?php endif; ?>

<!-- ============================== 审计 ============================== -->
<?php if ($canAudit): ?>
  <?php include __DIR__ . '/_audit.php'; ?>
<?php endif; ?>

<!-- ============================== 关于 ============================== -->
<div class="card" id="about">
  <div class="card-h">
    <h3>关于</h3>
    <span class="sub">版本与环境</span>
  </div>
  <div class="card-b">
    <div class="kv">
      <div class="k">应用版本</div>
      <div class="v mono">v<?= e((string) $appVersion) ?></div>
      <div class="k">PHP</div>
      <div class="v mono"><?= e((string) $phpVersion) ?></div>
      <div class="k">MySQL</div>
      <div class="v mono"><?= e((string) $mysqlVersion) ?></div>
      <div class="k">时区</div>
      <div class="v mono"><?= e($timezone) ?></div>
      <div class="k">存储占用</div>
      <div class="v"><?= e($storageMb) ?></div>
    </div>

    <hr class="hr">

    <div class="small mb8">健康检查</div>
    <div class="code-block">php bin/doctor.php</div>

    <div class="small mb8 mt12">数据库备份</div>
    <div class="code-block">mysqldump -u root -p --single-transaction --default-character-set=utf8mb4 <?= e($dbName) ?> &gt; backup-$(date +%F).sql</div>

    <div class="small mb8 mt12">升级</div>
    <div class="code-block">php bin/upgrade.php</div>

    <div class="tiny muted mt12">
      升级前先做一次备份；<span class="mono">storage/</span> 与 <span class="mono">app/config/config.php</span> 需要单独留存（含加密密钥与数据库口令）。
    </div>
  </div>
</div>
