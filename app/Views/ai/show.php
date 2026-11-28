<?php
/**
 * AI 直播复盘页
 * 变量：$session,$latest,$latestJson,$summaries,$convId,$messages,$aiReady,$aiModel,$latency
 */
$sid = (int) $session['id'];
$j = $latestJson ?: [];
$suggestions = [
    '这场直播最主要的问题是什么？',
    '峰值出现在第几分钟，之前的动作是什么？',
    '为什么 21:00 之后在线人数快速下降？',
    '下一场开播应该重点调整哪 3 件事？',
    '这场的转化漏斗哪一步最薄弱？',
];
?>
<div class="split">
  <div>
    <div class="card mb16">
      <div class="card-h">
        <h3>生成直播总结</h3>
        <span class="sub">基于本场场次级指标 + 分钟级行为 + 异常/峰谷/分层</span>
        <div class="right">
          <span class="badge <?= $aiReady ? 'good' : 'warn' ?>"><?= $aiReady ? 'AI 已接入' : '离线规则模式' ?></span>
        </div>
      </div>
      <div class="card-b">
        <?php if (!$aiReady): ?>
          <div class="notice mb12">
            未配置大模型 Key，当前使用<b>确定性规则引擎</b>生成总结（结论、风险、建议均来自真实数据，可正常用于复盘演示）。
            配置后可切换为大模型深度分析：<a href="<?= e(url('/settings')) ?>">系统设置 → AI 接口</a>。
          </div>
        <?php endif; ?>
        <div class="flex between items-center wrap gap12">
          <div class="stat-inline">
            <span>场次 <b><?= e((string) ($session['title'] ?: '未命名')) ?></b></span>
            <span>开播 <b><?= fmt_dt((string) $session['started_at'], 'm-d H:i') ?></b></span>
            <span>GMV <b><?= fmt_money_short((float) $session['gmv']) ?></b></span>
            <span>峰值 <b><?= num_short((int) $session['peak_online']) ?></b></span>
          </div>
          <div class="btn-row">
            <button class="btn primary" id="ai-generate" data-session="<?= $sid ?>">
              <?= $latest ? '重新生成' : '一键生成直播总结' ?>
            </button>
            <a class="btn ghost" href="<?= e(url('/sessions/' . $sid)) ?>">返回复盘</a>
          </div>
        </div>
        <div class="tiny muted mt8" id="ai-meta">
          <?php if ($latest): ?>
            <?= e((string) $latest['provider']) ?> · <?= e((string) $latest['model']) ?> ·
            <?= $latency ?>ms · <?= ago((string) $latest['created_at']) ?>
          <?php else: ?>
            生成约需 1–5 秒（离线模式 <1 秒）
          <?php endif; ?>
        </div>
      </div>
    </div>

    <div class="card mb16">
      <div class="card-h"><h3>一句话结论</h3></div>
      <div class="card-b">
        <div class="ai-headline" id="ai-headline"><?= e((string) ($j['headline'] ?? ($latest ? '点击上方按钮生成 AI 复盘' : '尚未生成'))) ?></div>
      </div>
    </div>

    <div class="grid g3 mb16" id="ai-cards">
      <?php if (!empty($j['health'])): ?>
        <div class="card"><div class="card-b">
          <div class="score">
            <div class="ring" style="--p:<?= (int) ($j['health']['score'] ?? 0) ?>"><span><?= (int) ($j['health']['score'] ?? 0) ?></span></div>
            <div><div style="font-weight:650">健康分 · <?= e((string) ($j['health']['level'] ?? '')) ?></div><div class="meta">峰值 / 互动 / 转化 / 停留</div></div>
          </div>
        </div></div>
      <?php endif; ?>
      <?php foreach (array_slice($j['kpi'] ?? [], 0, 4) as $k): ?>
        <div class="kpi">
          <div class="label"><?= e((string) ($k['label'] ?? '')) ?></div>
          <div class="value"><?= e((string) ($k['value'] ?? '—')) ?></div>
          <div class="delta <?= e((string) ($k['tone'] ?? 'flat')) ?>"><?= e((string) ($k['delta'] ?? '')) ?></div>
        </div>
      <?php endforeach; ?>
    </div>

    <div class="card">
      <div class="card-h"><h3>完整复盘</h3><span class="sub">结论 / 阶段 / 亮点 / 风险 / 建议 / 预判</span></div>
      <div class="card-b">
        <div class="ai-markdown" id="ai-output">
          <?php if ($latest): ?>
            <?= md_text((string) $latest['content_text']) ?>
          <?php else: ?>
            <div class="empty">
              <span class="big">🤖</span>
              点击「一键生成直播总结」，将输出：一句话结论、健康分、阶段复盘、可量化亮点、风险与证据、可执行建议、下一场预判。
            </div>
          <?php endif; ?>
        </div>
      </div>
    </div>

    <?php if ($summaries): ?>
      <div class="card mt16">
        <div class="card-h"><h3>历史生成记录</h3><span class="sub">近 7 次</span></div>
        <div class="card-b">
          <?php foreach ($summaries as $sm): ?>
            <details class="mb8">
              <summary class="small">
                <?= fmt_dt((string) $sm['created_at'], 'm-d H:i') ?> ·
                <span class="badge <?= $sm['offline'] ?? false ? 'muted' : 'info' ?>"><?= e((string) $sm['provider']) ?></span>
                <?= e(mb_substr((string) (json_decode((string) $sm['content_json'], true)['headline'] ?? ''), 0, 40)) ?>
              </summary>
              <div class="ai-markdown mt8"><?= md_text((string) $sm['content_text']) ?></div>
            </details>
          <?php endforeach; ?>
        </div>
      </div>
    <?php endif; ?>
  </div>

  <div>
    <div class="card">
      <div class="card-h">
        <h3>追问</h3>
        <span class="sub">AI 会读取本场真实数据后回答</span>
      </div>
      <div class="card-b">
        <div class="suggest mb12">
          <?php foreach (array_slice($suggestions, 0, 3) as $q): ?>
            <span class="chip" data-q="<?= e($q) ?>"><?= e(mb_substr($q, 0, 16)) ?></span>
          <?php endforeach; ?>
        </div>
        <div class="chat" id="chat-log">
          <?php if ($messages): ?>
            <?php foreach ($messages as $m): ?>
              <div class="msg <?= $m['role'] === 'user' ? 'user' : 'ai' ?>">
                <div class="avatar"><?= $m['role'] === 'user' ? e(mb_substr((string) (\App\Core\Auth::user()['display_name'] ?? '我'), 0, 1)) : 'AI' ?></div>
                <div class="bubble"><?= e((string) $m['content']) ?></div>
              </div>
            <?php endforeach; ?>
          <?php else: ?>
            <div class="msg ai">
              <div class="avatar">AI</div>
              <div class="bubble">你好，我已经读取了本场的场次级指标与分钟级行为数据。你可以问：为什么会掉人？峰值前做了什么？下一场怎么调？</div>
            </div>
          <?php endif; ?>
        </div>
        <form id="chat-form" data-session="<?= $sid ?>" data-conversation="<?= e($convId) ?>" class="chat-input">
          <textarea name="q" rows="2" placeholder="输入问题，Enter 发送（Shift+Enter 换行）"></textarea>
          <button class="btn primary" type="submit">发送</button>
        </form>
        <div class="suggest mt12">
          <?php foreach (array_slice($suggestions, 3) as $q): ?>
            <span class="chip" data-q="<?= e($q) ?>"><?= e(mb_substr($q, 0, 16)) ?></span>
          <?php endforeach; ?>
        </div>
        <div class="tiny muted mt12">
          模型：<?= e($aiModel ?: '离线规则') ?> · 仅发送聚合指标与本场行为数据，不发送任何用户级个人信息。
        </div>
      </div>
    </div>

    <div class="card mt16">
      <div class="card-h"><h3>AI 能回答什么</h3></div>
      <div class="card-b side-figure">
        <div>· 峰值/谷值出现的分钟与前后动作</div>
        <div>· 掉人点原因假设（话术、货品、流量质量）</div>
        <div>· 漏斗断裂步骤与优化优先级</div>
        <div>· 高价值时段特征，下场比赛如何排品</div>
        <div>· 与上一场的差距来自哪个指标</div>
        <hr class="hr">
        <div class="tiny muted">免责：AI 结论用于辅助判断，不替代经营决策；所有证据均可在复盘页对应图表中核对。</div>
      </div>
    </div>
  </div>
</div>
