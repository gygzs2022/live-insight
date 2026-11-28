/* ==========================================================================
   Charts — 零依赖 SVG 图表（折线/面积、柱状、漏斗、热力图、环形、迷你图）
   用法：Charts.line(el, {series:[{name,color,data:[..]}] , labels:[..]})
   ========================================================================== */
(function (global) {
  'use strict';

  /* 颜色全部从 CSS 变量取，切主题时重绘即可（浅色/深色各一套） */
  function css(name, fallback) {
    var v = getComputedStyle(document.documentElement).getPropertyValue(name);
    v = (v || '').trim();
    return v || fallback;
  }
  function pal() {
    return [
      css('--ch-s1', '#2f5cf6'),
      css('--ch-s3', '#7c5cf5'),
      css('--ch-s2', '#0aa2c0'),
      css('--ch-s4', '#0f9d6e'),
      css('--ch-s5', '#e08a00'),
      css('--ch-s6', '#d92d3a'),
      css('--info', '#2563eb'),
      '#e879f9'
    ];
  }
  var PALETTE = ['#2f5cf6', '#7c5cf5', '#0aa2c0', '#0f9d6e', '#e08a00', '#d92d3a', '#2563eb', '#e879f9'];

  function gridColor() { return css('--ch-grid', '#eef1f6'); }
  function axisColor() { return css('--ch-axis', '#98a3b5'); }
  function textColor() { return css('--ch-text', '#182131'); }
  function dimColor() { return css('--ch-dim', '#7b8698'); }
  function hoverColor() { return css('--ch-hover', '#c8d2e2'); }
  function hexToRgb(hex) {
    var h = (hex || '').trim();
    var m = h.match(/^#([0-9a-f]{6})$/i);
    if (!m) return '47,92,246';
    var n = parseInt(m[1], 16);
    return [(n >> 16) & 255, (n >> 8) & 255, n & 255].join(',');
  }

  function el(tag, attrs, children) {
    var ns = 'http://www.w3.org/2000/svg';
    var node = document.createElementNS(ns, tag);
    if (attrs) for (var k in attrs) if (attrs[k] !== undefined && attrs[k] !== null) node.setAttribute(k, attrs[k]);
    if (children) (Array.isArray(children) ? children : [children]).forEach(function (c) {
      if (c) node.appendChild(typeof c === 'string' ? document.createTextNode(c) : c);
    });
    return node;
  }

  function svgRoot(container, w, h) {
    container.innerHTML = '';
    var svg = el('svg', { viewBox: '0 0 ' + w + ' ' + h, preserveAspectRatio: 'none', width: '100%', height: '100%' });
    container.appendChild(svg);
    return svg;
  }

  function niceMax(v) {
    if (!isFinite(v) || v <= 0) return 10;
    var exp = Math.pow(10, Math.floor(Math.log10(v)));
    var f = v / exp;
    var nice = f <= 1 ? 1 : f <= 2 ? 2 : f <= 2.5 ? 2.5 : f <= 5 ? 5 : 10;
    return nice * exp;
  }

  function fmt(v) {
    if (v === null || v === undefined || isNaN(v)) return '—';
    var a = Math.abs(v);
    if (a >= 1e8) return (v / 1e8).toFixed(1) + '亿';
    if (a >= 1e4) return (v / 1e4).toFixed(a >= 1e6 ? 0 : 1) + '万';
    if (a >= 1000) return v.toFixed(0).replace(/\B(?=(\d{3})+(?!\d))/g, ',');
    return (Math.round(v * 100) / 100).toString();
  }

  function path(points, smooth) {
    if (!points.length) return '';
    if (!smooth) return points.map(function (p, i) { return (i ? 'L' : 'M') + p[0].toFixed(2) + ',' + p[1].toFixed(2); }).join(' ') ;
    var d = 'M' + points[0][0] + ',' + points[0][1];
    for (var i = 0; i < points.length - 1; i++) {
      var p0 = points[i], p1 = points[i + 1];
      var cx = (p0[0] + p1[0]) / 2;
      d += ' C' + cx + ',' + p0[1] + ' ' + cx + ',' + p1[1] + ' ' + p1[0] + ',' + p1[1];
    }
    return d;
  }

  function tooltip(container) {
    var tip = document.createElement('div');
    tip.className = 'chart-tip';
    container.appendChild(tip);
    return tip;
  }

  var Charts = {};

  /* -------- 折线 / 面积图 -------- */
  Charts.line = function (container, opt) {
    opt = opt || {};
    var labels = opt.labels || [];
    var series = (opt.series || []).map(function (s, i) {
      return { name: s.name || ('系列' + (i + 1)), color: s.color || pal()[i % pal().length], data: s.data || [], dashed: !!s.dashed, area: s.area !== false && opt.area !== false };
    });
    if (!container) return;
    container.style.position = 'relative';
    var W = opt.width || 900, H = opt.height || 260;
    var padL = opt.padL || 46, padR = 14, padT = 16, padB = 26;
    var svg = svgRoot(container, W, H);
    var iw = W - padL - padR, ih = H - padT - padB;

    var maxV = 0, minV = 0;
    series.forEach(function (s) { s.data.forEach(function (v) { if (isFinite(v)) { maxV = Math.max(maxV, v); minV = Math.min(minV, v); } }); });
    if (opt.maxValue) maxV = Math.max(maxV, opt.maxValue);
    minV = opt.minValue !== undefined ? opt.minValue : Math.min(0, minV);
    maxV = niceMax(maxV * 1.08 || 10);
    if (maxV === minV) maxV = minV + 1;

    var n = Math.max(labels.length, Math.max.apply(null, series.map(function (s) { return s.data.length; })) || 1);
    function X(i) { return padL + (n === 1 ? iw / 2 : (iw * i) / (n - 1)); }
    function Y(v) { return padT + ih - ((v - minV) / (maxV - minV)) * ih; }

    // 网格 + 轴
    for (var g = 0; g <= 4; g++) {
      var gy = padT + (ih * g) / 4;
      var val = maxV - ((maxV - minV) * g) / 4;
      svg.appendChild(el('line', { x1: padL, y1: gy, x2: W - padR, y2: gy, stroke: gridColor(), 'stroke-width': 1 }));
      svg.appendChild(el('text', { x: padL - 8, y: gy + 4, fill: axisColor(), 'font-size': 10, 'text-anchor': 'end' }, fmt(val)));
    }
    var step = Math.max(1, Math.ceil(n / 8));
    labels.forEach(function (lb, i) {
      if (i % step !== 0 && i !== n - 1) return;
      svg.appendChild(el('text', { x: X(i), y: H - 8, fill: axisColor(), 'font-size': 10, 'text-anchor': 'middle' }, String(lb)));
    });

    // 只有一个横坐标（如仅 1 场）：线无法成趋势，改画「单值点 + 数值标签」，避免整块空白
    if (n === 1) {
      series.forEach(function (s) {
        s.data.forEach(function (v) {
          if (v === null || v === undefined || !isFinite(v)) return;
          var y = Y(v);
          svg.appendChild(el('line', { x1: padL, y1: y, x2: W - padR, y2: y, stroke: s.color, 'stroke-width': 1, 'stroke-dasharray': '4 4', opacity: .45 }));
          svg.appendChild(el('circle', { cx: X(0), cy: y, r: 9, fill: s.color, opacity: .14 }));
          svg.appendChild(el('circle', { cx: X(0), cy: y, r: 4, fill: s.color }));
          svg.appendChild(el('text', { x: X(0) + 14, y: y - 8, fill: textColor(), 'font-size': 11.5, 'font-weight': 600 }, s.name + ' ' + fmt(v)));
        });
      });
    }

    // 面积与线
    series.forEach(function (s) {
      var pts = [];
      s.data.forEach(function (v, i) { if (v === null || v === undefined || !isFinite(v)) return; pts.push([X(i), Y(v)]); });
      if (opt.smooth !== false && pts.length > 2) {
        // 平滑：用相邻平均点做贝塞尔，保留原点的 hover 位置
      }
      if (s.area && !s.dashed && pts.length > 1) {
        var gid = 'grad' + Math.random().toString(36).slice(2, 8);
        var defs = el('defs', {}, el('linearGradient', { id: gid, x1: 0, y1: 0, x2: 0, y2: 1 },
          [el('stop', { offset: '0%', 'stop-color': s.color, 'stop-opacity': .28 }),
           el('stop', { offset: '100%', 'stop-color': s.color, 'stop-opacity': 0 })]));
        svg.appendChild(defs);
        svg.appendChild(el('path', {
          d: path(pts, false) + ' L' + pts[pts.length - 1][0] + ',' + (padT + ih) + ' L' + pts[0][0] + ',' + (padT + ih) + ' Z',
          fill: 'url(#' + gid + ')', stroke: 'none'
        }));
      }
      svg.appendChild(el('path', { d: path(pts, false), fill: 'none', stroke: s.color, 'stroke-width': s.dashed ? 1.6 : 2.2, 'stroke-linejoin': 'round', 'stroke-linecap': 'round', 'stroke-dasharray': s.dashed ? '5 4' : null, opacity: .95 }));
    });

    // 异常标记（垂直线 + 点）
    (opt.markers || []).forEach(function (m) {
      var x = X(m.index);
      var mc = m.color || css('--ch-s6', '#d92d3a');
      svg.appendChild(el('line', { x1: x, y1: padT, x2: x, y2: padT + ih, stroke: mc, 'stroke-width': 1, 'stroke-dasharray': '3 3', opacity: .55 }));
      if (m.value !== undefined) svg.appendChild(el('circle', { cx: x, cy: Y(m.value), r: 3.4, fill: mc }));
    });

    // hover 层
    var hover = el('line', { x1: 0, y1: padT, x2: 0, y2: padT + ih, stroke: hoverColor(), 'stroke-width': 1, opacity: 0 });
    svg.appendChild(hover);
    var tip = tooltip(container);
    var overlay = el('rect', { x: padL, y: padT, width: iw, height: ih, fill: 'transparent' });
    overlay.style.cursor = 'crosshair';
    overlay.addEventListener('mousemove', function (ev) {
      var rect = container.getBoundingClientRect();
      var ratio = (ev.clientX - rect.left) / rect.width;
      var idx = Math.round(((ratio * W) - padL) / (iw / (n - 1 || 1)));
      idx = Math.max(0, Math.min(n - 1, idx));
      var x = X(idx);
      hover.setAttribute('x1', x); hover.setAttribute('x2', x); hover.setAttribute('opacity', .7);
      var rows = series.map(function (s) {
        var v = s.data[idx];
        return '<div class="tr"><i style="width:7px;height:7px;border-radius:2px;background:' + s.color + ';display:inline-block"></i>' +
          s.name + ' <b>' + fmt(v) + '</b></div>';
      }).join('');
      tip.innerHTML = '<div class="tt">' + (labels[idx] !== undefined ? labels[idx] : ('#' + idx)) + '</div>' + rows;
      tip.style.left = (x / W * 100) + '%';
      tip.style.top = '24px';
      tip.style.opacity = 1;
    });
    overlay.addEventListener('mouseleave', function () { tip.style.opacity = 0; hover.setAttribute('opacity', 0); });
    svg.appendChild(overlay);
  };

  /* -------- 柱状图 -------- */
  Charts.bars = function (container, opt) {
    opt = opt || {};
    var labels = opt.labels || [];
    var values = opt.values || [];
    var colors = opt.colors || null;
    var W = opt.width || 900, H = opt.height || 240;
    var padL = 46, padR = 12, padT = 14, padB = 28;
    var svg = svgRoot(container, W, H);
    var iw = W - padL - padR, ih = H - padT - padB;
    var maxV = niceMax(Math.max.apply(null, values.concat([1])) * 1.12);
    var n = values.length || 1;
    var bw = Math.min(46, (iw / n) * 0.62);
    for (var g = 0; g <= 4; g++) {
      var gy = padT + (ih * g) / 4;
      svg.appendChild(el('line', { x1: padL, y1: gy, x2: W - padR, y2: gy, stroke: gridColor() }));
      svg.appendChild(el('text', { x: padL - 8, y: gy + 4, fill: axisColor(), 'font-size': 10, 'text-anchor': 'end' }, fmt(maxV - (maxV * g) / 4)));
    }
    values.forEach(function (v, i) {
      var x = padL + (iw * (i + 0.5)) / n - bw / 2;
      var h = Math.max(1, (Math.max(0, v) / maxV) * ih);
      var y = padT + ih - h;
      var c = colors ? colors[i] : (opt.color || css('--ch-s1', '#2f5cf6'));
      svg.appendChild(el('rect', { x: x, y: y, width: bw, height: h, rx: 4, fill: c, opacity: .9 }));
      svg.appendChild(el('title', {}, labels[i] + '：' + fmt(v)));
      if (labels[i] !== undefined && n <= 14) {
        svg.appendChild(el('text', { x: x + bw / 2, y: H - 9, fill: axisColor(), 'font-size': 10, 'text-anchor': 'middle' }, String(labels[i])));
      }
    });
  };

  /* -------- 漏斗 -------- */
  Charts.funnel = function (container, opt) {
    opt = opt || {};
    var steps = opt.steps || [];
    var W = opt.width || 620, H = opt.height || 260;
    var svg = svgRoot(container, W, H);
    var n = steps.length || 1;
    var rowH = Math.min(46, (H - 10) / n);
    var maxW = W - 190;
    var top = (H - rowH * n) / 2;
    steps.forEach(function (s, i) {
      var ratio = s.value / (steps[0].value || 1);
      var w = Math.max(6, maxW * ratio);
      var y = top + i * rowH;
      var c = pal()[i % pal().length];
      var x = 150;
      var barFill = c;
      svg.appendChild(el('rect', { x: x, y: y + 4, width: w, height: rowH - 8, rx: 6, fill: barFill, opacity: .18 }));
      svg.appendChild(el('rect', { x: x, y: y + 4, width: 3, height: rowH - 8, rx: 2, fill: barFill, opacity: .9 }));
      svg.appendChild(el('text', { x: 140, y: y + rowH / 2 + 4, fill: dimColor(), 'font-size': 12, 'text-anchor': 'end' }, s.name));
      svg.appendChild(el('text', { x: x + 10, y: y + rowH / 2 + 4, fill: textColor(), 'font-size': 12.5, 'font-weight': 600 }, fmt(s.value) + (s.label ? '  ' + s.label : '')));
      if (i > 0) {
        var rate = (s.value / (steps[i - 1].value || 1)) * 100;
        svg.appendChild(el('text', { x: x + w + 12, y: y + rowH / 2 + 4, fill: rate < 30 ? css('--bad', '#d92d3a') : css('--good', '#0f9d6e'), 'font-size': 11 }, rate.toFixed(1) + '%'));
      }
    });
  };

  /* -------- 热力图 -------- */
  Charts.heatmap = function (container, opt) {
    opt = opt || {};
    var labels = opt.labels || [], matrix = opt.matrix || [];
    var W = opt.width || 520, H = opt.height || 420;
    var svg = svgRoot(container, W, H);
    var n = labels.length || 1;
    var padL = 86, padT = 74, padR = 8, padB = 8;
    var cw = (W - padL - padR) / n, ch = (H - padT - padB) / n;
    labels.forEach(function (lb, i) {
      svg.appendChild(el('text', { x: padL + cw * (i + 0.5), y: padT - 8, fill: axisColor(), 'font-size': 10.5, 'text-anchor': 'start', transform: 'rotate(-38 ' + (padL + cw * (i + 0.5)) + ' ' + (padT - 8) + ')' }, lb));
      svg.appendChild(el('text', { x: padL - 8, y: padT + ch * (i + 0.5) + 4, fill: axisColor(), 'font-size': 10.5, 'text-anchor': 'end' }, lb));
    });
    var posRgb = hexToRgb(css('--ch-s1', '#2f5cf6'));
    var negRgb = hexToRgb(css('--ch-s6', '#d92d3a'));
    matrix.forEach(function (row, r) {
      (row || []).forEach(function (v, c) {
        var a = Math.min(1, Math.abs(v));
        var color = v >= 0 ? posRgb : negRgb;
        svg.appendChild(el('rect', {
          x: padL + cw * c + 1, y: padT + ch * r + 1, width: cw - 2, height: ch - 2, rx: 3,
          fill: 'rgba(' + color + ',' + (0.08 + a * 0.82).toFixed(2) + ')'
        }, el('title', {}, labels[r] + ' × ' + labels[c] + '：' + v.toFixed(2))));
        if (cw > 42) svg.appendChild(el('text', { x: padL + cw * (c + 0.5), y: padT + ch * (r + 0.5) + 3.5, fill: a > .5 ? '#fff' : textColor(), 'font-size': 10, 'text-anchor': 'middle' }, v.toFixed(2)));
      });
    });
  };

  /* -------- 环形图 -------- */
  Charts.donut = function (container, opt) {
    opt = opt || {};
    var items = opt.items || [];
    var W = opt.width || 220, H = opt.height || 220;
    var svg = svgRoot(container, W, H);
    var cx = W / 2, cy = H / 2, r = Math.min(W, H) / 2 - 12, sw = 16;
    var total = items.reduce(function (s, i) { return s + i.value; }, 0) || 1;
    var start = -Math.PI / 2;
    // 单一项时弧线起点与终点重合，A 命令画不出来 —— 直接用圆
    var drawable = items.filter(function (it) { return (it.value || 0) > 0; });
    if (drawable.length <= 1) {
      var only = drawable[0];
      svg.appendChild(el('circle', {
        cx: cx, cy: cy, r: r, fill: 'none', 'stroke-width': sw,
        stroke: (only && only.color) || pal()[0]
      }, only ? el('title', {}, only.name + '：' + fmt(only.value)) : null));
    } else {
      items.forEach(function (it, i) {
        var ang = (it.value / total) * Math.PI * 2;
        var x1 = cx + r * Math.cos(start), y1 = cy + r * Math.sin(start);
        var x2 = cx + r * Math.cos(start + ang), y2 = cy + r * Math.sin(start + ang);
        var large = ang > Math.PI ? 1 : 0;
        svg.appendChild(el('path', {
          d: 'M' + x1 + ',' + y1 + ' A' + r + ',' + r + ' 0 ' + large + ' 1 ' + x2 + ',' + y2,
          fill: 'none', stroke: it.color || pal()[i % pal().length], 'stroke-width': sw, 'stroke-linecap': 'butt'
        }, el('title', {}, it.name + '：' + fmt(it.value))));
        start += ang;
      });
    }
    svg.appendChild(el('text', { x: cx, y: cy - 2, fill: textColor(), 'font-size': 19, 'font-weight': 700, 'text-anchor': 'middle' }, opt.center || fmt(total)));
    svg.appendChild(el('text', { x: cx, y: cy + 16, fill: dimColor(), 'font-size': 10.5, 'text-anchor': 'middle' }, opt.centerLabel || '合计'));
  };

  /* -------- 迷你趋势 -------- */
  Charts.spark = function (container, data, color) {
    var W = 120, H = 32;
    var svg = svgRoot(container, W, H);
    var max = Math.max.apply(null, data.concat([1])), min = Math.min.apply(null, data.concat([0]));
    var pts = data.map(function (v, i) {
      return [(W * i) / Math.max(1, data.length - 1), H - 3 - ((v - min) / ((max - min) || 1)) * (H - 8)];
    });
    svg.appendChild(el('path', { d: path(pts, false), fill: 'none', stroke: color || css('--ch-s1', '#2f5cf6'), 'stroke-width': 1.8, 'stroke-linecap': 'round' }));
  };

  global.Charts = Charts;
  global.ChartFmt = fmt;
})(window);
