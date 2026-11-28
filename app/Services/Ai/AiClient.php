<?php
declare(strict_types=1);

namespace App\Services\Ai;

use App\Core\Log;

/**
 * OpenAI 兼容协议的 Chat Completions 客户端。
 *
 * 支持 DeepSeek / 通义 / Kimi / 本地 vLLM 等一切「POST {base_url}/chat/completions」的服务。
 * 约定（docs/INTERFACES.md §3.2）：
 *  - 只走 POST {base_url}/chat/completions，头 Authorization: Bearer {key}
 *  - 超时默认 60s；网络错误 / 5xx / 429 重试 2 次，退避 1s、3s
 *  - 首次请求带 response_format={"type":"json_object"}；重试时去掉该参数（部分服务不支持）
 *  - 日志只记字符数、耗时、session_id、HTTP 状态，**绝不记录 api_key 与 prompt 全文**
 *
 * 本类只负责「一次可用调用」，不做业务降级；降级策略在 AiService / RuleSummary。
 */
final class AiClient
{
    /** 每次重试前的等待秒数：第 1 次重试等 1s，第 2 次重试等 3s */
    private const RETRY_DELAYS = [1, 3];

    /** 这些状态码重试没有意义（凭据或路径错误），直接结束 */
    private const NO_RETRY_STATUS = [401, 403];

    /** @var array<string,mixed> 规范化后的运行配置 */
    private array $cfg;

    /**
     * @param array $cfg 由 ai_config() 提供：provider/base_url/api_key/model/temperature/max_tokens/timeout/enabled
     */
    public function __construct(array $cfg)
    {
        $this->cfg = [
            'provider'    => (string) ($cfg['provider'] ?? 'openai_compatible'),
            'base_url'    => (string) ($cfg['base_url'] ?? ''),
            'api_key'     => (string) ($cfg['api_key'] ?? ''),
            'model'       => (string) ($cfg['model'] ?? 'deepseek-chat'),
            'temperature' => (float) ($cfg['temperature'] ?? 0.3),
            'max_tokens'  => (int) ($cfg['max_tokens'] ?? 1600),
            'timeout'     => max(1, (int) ($cfg['timeout'] ?? 60)),
            'enabled'     => (bool) ($cfg['enabled'] ?? true),
        ];
    }

    /** 是否具备真实调用能力：有 key 且未被关闭（兼容字符串 '0'/'false'） */
    public function available(): bool
    {
        if ($this->cfg['enabled'] === false) {
            return false;
        }
        return trim($this->cfg['api_key']) !== '' && $this->cfg['base_url'] !== '';
    }

    public function provider(): string
    {
        return $this->cfg['provider'];
    }

    public function model(): string
    {
        return $this->cfg['model'];
    }

    /** 拼出完整请求地址；若 base_url 已含 /chat/completions 则不重复拼接 */
    public function endpoint(): string
    {
        $base = rtrim(trim($this->cfg['base_url']), '/');
        if ($base === '') {
            return '';
        }
        if (substr($base, -17) === '/chat/completions') {
            return $base;
        }
        return $base . '/chat/completions';
    }

    /**
     * 发起一次对话补全。
     *
     * @param array $messages [['role'=>'system|user|assistant','content'=>'...'], ...]
     * @param array $opts     json(bool) 是否使用 JSON 模式；temperature/max_tokens/timeout 可覆盖；session_id 仅用于日志
     * @return array{ok:bool,content:string,error:string,tokens_in:int,tokens_out:int,latency_ms:int,raw:array}
     */
    public function chat(array $messages, array $opts = []): array
    {
        $t0 = microtime(true);
        $out = [
            'ok'         => false,
            'content'    => '',
            'error'      => '',
            'tokens_in'  => 0,
            'tokens_out' => 0,
            'latency_ms' => 0,
            'raw'        => [],
        ];

        $url = $this->endpoint();
        if (!$this->available()) {
            return $this->fail($out, $t0, '未能调用 AI：未配置 api_key 或 ai.enabled=false');
        }
        if (!function_exists('curl_init')) {
            return $this->fail($out, $t0, '未能调用 AI：PHP 未启用 curl 扩展');
        }
        if ($messages === []) {
            return $this->fail($out, $t0, '未能调用 AI：messages 为空');
        }

        $jsonMode  = array_key_exists('json', $opts) ? (bool) $opts['json'] : true;
        $sessionId = (int) ($opts['session_id'] ?? 0);
        $timeout   = isset($opts['timeout']) ? max(1, (int) $opts['timeout']) : $this->cfg['timeout'];
        $promptChars = 0;
        foreach ($messages as $m) {
            $promptChars += mb_strlen((string) ($m['content'] ?? ''));
        }

        $attempts   = count(self::RETRY_DELAYS) + 1;
        $lastError  = '';

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            // 第一次尝试带 JSON 模式；重试时去掉 response_format，兼容不支持该参数的服务
            $useJson = $jsonMode && $attempt === 1;
            $payload = [
                'model'       => $this->cfg['model'],
                'messages'    => $messages,
                'temperature' => isset($opts['temperature']) ? (float) $opts['temperature'] : $this->cfg['temperature'],
                'max_tokens'  => isset($opts['max_tokens']) ? (int) $opts['max_tokens'] : $this->cfg['max_tokens'],
                'stream'      => false,
            ];
            if ($useJson) {
                $payload['response_format'] = ['type' => 'json_object'];
            }

            $resp = $this->postJson($url, $payload, $timeout);
            $latency = (int) round((microtime(true) - $t0) * 1000);

            // 日志：只记规模与状态，不记 prompt / key
            Log::info('AI 请求', [
                'provider'     => $this->cfg['provider'],
                'model'        => $this->cfg['model'],
                'session_id'   => $sessionId,
                'attempt'      => $attempt,
                'json_mode'    => $useJson,
                'prompt_chars' => $promptChars,
                'http'         => $resp['status'],
                'latency_ms'   => $latency,
                'ok'           => $resp['ok'],
                'error'        => $resp['ok'] ? '' : $this->scrub($resp['error']),
            ]);

            if ($resp['ok']) {
                $decoded = $resp['json'];
                $content = self::extractContent($decoded);
                if ($content !== '') {
                    $usage = is_array($decoded['usage'] ?? null) ? $decoded['usage'] : [];
                    $out['ok']         = true;
                    $out['content']    = $content;
                    $out['tokens_in']  = (int) ($usage['prompt_tokens'] ?? 0);
                    $out['tokens_out'] = (int) ($usage['completion_tokens'] ?? 0);
                    $out['latency_ms'] = $latency;
                    $out['raw']        = $decoded;
                    return $out;
                }
                $lastError = 'AI 返回内容为空';
            } else {
                $lastError = $resp['error'];
                // 凭据错误重试无意义，直接结束
                if (in_array($resp['status'], self::NO_RETRY_STATUS, true)) {
                    break;
                }
            }

            // 退避等待（最后一次不等待）
            if ($attempt < $attempts) {
                sleep(self::RETRY_DELAYS[$attempt - 1]);
            }
        }

