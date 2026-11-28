<?php
/**
 * 数据接入页
 * 变量：$collectors,$channels,$sources,$jobs,$jobsPage,$rooms,$stats,$netSources,
 *       $csvHeaders,$csvColumnMap,$old,$jobStatusLabels
 *
 * 注意：CSP 为 script-src 'self'，本页不得写内联 <script> 或 onclick；
 *       所有交互依赖 public/assets/app.js 的 data-confirm / data-once / data-copy 绑定。
 */
use App\Core\Csrf;

$mock = $channels['mock'] ?? null;
$step = 0;
$channelSummary = [];
foreach (['csv' => 'CSV', 'douyin_api' => '抖音', 'kuaishou_api' => '快手', 'browser' => '授权导出', 'mock' => '模拟'] as $cc => $cn) {
    if (isset($channels[$cc])) {
        $channelSummary[] = $cn;
    }
}
$old = is_array($old ?? null) ? $old : [];
$oldVal = static fn(string $key, string $default = ''): string => e((string) ($old[$key] ?? $default));
$lastJob = $stats['last_job'] ?? null;
$jobCounts = $stats['job_counts'] ?? ['total' => 0, 'running' => 0, 'failed' => 0, 'pending' => 0, 'done' => 0];
$perPage = (int) ($jobsPage['per_page'] ?? 20);
$pageNow = (int) ($jobsPage['page'] ?? 1);
$pagesTotal = (int) ($jobsPage['pages'] ?? 1);
$jobsTotal = (int) ($jobsPage['total'] ?? $jobCounts['total']);
$pageLink = static function (int $p) use ($jobsPage): string {
    $q = ['page' => $p];
    if (!empty($jobsPage['status'])) {
        $q['status'] = (string) $jobsPage['status'];
    }
    return url('/ingest/jobs?' . http_build_query($q));
};
?>
<div class="kpi-grid mb16">
  <div class="kpi"><div class="label">已入库场次</div><div class="value"><?= num_short((int) $stats['sessions']) ?></div><div class="delta flat">场次级</div></div>
  <div class="kpi"><div class="label">分钟级数据点</div><div class="value"><?= num_short((int) $stats['facts']) ?></div><div class="delta flat">metric_fact</div></div>
  <div class="kpi"><div class="label">采集通道</div><div class="value"><?= count($channels) ?></div><div class="delta flat"><?= e($channelSummary !== [] ? implode(' / ', $channelSummary) : '暂无可用通道') ?></div></div>
  <div class="kpi"><div class="label">最近任务</div>
    <div class="value" style="font-size:18px">
      <?php if ($lastJob): ?>
        <span class="badge <?= e((string) ($lastJob['status_tone'] ?? 'muted')) ?>"><?= e((string) ($lastJob['label'] ?? '未知')) ?></span>
      <?php else: ?>
        <span class="badge muted">无任务</span>
      <?php endif; ?>
    </div>
    <div class="delta flat">
      <?php if ($lastJob): ?>
        <?= e((string) ($lastJob['source_label'] ?? '')) ?> · <?= ago((string) $lastJob['started_at']) ?> · <a href="<?= e(url('/ingest/jobs')) ?>">全部任务</a>
      <?php else: ?>
        尚未导入 · <a href="<?= e(url('/ingest/jobs')) ?>">任务明细</a>
      <?php endif; ?>
    </div>
  </div>
</div>

