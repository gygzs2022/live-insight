<?php
/**
 * 用户管理（仅管理员）
 * 变量：$users, $roles, $me, $stat, $passwordMin
 */
use App\Core\Auth;
use App\Core\Csrf;

$users = $users ?? [];
$roles = $roles ?? Auth::ROLE_LABELS;
$me    = (int) ($me ?? 0);
$stat  = $stat ?? ['total' => 0, 'active' => 0, 'must_change' => 0, 'admin' => 0];
$pwdMin = (int) ($passwordMin ?? \App\Core\Security::PASSWORD_MIN);

$roleDesc = [
    'admin'      => '全部权限，含用户管理与系统设置',
    'supervisor' => '场内写入、数据接入、数据源管理、设置查看',
    'operator'   => '场内写入、数据接入、告警确认',
    'analyst'    => '分析只读，可做数据接入',
    'viewer'     => '仅查看，不能写入或导出',
];

// 侧栏可见页面（与 Auth::PERMS 保持一致；PERMS 为私有常量，无法在视图内读取）
$navVisible = [
    'admin'      => '全部页面',
    'supervisor' => '总览、场次复盘、多场对比、数据接入、数据源、监控告警、报告导出、指标字典、系统设置',
    'operator'   => '总览、场次复盘、多场对比、数据接入、监控告警、报告导出、指标字典',
    'analyst'    => '总览、场次复盘、多场对比、数据接入、监控告警、报告导出、指标字典',
    'viewer'     => '总览、场次复盘、多场对比、监控告警、报告导出、指标字典',
];
?>
<div class="kpi-grid">
  <div class="kpi">
    <div class="label">账号总数</div>
    <div class="value"><?= (int) $stat['total'] ?></div>
    <div class="delta flat">含已停用账号</div>
  </div>
  <div class="kpi">
    <div class="label">启用中</div>
    <div class="value"><?= (int) $stat['active'] ?></div>
    <div class="delta flat">可登录工作台</div>
  </div>
  <div class="kpi">
    <div class="label">待改密</div>
    <div class="value"><?= (int) $stat['must_change'] ?></div>
    <div class="delta flat">首次登录或被重置后必须改口令</div>
  </div>
  <div class="kpi">
    <div class="label">启用管理员</div>
    <div class="value"><?= (int) $stat['admin'] ?></div>
    <div class="delta flat">系统至少保留一名启用管理员</div>
  </div>
</div>

<section class="card mt16">
  <div class="card-h">
    <h3>新建账号</h3>
    <div class="sub">创建后由本人首次登录时自行设置新口令，管理员不掌握长期口令</div>
  </div>
  <div class="card-b">
    <form method="post" action="<?= e(url('/users/create')) ?>" class="user-form" data-once>
      <?= Csrf::field() ?>
      <div class="form-grid">
        <div class="field">
          <label for="new-username">账号</label>
          <input id="new-username" name="username" type="text" required maxlength="32"
                 pattern="[A-Za-z0-9_.\-]{3,32}" autocapitalize="off" spellcheck="false"
                 placeholder="3-32 位字母、数字、点、下划线或短横线">
          <div class="help">登录名，创建后不可修改；建议与成员工号或英文名一致。</div>
        </div>
        <div class="field">
          <label for="new-password">初始口令</label>
          <input id="new-password" name="password" type="password" required minlength="<?= $pwdMin ?>" maxlength="200"
                 autocomplete="new-password" placeholder="至少 <?= $pwdMin ?> 位，字母 + 数字">
          <div class="help">仅用于首次登录；系统会强制对方登录后立即改密。</div>
        </div>
        <div class="field">
          <label for="new-display">显示名</label>
          <input id="new-display" name="display_name" type="text" maxlength="60" placeholder="如：王小明（运营）">
          <div class="help">留空则显示账号名。</div>
        </div>
        <div class="field">
          <label for="new-role">角色</label>
          <select id="new-role" name="role" required>
            <?php foreach ($roles as $key => $label): ?>
              <option value="<?= e($key) ?>"<?= $key === 'viewer' ? ' selected' : '' ?>><?= e($label) ?></option>
            <?php endforeach; ?>
          </select>
          <div class="help">角色决定侧栏可见页面与可执行操作。</div>
        </div>
      </div>
      <div class="btn-row">
        <button class="btn primary" type="submit">创建账号</button>
        <span class="tiny muted">口令规则：至少 <?= $pwdMin ?> 位，字母 + 数字，不能含账号名与常见弱口令片段。</span>
      </div>
    </form>
  </div>
</section>

