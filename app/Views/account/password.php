<?php
/**
 * 账号自助 · 修改口令
 * 变量：$user, $mustChange
 */
$user       = $user ?? [];
$mustChange = !empty($mustChange);
$pwdMin     = \App\Core\Security::PASSWORD_MIN;
$uname      = (string) ($user['username'] ?? '');
$display    = (string) ($user['display_name'] ?? '');
$roleLabel  = \App\Core\Auth::roleLabel((string) ($user['role'] ?? 'viewer'));
$lastLogin  = $user['last_login_at'] ?? null;
$pwdChanged = $user['password_changed_at'] ?? null;
?>
<div class="split">
  <section class="card">
    <div class="card-h">
      <h3>修改口令</h3>
      <div class="sub">修改后本机会话自动续签，其它设备需重新登录</div>
    </div>
    <div class="card-b">
      <?php if ($mustChange): ?>
        <div class="flash warn">首次登录（或被管理员重置口令后）需要先设置新口令，之后才能使用其它页面。</div>
      <?php endif; ?>

      <form method="post" action="<?= e(url('/account/password')) ?>" class="form-grid" id="pwd-form">
        <?= \App\Core\Csrf::field() ?>
        <div class="field full">
          <label for="old_password">原口令</label>
          <input id="old_password" name="old_password" type="password" required autocomplete="current-password" maxlength="200" placeholder="当前正在使用的口令">
        </div>
        <div class="field">
          <label for="new_password">新口令</label>
          <input id="new_password" name="new_password" type="password" required autocomplete="new-password" maxlength="200" minlength="<?= (int) $pwdMin ?>" placeholder="至少 <?= (int) $pwdMin ?> 位，字母 + 数字">
        </div>
        <div class="field">
          <label for="confirm_password">确认新口令</label>
          <input id="confirm_password" name="confirm_password" type="password" required autocomplete="new-password" maxlength="200" placeholder="再次输入新口令">
        </div>
        <div class="field full">
          <div class="hint" id="pwd-hint">
            口令规则：至少 <?= (int) $pwdMin ?> 位，需同时包含字母与数字；不能是单一字符重复，
            不能包含常见弱口令片段（如 123456、password、admin、qwerty），也不能包含自己的账号名。
          </div>
        </div>
        <div class="field full btn-row">
          <button class="btn primary" type="submit">保存新口令</button>
          <a class="btn ghost" href="<?= e(url('/')) ?>">返回工作台</a>
        </div>
      </form>
    </div>
  </section>

  <aside class="card">
    <div class="card-h"><h3>账号信息</h3></div>
    <div class="card-b">
      <div class="kv">
        <div class="k">账号</div><div class="v mono"><?= e($uname) ?></div>
        <div class="k">显示名</div><div class="v"><?= e($display !== '' ? $display : $uname) ?></div>
        <div class="k">角色</div><div class="v"><span class="badge brand"><?= e($roleLabel) ?></span></div>
        <div class="k">最近登录</div><div class="v"><?= e($lastLogin ? fmt_dt((string) $lastLogin) : '—') ?></div>
        <div class="k">口令更新</div><div class="v"><?= e($pwdChanged ? fmt_dt((string) $pwdChanged) : '—') ?></div>
      </div>
      <div class="hint mt16">
        账号由管理员创建与分配；如需新增、停用或重置其他成员的口令，请联系管理员在「用户管理」中操作。
      </div>
    </div>
  </aside>
</div>

<script>
(function () {
  'use strict';
  var form = document.getElementById('pwd-form');
  if (!form) return;
  var np = document.getElementById('new_password');
  var cp = document.getElementById('confirm_password');
  var hint = document.getElementById('pwd-hint');
  if (!np || !cp || !hint) return;

  function check() {
    var v = np.value || '';
    var msgs = [];
    if (v.length > 0 && v.length < <?= (int) $pwdMin ?>) msgs.push('新口令至少 <?= (int) $pwdMin ?> 位');
    if (v.length > 0 && (!/[A-Za-z]/.test(v) || !/\d/.test(v))) msgs.push('需同时包含字母与数字');
    if (cp.value.length > 0 && cp.value !== v) msgs.push('两次输入不一致');
    if (msgs.length) {
      hint.textContent = msgs.join('；');
      hint.className = 'hint hint-bad';
    } else if (v.length > 0 && cp.value === v) {
      hint.textContent = '两次输入一致，提交后将以新口令重新签发会话。';
      hint.className = 'hint hint-ok';
    } else {
      hint.className = 'hint';
    }
  }
  np.addEventListener('input', check);
  cp.addEventListener('input', check);
})();
</script>