        return $this->fail($out, $t0, 'AI 调用失败（已重试 ' . (count(self::RETRY_DELAYS)) . ' 次）：' . $lastError);
    }

    /**
     * 发送 JSON 请求。
     *
     * @return array{ok:bool,status:int,body:string,json:array,error:string}
     */
    private function postJson(string $url, array $payload, int $timeout): array
    {
        $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($body === false) {
            return ['ok' => false, 'status' => 0, 'body' => '', 'json' => [], 'error' => '请求体 JSON 编码失败'];
        }

        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL            => $url,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_HTTPHEADER     => [
                'Content-Type: application/json; charset=utf-8',
                'Accept: application/json',
                'Authorization: Bearer ' . $this->cfg['api_key'],
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_CONNECTTIMEOUT => max(2, min(10, $timeout)),
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_ENCODING       => '',
            CURLOPT_USERAGENT      => 'LiveInsight/1.0 (+php-curl)',
        ]);

        $raw    = curl_exec($ch);
        $errno  = curl_errno($ch);
        $errMsg = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if ($errno !== 0 || $raw === false) {
            // 网络层错误：错误串里可能带 URL，脱敏后再向上抛
            return [
                'ok'     => false,
                'status' => $status,
                'body'   => '',
                'json'   => [],
                'error'  => '网络错误(code=' . $errno . ')：' . $this->scrub((string) $errMsg),
            ];
        }

        $decoded = json_decode((string) $raw, true);
        if (!is_array($decoded)) {
            return [
                'ok'     => false,
                'status' => $status,
                'body'   => (string) $raw,
                'json'   => [],
                'error'  => '返回内容不是合法 JSON（HTTP ' . $status . '）',
            ];
        }

        if ($status < 200 || $status >= 300) {
            $apiMsg = '';
            if (isset($decoded['error'])) {
                $apiMsg = is_array($decoded['error'])
                    ? (string) ($decoded['error']['message'] ?? json_encode($decoded['error'], JSON_UNESCAPED_UNICODE))
                    : (string) $decoded['error'];
            } elseif (isset($decoded['message'])) {
                $apiMsg = (string) $decoded['message'];
            }
            return [
                'ok'     => false,
                'status' => $status,
                'body'   => (string) $raw,
                'json'   => $decoded,
                'error'  => 'HTTP ' . $status . '：' . $this->scrub(mb_substr($apiMsg !== '' ? $apiMsg : '服务端返回错误', 0, 200)),
            ];
        }

        return ['ok' => true, 'status' => $status, 'body' => (string) $raw, 'json' => $decoded, 'error' => ''];
    }

    /** 从 OpenAI 兼容响应里取正文（兼容 message.content 与旧版 text） */
    private static function extractContent(array $decoded): string
    {
        $choice = $decoded['choices'][0] ?? null;
        if (!is_array($choice)) {
            return '';
        }
        $content = $choice['message']['content'] ?? ($choice['text'] ?? '');
        if (is_array($content)) {
            // 少数服务把 content 返回成分段数组
            $parts = [];
            foreach ($content as $seg) {
                $parts[] = is_array($seg) ? (string) ($seg['text'] ?? '') : (string) $seg;
            }
            $content = implode('', $parts);
        }
        return trim((string) $content);
    }

    /** 失败结果补全耗时后再返回，保证 latency_ms 一定有效 */
    private function fail(array $out, float $t0, string $error): array
    {
        $out['ok']         = false;
        $out['error']      = $this->scrub($error);
        $out['latency_ms'] = (int) round((microtime(true) - $t0) * 1000);
        Log::warn('AI 调用未成功', ['provider' => $this->cfg['provider'], 'error' => $out['error']]);
        return $out;
    }

    /** 脱敏：抹掉 key 片段、查询串与超长文本，避免日志泄露 */
    private function scrub(string $text): string
    {
        $key = trim($this->cfg['api_key']);
        if ($key !== '') {
            $text = str_replace($key, '***', $text);
        }
        $text = (string) preg_replace('/(sk-|Bearer\s+)[A-Za-z0-9._\-]{6,}/i', '$1***', $text);
        $text = (string) preg_replace('/\?[^\s]*/', '?***', $text);
        return mb_substr(trim($text), 0, 300);
    }
}