<div class="card mb16">
  <div class="card-h">
    <h3>采集通道</h3>
    <span class="sub">全部通道输出统一归一化载荷；点标题展开配置（默认收起）</span>
    <div class="right"><a class="btn ghost sm" href="<?= e(url('/sources')) ?>">数据源管理</a></div>
  </div>
  <div class="card-b">
    <?php if (!empty($netSources)): ?>
      <div class="notice mb12" style="display:flex;gap:12px;align-items:center;justify-content:space-between;flex-wrap:wrap">
        <div>
          <b>官方接口自动同步已就绪</b>
          <span class="small muted">　已启用 <?= count($netSources) ?> 个通道（<?= e(implode('、', array_map(static fn ($s) => (string) $s['name'], $netSources))) ?>），点右侧按钮立刻拉取；配置定时任务后可完全免手工。</span>
        </div>
        <form method="post" action="<?= e(url('/ingest/sync-all')) ?>" data-once style="margin:0">
          <?= Csrf::field() ?>
          <button class="btn primary sm" type="submit">同步全部已启用通道</button>
        </form>
      </div>
    <?php else: ?>
      <div class="notice mb12">
        <b>想免手工录入？</b>
        <span class="small muted">　到「数据源」页填写抖音开放平台 / 快手开放平台的凭据并启用，本页会出现「同步全部」按钮；再用 <code class="mono">bin/sync.php</code> 挂定时任务即可每天自动入库（官方接口为场次级聚合，通常 T+1）。</span>
        <a class="btn ghost sm" style="margin-left:8px" href="<?= e(url('/sources')) ?>">去配置凭据</a>
      </div>
    <?php endif; ?>

    <div class="grid g3">
      <?php foreach ($channels as $code => $c): ?>
        <details class="card" id="ch-<?= e((string) $code) ?>">
          <summary class="flex between items-center" style="list-style:none;cursor:pointer;padding:12px 14px">
            <span class="flex items-center gap8 wrap">
              <b><?= e((string) $c['label']) ?></b>
              <span class="badge <?= e((string) $c['status_tone']) ?>"><?= e((string) $c['status_label']) ?></span>
            </span>
            <span class="tiny muted nowrap">上次同步：<?= !empty($c['last_sync']) ? e(fmt_dt((string) $c['last_sync'], 'm-d H:i')) : '—' ?></span>
          </summary>
          <div class="card-b tight">
            <div class="small muted"><?= e((string) $c['description']) ?></div>
            <div class="tiny muted mt8 mono"><?= e((string) $code) ?></div>

            <?php if ($code === 'browser'): ?>
              <div class="notice danger mt12">
                <b>合规红线：</b>本系统<b>不发起任何浏览器抓取</b>，仅接收运营人工从平台后台导出的文件。开启通道即视为已取得书面授权。
              </div>
            <?php endif; ?>

            <div class="btn-row mt12">
              <?php if ($code === 'csv'): ?>
                <a class="btn sm" href="#csv">去上传</a>
                <a class="btn ghost sm" href="<?= e(url('/ingest/template')) ?>">下载模板</a>
              <?php elseif ($code === 'browser'): ?>
                <a class="btn ghost sm" href="<?= e(url('/sources#src-browser')) ?>">配置授权与文件</a>
              <?php else: ?>
                <a class="btn ghost sm" href="<?= e(url('/sources#src-' . $code)) ?>">配置凭据</a>
              <?php endif; ?>

              <?php if (!empty($c['row'])): ?>
                <form method="post" action="<?= e(url('/ingest/run')) ?>" data-once style="margin:0">
                  <?= Csrf::field() ?>
                  <input type="hidden" name="source_id" value="<?= (int) $c['row']['id'] ?>">
                  <button class="btn ghost sm" type="submit">立即同步</button>
                </form>
              <?php endif; ?>
            </div>
          </div>
        </details>
      <?php endforeach; ?>
    </div>
  </div>
</div>

