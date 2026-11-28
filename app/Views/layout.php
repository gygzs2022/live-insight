<?php
/**
 * 主布局
 * 可用变量：$content（子视图 HTML）、$data（视图数据数组）、$user、$appName、$flashes
 *
 * V1.2：移动端汉堡 + 抽屉导航；侧栏按权限显示；页脚改为「数据截止」（数据本身的最新时间）
 */
$title    = $data['title'] ?? '总览';
$crumb    = $data['crumb'] ?? '';
$user     = $user ?? \App\Core\Auth::user();
$appName  = $appName ?? (string) config('app.name', '直播洞察');
$flashes  = $flashes ?? flashes();
$role     = $user['role'] ?? 'viewer';
$uid      = (int) ($user['id'] ?? 0);

// 侧栏：按权限过滤；第 4 列为 null 表示登录即可见
$navGroups = [
    '工作台' => [
        ['/', '总览', 'dashboard', null],
        ['/sessions', '场次复盘', 'sessions', null],
        ['/compare', '多场对比', 'compare', null],
        ['/ingest', '数据接入', 'ingest', 'ingest'],
        ['/sources', '数据源', 'sources', 'source.manage'],
        ['/alerts', '监控告警', 'alerts', null],
        ['/reports', '报告导出', 'reports', null],
    ],
    '系统' => [
        ['/metrics', '指标字典', 'metrics', null],
        ['/settings', '系统设置', 'settings', 'settings.view'],
        ['/users', '用户管理', 'users', 'users.manage'],
    ],
];

// app_icon() 只有 dashboard/sessions/ingest/sources/alerts/reports/settings/ai，
// 新增页面（多场对比 / 指标字典 / 用户管理）在本文件内自带图标，避免改动 Core。
$extraIcons = [
    'compare' => '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M4 20V4"/><path d="M9 20v-6"/><path d="M14 20V9"/><path d="M19 20v-4"/><path d="M3 20h18"/></svg>',
    'metrics' => '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M4 5.5h11"/><path d="M4 10.5h7"/><path d="M4 15.5h9"/><path d="M4 20.5h6"/><path d="M17 11l3 3-3 3"/></svg>',
    'users'   => '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><circle cx="9" cy="8" r="3.2"/><path d="M3.4 19c.6-3.1 2.9-4.7 5.6-4.7s5 1.6 5.6 4.7"/><path d="M16.2 5.6a3 3 0 0 1 0 5.4"/><path d="M18 19.2c-.2-1.7-.8-3-1.8-4"/></svg>',
];

// 数据截止时间：取库里最新一场直播的开始时间（不是服务器当前时间）
$dataThrough = null;
try {
    $dataThrough = \App\Core\Db::value('SELECT MAX(started_at) FROM live_session WHERE deleted_at IS NULL');
} catch (\Throwable $e) {
    $dataThrough = null;
}
$dataThroughText = ($dataThrough !== null && $dataThrough !== '') ? fmt_dt((string) $dataThrough) : '暂无数据';

$name    = (string) ($user['display_name'] ?: ($user['username'] ?? '访客'));
$initial = mb_substr($name, 0, 1);

