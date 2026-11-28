<?php
/**
 * 网页安装向导（v1.3.1）。
 *
 * 打开 http://<你的域名>/install.php（Apache/Nginx 下也可用 /install），
 * 四步走完：环境体检 → 数据库 → 管理员 → 完成（自动删除本文件）。
 *
 * 设计要点：
 *  - 不依赖 app/bootstrap.php：此时通常还没有 config.php，内核会拦截为「未初始化」页；
 *  - 安装完成写 storage/install.lock，之后即使文件没删掉也一律 403；
 *  - 所有写操作都要 CSRF 令牌；错误只提示可读信息，不回显口令。
 */
declare(strict_types=1);

require __DIR__ . '/../app/Install/Installer.php';

use App\Install\Installer;

// ---------------------------------------------------------------- 安全响应头
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');
header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; frame-ancestors 'none'; base-uri 'none'; form-action 'self'");
header('Cache-Control: no-store');

$appVersion = '1.3.1';
$bootstrap = dirname(__DIR__) . '/app/bootstrap.php';
if (is_file($bootstrap) && preg_match("/APP_VERSION',\s*'([^']+)'/", (string) file_get_contents($bootstrap), $m)) {
    $appVersion = $m[1];
}

// ---------------------------------------------------------------- 会话
session_name('live_install');
session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'httponly' => true,
    'samesite' => 'Lax',
    'secure' => Installer::requestIsHttps(),
]);
session_start();

function e(?string $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function csrf(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(24));
    }
    return (string) $_SESSION['csrf'];
}

function csrf_ok(): bool
{
    $sent = (string) ($_POST['_csrf'] ?? '');
    return $sent !== '' && !empty($_SESSION['csrf']) && hash_equals((string) $_SESSION['csrf'], $sent);
}

function flash(string $type, string $text): void
{
    $_SESSION['flash'][] = ['type' => $type, 'text' => $text];
}

/** @return list<array{type: string, text: string}> */
function take_flash(): array
{
    $out = (array) ($_SESSION['flash'] ?? []);
    unset($_SESSION['flash']);
    return $out;
}

function redirect(string $to): void
{
    header('Location: ' . $to, true, 303);
    exit;
}

function post(string $key, string $default = ''): string
{
    $v = $_POST[$key] ?? $default;
    return is_string($v) ? trim($v) : $default;
}

$stage = (string) ($_SESSION['stage'] ?? 'start');
$stored = (array) ($_SESSION['db'] ?? []);
$adminInfo = (array) ($_SESSION['admin'] ?? []);

// ---------------------------------------------------------------- 已安装：一律拒绝
// 例外：本次会话刚装完（stage=done）且在 15 分钟窗口内，还要给它看「完成」页与自动删除结果；
// 超过窗口期，连这个例外也失效（防止有人把 install.php 拷回来蹭旧会话）。
$justInstalled = $stage === 'done' && Installer::justInstalled();
$blocked = Installer::isLocked() && !$justInstalled;

