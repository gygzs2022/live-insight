/* 全局交互脚本：AJAX、AI 总结、聊天、确认删除、提示 */
(function () {
  'use strict';

  function jsonFrom(id) {
    var node = document.getElementById(id);
    if (!node) return null;
    try { return JSON.parse(node.textContent || '{}'); } catch (e) { return null; }
  }

  function csrf() {
    var m = document.querySelector('meta[name="csrf-token"]');
    return m ? m.getAttribute('content') : '';
  }

  function post(url, payload) {
    return fetch(url, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
        'X-CSRF-Token': csrf(),
        'Accept': 'application/json'
      },
      body: JSON.stringify(payload || {}),
      credentials: 'same-origin'
    }).then(function (r) {
      return r.json().catch(function () { return { ok: false, error: '响应解析失败（HTTP ' + r.status + '）' }; });
    });
  }

  function toast(msg, type) {
    var box = document.querySelector('.toast');
    if (!box) {
      box = document.createElement('div');
      box.className = 'toast';
      document.body.appendChild(box);
    }
    var el = document.createElement('div');
    el.className = 'flash ' + (type || 'info');
    el.style.cssText += 'margin:0;box-shadow:0 10px 30px rgba(0,0,0,.45);min-width:240px;max-width:380px';
    el.textContent = msg;
    box.appendChild(el);
    setTimeout(function () { el.style.opacity = '0'; el.style.transition = '.4s'; }, 3600);
    setTimeout(function () { el.remove(); }, 4100);
  }

  function mdLite(text) {
    // 极简 Markdown → HTML（标题/列表/加粗/分隔线/强调），已转义
    var esc = function (s) { return s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;'); };
    var lines = esc(text || '').split('\n');
    var html = '', inList = false;
    lines.forEach(function (line) {
      var t = line.trim();
      if (/^#{1,4}\s+/.test(t)) {
        if (inList) { html += '</ul>'; inList = false; }
        var lv = Math.min(3, t.match(/^#+/)[0].length) + 1;
        html += '<h' + lv + '>' + t.replace(/^#{1,4}\s+/, '') + '</h' + lv + '>';
      } else if (/^[-*]\s+/.test(t)) {
        if (!inList) { html += '<ul>'; inList = true; }
        html += '<li>' + t.replace(/^[-*]\s+/, '') + '</li>';
      } else if (/^---+$/.test(t)) {
        if (inList) { html += '</ul>'; inList = false; }
        html += '<hr>';
      } else if (t === '') {
        if (inList) { html += '</ul>'; inList = false; }
      } else {
        if (inList) { html += '</ul>'; inList = false; }
        html += '<p>' + t + '</p>';
      }
    });
    if (inList) html += '</ul>';
    return html.replace(/\*\*(.+?)\*\*/g, '<strong>$1</strong>');
  }

  /* ---------- AI 总结 ---------- */
  function bindAiSummary() {
    var btn = document.getElementById('ai-generate');
    if (!btn) return;
    var sid = btn.getAttribute('data-session');
    var output = document.getElementById('ai-output');
    var meta = document.getElementById('ai-meta');
    btn.addEventListener('click', function () {
      btn.disabled = true;
      var old = btn.textContent;
      btn.textContent = '生成中…';
      if (meta) meta.textContent = '正在分析场内数据…';
      post('/sessions/' + sid + '/ai/summary', { style: 'standard', force: true }).then(function (res) {
        btn.disabled = false;
        btn.textContent = old;
        if (!res.ok) {
          toast(res.error || '生成失败', 'error');
          if (meta) meta.textContent = '';
          return;
        }
        if (output) output.innerHTML = mdLite(res.text || '');
        var head = document.getElementById('ai-headline');
        if (head && res.json && res.json.headline) head.textContent = res.json.headline;
        if (meta) {
          meta.textContent = (res.offline ? '离线规则分析' : (res.provider + ' · ' + res.model)) +
            ' · ' + (res.latency_ms || 0) + 'ms · tokens ' + (res.tokens_in || 0) + '/' + (res.tokens_out || 0) +
            (res.cached ? ' · 缓存命中' : '');
        }
        var box = document.getElementById('ai-cards');
        if (box && res.json) renderAiCards(box, res.json);
        toast('已生成直播总结', 'success');
      }).catch(function (e) {
        btn.disabled = false; btn.textContent = old;
        toast('请求失败：' + e.message, 'error');
      });
    });
  }

  function renderAiCards(box, j) {
    var html = '';
    if (j.health) {
      html += '<div class="card"><div class="card-b"><div class="score"><div class="ring" style="--p:' + (j.health.score || 0) + '"><span>' + (j.health.score || 0) + '</span></div>' +
        '<div><div style="font-weight:650">健康分 · ' + (j.health.level || '') + '</div><div class="meta">基于峰值达成、互动、转化与停留时长</div></div></div></div></div>';
    }
    if (j.kpi && j.kpi.length) {
      html += j.kpi.map(function (k) {
        var tone = k.tone === 'up' ? 'up' : k.tone === 'down' ? 'down' : 'flat';
        return '<div class="kpi"><div class="label">' + (k.label || '') + '</div><div class="value">' + (k.value || '—') + '</div><div class="delta ' + tone + '">' + (k.delta || '') + '</div></div>';
      }).join('');
    }
    box.innerHTML = html;
  }

  /* ---------- AI 聊天 ---------- */
  function bindChat() {
    var form = document.getElementById('chat-form');
    if (!form) return;
    var sid = form.getAttribute('data-session');
    var input = form.querySelector('textarea');
    var log = document.getElementById('chat-log');
    var send = form.querySelector('button');
    var conv = form.getAttribute('data-conversation') || '';

    function append(role, text) {
      var wrap = document.createElement('div');
      wrap.className = 'msg ' + (role === 'user' ? 'user' : 'ai');
      var av = document.createElement('div');
      av.className = 'avatar';
      av.textContent = role === 'user' ? (document.body.getAttribute('data-initial') || '我') : 'AI';
      var bubble = document.createElement('div');
      bubble.className = 'bubble';
      bubble.textContent = text;
      wrap.appendChild(av);
      wrap.appendChild(bubble);
      log.appendChild(wrap);
      log.scrollTop = log.scrollHeight;
      return bubble;
    }

    document.querySelectorAll('.chip[data-q]').forEach(function (chip) {
      chip.addEventListener('click', function () {
        input.value = chip.getAttribute('data-q');
        input.focus();
      });
    });

    form.addEventListener('submit', function (ev) {
      ev.preventDefault();
      var q = (input.value || '').trim();
      if (!q) return;
      append('user', q);
      input.value = '';
      send.disabled = true;
      var bubble = append('ai', '正在读取本场数据并分析…');
      post('/sessions/' + sid + '/ai/chat', { question: q, conversation_id: conv }).then(function (res) {
        send.disabled = false;
        if (!res.ok) { bubble.textContent = res.error || '分析失败'; return; }
        conv = res.conversation_id || conv;
        form.setAttribute('data-conversation', conv);
        bubble.textContent = res.answer || '';
        if (res.offline) {
          var tag = document.createElement('div');
          tag.className = 'tiny muted';
          tag.style.marginTop = '6px';
          tag.textContent = '离线规则回答（未配置 AI Key 或调用失败）';
          bubble.appendChild(tag);
        }
      }).catch(function (e) {
        send.disabled = false;
        bubble.textContent = '请求失败：' + e.message;
      });
    });
    form.addEventListener('keydown', function (ev) {
      if (ev.key === 'Enter' && !ev.shiftKey && ev.target === input) {
        ev.preventDefault();
        form.dispatchEvent(new Event('submit'));
      }
    });
    if (log.querySelectorAll('.msg').length === 1) log.scrollTop = 0;
  }

  /* ---------- 移动端抽屉导航 ---------- */
  function bindDrawer() {
    var sidebar = document.getElementById('sidebar');
    var toggle = document.querySelector('[data-nav-toggle]');
    var scrim = document.getElementById('nav-scrim');
    if (!sidebar || !toggle || !scrim) return;

    function isOpen() {
      return sidebar.classList.contains('open');
    }

    function openDrawer() {
      sidebar.classList.add('open');
      scrim.hidden = false;
      document.body.classList.add('nav-open');
      toggle.setAttribute('aria-expanded', 'true');
      window.requestAnimationFrame(function () {
        scrim.classList.add('open');
      });
    }

    function closeDrawer() {
      if (!isOpen()) return;
      sidebar.classList.remove('open');
      scrim.classList.remove('open');
      document.body.classList.remove('nav-open');
      toggle.setAttribute('aria-expanded', 'false');
      window.setTimeout(function () {
        if (!isOpen()) scrim.hidden = true;
      }, 260);
    }

    toggle.addEventListener('click', function () {
      if (isOpen()) closeDrawer(); else openDrawer();
    });

    // 遮罩 / 抽屉内的关闭按钮
    document.querySelectorAll('[data-nav-close]').forEach(function (el) {
      el.addEventListener('click', closeDrawer);
    });

    // 抽屉里的链接点击后立即收起（避免移动端返回时抽屉还开着）
    sidebar.querySelectorAll('a[href]').forEach(function (a) {
      a.addEventListener('click', closeDrawer);
    });

    document.addEventListener('keydown', function (ev) {
      if ((ev.key === 'Escape' || ev.key === 'Esc') && isOpen()) closeDrawer();
    });

    window.addEventListener('resize', function () {
      if (window.innerWidth > 900 && isOpen()) closeDrawer();
    });

    if (window.innerWidth > 900) closeDrawer();
  }

  /* ---------- 表单防重复提交（200ms 内拦截重复点击；data-once 复用原逻辑） ---------- */
  function bindSubmitGuard() {
    document.querySelectorAll('form').forEach(function (f) {
      if (f.id === 'chat-form') return;                 // AJAX 表单自己管状态
      if (f.hasAttribute('data-once')) return;          // 已有按钮禁用 + 文案反馈
      f.addEventListener('submit', function (ev) {
        if (ev.defaultPrevented) return;                // data-confirm 已取消提交
        if (f.getAttribute('data-submitting') === '1') {
          ev.preventDefault();
          return;
        }
        f.setAttribute('data-submitting', '1');
        var btns = [];
        f.querySelectorAll('button[type=submit],input[type=submit]').forEach(function (b) { btns.push(b); });
        if (f.id) {
          document.querySelectorAll('button[form="' + f.id + '"],input[form="' + f.id + '"]').forEach(function (b) { btns.push(b); });
        }
        btns.forEach(function (b) { b.disabled = true; });
        window.setTimeout(function () {
          f.removeAttribute('data-submitting');
          btns.forEach(function (b) { b.disabled = false; });
        }, 200);
      });
    });
  }

  /* ---------- 图表渲染 / 主题切换 ---------- */
  /** 重绘页面里所有 [data-chart]：图表颜色取自 CSS 变量，切主题后必须重绘 */
  function renderCharts() {
    document.querySelectorAll('[data-chart]').forEach(function (box) {
      var src = jsonFrom(box.getAttribute('data-src'));
      if (!src) return;
      var type = box.getAttribute('data-chart');
      try {
        if (type === 'line') Charts.line(box, src);
        else if (type === 'bars') Charts.bars(box, src);
        else if (type === 'funnel') Charts.funnel(box, src);
        else if (type === 'heatmap') Charts.heatmap(box, src);
        else if (type === 'donut') Charts.donut(box, src);
        else if (type === 'spark') Charts.spark(box, src.data || src, src.color);
      } catch (e) {
        box.innerHTML = '<div class="empty">图表渲染失败：' + e.message + '</div>';
      }
    });
  }
  window.renderCharts = renderCharts;

  /**
   * 浅色 / 深色切换。
   * 主题落在 Cookie 上而不是 localStorage：服务端渲染 <html data-theme> 时直接读 Cookie，
   * 首屏就是正确主题（CSP 禁止内联脚本，没有更早的时机可用）。
   */
  function bindTheme() {
    var root = document.documentElement;
    document.querySelectorAll('[data-theme-toggle]').forEach(function (btn) {
      btn.setAttribute('aria-pressed', root.getAttribute('data-theme') === 'dark' ? 'true' : 'false');
      btn.addEventListener('click', function () {
        var next = root.getAttribute('data-theme') === 'dark' ? 'light' : 'dark';
        root.setAttribute('data-theme', next);
        document.cookie = 'theme=' + next + ';path=/;max-age=31536000;SameSite=Strict';
        btn.setAttribute('aria-pressed', next === 'dark' ? 'true' : 'false');
        window.requestAnimationFrame(function () {
          try { renderCharts(); } catch (e) { /* 忽略：非图表页 */ }
        });
      });
    });
  }

  /* ---------- 其他 ---------- */
  document.addEventListener('DOMContentLoaded', function () {
    bindAiSummary();
    bindChat();
    bindDrawer();

    document.querySelectorAll('form[data-confirm]').forEach(function (f) {
      f.addEventListener('submit', function (ev) {
        if (!window.confirm(f.getAttribute('data-confirm'))) ev.preventDefault();
      });
    });

    document.querySelectorAll('[data-copy]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var text = btn.getAttribute('data-copy');
        if (navigator.clipboard) navigator.clipboard.writeText(text).then(function () { toast('已复制', 'success'); });
      });
    });

    // 图表初始化：<div class="chart" data-chart="line" data-src="chart-sales"></div>
    renderCharts();

    bindTheme();

    // 自动刷新状态（数据源自检等）不需要；这里处理提交按钮防重复
    document.querySelectorAll('form[data-once]').forEach(function (f) {
      f.addEventListener('submit', function () {
        var b = f.querySelector('button[type=submit]');
        if (b) { b.disabled = true; b.textContent = '处理中…'; }
      });
    });

    bindSubmitGuard();
    bindCompareSelectAll();
    bindRuleTest();
  });

  /** 场次列表的「全选本页」：勾选后同步所有 name="ids[]" 复选框 */
  function bindCompareSelectAll() {
    var master = document.querySelector('[data-compare="all"]');
    if (!master) return;
    var boxes = function () {
      return Array.prototype.slice.call(document.querySelectorAll('input[name="ids[]"]'));
    };
    master.addEventListener('change', function () {
      boxes().forEach(function (b) { b.checked = master.checked; });
      syncLabel();
    });
    boxes().forEach(function (b) {
      b.addEventListener('change', function () {
        var all = boxes();
        master.checked = all.length > 0 && all.every(function (x) { return x.checked; });
        master.indeterminate = !master.checked && all.some(function (x) { return x.checked; });
        syncLabel();
      });
    });
    function syncLabel() {
      var form = master.closest('form');
      if (!form) return;
      var btn = form.querySelector('[data-compare-submit]');
      if (!btn) return;
      var n = boxes().filter(function (b) { return b.checked; }).length;
      btn.textContent = n > 0 ? '对比选中（' + n + ' 场）' : '对比选中场次';
      btn.classList.toggle('primary', n > 0);
    }
    syncLabel();
  }

  /** 告警规则回测：button[data-rule-test][data-form="#id"] */
  function bindRuleTest() {
    document.querySelectorAll('button[data-rule-test]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var form = document.querySelector(btn.getAttribute('data-form') || '');
        var out = btn.parentNode.querySelector('[data-rule-test-result]') ||
          document.querySelector('[data-rule-test-result]');
        if (!form) return;
        var payload = {
          metric: (form.querySelector('[name="metric"]') || {}).value,
          op: (form.querySelector('[name="op"]') || {}).value,
          threshold: (form.querySelector('[name="threshold"]') || {}).value,
          window_min: (form.querySelector('[name="window_min"]') || {}).value
        };
        var label = btn.textContent;
        btn.disabled = true;
        btn.textContent = '回测中…';
        post('/alerts/rule/test', payload).then(function (res) {
          var msg;
          if (!res.ok) {
            msg = res.error || '回测失败';
          } else if (res.hits > 0) {
            msg = '命中 ' + res.hits + ' 次（' + (res.note || '') + '）' +
              (res.samples && res.samples[0] ? '，最近：' + res.samples[0] : '');
          } else {
            msg = '未命中（' + (res.note || '') + '）';
          }
          if (out) { out.textContent = msg; out.hidden = false; }
          else toast(msg, res.ok ? 'success' : 'error');
        }).catch(function (e) {
          if (out) { out.textContent = '回测失败：' + e.message; out.hidden = false; }
        }).then(function () {
          btn.disabled = false;
          btn.textContent = label;
        });
      });
    });
  }
})();
