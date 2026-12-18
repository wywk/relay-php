<?php

declare(strict_types=1);

/**
 * AI 客服服务入口（PHP 内置服务器路由脚本，也可作为 Nginx/PHP-FPM 的
 * front controller 改造参考）。
 *
 * 启动：
 *   php -S 127.0.0.1:8080 examples/support-service/server.php
 * 打开：
 *   http://127.0.0.1:8080/         聊天页面
 *   http://127.0.0.1:8080/api/health
 *
 * 路由：
 *   GET  /                      Web 聊天页（public/index.html）
 *   GET  /api/health            服务模式/模型/知识段落数/待审批数量
 *   POST /api/chat              JSON 对话 {session_id, message}
 *   POST /api/chat/stream       SSE 流式对话 {session_id, message}
 *   GET  /api/approvals         待审批列表（退款申请）
 *   POST /api/approvals/decide  审批决定 {run_id, call_id, decision: approve|reject, reason?}
 */

if (PHP_SAPI === 'cli' && ! isset($_SERVER['HTTP_HOST'])) {
    echo "启动 AI 客服服务（离线演示模式可直接运行）：\n";
    echo "  php -S 127.0.0.1:8080 examples/support-service/server.php\n";
    echo "然后打开 http://127.0.0.1:8080/\n";
    echo "接入真实模型：DEEPSEEK_API_KEY=sk-xxx php -S 127.0.0.1:8080 examples/support-service/server.php\n";
    exit(0);
}

require __DIR__.'/app.php';

use Relay\DTO\StreamDelta;

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
$path = is_string($path) && $path !== '' ? $path : '/';

$json = static function (array $data, int $status = 200): void {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
};

$readBody = static function (): array {
    $raw = (string) file_get_contents('php://input');
    if (trim($raw) === '') {
        return [];
    }
    $decoded = json_decode($raw, true);

    return is_array($decoded) ? $decoded : [];
};

$resolveSessionId = static function (array $body): string {
    if (isset($body['session_id']) && is_string($body['session_id']) && trim($body['session_id']) !== '') {
        return trim($body['session_id']);
    }
    $header = $_SERVER['HTTP_X_SESSION_ID'] ?? '';
    if (is_string($header) && trim($header) !== '') {
        return trim($header);
    }

    return 'web-'.bin2hex(random_bytes(6));
};

try {
    if ($method === 'GET' && ($path === '/' || $path === '/index.html')) {
        $html = @file_get_contents(__DIR__.'/public/index.html');
        if ($html === false) {
            $json(['error' => '聊天页面文件缺失'], 500);

            return true;
        }
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-cache');
        echo $html;

        return true;
    }

    if ($method === 'GET' && $path === '/api/health') {
        $json(support_service()->health());

        return true;
    }

    if ($method === 'GET' && $path === '/api/approvals') {
        $json(['pending' => support_service()->pendingApprovals()]);

        return true;
    }

    if ($method === 'POST' && $path === '/api/approvals/decide') {
        $body = $readBody();
        $result = support_service()->decide(
            (string) ($body['run_id'] ?? ''),
            (string) ($body['call_id'] ?? ''),
            (string) ($body['decision'] ?? ''),
            isset($body['reason']) && is_string($body['reason']) ? $body['reason'] : ''
        );
        $json($result);

        return true;
    }

    if ($method === 'POST' && $path === '/api/chat') {
        $body = $readBody();
        $sessionId = $resolveSessionId($body);
        $message = isset($body['message']) && is_string($body['message']) ? $body['message'] : '';
        $result = support_service()->chat($sessionId, $message, false);
        $json($result);

        return true;
    }

    if ($method === 'POST' && $path === '/api/chat/stream') {
        $body = $readBody();
        $sessionId = $resolveSessionId($body);
        $message = isset($body['message']) && is_string($body['message']) ? $body['message'] : '';
        if (trim($message) === '') {
            $json(['error' => '消息不能为空'], 400);

            return true;
        }

        // SSE 响应头：关闭所有缓冲，逐块推送。
        header('Content-Type: text/event-stream; charset=utf-8');
        header('Cache-Control: no-cache');
        header('Connection: keep-alive');
        header('X-Accel-Buffering: no');
        while (ob_get_level() > 0) {
            ob_end_flush();
        }
        ignore_user_abort(false);
        set_time_limit(0);

        $send = static function (string $event, array $data): void {
            echo 'event: '.$event."\n";
            echo 'data: '.json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n\n";
            if (ob_get_level() > 0) {
                @ob_flush();
            }
            flush();
        };

        echo ": connected\n\n";
        flush();
        $send('start', ['session_id' => $sessionId]);

        try {
            $result = support_service()->chat(
                $sessionId,
                $message,
                true,
                static function (StreamDelta $delta, int $turn) use ($send): void {
                    if ($delta->content !== null && $delta->content !== '' && ! connection_aborted()) {
                        $send('delta', ['text' => $delta->content, 'turn' => $turn]);
                    }
                }
            );

            if (($result['type'] ?? '') === 'awaiting_approval') {
                $send('approval_required', [
                    'session_id' => $result['session_id'] ?? $sessionId,
                    'approval' => $result['approval'] ?? null,
                    'tools' => $result['tools'] ?? [],
                ]);
            } else {
                $send('done', [
                    'session_id' => $result['session_id'] ?? $sessionId,
                    'answer' => $result['answer'] ?? '',
                    'sources' => $result['sources'] ?? [],
                    'tools' => $result['tools'] ?? [],
                ]);
            }
        } catch (\Throwable $e) {
            $send('error', ['message' => $e->getMessage()]);
        }

        echo "data: [DONE]\n\n";
        flush();

        return true;
    }

    $json(['error' => 'Not Found: '.$method.' '.$path], 404);

    return true;
} catch (\InvalidArgumentException $e) {
    $json(['error' => $e->getMessage()], 400);

    return true;
} catch (\Throwable $e) {
    $json(['error' => $e->getMessage()], 500);

    return true;
}