// ---------------------------------------------------------------- 动作处理
if (!$blocked && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_ok()) {
        flash('error', '表单已过期，请重新提交。');
        redirect('/install.php?step=' . (int) ($_POST['step'] ?? 1));
    }
    $action = post('action');

    if ($action === 'reset') {
        $_SESSION = [];
        redirect('/install.php');
    }

    if ($action === 'db') {
        $input = [
            'host' => post('db_host', '127.0.0.1'),
            'port' => (int) post('db_port', '3306'),
            'database' => post('db_name', 'live_insight'),
            'username' => post('db_user', 'root'),
            'password' => (string) ($_POST['db_pass'] ?? ''),
        ];
        $_SESSION['db_form'] = $input;
        try {
            Installer::assertDbName($input['database']);
            $pdo = Installer::connect($input['host'], $input['port'], $input['username'], $input['password']);
            $created = Installer::ensureDatabase($pdo, $input['database']);
            $result = Installer::applySchema($pdo, $input['database']);
            Installer::writeConfig($input);
            $_SESSION['db'] = $input;
            $_SESSION['stage'] = 'db_done';
            unset($_SESSION['db_form']);
            flash('success', ($created ? '已创建数据库 ' : '已使用现有数据库 ') . $input['database']
                . '，建成 ' . $result['tables'] . ' 张表，结构版本 ' . count($result['versions']) . ' 条。配置文件已生成。');
            redirect('/install.php?step=3');
        } catch (Throwable $ex) {
            flash('error', $ex->getMessage());
            redirect('/install.php?step=2');
        }
    }

    if ($action === 'admin') {
        if ($stage !== 'db_done') {
            flash('error', '请先完成数据库这一步。');
            redirect('/install.php?step=2');
        }
        $username = post('admin_user', 'admin');
        $display = post('admin_display', '系统管理员');
        $password = (string) ($_POST['admin_pass'] ?? '');
        $password2 = (string) ($_POST['admin_pass2'] ?? '');
        $force = post('force_change') === '1';
        $_SESSION['admin_form'] = ['user' => $username, 'display' => $display, 'force' => $force];
        if ($password !== $password2) {
            flash('error', '两次输入的口令不一致。');
            redirect('/install.php?step=3');
        }
        try {
            if ($stored === []) {
                throw new RuntimeException('会话已失效：请回到数据库这一步重新填写。');
            }
            $pdo = Installer::connect($stored['host'], (int) $stored['port'], $stored['username'], $stored['password']);
            Installer::useDatabase($pdo, (string) $stored['database']);
            $made = Installer::createAdmin($pdo, $username, $password, $display, $force);
            $seed = Installer::seedDefaults($pdo);
            Installer::finish('web');
            $_SESSION['admin'] = ['username' => $username, 'display' => $display, 'created' => $made['created'], 'force' => $force];
            $_SESSION['stage'] = 'done';
            unset($_SESSION['admin_form']);
            flash('success', ($made['created'] ? '管理员已创建' : '管理员口令已更新')
                . '；默认告警规则 ' . $seed['rules'] . ' 条、默认设置 ' . $seed['settings'] . ' 项。安装锁已写入。');
            redirect('/install.php?step=4');
        } catch (Throwable $ex) {
            flash('error', $ex->getMessage());
            redirect('/install.php?step=3');
        }
    }

    if ($action === 'delete') {
        $result = Installer::selfDestruct();
        $_SESSION['deleted'] = $result;
        redirect('/install.php?step=done');
    }
}

// ---------------------------------------------------------------- 步骤判定
$requested = isset($_GET['step']) ? (string) $_GET['step'] : '';
$step = 1;
if ($blocked) {
    $step = 0;
} elseif ($requested === 'done' || ($requested === '4' && $stage === 'done')) {
    $step = 4;
} elseif ($requested === '4') {
    $step = 3;
} elseif ($requested === '3') {
    $step = $stage === 'db_done' || $stage === 'done' ? 3 : 2;
} elseif ($requested === '2') {
    $step = 2;
} else {
    $step = $stage === 'done' ? 4 : ($stage === 'db_done' ? 3 : 1);
}

[$checks, $blockers, $warns] = Installer::checks();
$checksOk = $blockers === 0;
if ($step === 0) {
    http_response_code(403);
}
$dbForm = (array) ($_SESSION['db_form'] ?? $stored ?? []);
$dbForm += ['host' => '127.0.0.1', 'port' => 3306, 'database' => 'live_insight', 'username' => 'root', 'password' => ''];
$adminForm = (array) ($_SESSION['admin_form'] ?? ['user' => 'admin', 'display' => '系统管理员', 'force' => true]);
$deleted = (array) ($_SESSION['deleted'] ?? []);
$flashes = take_flash();

$steps = [
    1 => ['环境检查', 'PHP 扩展、目录权限'],
    2 => ['数据库', '连接、建库、建表'],
    3 => ['管理员', '账号与初始口令'],
    4 => ['完成', '登录并删除安装程序'],
];

