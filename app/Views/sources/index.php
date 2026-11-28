<?php
/**
 * 数据源管理（凭据 / 连通性 / 合规）
 * 变量：$sources,$compliance
 * 约定：CSP script-src 'self' —— 不得写内联 <script> / onclick，交互靠 app.js 的 data-confirm / data-once
 */
use App\Core\Csrf;

$healthTone = ['ok' => 'good', 'warn' => 'warn', 'bad' => 'bad'];
$statusText = static function (string $s): string {
    $map = ['ok' => '成功', 'success' => '成功', 'error' => '失败', 'fail' => '失败', 'failed' => '失败', 'partial' => '部分成功', 'running' => '同步中'];
    return $map[strtolower(trim($s))] ?? ($s === '' ? '未同步' : $s);
};
$expiryHtml = static function (array $s): string {
    if (!in_array((string) $s['code'], ['douyin_api', 'kuaishou_api'], true)) {
        return '<span class="tiny muted">本地通道，无需凭据</span>';
    }
    if (empty($s['expires_at'])) {
        return '<span class="small muted">未设置</span>';
    }
    $days = $s['expires_in_days'];
    $color = '#c8cfda';
    if ($days !== null && $days <= 7) {
        $color = '#ff8b8b';
    } elseif ($days !== null && $days <= 30) {
        $color = '#ffb454';
    }
    $tail = $days === null ? '' : ($days < 0 ? '（已过期 ' . abs($days) . ' 天）' : '（剩 ' . $days . ' 天）');
    return '<span class="small" style="color:' . $color . '">' . e(fmt_dt((string) $s['expires_at'])) . e($tail) . '</span>';
};
?>
<div class="notice mb16">
  <b>合规声明</b>
  <ol class="small muted" style="margin:6px 0 0 18px">
    <?php foreach ($compliance as $line): ?>
      <li><?= e((string) $line) ?></li>
    <?php endforeach; ?>
  </ol>
</div>

<?php if (!$sources): ?>
  <div class="empty">没有可配置的采集通道。</div>
<?php endif; ?>

