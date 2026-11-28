<?php
/**
 * 配置样例。
 *
 * 推荐做法：直接运行 `php bin/install.php`，脚本会询问数据库信息并自动生成本文件
 * （随机 secret_key、debug=false）。手工复制时请务必修改 secret_key。
 */
return [
    'app' => [
        'name'           => '直播间访客行为挖掘与趋势研判系统',
        'short_name'     => '直播研判',
        'base_url'       => '',          // 留空自动识别，例如 https://live.example.com
        'debug'          => false,       // 生产必须 false；仅 127.0.0.1 访问时才会生效
        'timezone'       => 'Asia/Shanghai',
        'locale'         => 'zh_CN',
        'retention_days' => 365,         // 数据保留天数（合规用）
        'page_size'      => 20,
    ],
    'db' => [
        'host'      => '127.0.0.1',
        'port'      => 3306,             // MySQL 默认端口；实际端口以你的实例为准
        'database'  => 'live_insight',
        'username'  => 'live_insight',   // 建议专用账号，不要用 root
        'password'  => '',
        'charset'   => 'utf8mb4',
        'collation' => 'utf8mb4_general_ci',
    ],
    'security' => [
        // 用于加密存储 API Key / 平台凭据（AES-256-GCM）。安装时随机生成，请勿泄露。
        'secret_key'       => 'CHANGE-ME-RANDOM-32-BYTES',
        // API 令牌哈希的 pepper；留空时回退使用 secret_key
        'token_pepper'     => '',
        'session_name'     => 'live_insight_sid',
        'idle_timeout'     => 7200,      // 会话空闲超时（秒），0 表示不限制
        // 反向代理场景：配置代理 IP 后才会采信 X-Forwarded-Proto/For
        'trusted_proxies'  => [],
        'force_https'      => false,     // 明确走 HTTPS 时置 true（Cookie Secure + HSTS）
        'login_max_per_user' => 10,      // 同一账号 15 分钟内的失败上限
        'login_max_per_ip'   => 20,      // 同一 IP 15 分钟内的失败上限
        'login_window_min'   => 15,
    ],
    'ai' => [
        // 默认走 OpenAI 兼容协议（DeepSeek / 通义 / Kimi / 本地 vLLM 均可）
        'provider'    => 'openai_compatible',
        'base_url'    => 'https://api.deepseek.com/v1',
        'api_key'     => '',
        'model'       => 'deepseek-chat',
        'temperature' => 0.3,
        'max_tokens'  => 1600,
        'timeout'     => 60,
        'enabled'     => true,
    ],
    'collect' => [
        // 「官方接口」通道允许访问的主机白名单；留空表示使用内置默认白名单
        'allowed_hosts' => [
        'open.douyin.com', 'developer.open-douyin.com', 'open.kuaishou.com', 'openapi.kuaishou.com',
        // 抖店开放平台（订单/成交归因通道）
        'openapi-fxg.jinritemai.com', 'openapi.jinritemai.com',
    ],
        'agent_token'   => '',
        'rate_limit_ms' => 1200,
        // 模拟数据通道是否出现在界面（默认关闭：生产系统只接受官方接口 / 授权导出 / CSV / 手工录入）
        'mock_enabled'  => false,
        // 抖店订单归因通道是否启用（需要 app_key/app_secret/shop_id；不填凭据不会产生任何数据）
        'shop_enabled'  => true,
    ],
];