// 「完成」页：先渲染，再尝试自动删除安装脚本（Windows 下文件被占用时退化为改名移走）
$deleteResult = null;
if ($step === 4) {
    $deleteResult = Installer::selfDestruct();
}
?><!DOCTYPE html>
<html lang="zh-CN" data-theme="light">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>安装向导 · 直播访客行为数据挖掘与趋势研判系统</title>
<link rel="stylesheet" href="/assets/app.css">
<style>
  .install-wrap{min-height:100vh;display:grid;grid-template-columns:.92fr 1.08fr;background:var(--bg)}
  @media (max-width:980px){.install-wrap{grid-template-columns:1fr}.install-aside{display:none}}
  .install-aside{
    padding:56px 48px;display:flex;flex-direction:column;justify-content:flex-start;gap:20px;position:relative;overflow:hidden;
    background:
      radial-gradient(760px 460px at 12% 6%, color-mix(in srgb,var(--brand) 20%,transparent), transparent 64%),
      linear-gradient(160deg, color-mix(in srgb,var(--brand) 7%,var(--panel)), var(--panel) 60%);
    border-right:1px solid var(--line);
  }
  .install-aside h1{font-size:26px;line-height:1.35;margin:0;letter-spacing:-.01em}
  .install-aside .lead{color:var(--text-2);font-size:13.5px;line-height:1.8;margin:0;max-width:440px}
  .stepper{list-style:none;margin:8px 0 0;padding:0;display:flex;flex-direction:column;gap:14px}
  .stepper li{display:flex;gap:12px;align-items:flex-start;font-size:13px;color:var(--muted)}
  .stepper .no{
    flex:0 0 26px;height:26px;border-radius:50%;display:grid;place-items:center;
    font-size:12px;font-weight:600;border:1px solid var(--line);background:var(--panel);color:var(--muted)
  }
  .stepper li.on{color:var(--text)}
  .stepper li.on .no{background:var(--brand);border-color:var(--brand);color:#fff}
  .stepper li.done .no{background:var(--brand-soft);border-color:color-mix(in srgb,var(--brand) 40%,var(--line));color:var(--brand-hi)}
  .stepper .t b{display:block;font-weight:600;font-size:13px;color:inherit}
  .stepper .t span{font-size:11.5px;color:var(--muted)}
  .install-main{display:flex;align-items:flex-start;justify-content:center;padding:44px 28px 64px}
  .install-card{width:100%;max-width:620px}
  .install-card h2{font-size:20px;margin:0 0 6px}
  .install-card .sub{color:var(--muted);font-size:12.5px;margin:0 0 22px;line-height:1.7}
  .check-table{width:100%;border-collapse:collapse;font-size:12.5px}
  .check-table th{font-size:11px;letter-spacing:.04em;text-transform:uppercase;color:var(--muted);text-align:left;padding:8px 10px;border-bottom:1px solid var(--line)}
  .check-table td{padding:9px 10px;border-bottom:1px solid var(--line-soft);vertical-align:middle}
  .check-table tr:last-child td{border-bottom:0}
  .check-group{font-size:11px;color:var(--muted);padding:14px 10px 6px;font-weight:600;letter-spacing:.04em}
  .state{font-size:11.5px;font-weight:600;white-space:nowrap}
  .state.ok{color:var(--good)}
  .state.warn{color:var(--warn)}
  .state.bad{color:var(--bad)}
  .step-actions{display:flex;gap:10px;align-items:center;margin-top:22px;flex-wrap:wrap}
  .steps-dots{display:flex;gap:6px;margin-top:18px}
  .steps-dots i{height:3px;flex:1;border-radius:2px;background:var(--line)}
  .steps-dots i.on{background:var(--brand)}
  .kv-note{font-size:12px;color:var(--muted);line-height:1.8}
  .who{display:flex;gap:12px;align-items:center;padding:14px 16px;border:1px solid var(--line);border-radius:12px;background:var(--panel-2)}
  .who .avatar{width:38px;height:38px;border-radius:50%;background:var(--brand);color:#fff;display:grid;place-items:center;font-weight:600}
  .link-row{display:flex;gap:10px;align-items:center;flex-wrap:wrap;font-size:12.5px;color:var(--text-2)}
  code.inline{font-family:var(--mono);font-size:12px;background:var(--panel-2);border:1px solid var(--line);border-radius:6px;padding:2px 6px}
</style>
</head>
<body class="install-page">
<div class="install-wrap">
  <aside class="install-aside">
    <div class="brand" style="margin-bottom:6px">
      <span class="logo">播</span>
      <div>
        <div class="name">直播访客行为挖掘与趋势研判系统</div>
        <div class="sub">安装向导 · v<?= e($appVersion) ?></div>
      </div>
    </div>
    <h1>四步装好，<br>装完自己消失。</h1>
    <p class="lead">不用碰终端：填数据库、设管理员，向导会建库建表、生成配置文件、写入安装锁，然后把 <code class="inline">install.php</code> 自动删除。</p>
    <ul class="stepper">
      <?php foreach ($steps as $no => $meta): ?>
        <?php
        $class = '';
        if ($no === $step) {
            $class = 'on';
        } elseif ($no < $step || $step === 4) {
            $class = 'done';
        }
        ?>
        <li class="<?= e($class) ?>">
          <span class="no"><?= $no < $step || $step === 4 ? '✓' : (int) $no ?></span>
          <span class="t"><b><?= e($meta[0]) ?></b><span><?= e($meta[1]) ?></span></span>
        </li>
      <?php endforeach; ?>
    </ul>
  </aside>

  <main class="install-main">
    <div class="install-card">
      <?php foreach ($flashes as $f): ?>
        <div class="flash <?= e((string) $f['type']) ?> mb16"><?= e((string) $f['text']) ?></div>
      <?php endforeach; ?>

      <?php if ($step === 0): ?>
        <!-- ------------------------------ 已安装：拒绝 -->
        <h2>系统已安装</h2>
        <p class="sub">检测到 <code class="inline">storage/install.lock</code>：安装向导已锁定，不能被重复执行。</p>
        <div class="notice danger mb16">
          <b>如果是你刚装的：</b>直接打开首页登录即可。安装脚本可能还留在 <code class="inline">public/install.php</code>（Windows 下运行时无法删除自身），请手动删除它。
        </div>
        <div class="kv-note mb16">要重装：先删除 <code class="inline">app/config/config.php</code> 与 <code class="inline">storage/install.lock</code>，再刷新本页。</div>
        <div class="step-actions"><a class="btn primary" href="/">进入系统</a></div>

      <?php elseif ($step === 1): ?>
        <!-- ------------------------------ 1 环境检查 -->
        <h2>环境检查</h2>
        <p class="sub">安装前先确认运行环境。带「阻断」的项不通过就无法继续安装。</p>
        <table class="check-table">
          <?php $lastGroup = ''; ?>
          <?php foreach ($checks as $row): ?>
            <?php if ($row['group'] !== $lastGroup): $lastGroup = $row['group']; ?>
              <tr><td class="check-group" colspan="3"><?= e($row['group']) ?></td></tr>
            <?php endif; ?>
            <tr>
              <td style="width:42%"><?= e($row['name']) ?></td>
              <td style="width:16%">
                <?php if ($row['ok']): ?>
                  <span class="state ok">通过</span>
                <?php elseif ($row['blocker']): ?>
                  <span class="state bad">阻断</span>
                <?php else: ?>
                  <span class="state warn">提示</span>
                <?php endif; ?>
              </td>
              <td class="muted"><?= e($row['detail']) ?></td>
            </tr>
          <?php endforeach; ?>
        </table>
        <div class="steps-dots"><i class="on"></i><i></i><i></i><i></i></div>
        <div class="step-actions">
          <?php if ($checksOk): ?>
            <a class="btn primary" href="/install.php?step=2">下一步：数据库</a>
          <?php else: ?>
            <a class="btn" href="/install.php?step=1">重新检查</a>
            <span class="tiny muted">还有 <?= (int) $blockers ?> 项阻断，请按右侧说明处理后重试</span>
          <?php endif; ?>
        </div>
        <p class="kv-note mt16">提示：若使用宝塔/虚拟主机，目录权限问题通常给 <code class="inline">storage/</code> 与 <code class="inline">app/config/</code> 755/775 即可；PHP 扩展在「软件商店 → PHP 设置 → 安装扩展」里打开。</p>

      <?php elseif ($step === 2): ?>
        <!-- ------------------------------ 2 数据库 -->
        <h2>数据库</h2>
        <p class="sub">填写 MySQL 连接信息。数据库不存在会自动创建；建表脚本执行是幂等的，重复运行不会丢已有数据。</p>
        <form method="post" action="/install.php" autocomplete="off">
          <input type="hidden" name="_csrf" value="<?= e(csrf()) ?>">
          <input type="hidden" name="action" value="db">
          <div class="form-grid">
            <div class="field">
              <label for="db_host">主机</label>
              <input id="db_host" name="db_host" value="<?= e((string) $dbForm['host']) ?>" placeholder="127.0.0.1" required>
              <span class="help">本机填 127.0.0.1；云数据库填内网地址</span>
            </div>
            <div class="field">
              <label for="db_port">端口</label>
              <input id="db_port" name="db_port" type="number" min="1" max="65535" value="<?= (int) $dbForm['port'] ?>">
              <span class="help">MySQL 默认 3306</span>
            </div>
            <div class="field">
              <label for="db_name">数据库名</label>
              <input id="db_name" name="db_name" value="<?= e((string) $dbForm['database']) ?>" required pattern="[A-Za-z0-9_]{1,64}">
              <span class="help">只允许字母、数字、下划线；不存在会自动创建</span>
            </div>
            <div class="field">
              <label for="db_user">账号</label>
              <input id="db_user" name="db_user" value="<?= e((string) $dbForm['username']) ?>" required>
              <span class="help">需要建库建表权限</span>
            </div>
            <div class="field full">
              <label for="db_pass">口令</label>
              <input id="db_pass" name="db_pass" type="password" value="<?= e((string) $dbForm['password']) ?>" autocomplete="new-password">
              <span class="help">写入 <code class="inline">app/config/config.php</code> 后权限设为 600；页面不会回显</span>
            </div>
          </div>
          <div class="steps-dots"><i class="on"></i><i class="on"></i><i></i><i></i></div>
          <div class="step-actions">
            <button class="btn primary" type="submit">连接并建表</button>
            <a class="btn ghost" href="/install.php?step=2">重置本步</a>
          </div>
        </form>

      <?php elseif ($step === 3): ?>
        <!-- ------------------------------ 3 管理员 -->
        <h2>管理员账号</h2>
        <p class="sub">这是系统里权限最高的账号（<code class="inline">admin</code> 角色，全部权限）。口令只保存哈希，装完请自行保管。</p>
        <form method="post" action="/install.php" autocomplete="off">
          <input type="hidden" name="_csrf" value="<?= e(csrf()) ?>">
          <input type="hidden" name="action" value="admin">
          <div class="form-grid">
            <div class="field">
              <label for="admin_user">登录名</label>
              <input id="admin_user" name="admin_user" value="<?= e((string) $adminForm['user']) ?>" required pattern="[A-Za-z0-9_.\-]{3,32}">
              <span class="help">3–32 位字母、数字、点、下划线或短横线</span>
            </div>
            <div class="field">
              <label for="admin_display">显示名</label>
              <input id="admin_display" name="admin_display" value="<?= e((string) $adminForm['display']) ?>" placeholder="系统管理员">
            </div>
            <div class="field">
              <label for="admin_pass">口令</label>
              <input id="admin_pass" name="admin_pass" type="password" required autocomplete="new-password" minlength="8">
              <span class="help">至少 8 位，字母 + 数字，不能含账号名或常见弱口令</span>
            </div>
            <div class="field">
              <label for="admin_pass2">再输一次</label>
              <input id="admin_pass2" name="admin_pass2" type="password" required autocomplete="new-password" minlength="8">
              <span class="help">两次必须一致</span>
            </div>
            <div class="field full">
              <label class="check" for="force_change">
                <input id="force_change" type="checkbox" name="force_change" value="1" <?= !empty($adminForm['force']) ? 'checked' : '' ?>>
                要求首次登录时修改口令
              </label>
              <span class="help">勾选后，管理员第一次登录会被强制跳转到改密页；自己刚设的口令可取消勾选</span>
            </div>
          </div>
          <div class="notice mb16">
            数据库已就绪：<b><?= e((string) ($stored['database'] ?? '')) ?></b>　·　
            主机 <?= e((string) ($stored['host'] ?? '')) ?>:<?= (int) ($stored['port'] ?? 0) ?>
            <a class="ml8 tiny" href="/install.php?step=2">改数据库</a>
          </div>
          <div class="steps-dots"><i class="on"></i><i class="on"></i><i class="on"></i><i></i></div>
          <div class="step-actions">
            <button class="btn primary" type="submit">完成安装</button>
            <span class="tiny muted">点下去会写入默认告警规则与设置，并写安装锁</span>
          </div>
        </form>

      <?php else: ?>
        <!-- ------------------------------ 4 完成 -->
        <h2>安装完成</h2>
        <p class="sub">系统已经可以用了。下面是这次安装的结果，以及剩下要做的事。</p>
        <div class="who mb16">
          <span class="avatar"><?= e(function_exists('mb_substr') ? mb_substr((string) ($adminInfo['display'] ?? '管理员'), 0, 1, 'UTF-8') : 'A') ?></span>
          <div>
            <div class="t1"><?= e((string) ($adminInfo['username'] ?? 'admin')) ?>　<span class="badge brand">系统管理员</span></div>
            <div class="tiny muted"><?= e((string) ($adminInfo['display'] ?? '系统管理员')) ?><?= !empty($adminInfo['force']) ? ' · 首次登录需改口令' : '' ?></div>
          </div>
        </div>
        <div class="link-row mb16">
          <span>登录地址</span>
          <a class="btn primary sm" href="/login">打开登录页</a>
          <span class="tiny muted">若访问不到，确认 Web 根目录指向 <code class="inline">public/</code></span>
        </div>
        <div class="card mb16">
          <div class="card-h"><h3>装完自动清理</h3></div>
          <div class="card-b">
            <?php if ($deleteResult !== null && $deleteResult['ok']): ?>
              <div class="flash success mb0"><?= e($deleteResult['message']) ?></div>
            <?php elseif ($deleteResult !== null): ?>
              <div class="flash warn mb12"><?= e($deleteResult['message']) ?></div>
              <form method="post" action="/install.php">
                <input type="hidden" name="_csrf" value="<?= e(csrf()) ?>">
                <input type="hidden" name="action" value="delete">
                <button class="btn" type="submit">再试一次删除</button>
              </form>
            <?php else: ?>
              <div class="flash success mb0">安装脚本已处理完毕。</div>
            <?php endif; ?>
            <p class="kv-note mt12 mb0">即使文件还在，<code class="inline">storage/install.lock</code> 也已经让向导永久拒绝执行，不会成为入侵入口。重装需同时删除 <code class="inline">app/config/config.php</code> 与该锁文件。</p>
          </div>
        </div>
        <div class="card">
          <div class="card-h"><h3>接下来做三件事</h3></div>
          <div class="card-b">
            <div class="rows">
              <div class="row"><div class="grow"><div class="t1">1. 进「数据接入」导入第一场直播</div><div class="t2">抖音后台「整场数据下载」的 .xlsx 可直接上传；分钟级数据用 CSV 或页面复制粘贴。</div></div></div>
              <div class="row"><div class="grow"><div class="t1">2. 配 AI（可选）</div><div class="t2">系统设置 → AI 接口填 Key 即走大模型；不填也能用离线规则引擎生成结构化复盘。</div></div></div>
              <div class="row"><div class="grow"><div class="t1">3. 建人、配凭据</div><div class="t2">用户管理里建运营/分析师账号；要自动同步就到「数据源」填抖音/快手/抖店凭据。</div></div></div>
            </div>
          </div>
        </div>
        <div class="steps-dots mt16"><i class="on"></i><i class="on"></i><i class="on"></i><i class="on"></i></div>
        <p class="kv-note mt16 mb0">安全提醒：生产环境请启用 HTTPS；上线前建议跑一次 <code class="inline">php bin/doctor.php</code> 体检（0 通过 / 1 告警 / 2 阻断）。</p>
      <?php endif; ?>
    </div>
  </main>
</div>
</body>
</html>