// 主题：默认浅色；用户切到深色后写 Cookie，服务端渲染时直接落到 <html data-theme>，
// 避免首屏闪白（CSP 禁止内联脚本，所以不能靠 <head> 里的小脚本兜底）。
$theme = ((string) ($_COOKIE['theme'] ?? 'light')) === 'dark' ? 'dark' : 'light';
?><!DOCTYPE html>
<html lang="zh-CN" data-theme="<?= e($theme) ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="csrf-token" content="<?= e(\App\Core\Csrf::token()) ?>">
<title><?= e($title) ?> · <?= e($appName) ?></title>
<link rel="stylesheet" href="<?= e(asset('app.css')) ?>">
<link rel="icon" href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 100 100'><text y='.9em' font-size='90'>&#128200;</text></svg>">
</head>
<body data-initial="<?= e($initial) ?>">
<div class="shell">
  <aside class="sidebar" id="sidebar" aria-label="主导航">
    <button class="drawer-close" type="button" aria-label="关闭导航" data-nav-close>
      <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round"><path d="M6 6l12 12M18 6L6 18"/></svg>
    </button>
    <div class="brand">
      <div class="logo">播</div>
      <div>
        <div class="name"><?= e($appName) ?></div>
        <div class="sub">访客行为挖掘 · 趋势研判</div>
      </div>
    </div>
    <?php foreach ($navGroups as $groupLabel => $items): ?>
      <?php
      $visible = [];
      foreach ($items as $item) {
          if ($item[3] === null || \App\Core\Auth::can($item[3])) {
              $visible[] = $item;
          }
      }
      if (!$visible) {
          continue;
      }
      ?>
      <div class="nav-label"><?= e($groupLabel) ?></div>
      <?php foreach ($visible as [$href, $label, $key]): ?>
        <?php $isActive = nav_active($href); ?>
        <a class="nav-item <?= $isActive ?>" href="<?= e(url($href)) ?>"<?= $isActive ? ' aria-current="page"' : '' ?>>
          <span class="ico"><?= $extraIcons[$key] ?? app_icon($key) ?></span><span><?= e($label) ?></span>
        </a>
      <?php endforeach; ?>
    <?php endforeach; ?>
    <div class="foot">
      <div>v<?= e(APP_VERSION) ?> · PHP <?= e(PHP_VERSION) ?></div>
      <div class="mt8">数据仅来自平台授权接口与人工上传，不含用户级个人信息。</div>
    </div>
  </aside>

  <div class="nav-scrim" id="nav-scrim" data-nav-close hidden></div>

  <main class="main">
    <header class="topbar">
      <button class="nav-toggle" id="nav-toggle" type="button" aria-label="打开导航" aria-controls="sidebar" aria-expanded="false" data-nav-toggle>
        <span class="bars" aria-hidden="true"><i></i><i></i><i></i></span>
      </button>
      <div class="tb-head">
        <div class="title"><?= e($title) ?></div>
        <?php if ($crumb): ?><div class="crumb"><?= e($crumb) ?></div><?php endif; ?>
      </div>
      <div class="spacer"></div>
      <button class="theme-toggle" type="button" id="theme-toggle" data-theme-toggle
              aria-label="切换浅色/深色主题" title="切换浅色/深色主题">
        <svg class="ico-moon" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M20 14.5A8.5 8.5 0 0 1 9.5 4a8.5 8.5 0 1 0 10.5 10.5z"/></svg>
        <svg class="ico-sun" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="4"/><path d="M12 2.5v2M12 19.5v2M2.5 12h2M19.5 12h2M5.2 5.2l1.4 1.4M17.4 17.4l1.4 1.4M18.8 5.2l-1.4 1.4M6.6 17.4l-1.4 1.4"/></svg>
      </button>
      <div class="userbox">
        <div class="avatar" title="<?= e($name) ?>"><?= e($initial) ?></div>
        <div class="who">
          <div><?= e($name) ?></div>
          <div class="tiny muted"><?= e(\App\Core\Auth::roleLabel($role)) ?></div>
        </div>
        <a class="btn ghost sm" href="<?= e(url('/account/password')) ?>">改口令</a>
        <form method="post" action="<?= e(url('/logout')) ?>">
          <?= \App\Core\Csrf::field() ?>
          <button class="btn ghost sm" type="submit">退出</button>
        </form>
      </div>
    </header>

    <div class="content<?= !empty($data['narrow']) ? ' narrow' : '' ?>">
      <?php foreach ($flashes as $f): ?>
        <div class="flash <?= e($f['type'] ?? 'info') ?>"><?= e($f['message'] ?? '') ?></div>
      <?php endforeach; ?>
      <?= $content ?>
      <div class="page-foot tiny muted">
        <?= e($appName) ?> · v<?= e(APP_VERSION) ?> ·
        数据截止：<span class="mono"><?= e($dataThroughText) ?></span> ·
        指标口径见 <a href="<?= e(url('/metrics')) ?>">指标字典</a>
      </div>
    </div>
  </main>
</div>
<script src="<?= e(asset('charts.js')) ?>"></script>
<script src="<?= e(asset('app.js')) ?>"></script>
<?php if (!empty($data['page_script'])): ?>
<script><?= $data['page_script'] ?></script>
<?php endif; ?>
</body>
</html>
