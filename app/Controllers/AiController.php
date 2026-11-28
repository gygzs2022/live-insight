<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Db;
use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Services\Ai\AiService;

final class AiController
{
    public function page(array $params): void
    {
        // AI 对话记录可能包含运营的内部判断，只读观察者不应看到全部会话
        Auth::requirePerm('ai');
        $id = (int) ($params['id'] ?? 0);
        $session = Db::one(
            'SELECT s.*, r.platform, r.room_name, r.anchor_name FROM live_session s
             JOIN live_room r ON r.id = s.room_id WHERE s.id = ? AND s.deleted_at IS NULL', [$id]
        );
        if (!$session) {
            abort(404, '场次不存在');
            return;
        }

        $summaries = Db::all('SELECT * FROM ai_summary WHERE session_id = ? ORDER BY id DESC LIMIT 8', [$id]);
        $latest = $summaries[0] ?? null;

        $convId = (string) Db::value(
            'SELECT conversation_id FROM ai_message WHERE session_id = ? ORDER BY id DESC LIMIT 1', [$id], ''
        );
        $messages = [];
        if ($convId !== '') {
            $messages = Db::all(
                'SELECT role, content, created_at FROM ai_message WHERE conversation_id = ? ORDER BY id ASC LIMIT 30',
                [$convId]
            );
        }

        $cfg = ai_config();
        $aiReady = !empty($cfg['api_key']) && !empty($cfg['enabled']);

        View::render('ai/show', [
            'title' => 'AI 直播复盘',
            'crumb' => platform_label((string) $session['platform']) . ' · ' . $session['room_name'] . ' · ' . fmt_dt((string) $session['started_at'], 'm-d H:i'),
            'session' => $session,
            'latest' => $latest,
            'latestJson' => $latest ? (json_decode((string) $latest['content_json'], true) ?: null) : null,
            'summaries' => array_slice($summaries, 1),
            'convId' => $convId,
            'messages' => $messages,
            'aiReady' => $aiReady,
            'aiModel' => ($cfg['provider'] ?? 'openai_compatible') . ' · ' . ($cfg['model'] ?? ''),
            'latency' => $latest ? (int) $latest['latency_ms'] : 0,
        ]);
    }

    /** POST /sessions/{id}/ai/summary */
    public function summary(array $params): void
    {
        Auth::requirePerm('ai');
        $id = (int) ($params['id'] ?? 0);
        if ($id <= 0 || !Db::one('SELECT id FROM live_session WHERE id = ?', [$id])) {
            Response::json(['ok' => false, 'error' => '场次不存在'], 404);
            return;
        }
        $body = Request::json();
        if (!is_array($body)) {
            $body = [];
        }
        $style = (string) ($body['style'] ?? Request::input('style', 'standard'));
        if (!in_array($style, ['standard', 'brief', 'deep'], true)) {
            $style = 'standard';
        }
        $force = (bool) ($body['force'] ?? Request::input('force', false));
        try {
            $res = AiService::summarize($id, $style, $force, Auth::id());
        } catch (\Throwable $e) {
            \App\Core\Log::error('ai summary failed: ' . $e->getMessage(), ['session' => $id]);
            Response::json(['ok' => false, 'error' => '生成失败：' . $e->getMessage()], 500);
            return;
        }
        Response::json([
            'ok' => ($res['status'] ?? 'failed') === 'done',
            'id' => $res['id'] ?? 0,
            'text' => $res['text'] ?? '',
            'json' => $res['json'] ?? [],
            'provider' => $res['provider'] ?? 'offline',
            'model' => $res['model'] ?? '',
            'offline' => (bool) ($res['offline'] ?? false),
            'cached' => (bool) ($res['cached'] ?? false),
            'tokens_in' => (int) ($res['tokens_in'] ?? 0),
            'tokens_out' => (int) ($res['tokens_out'] ?? 0),
            'latency_ms' => (int) ($res['latency_ms'] ?? 0),
            'error' => $res['error'] ?? '',
        ]);
    }

    /** POST /sessions/{id}/ai/chat */
    public function chat(array $params): void
    {
        Auth::requirePerm('ai');
        $id = (int) ($params['id'] ?? 0);
        $payload = Request::json();
        if (!is_array($payload)) {
            $payload = [];
        }
        $question = trim((string) ($payload['question'] ?? Request::input('question', '')));
        $convId = (string) ($payload['conversation_id'] ?? Request::input('conversation_id', ''));
        if ($question === '') {
            Response::json(['ok' => false, 'error' => '请输入问题'], 400);
            return;
        }
        if (mb_strlen($question) > 500) {
            Response::json(['ok' => false, 'error' => '问题过长（≤500 字）'], 400);
            return;
        }
        try {
            $res = AiService::chat($id, $question, $convId, Auth::id());
        } catch (\Throwable $e) {
            \App\Core\Log::error('ai chat failed: ' . $e->getMessage(), ['session' => $id]);
            Response::json(['ok' => false, 'error' => '分析失败：' . $e->getMessage()], 500);
            return;
        }
        Response::json([
            'ok' => (bool) ($res['ok'] ?? false),
            'answer' => $res['answer'] ?? '',
            'conversation_id' => $res['conversation_id'] ?? $convId,
            'provider' => $res['provider'] ?? 'offline',
            'model' => $res['model'] ?? '',
            'offline' => (bool) ($res['offline'] ?? false),
            'tokens_in' => (int) ($res['tokens_in'] ?? 0),
            'tokens_out' => (int) ($res['tokens_out'] ?? 0),
            'error' => $res['error'] ?? '',
        ]);
    }

    /** POST /sessions/{id}/ai/anomalies */
    public function anomalies(array $params): void
    {
        Auth::requirePerm('ai');
        $id = (int) ($params['id'] ?? 0);
        try {
            $res = AiService::explainAnomalies($id, 0, Auth::id());
        } catch (\Throwable $e) {
            Response::json(['ok' => false, 'error' => $e->getMessage()], 500);
            return;
        }
        Response::json([
            'ok' => (bool) ($res['ok'] ?? false),
            'text' => $res['text'] ?? '',
            'items' => $res['items'] ?? [],
            'provider' => $res['provider'] ?? 'offline',
        ]);
    }
}