<?php foreach ($sources as $code => $s): ?>
  <?php
  $row = $s['row'];
  $enabled = (bool) $s['enabled'];
  $isBrowser = $code === 'browser';
  $isLocal = in_array($code, ['mock', 'csv'], true);
  $selfTest = $s['last_self_test'];
  ?>
  <div class="card mb16" id="src-<?= e((string) $code) ?>">
    <div class="card-h">
      <h3><?= e((string) $s['label']) ?></h3>
      <span class="sub"><?= e((string) $s['description']) ?></span>
      <div class="right flex items-center gap8 wrap">
        <span class="badge <?= e($healthTone[$s['health']] ?? 'muted') ?>">健康度：<?= e((string) $s['health_label']) ?></span>
        <?php if ($isBrowser): ?>
          <span class="badge bad">合规红线</span>
        <?php endif; ?>
        <?php if (!$row): ?>
          <span class="badge muted">未配置</span>
        <?php elseif ($enabled): ?>
          <span class="badge good">已启用</span>
        <?php else: ?>
          <span class="badge warn">已停用</span>
        <?php endif; ?>
        <span class="tiny muted mono"><?= e((string) $code) ?></span>
      </div>
    </div>
    <div class="card-b">
      <?php if ($isBrowser): ?>
        <div class="notice danger mb12">
          <b>合规红线：本系统不发起任何浏览器抓取，仅接收运营人工导出的文件。</b>
          <div class="small muted mt8">开启该通道即视为已取得书面授权；导入的文件须为您有权访问的后台导出结果，且不得包含用户级个人信息。</div>
        </div>
      <?php endif; ?>

      <div class="grid g3 mb12">
        <div>
          <div class="tiny muted">上次成功</div>
          <div class="small"><?= !empty($s['last_ok_at']) ? e(fmt_dt((string) $s['last_ok_at'])) . ' <span class="tiny muted">' . e(ago((string) $s['last_ok_at'])) . '</span>' : '<span class="muted">从未成功</span>' ?></div>
        </div>
        <div>
          <div class="tiny muted">上次失败</div>
          <div class="small">
            <?php
            $badStatus = in_array(strtolower((string) $s['last_status']), ['error', 'fail', 'failed', 'unauthorized', 'denied', 'forbidden', 'invalid'], true);
            ?>
            <?php if ($badStatus && !empty($s['last_run_at'])): ?>
              <span class="risk-hi"><?= e(fmt_dt((string) $s['last_run_at'])) ?></span>
              <span class="badge bad" style="margin-left:6px"><?= e($statusText((string) $s['last_status'])) ?></span>
            <?php elseif (!empty($s['last_run_at'])): ?>
              <span class="muted">无（上次：<?= e(fmt_dt((string) $s['last_run_at'])) ?> · <?= e($statusText((string) $s['last_status'])) ?>）</span>
            <?php else: ?>
              <span class="muted">无记录</span>
            <?php endif; ?>
          </div>
        </div>
        <div>
          <div class="tiny muted">凭据到期</div>
          <div><?= $expiryHtml($s) ?></div>
        </div>
      </div>

      <?php if (!empty($s['last_error'])): ?>
        <details class="mb12">
          <summary class="small risk-hi">上次失败原因（点击展开）</summary>
          <div class="code-block mt8"><?= e((string) $s['last_error']) ?></div>
        </details>
      <?php endif; ?>

      <?php if ($isLocal && !$row): ?>
        <div class="small muted mb12">该通道无需凭据，直接在「数据接入」页使用即可。</div>
      <?php endif; ?>

      <?php if ($selfTest): ?>
        <div class="mb12">
          <span class="badge <?= !empty($selfTest['ok']) ? 'good' : 'bad' ?>">自检<?= !empty($selfTest['ok']) ? '通过' : '失败' ?></span>
          <?php if ((string) $selfTest['at'] !== ''): ?>
            <span class="tiny muted">　<?= e(fmt_dt((string) $selfTest['at'])) ?><?= (string) $selfTest['by'] !== '' ? ' · ' . e((string) $selfTest['by']) : '' ?></span>
          <?php endif; ?>
          <?php if ((string) $selfTest['message'] !== ''): ?>
            <div class="small mt8"><?= e((string) $selfTest['message']) ?></div>
          <?php endif; ?>
          <?php if (!empty($selfTest['log'])): ?>
            <details class="mt8">
              <summary class="tiny muted">自检日志（<?= count($selfTest['log']) ?> 行）</summary>
              <div class="code-block mt8"><?php foreach ($selfTest['log'] as $line): ?><?= e((string) $line) ?>