<div class="split">
  <div>
    <?php if ($mock): ?>
    <div class="card mb16" id="mock">
      <div class="card-h"><h3><?= ++$step ?> 模拟生成一场直播</h3><span class="sub">仅开发/演示环境开启：40–240 分钟曲线，无需任何凭据</span></div>
      <div class="card-b">
          <form method="post" action="<?= e(url('/ingest/mock')) ?>" data-once class="form-grid">
            <?= Csrf::field() ?>
            <?php foreach ($mock['fields'] as $f):
                $k = (string) $f['key'];
                $type = (string) ($f['type'] ?? 'text');
                $default = $mock['sample'][$k] ?? ($f['default'] ?? '');
                if ($type === 'textarea') {
                    continue;
                }
            ?>
              <div class="field">
                <label><?= e((string) $f['label']) ?><?= !empty($f['required']) ? ' *' : '' ?></label>
                <?php if ($type === 'select'): ?>
                  <select name="<?= e($k) ?>">
                    <?php foreach (($f['options'] ?? []) as $ov => $ol): ?>
                      <option value="<?= e((string) $ov) ?>" <?= (string) $default === (string) $ov ? 'selected' : '' ?>><?= e((string) $ol) ?></option>
                    <?php endforeach; ?>
                  </select>
                <?php elseif ($type === 'number'): ?>
                  <input type="number" name="<?= e($k) ?>" value="<?= e((string) $default) ?>" step="any">
                <?php else: ?>
                  <input type="text" name="<?= e($k) ?>" value="<?= e((string) $default) ?>" placeholder="<?= e((string) ($f['placeholder'] ?? '')) ?>">
                <?php endif; ?>
                <?php if (!empty($f['help'])): ?><div class="help"><?= e((string) $f['help']) ?></div><?php endif; ?>
              </div>
            <?php endforeach; ?>
            <div class="field full">
              <button class="btn primary" type="submit">生成并入库</button>
              <span class="tiny muted">生成后自动完成清洗、特征、异常、峰谷、分层等全部分析</span>
            </div>
          </form>
      </div>
    </div>
    <?php endif; ?>

    <div class="card mb16" id="csv">
      <div class="card-h"><h3><?= ++$step ?> 文件上传（CSV / Excel）</h3><span class="sub">官方后台、第三方工具导出的文件，最保底、最合规的通道</span></div>
      <div class="card-b">
        <div class="notice mb12">
          <b>两种文件都支持：</b><br>
          ① <b>Excel（.xlsx）</b>：抖音后台「直播间详情页 → 整场数据下载」导出的多工作表报表可直接上传，
          系统自动识别「基本信息 / 整体看板 / 渠道分析」并入库（注意：该报表只有场次级汇总，没有分钟明细）；
          其它表格型 .xlsx 会取行数最多的工作表按中文列名解析。<br>
          ② <b>CSV / TXT</b>：≤8MB；含「分钟」或「时间」列 + 「在线人数」列；UTF-8 / GBK 均可；一行 = 一分钟，场次级字段写在首行即可。
          <a class="btn ghost sm" style="margin-left:8px" href="<?= e(url('/ingest/template')) ?>">下载 CSV 模板</a>
        </div>

        <?php if ($csvHeaders): ?>
          <div class="notice warn mb12">
            <b>表头不匹配：</b>本次未入库。系统读取到的首行表头是
            <span class="mono tiny"><?= e(implode(' | ', $csvHeaders)) ?></span>。
            请把首行改成系统列名，或下载模板后按模板填写；对照表见下方「常见列名映射表」。
          </div>
          <div class="code-block mb12"><?php foreach ($csvColumnMap as $label => $field): ?><?= e((string) $label) ?> → <?= e((string) $field) ?>
