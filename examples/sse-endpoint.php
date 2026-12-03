<?php

declare(strict_types=1);

/**
 * 把模型流式输出推给浏览器（Server-Sent Events 端点）。
 *
 * 启动（PHP 内置服务器即可，无需 Nginx）：
 *   php -S localhost:8080 examples/sse-endpoint.php
 *
 * 试一下：
 *   curl -N "http://localhost:8080/?q=用三句话介绍PHP"
 * 或浏览器打开 http://localhost:8080/?q=你好
 *
 * 前端接收（EventSource 或 fetch 流）：
 *   const es = new EventSource('/?q=你好');
 *   es.onmessage = (e) => { if (e.data === '[DONE]') es.close();
 *                           else console.log(JSON.parse(e.data).delta); };
 *
 * 生产注意（都写在下面的注释里）：
 *  - 关闭所有层的输出缓冲（Nginx proxy_buffering / X-Accel-Buffering）
 *  - 客户端断开后及时停止上游请求（connection_aborted()）
 *  - SSE 会长时间占用 PHP-FPM worker，高并发场景考虑 Swoole/Swow 长驻进程
 *
 * 需要 DEEPSEEK_API_KEY 环境变量。
 */

require __DIR__.'/../vendor/autoload.php';

use Relay\AI;

// CLI 直跑（php examples/sse-endpoint.php）时只打印说明，不启动 HTTP。
if (PHP_SAPI === 'cli' && ! isset($_SERVER['HTTP_HOST'])) {
    echo "这是 SSE 端点，请用内置服务器启动：\n";
    echo "  php -S localhost:8080 examples/sse-endpoint.php\n";
    echo "然后访问 http://localhost:8080/?q=你好\n";
    exit(0);
}

$key = getenv('DEEPSEEK_API_KEY');
if ($key === false || $key === '') {
    header('Content-Type: text/plain', true, 500);
    exit("DEEPSEEK_API_KEY not set\n");
}

$q = isset($_GET['q']) && trim((string) $_GET['q']) !== ''
    ? (string) $_GET['q']
    : '用三句话介绍 PHP';

// ---- SSE 必备响应头 ----
header('Content-Type: text/event-stream; charset=utf-8');
header('Cache-Control: no-cache');
header('Connection: keep-alive');
// Nginx 反代时禁用缓冲（Apache/内置服务器忽略此头，无害）。
header('X-Accel-Buffering: no');

// 关闭 PHP 层所有输出缓冲，逐 chunk 直吐。
while (ob_get_level() > 0) {
    ob_end_flush();
}
// 客户端断开不要让脚本默默继续；我们自己轮询 connection_aborted()。
ignore_user_abort(false);
set_time_limit(0);

// CORS（浏览器直连调试用；生产请收敛到自己的域名）。
header('Access-Control-Allow-Origin: *');

$ai = AI::preset('deepseek', $key);

function sseSend(string $event, array $data): void
{
    echo 'event: '.$event."\n";
    echo 'data: '.json_encode($data, JSON_UNESCAPED_UNICODE)."\n\n";
    flush();                          // 立刻推出，这是流式的关键
}

try {
    sseSend('open', ['q' => $q]);

    foreach ($ai->askStream($q) as $chunk) {
        sseSend('delta', ['delta' => $chunk]);

        // 每发一个 chunk 检查一次客户端是否已断开；断了就终止上游。
        if (connection_aborted()) {
            break;
        }
    }

    sseSend('done', []);
    echo "data: [DONE]\n\n";
    flush();
} catch (\Throwable $e) {
    // 重试/降级全部失败时，把错误作为 SSE error 事件推给前端，
    // 而不是让连接半途挂死 —— 前端可以据此展示重试按钮。
    sseSend('error', ['message' => $e->getMessage()]);
    echo "data: [DONE]\n\n";
    flush();
}
