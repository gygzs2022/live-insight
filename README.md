# 直播访客行为挖掘与趋势研判系统（Live Insight）

一套 **PHP + MySQL** 的直播复盘系统：把抖音 / 快手 / 抖店后台导出的场次数据变成
「能直接进复盘会」的结构化结论——峰值与掉人点、转化漏斗、时段价值分层、下一场预判，
以及一份可追问的 AI 直播总结。

> 仓库自带的演示数据里，品牌、直播间 ID、主播昵称均为示例占位。

## 它解决什么问题

直播结束后 10 分钟，运营需要回答三个问题：这场好在哪、掉在哪、下一场怎么办。
平台后台给的是流水账和 T+1 的场次汇总，本系统负责把这些数据变成可复盘的结论，并把
「口径」写进代码与页面，避免同名指标两个数。

## 核心能力

| 模块 | 说明 |
|---|---|
| 数据接入 | CSV / Excel（抖音「整场数据下载」多表报表）/ 页面复制粘贴 / 抖音·快手开放平台接口 / 抖店订单归因 |
| 数据清洗 | 缺失补零、异常裁剪、质量分（0–100）与数据等级 A/B/C |
| 行为挖掘 | 分钟级异常检测（z 分数）、峰谷识别、时段价值分层、转化漏斗、指标相关性、聚类 |
| 趋势研判 | 同直播间历史回归（R² / MAPE）与下一场在线人数预测，含降级提示 |
| AI 复盘 | OpenAI 兼容接口；不配 Key 时用离线规则引擎生成同结构总结；支持追问与异常解读 |
| 告警 | 规则引擎（断崖下跌 / 低于阈值）、去重、批量确认、规则回测 |
| 报告 | 单场可打印 HTML（A4 分页）、周期报告、CSV 导出、导出审计 |
| 平台化 | 5 角色 RBAC、用户与口令自助管理、API Token（scope + 过期）、审计日志、安装向导 |

## 技术栈

- PHP 8.1+（无框架、无 Composer 依赖），PDO/MySQL 5.7+（8.0 亦可）
- 前端原生 JS + 手写 SVG 图表（零依赖），CSS 变量双主题（浅色 / 深色）
- 安全基线：AES-256-GCM 凭据加密、CSRF、登录限流、CSP/XFO/nosniff、SSRF 白名单、审计

## 快速开始

```bash
# 1) 建库并初始化（命令行方式）
php bin/install.php --db-host=127.0.0.1 --db-port=3306 --db-name=live_insight --db-user=root --db-pass=***

# 或者：浏览器打开 /install.php 走四步向导（装完自动删除安装脚本）
```

```bash
# 2) 启动
php -S 127.0.0.1:8080 -t public
# 生产环境请把站点根目录指向 public/，并参考 deploy/nginx.conf.sample
```

详见 `docs/INSTALL.md`（安装）、`docs/README.md`（功能与验收对照）、`docs/API.md`（REST API）、
`docs/SECURITY.md`（安全基线）、`docs/DATA-SOURCES.md`（四条合规取数通道）。

## 合规说明

本系统**不做网页抓取**：只接平台官方接口、后台导出的文件、以及用户手工复制粘贴的表格，
不采集用户级个人信息、不绕过平台鉴权。取数通道的边界与风险在 `docs/DATA-SOURCES.md` 里逐条写清。

## 测试

```bash
php tests/analytics_test.php     # 309 断言
php tests/collector_test.php     # 198 断言
php tests/xlsx_test.php          # 33 断言
php tests/shop_test.php          # 45 断言
php tests/ai_test.php            # 70 断言
php tools/install_web_test.php   # 26 断言（需先起一个未安装的副本）
```

## 许可

MIT，见 `LICENSE`。