<?php endforeach; ?></div>
        <?php endif; ?>

        <form method="post" action="<?= e(url('/ingest/csv')) ?>" enctype="multipart/form-data" data-once class="form-grid">
          <?= Csrf::field() ?>
          <div class="field full">
            <label>文件 *</label>
            <input type="file" name="file" accept=".csv,.txt,.xlsx,text/csv,text/plain,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" required>
            <div class="help">支持 .csv / .txt / .xlsx；上限 8MB。.xls（Excel 97-2003）请先在 Excel 中「另存为 .xlsx」。</div>
          </div>
          <div class="field">
            <label>平台（文件缺列时兜底）</label>
            <select name="platform">
              <option value="">按文件内容识别</option>
              <option value="douyin">抖音</option>
              <option value="kuaishou">快手</option>
            </select>
          </div>
          <div class="field">
            <label>直播间 ID <span class="muted">（抖音整场报表必填）</span></label>
            <input type="text" name="room_id" placeholder="如 7100000000000000001">
            <div class="help">报表里通常没有直播间 ID；填抖店罗盘链接里的 <span class="mono">live_room_id</span> 即可。</div>
          </div>
          <div class="field">
            <label>直播间名称（可选）</label>
            <input type="text" name="room_name" placeholder="留空则用达人昵称">
          </div>
          <div class="field">
            <label>主播（可选）</label>
            <input type="text" name="anchor_name" placeholder="留空则用报表里的达人昵称">
          </div>
          <div class="field full">
            <label>场次标题（可选）</label>
            <input type="text" name="title" placeholder="留空自动生成，如「示例品牌 2026-11-15 场次」">
          </div>
          <div class="field full">
            <button class="btn primary" type="submit">上传并导入</button>
            <a class="btn ghost" href="<?= e(url('/sessions')) ?>">查看已导入场次</a>
          </div>
        </form>

        <details class="mt12">
          <summary class="small muted">常见列名映射表与示例（点击展开）</summary>
          <div class="table-wrap mt8">
            <table class="table">
              <thead><tr><th>导出的中文列名</th><th>对应系统字段</th></tr></thead>
              <tbody>
                <?php foreach ($csvColumnMap as $label => $field): ?>
                  <tr><td><?= e((string) $label) ?></td><td class="mono small"><?= e((string) $field) ?></td></tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
          <div class="code-block mt12">分钟,时间,在线人数,进入人数,离开人数,商品点击,订单数,成交金额,评论数,点赞数,分享数,新增关注
0,2026-11-10 20:00:00,1820,120,40,18,1,68.00,6,32,2,3
1,2026-11-10 20:01:00,1904,150,52,25,2,129.00,9,41,3,4</div>
        </details>
      </div>
    </div>

    <div class="card mb16" id="paste">
      <div class="card-h"><h3><?= ++$step ?> 粘贴表格</h3><span class="sub">在罗盘 / 后台报表页选中表格复制，粘贴进来即可；系统不访问任何页面</span></div>
      <div class="card-b">
        <div class="notice mb12">
          <b>怎么用：</b>打开抖店罗盘（直播明细 / 诊断）或快手小店后台的直播数据页 → 鼠标拖选「表头 + 数据行」→ Ctrl+C →
          粘贴到下面的框里 → 填好直播间 ID 与开播时间 → 「解析并导入」。列名写「时间 / 在线人数 / 进入人数 / 成交金额 / 订单数」这类中文都认得，不认识的列会被忽略。
          <br><b>系统边界：</b>本功能只解析你粘贴的文本，不登录任何平台、不发起页面抓取。数据的来源是你自己的账号页面，是否允许导出/复用请遵守平台条款。
        </div>

        <?php if ($csvHeaders): ?>
          <div class="notice warn mb12">
            <b>表头不匹配：</b>本次未入库。系统读取到的首行表头是
            <span class="mono tiny"><?= e(implode(' | ', $csvHeaders)) ?></span>。
            请把列名改成系统能识别的写法，对照表见上方 CSV 卡片的「常见列名映射表」。
          </div>
        <?php endif; ?>

        <form method="post" action="<?= e(url('/ingest/paste')) ?>" data-once class="form-grid">
          <?= Csrf::field() ?>
          <div class="field full">
            <label>表格内容 *</label>
            <textarea name="table_text" rows="9" required spellcheck="false" style="font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;font-size:12px" placeholder="时间	在线人数	进入人数	成交金额	订单数
