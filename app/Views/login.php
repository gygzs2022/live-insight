<?php
/**
 * 登录页（不使用主布局）
 * 变量：$error, $username, $flashes, $mustChange, $next
 *
 * 安全：页面不出现任何演示账号/明文口令；错误文案统一由 Auth::attempt 给出。
 */
$appName  = (string) config('app.name', '直播洞察');
$error    = $error ?? '';
$username = $username ?? '';
$flashes  = $flashes ?? [];
$mustChange = !empty($mustChange);
$next     = (string) ($next ?? '');
$theme    = ((string) ($_COOKIE['theme'] ?? 'light')) === 'dark' ? 'dark' : 'light';
?><!DOCTYPE html>
<html lang="zh-CN" data-theme="<?= e($theme) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="#0a0e16">
<title>登录 · <?= e($appName) ?></title>
<link rel="stylesheet" href="<?= e(asset('app.css')) ?>">
<link rel="icon" href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 100 100'><text y='.9em' font-size='90'>&#128200;</text></svg>">
</head>
<body>
<div class="login-wrap">
  <section class="login-art">
    <div class="brand">
      <div class="logo">播</div>
      <div>
        <div class="name"><?= e($appName) ?></div>
        <div class="sub">电商直播间访客行为数据挖掘与趋势研判</div>
      </div>
    </div>
    <h1>把每一场直播，<br>变成可复用的经营判断。</h1>
    <p>分钟级访客行为清洗、异常与峰谷识别、转化漏斗、时段价值分层，加一份能直接进复盘的 AI 直播总结。</p>
    <div class="bullets">
      <div><span class="dot" style="color:var(--brand);margin-top:7px"></span><span><b>播后 10 分钟出复盘</b>：峰值、掉人点、漏斗、下一场预判一次看全</span></div>
      <div><span class="dot" style="color:var(--violet);margin-top:7px"></span><span><b>数据可追溯</b>：每次分析落 analysis_run，口径与算法版本可复算</span></div>
      <div><span class="dot" style="color:var(--good);margin-top:7px"></span><span><b>AI 接口开放</b>：页面总结、追问、异常解读，也可用 API Token 给外部 AI 读取</span></div>
      <div><span class="dot" style="color:var(--warn);margin-top:7px"></span><span><b>合规优先</b>：仅接平台授权接口与人工上传，不抓用户级信息、不绕过鉴权</span></div>
    </div>
  </section>

  <section class="login-form">
    <div class="login-card">
      <div class="flex between items-center mb8">
        <h2 style="margin:0">登录工作台</h2>
        <button class="theme-toggle" type="button" data-theme-toggle
                aria-label="切换浅色/深色主题" title="切换浅色/深色主题">
          <svg class="ico-moon" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M20 14.5A8.5 8.5 0 0 1 9.5 4a8.5 8.5 0 1 0 10.5 10.5z"/></svg>
          <svg class="ico-sun" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="4"/><path d="M12 2.5v2M12 19.5v2M2.5 12h2M19.5 12h2M5.2 5.2l1.4 1.4M17.4 17.4l1.4 1.4M18.8 5.2l-1.4 1.4M6.6 17.4l-1.4 1.4"/></svg>
        </button>
      </div>
      <div class="sub">使用系统分配的账号进入</div>

      <?php if ($error): ?><div class="flash error"><?= e($error) ?></div><?php endif; ?>
      <?php foreach ($flashes as $f): ?>
        <div class="flash <?= e($f['type'] ?? 'info') ?>"><?= e($f['message'] ?? '') ?></div>
      <?php endforeach; ?>

      <?php if ($mustChange): ?>
        <div class="flash warn">首次登录需设置新口令：登录后系统会要求你先修改口令，才能进入工作台。</div>
      <?php endif; ?>

      <form method="post" action="<?= e(url('/login')) ?>">
        <?= \App\Core\Csrf::field() ?>
        <?php if ($next !== ''): ?>
          <input type="hidden" name="next" value="<?= e($next) ?>">
        <?php endif; ?>
        <div class="field">
          <label for="username">账号</label>
          <input id="username" name="username" type="text" value="<?= e($username) ?>" required autofocus
                 autocomplete="username" autocapitalize="off" spellcheck="false" maxlength="64" placeholder="请输入账号">
        </div>
        <div class="field">
          <label for="password">口令</label>
          <input id="password" name="password" type="password" required autocomplete="current-password" maxlength="200" placeholder="请输入口令">
        </div>
        <button class="btn primary" type="submit">进入工作台</button>
      </form>

      <div class="login-note">账号由管理员分配，忘记口令请联系管理员。</div>
    </div>
  </section>
</div>
</body>
</html>