<section class="card mt16">
  <div class="card-h">
    <h3>成员与权限</h3>
    <div class="sub">修改显示名 / 角色 / 状态后点击「保存」；重置口令会生成一次性临时口令</div>
  </div>
  <div class="table-wrap">
    <?php if (!$users): ?>
      <div class="empty">暂无账号数据</div>
    <?php else: ?>
    <table class="table stack">
      <thead>
        <tr>
          <th>账号</th>
          <th>显示名</th>
          <th>角色</th>
          <th>状态</th>
          <th>口令</th>
          <th>最近登录</th>
          <th class="num">操作</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($users as $u): ?>
          <?php
          $id       = (int) $u['id'];
          $isMe     = $id === $me;
          $active   = (int) $u['status'] === 1;
          $needChg  = (int) $u['must_change_password'] === 1;
          $roleKey  = (string) $u['role'];
          $uname    = (string) $u['username'];
          $display  = (string) $u['display_name'];
          $formId   = 'user-form-' . $id;
          $resetId  = 'user-reset-' . $id;
          ?>
          <tr>
            <td data-label="账号">
              <div class="name mono"><?= e($uname) ?></div>
              <div class="tiny muted">
                #<?= $id ?> · 创建 <?= e(fmt_dt((string) $u['created_at'])) ?>
                <?php if ($isMe): ?> · <span class="badge brand">当前账号</span><?php endif; ?>
              </div>
            </td>
            <td data-label="显示名">
              <input class="cell-input" form="<?= e($formId) ?>" type="text" name="display_name"
                     value="<?= e($display) ?>" maxlength="60" placeholder="<?= e($uname) ?>"
                     aria-label="<?= e($uname) ?> 的显示名">
            </td>
            <td data-label="角色">
              <?php if ($isMe): ?>
                <span class="badge info"><?= e($roles[$roleKey] ?? $roleKey) ?></span>
                <div class="tiny muted">不能修改自己的角色</div>
              <?php else: ?>
                <select class="cell-input" form="<?= e($formId) ?>" name="role" aria-label="<?= e($uname) ?> 的角色">
                  <?php foreach ($roles as $key => $label): ?>
                    <option value="<?= e($key) ?>"<?= $key === $roleKey ? ' selected' : '' ?>><?= e($label) ?></option>
                  <?php endforeach; ?>
                </select>
              <?php endif; ?>
            </td>
            <td data-label="状态">
              <?php if ($isMe): ?>
                <span class="badge good">启用</span>
                <div class="tiny muted">不能停用自己</div>
              <?php else: ?>
                <select class="cell-input" form="<?= e($formId) ?>" name="status" aria-label="<?= e($uname) ?> 的状态">
                  <option value="1"<?= $active ? ' selected' : '' ?>>启用</option>
                  <option value="0"<?= $active ? '' : ' selected' ?>>停用</option>
                </select>
              <?php endif; ?>
            </td>
            <td data-label="口令">
              <?php if ($needChg): ?>
                <span class="badge warn">需改密</span>
              <?php else: ?>
                <span class="badge muted">已设置</span>
              <?php endif; ?>
            </td>
            <td data-label="最近登录">
              <span class="tiny muted"><?= e($u['last_login_at'] ? fmt_dt((string) $u['last_login_at']) : '从未登录') ?></span>
            </td>
            <td data-label="操作" class="num">
              <div class="btn-row btn-row-end">
                <button class="btn sm" type="submit" form="<?= e($formId) ?>">保存</button>
                <?php if (!$isMe): ?>
                  <button class="btn danger sm" type="submit" form="<?= e($resetId) ?>"
                          data-confirm="重置后该账号需用临时口令登录并立即改密，确认重置「<?= e($uname) ?>」的口令？">重置口令</button>
                <?php endif; ?>
              </div>

              <form id="<?= e($formId) ?>" method="post" action="<?= e(url('/users/update')) ?>">
                <?= Csrf::field() ?>
                <input type="hidden" name="id" value="<?= $id ?>">
                <?php if ($isMe): ?>
                  <input type="hidden" name="role" value="<?= e($roleKey) ?>">
                  <input type="hidden" name="status" value="<?= $active ? '1' : '0' ?>">
                <?php endif; ?>
              </form>
              <?php if (!$isMe): ?>
                <form id="<?= e($resetId) ?>" method="post" action="<?= e(url('/users/reset')) ?>">
                  <?= Csrf::field() ?>
                  <input type="hidden" name="id" value="<?= $id ?>">
                </form>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
    <?php endif; ?>
  </div>
  <div class="card-b tight">
    <div class="tiny muted">
      安全提示：账号与口令只通过线下/内部渠道转交；临时口令只在提交重置后的提示条中出现一次，刷新即消失。
      系统至少保留一名启用的管理员，且不允许停用自己或移除自己的管理员角色。
    </div>
  </div>
</section>

<section class="card mt16">
  <div class="card-h"><h3>角色权限对照</h3></div>
  <div class="table-wrap">
    <table class="table stack">
      <thead>
        <tr><th>角色</th><th>说明</th><th>侧栏可见</th></tr>
      </thead>
      <tbody>
        <?php foreach ($roles as $key => $label): ?>
          <tr>
            <td data-label="角色"><span class="badge <?= $key === 'admin' ? 'brand' : 'muted' ?>"><?= e($label) ?></span></td>
            <td data-label="说明"><?= e($roleDesc[$key] ?? '按系统配置') ?></td>
            <td data-label="侧栏可见">
              <span class="tiny muted"><?= e($navVisible[$key] ?? '按系统配置') ?></span>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</section>