20:05	5222	1203	8613.00	42
20:06	5388	1102	10240.00	51"></textarea>
            <div class="help">支持 Tab / 逗号 / 竖线分隔；首行必须是表头；上限 512KB。若表头里有「观看人次 / 访客数 / 人均停留」，会一并读进场次级指标。</div>
          </div>
          <div class="field">
            <label>平台 *</label>
            <select name="platform">
              <option value="douyin">抖音</option>
              <option value="kuaishou">快手</option>
            </select>
          </div>
          <div class="field">
            <label>直播间 ID *</label>
            <input type="text" name="room_id" required placeholder="罗盘链接里的 live_room_id，如 7100000000000000001">
          </div>
          <div class="field">
            <label>直播间名称</label>
            <input type="text" name="room_name" placeholder="留空则用直播间 ID">
          </div>
          <div class="field">
            <label>主播</label>
            <input type="text" name="anchor_name">
          </div>
          <div class="field">
            <label>开播时间</label>
            <input type="text" name="started_at" placeholder="YYYY-MM-DD HH:MM">
            <div class="help">建议留空：系统以表格第一行的时间作为开播时间。仅当时间列没有日期（只有 20:05）且需要指定日期时再填。</div>
          </div>
          <div class="field">
            <label>场次标题</label>
            <input type="text" name="title" placeholder="如 双十一第二场">
          </div>
          <div class="field full">
            <button class="btn primary" type="submit">解析并导入</button>
          </div>
        </form>
      </div>
    </div>

    <div class="card" id="manual">
      <div class="card-h"><h3><?= ++$step ?> 手工录入</h3><span class="sub">没有导出文件时，按官方后台截图/报表填写；必填项标 *</span></div>
      <div class="card-b">
        <?php if ($old): ?>
          <div class="notice mb12"><b>已回填上次提交的内容</b>（上次提交未通过校验，请修正后重新提交）。</div>
        <?php endif; ?>
        <form method="post" action="<?= e(url('/ingest/manual')) ?>" data-once class="form-grid">
          <?= Csrf::field() ?>
          <div class="field full"><div class="small"><b>① 场次信息</b></div></div>
          <div class="field">
            <label>平台 *</label>
            <select name="platform">
              <option value="douyin" <?= (string) ($old['platform'] ?? 'douyin') === 'douyin' ? 'selected' : '' ?>>抖音</option>
              <option value="kuaishou" <?= (string) ($old['platform'] ?? '') === 'kuaishou' ? 'selected' : '' ?>>快手</option>
            </select>
          </div>
          <div class="field"><label>直播间 ID *</label><input type="text" name="room_id" required value="<?= $oldVal('room_id') ?>" placeholder="平台直播间号"></div>
          <div class="field"><label>直播间名称</label><input type="text" name="room_name" value="<?= $oldVal('room_name') ?>" placeholder="如 新中式女装旗舰店"></div>
          <div class="field"><label>主播</label><input type="text" name="anchor_name" value="<?= $oldVal('anchor_name') ?>"></div>
          <div class="field"><label>场次标题</label><input type="text" name="title" value="<?= $oldVal('title') ?>" placeholder="如 双11 预热场"></div>
          <div class="field"><label>品类</label><input type="text" name="category" value="<?= $oldVal('category') ?>" placeholder="如 服饰内衣"></div>
          <div class="field"><label>开播时间 *</label><input type="datetime-local" name="started_at" required value="<?= $oldVal('started_at') ?>"></div>
          <div class="field"><label>结束时间</label><input type="datetime-local" name="ended_at" value="<?= $oldVal('ended_at') ?>"></div>
          <div class="field"><label>观看人次</label><input type="number" name="viewers_total" min="0" value="<?= $oldVal('viewers_total') ?>"></div>
          <div class="field"><label>访客数 UV</label><input type="number" name="uv" min="0" value="<?= $oldVal('uv') ?>"></div>
          <div class="field"><label>人均停留(秒)</label><input type="number" name="avg_stay_sec" min="0" value="<?= $oldVal('avg_stay_sec') ?>" placeholder="如 186"></div>
          <div class="field"><label>新增关注</label><input type="number" name="new_followers" min="0" value="<?= $oldVal('new_followers') ?>"></div>
          <div class="field"><label>点赞</label><input type="number" name="likes" min="0" value="<?= $oldVal('likes') ?>"></div>
          <div class="field"><label>评论</label><input type="number" name="comments" min="0" value="<?= $oldVal('comments') ?>"></div>
          <div class="field"><label>分享</label><input type="number" name="shares" min="0" value="<?= $oldVal('shares') ?>"></div>
          <div class="field"><label>订单数</label><input type="number" name="order_count" min="0" value="<?= $oldVal('order_count') ?>"></div>
          <div class="field"><label>GMV(元)</label><input type="number" name="gmv" min="0" step="0.01" value="<?= $oldVal('gmv') ?>"></div>
          <div class="field"><label>礼物价值(元)</label><input type="number" name="gift_value" min="0" step="0.01" value="<?= $oldVal('gift_value') ?>"></div>

          <div class="field full mt8"><div class="small"><b>② 分钟明细</b>（可选；留空则只做场次级分析）</div></div>
          <div class="field full">
            <label>分钟级明细（一行一分钟）</label>
            <textarea name="metrics_text" rows="6" placeholder="0,2026-11-15 20:00,7395,820,120,86,12,1860.00,42,318,26,18&#10;1,2026-11-15 20:01,7620,910,150,102,15,2410.00,51,402,31,22"><?= $oldVal('metrics_text') ?></textarea>
            <div class="help">
              每行 12 列，逗号分隔，示例：<span class="mono tiny">0,2026-11-15 20:00,7395,820,…</span><br>
              列序：分钟,时间,在线人数,进入人数,离开人数,商品点击,订单数,成交金额,评论数,点赞数,分享数,新增关注。
              提交后会提示「有效 N 行 / 跳过 M 行」，跳过原因会一并列出。
            </div>
          </div>
          <div class="field full"><button class="btn primary" type="submit">保存并入库</button></div>
        </form>
      </div>
    </div>
  </div>

  <div>
    <div class="card mb16">
      <div class="card-h">
        <h3><?= $jobsPage === null ? '导入任务' : '全部导入任务' ?></h3>
        <span class="sub">
          <?php if ($jobsPage === null): ?>
            最近 <?= count($jobs) ?> 条 · 共 <?= (int) $jobsTotal ?> 条
          <?php else: ?>
            共 <?= (int) $jobsTotal ?> 条 · 第 <?= $pageNow ?>/<?= $pagesTotal ?> 页 · 每页 <?= $perPage ?> 条
          <?php endif; ?>
        </span>
        <div class="right"><a class="btn ghost sm" href="<?= e(url($jobsPage === null ? '/ingest/jobs' : '/ingest')) ?>"><?= $jobsPage === null ? '查看全部' : '返回接入页' ?></a></div>
      </div>
      <div class="card-b tight">
        <?php if (!$jobs): ?>
          <div class="empty">
            暂无导入任务。<br>
            <span class="small muted">先在左侧「CSV 上传」导入导出的报表，或在「数据源」页配置抖音 / 快手官方接口后点「同步全部已启用通道」。</span>
          </div>
        <?php else: ?>
          <div class="table-wrap">
            <table class="table">
              <thead><tr><th>#</th><th>通道</th><th>状态</th><th class="num">行数</th><th class="num">耗时</th><th>时间</th></tr></thead>
              <tbody>
                <?php foreach ($jobs as $j): ?>
                  <?php $hasDetail = (string) ($j['error_detail'] ?? '') !== '' || (int) ($j['rows_fail'] ?? 0) > 0; ?>
                  <tr>
                    <td class="mono"><?= (int) $j['id'] ?></td>
                    <td class="small"><?= e((string) ($j['source_label'] ?? '')) ?></td>
                    <td>
                      <span class="badge <?= e((string) ($j['status_tone'] ?? 'muted')) ?>"><?= e((string) ($j['label'] ?? '')) ?></span>
                      <?php if ((int) ($j['rows_fail'] ?? 0) > 0): ?>
                        <div class="tiny muted">失败 <?= (int) $j['rows_fail'] ?> 行</div>
                      <?php endif; ?>
                    </td>
                    <td class="num small"><?= e((string) ($j['rows_text'] ?? '—')) ?></td>
                    <td class="num small muted"><?= e((string) ($j['elapsed_text'] ?? '—')) ?></td>
                    <td class="small muted nowrap"><?= fmt_dt((string) $j['started_at'], 'm-d H:i') ?></td>
                  </tr>
                  <?php if ($hasDetail): ?>
                    <tr>
                      <td colspan="6" style="padding-top:0">
                        <details>
                          <summary class="tiny muted">查看错误摘要（<?= (int) ($j['error_count'] ?? 0) ?> 条）</summary>
                          <div class="code-block mt8"><?= e((string) ($j['error_detail'] !== '' ? $j['error_detail'] : (string) ($j['message'] ?? ''))) ?></div>
                          <div class="btn-row mt8">
                            <button class="btn ghost sm" type="button"
                                    data-copy="<?= e((string) ($j['error_detail'] !== '' ? $j['error_detail'] : (string) ($j['message'] ?? ''))) ?>">复制</button>
                            <a class="btn ghost sm" href="<?= e(url('/ingest/job/' . (int) $j['id'])) ?>">任务 JSON</a>
                          </div>
                        </details>
                      </td>
                    </tr>
                  <?php endif; ?>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
          <?php if ($jobsPage !== null && $pagesTotal > 1): ?>
            <div class="btn-row mt12">
              <?php if ($pageNow > 1): ?>
                <a class="btn ghost sm" href="<?= e($pageLink($pageNow - 1)) ?>">上一页</a>
              <?php endif; ?>
              <span class="small muted">第 <?= $pageNow ?> / <?= $pagesTotal ?> 页</span>
              <?php if ($pageNow < $pagesTotal): ?>
                <a class="btn ghost sm" href="<?= e($pageLink($pageNow + 1)) ?>">下一页</a>
              <?php endif; ?>
            </div>
          <?php endif; ?>
        <?php endif; ?>

        <?php if (!empty($jobCounts['total'])): ?>
          <div class="tiny muted mt12">
            任务统计：已完成 <?= (int) $jobCounts['done'] ?> · 进行中 <?= (int) $jobCounts['running'] ?>
            · 排队中 <?= (int) $jobCounts['pending'] ?> · 失败 <?= (int) $jobCounts['failed'] ?>
          </div>
        <?php endif; ?>
      </div>
    </div>

    <div class="card">
      <div class="card-h"><h3>已有直播间</h3><span class="sub">最近 <?= min(60, count($rooms)) ?> 个 · 含上次同步与数据等级</span></div>
      <div class="card-b tight">
        <?php if (!$rooms): ?>
          <div class="empty">还没有直播间，先导入一场数据</div>
        <?php else: ?>
          <div class="table-wrap">
            <table class="table">
              <thead><tr><th>直播间</th><th>平台</th><th>上次同步</th><th>数据等级</th></tr></thead>
              <tbody>
                <?php foreach (array_slice($rooms, 0, 20) as $r): ?>
                  <tr>
                    <td>
                      <div class="t1"><?= e((string) $r['room_name']) ?></div>
                      <div class="t2 tiny muted"><?= e((string) $r['room_id']) ?><?= $r['anchor_name'] ? ' · ' . e((string) $r['anchor_name']) : '' ?></div>
                    </td>
                    <td class="small"><?= e(platform_label((string) $r['platform'])) ?></td>
                    <td class="small muted nowrap"><?= !empty($r['last_session_at']) ? e(fmt_dt((string) $r['last_session_at'], 'm-d H:i')) : '—' ?></td>
                    <td class="small">
                      <?php if (!empty($r['data_grade'])): ?>
                        <span class="badge <?= (string) $r['data_grade'] === 'A' ? 'good' : 'muted' ?>"><?= e((string) $r['data_grade']) ?> 级</span>
                      <?php else: ?>
                        <span class="tiny muted">—</span>
                      <?php endif; ?>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        <?php endif; ?>
      </div>
    </div>
  </div>
</div>