<?php endforeach; ?></div>
            </details>
          <?php endif; ?>
        </div>
      <?php endif; ?>

      <form method="post" action="<?= e(url('/sources/save')) ?>" class="form-grid" data-once>
        <?= Csrf::field() ?>
        <input type="hidden" name="code" value="<?= e((string) $code) ?>">
        <div class="field">
          <label>显示名称</label>
          <input type="text" name="name" value="<?= e((string) ($row['name'] ?? $s['label'])) ?>" placeholder="<?= e((string) $s['label']) ?>">
        </div>
        <div class="field">
          <label>默认平台</label>
          <select name="platform">
            <?php $plat = (string) ($row['platform'] ?? ($s['config']['platform'] ?? 'douyin')); ?>
            <option value="douyin" <?= $plat === 'douyin' ? 'selected' : '' ?>>抖音</option>
            <option value="kuaishou" <?= $plat === 'kuaishou' ? 'selected' : '' ?>>快手</option>
            <option value="all" <?= $plat === 'all' ? 'selected' : '' ?>>全部平台</option>
          </select>
        </div>

        <?php foreach ($s['fields'] as $f): ?>
          <?php
          $k = (string) $f['key'];
          $type = (string) ($f['type'] ?? 'text');
          $val = $s['config'][$k] ?? ($f['default'] ?? '');
          if ($type === 'checkbox') {
              $checked = array_key_exists($k, $s['config']) ? (bool) $s['config'][$k] : (bool) ($f['default'] ?? false);
              ?>
              <div class="field full">
                <label class="check">
                  <input type="checkbox" name="<?= e($k) ?>" value="1" <?= $checked ? 'checked' : '' ?>>
                  <?= e((string) $f['label']) ?>
                </label>
                <?php if (!empty($f['help'])): ?><div class="help"><?= e((string) $f['help']) ?></div><?php endif; ?>
              </div>
              <?php
              continue;
          }
          ?>
          <div class="field <?= $type === 'textarea' ? 'full' : '' ?>">
            <label><?= e((string) $f['label']) ?><?= !empty($f['required']) ? ' *' : '' ?></label>
            <?php if ($type === 'select'): ?>
              <select name="<?= e($k) ?>">
                <?php foreach (($f['options'] ?? []) as $ov => $ol): ?>
                  <option value="<?= e((string) $ov) ?>" <?= (string) $val === (string) $ov ? 'selected' : '' ?>><?= e((string) $ol) ?></option>
                <?php endforeach; ?>
              </select>
            <?php elseif ($type === 'textarea'): ?>
              <textarea name="<?= e($k) ?>" rows="3" placeholder="<?= e((string) ($f['placeholder'] ?? '')) ?>"><?= e(is_scalar($val) ? (string) $val : '') ?></textarea>
            <?php elseif ($type === 'password'): ?>
              <input type="password" name="<?= e($k) ?>" autocomplete="new-password"
                     placeholder="<?= $row ? '已保存（留空表示不修改）' : e((string) ($f['placeholder'] ?? '')) ?>">
            <?php elseif ($type === 'number'): ?>
              <input type="number" name="<?= e($k) ?>" step="any" value="<?= e(is_scalar($val) ? (string) $val : '') ?>">
            <?php else: ?>
              <input type="text" name="<?= e($k) ?>" value="<?= e(is_scalar($val) ? (string) $val : '') ?>" placeholder="<?= e((string) ($f['placeholder'] ?? '')) ?>">
            <?php endif; ?>
            <?php if (!empty($f['help'])): ?><div class="help"><?= e((string) $f['help']) ?></div><?php endif; ?>
          </div>
        <?php endforeach; ?>

        <?php if (!$isBrowser): ?>
          <div class="field full">
            <label class="check">
              <input type="checkbox" name="enabled" value="1" <?= $enabled ? 'checked' : '' ?>>
              启用该通道（启用后会出现在「数据接入」页与定时同步任务中）
            </label>
          </div>
        <?php endif; ?>

        <?php if ($row): ?>
          <div class="field full">
            <div class="tiny muted">凭据以 AES-256-CBC 加密存储；留空表示保持原值不变。</div>
          </div>
        <?php endif; ?>

        <div class="field full">
          <button class="btn primary" type="submit">保存配置</button>
        </div>
      </form>

      <div class="btn-row mt12">
        <form method="post" action="<?= e(url('/sources/test')) ?>" data-once style="margin:0">
          <?= Csrf::field() ?>
          <input type="hidden" name="code" value="<?= e((string) $code) ?>">
          <button class="btn ghost" type="submit">连通性自检</button>
        </form>
        <?php if ($row): ?>
          <form method="post" action="<?= e(url('/sources/delete')) ?>" data-confirm="确认删除该数据源配置？已保存的凭据将一并清除，历史导入不受影响。" style="margin:0">
            <?= Csrf::field() ?>
            <input type="hidden" name="id" value="<?= (int) $row['id'] ?>">
            <button class="btn danger" type="submit">删除配置</button>
          </form>
        <?php endif; ?>
      </div>
    </div>
  </div>
<?php endforeach; ?>
