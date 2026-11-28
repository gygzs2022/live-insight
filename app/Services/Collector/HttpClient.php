<?php
declare(strict_types=1);

namespace App\Services\Collector;

/**
 * 极简 HTTP 客户端（curl）：超时 20s、失败重试 2 次、跨调用限速。
 * 无外部依赖；仅用于官方开放平台 API（抖音/快手），不用于任何抓取行为。
 */
final class HttpClient
{
    /** 默认超时（秒），接口契约要求 20s */
    public const TIMEOUT = 20;

    /** 默认重试次数（不含首次） */
    public const RETRIES = 2;

    /** 上次请求结束的微秒时间戳（限速用） */
    private static float $lastAt = 0.0;

    /**
     * 发起请求，自动重试。
     *
     * @param string $method GET|POST|PUT
     * @param string $url    完整 URL
     * @param array  $opts   ['headers'=>[], 'json'=>array|null, 'form'=>array|null,
     *                        'timeout'=>int, 'retries'=>int, 'rate_limit_ms'=>int]
     * @return array{ok:bool,status:int,body:string,json:?array,error:string,attempts:int,elapsed_ms:int}
     */
    public static function request(string $method, string $url, array $opts = []): array
    {
        $method  = strtoupper($method) === 'POST' ? 'POST' : 'GET';
        $timeout = (int) ($opts['timeout'] ?? self::TIMEOUT);
        $retries = max(0, (int) ($opts['retries'] ?? self::RETRIES));
        $rateMs  = (int) ($opts['rate_limit_ms'] ?? 1200);
        $headers = (array) ($opts['headers'] ?? []);
        $payload = null;
        $contentType = '';

        // SSRF 防护：只允许白名单主机的 http/https 地址（管理员可在 config.collect.allowed_hosts 追加）
        $extraHosts = (array) ($opts['allowed_hosts'] ?? []);
        $blocked = self::assertSafeUrl($url, $extraHosts);
        if ($blocked !== null) {
            return [
                'ok' => false, 'status' => 0, 'body' => '', 'json' => null,
                'error' => $blocked, 'attempts' => 0, 'elapsed_ms' => 0,
            ];
        }

        if (isset($opts['json']) && is_array($opts['json'])) {
            $payload = (string) json_encode($opts['json'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $contentType = 'Content-Type: application/json';
        } elseif (isset($opts['form']) && is_array($opts['form'])) {
            $payload = http_build_query($opts['form']);
            $contentType = 'Content-Type: application/x-www-form-urlencoded';
        }
        if ($contentType !== '') {
            $headers[] = $contentType;
        }
        $headers[] = 'Accept: application/json';
        $headers[] = 'User-Agent: LiveInsight/1.0 (+official-open-platform-client)';

        $attempts = 0;
        $error = '';
        $lastStatus = 0;
        $body = '';
        $t0 = microtime(true);

        for ($i = 0; $i <= $retries; $i++) {
            $attempts = $i + 1;
            self::throttle($rateMs);

            $ch = curl_init();
            $curlOpts = [
                CURLOPT_URL            => $url,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => $timeout,
                CURLOPT_CONNECTTIMEOUT => min(10, $timeout),
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_HTTPHEADER     => $headers,
                CURLOPT_CUSTOMREQUEST  => $method,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
            ];
            if (defined('CURLOPT_PROTOCOLS')) {
                $curlOpts[CURLOPT_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
            }
            if (defined('CURLOPT_REDIR_PROTOCOLS')) {
                $curlOpts[CURLOPT_REDIR_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
            }
            curl_setopt_array($ch, $curlOpts);
            if ($payload !== null) {
                curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
            }
            $raw = curl_exec($ch);
            $errno = curl_errno($ch);
            $err = curl_error($ch);
            $lastStatus = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $tCost = (int) round((microtime(true) - $t0) * 1000);
            unset($ch);
            self::$lastAt = microtime(true);

            if ($errno === 0 && is_string($raw)) {
                $body = $raw;
                $decoded = json_decode($raw, true);
                // 2xx 视为成功；平台业务错误码交由采集器判断
                if ($lastStatus >= 200 && $lastStatus < 300) {
                    return [
                        'ok'         => true,
                        'status'     => $lastStatus,
                        'body'       => $raw,
                        'json'       => is_array($decoded) ? $decoded : null,
                        'error'      => '',
                        'attempts'   => $attempts,
                        'elapsed_ms' => $tCost,
                    ];
                }
                $error = 'HTTP ' . $lastStatus;
                // 4xx（除 429）不再重试：参数/凭据问题，重试无意义
                if ($lastStatus >= 400 && $lastStatus < 500 && $lastStatus !== 429) {
                    break;
                }
            } else {
                $error = '网络错误(' . $errno . ')：' . ($err ?: '请求失败');
            }

            if ($i < $retries) {
                usleep(500000 * ($i + 1)); // 0.5s / 1.0s 退避
            }
        }

        $decoded = json_decode($body, true);
        return [
            'ok'         => false,
            'status'     => $lastStatus,
            'body'       => $body,
            'json'       => is_array($decoded) ? $decoded : null,
            'error'      => $error !== '' ? $error : '请求失败',
            'attempts'   => $attempts,
            'elapsed_ms' => (int) round((microtime(true) - $t0) * 1000),
        ];
    }

    /** 简单限速：保证两次请求间隔不小于 rate_limit_ms */
    private static function throttle(int $rateMs): void
    {
        if ($rateMs <= 0 || self::$lastAt <= 0) {
            return;
        }
        $wait = ($rateMs / 1000) - (microtime(true) - self::$lastAt);
        if ($wait > 0) {
            usleep((int) ($wait * 1000000));
        }
    }

    /**
     * 校验目标 URL 是否允许访问。返回 null 表示允许，否则返回用户可读的原因。
     *
     * 规则：
     * - 只允许 http/https；
     * - 主机必须在内置白名单（抖音/快手开放平台）或 config.collect.allowed_hosts 或调用方显式传入；
     * - 主机解析出的 IP 不能是私网/回环/链路本地（除非测试模式 collect.allow_private_hosts=true）。
     */
    public static function assertSafeUrl(string $url, array $extraHosts = []): ?string
    {
        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return '接口地址格式不正确：需要形如 https://open.douyin.com/... 的完整地址';
        }
        $scheme = strtolower((string) $parts['scheme']);
        if (!in_array($scheme, ['http', 'https'], true)) {
            return '只允许 http/https 协议';
        }
        if (!empty($parts['user']) || !empty($parts['pass'])) {
            return '接口地址不允许携带账号口令';
        }
        $host = strtolower(rtrim((string) $parts['host'], '.'));
        $allow = array_merge(
            [
                'open.douyin.com', 'developer.open-douyin.com', 'open.kuaishou.com', 'openapi.kuaishou.com',
            'openapi-fxg.jinritemai.com', 'openapi.jinritemai.com',
            ],
            array_map('strval', (array) config('collect.allowed_hosts', [])),
            array_map('strval', $extraHosts)
        );
        $allow = array_values(array_unique(array_filter(array_map(static function ($h) {
            return strtolower(trim((string) $h));
        }, $allow))));
        if (!in_array($host, $allow, true)) {
            return '目标主机不在允许清单内（' . $host . '）；如需接入其它域名，请在'
                . ' app/config/config.php 的 collect.allowed_hosts 中追加';
        }
        if (!empty(config('collect.allow_private_hosts'))) {
            return null;
        }
        $ips = [];
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $ips[] = $host;
        } else {
            $resolved = @gethostbynamel($host);
            if (is_array($resolved)) {
                $ips = $resolved;
            }
        }
        foreach ($ips as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                return '目标主机解析到内网地址，已阻止（防止 SSRF）';
            }
        }
        return null;
    }
}
