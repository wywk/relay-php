<?php

declare(strict_types=1);

/**
 * 真实模型接入自检（CLI）。
 *
 * 先配好 examples/support-service/.env（模板见 env.example），再运行：
 *   php examples/support-service/check-llm.php            # 连通性 + 工具调用
 *   php examples/support-service/check-llm.php --service  # 额外跑一遍客服服务链路（search_kb）
 *   php examples/support-service/check-llm.php --json     # 机器可读输出
 *
 * 退出码：0 全部通过；1 配置或调用失败；2 参数错误。
 */

require_once __DIR__.'/app.php';

use Relay\AI;
use Relay\DTO\Tool;
use Relay\Exceptions\ProviderException;

function support_check_mask(string $key): string
{
    $key = trim($key);
    if ($key === '') {
        return '(空)';
    }
    $length = strlen($key);
    if ($length <= 6) {
        return str_repeat('*', $length);
    }

    return substr($key, 0, 3).'***'.substr($key, -4);
}

/**
 * @return list<string>
 */
function support_check_hints(\Throwable $e): array
{
    $chain = [];
    for ($current = $e; $current !== null; $current = $current->getPrevious()) {
        $chain[] = $current->getMessage();
    }
    $text = strtolower(implode(' | ', $chain));
    $status = $e instanceof ProviderException ? $e->statusCode : 0;
    $hints = [];

    if ($status === 401 || $status === 403
        || strpos($text, 'unauthorized') !== false
        || strpos($text, 'authentication') !== false
        || strpos($text, 'invalid api key') !== false
        || strpos($text, 'invalid_api_key') !== false
    ) {
        $hints[] = 'API key 无效或无权限：确认 .env 里 LLM_API_KEY 是这家厂商控制台创建的 key，前后没有引号或空格，账号已开通该模型。';
    }
    if ($status === 404 || strpos($text, 'not found') !== false) {
        $hints[] = '端点或模型名不对：检查 LLM_BASE_URI（多数 OpenAI 兼容端点以 /v1 结尾）与 LLM_MODEL 是否为该厂商确切的模型 ID。';
    }
    if ($status === 429
        || strpos($text, 'rate limit') !== false
        || strpos($text, 'rate_limit') !== false
        || strpos($text, 'quota') !== false
        || strpos($text, 'insufficient') !== false
    ) {
        $hints[] = '被限流 / 余额不足 / 配额用尽：稍后重试，或到厂商控制台检查余额与限流额度。';
    }
    if ($status === 400 || strpos($text, 'does not support tools') !== false || strpos($text, 'function calling') !== false) {
        $hints[] = '请求被拒（400）：常见原因是模型不支持 tools / function calling，换成 deepseek-chat、qwen-plus、gpt-4o-mini 这类支持工具调用的模型。';
    }
    if ($status === 400 && strpos($text, 'model') !== false) {
        $hints[] = '模型名可能不被该端点接受：核对 LLM_MODEL 与控制台里的模型 ID 完全一致（大小写、斜杠前缀都要对）。';
    }
    if (strpos($text, 'timed out') !== false || strpos($text, 'timeout') !== false || strpos($text, 'curl error 28') !== false) {
        $hints[] = '请求超时：检查服务器到端点的网络/代理；可先把 LLM_TIMEOUT 调大（默认 60 秒）。';
    }
    if (strpos($text, 'could not resolve') !== false
        || strpos($text, 'connection refused') !== false
        || strpos($text, 'ssl') !== false
        || strpos($text, 'curl error 6') !== false
        || strpos($text, 'curl error 7') !== false
        || strpos($text, 'curl error 35') !== false
    ) {
        $hints[] = '网络连接失败：确认这台机器能访问 LLM_BASE_URI（DNS / 防火墙 / 代理 / 证书）；本地 Ollama 要确认服务已启动且地址是 http://127.0.0.1:11434/v1。';
    }
    if ($hints === []) {
        $hints[] = '查看上面的错误信息；必要时先用 curl 直接请求 LLM_BASE_URI 排除 Relay 之外的问题。';
    }

    return $hints;
}

function support_check_detail(\Throwable $e): string
{
    $detail = $e->getMessage();
    if ($e instanceof ProviderException && $e->responseBody !== '') {
        $body = trim(preg_replace('/\s+/u', ' ', $e->responseBody) ?? $e->responseBody);
        if ($body !== '') {
            $detail .= ' | 响应: '.mb_substr($body, 0, 300);
        }
    }
    $previous = $e->getPrevious();
    if ($previous !== null && $previous->getMessage() !== $e->getMessage()) {
        $detail .= ' | 原因: '.$previous->getMessage();
    }

    return $detail;
}

$args = array_slice($_SERVER['argv'] ?? [], 1);
$runService = in_array('--service', $args, true);
$jsonOut = in_array('--json', $args, true);
foreach ($args as $arg) {
    if (! in_array($arg, ['--service', '--json', '--help', '-h'], true)) {
        fwrite(STDERR, "未知参数: {$arg}\n用法: php examples/support-service/check-llm.php [--service] [--json]\n");
        exit(2);
    }
}
if (in_array('--help', $args, true) || in_array('-h', $args, true)) {
    echo "用法: php examples/support-service/check-llm.php [--service] [--json]\n";
    echo "  --service  额外验证客服服务链路（通过 SupportService 问一个知识库问题）\n";
    echo "  --json     输出 JSON 结果，便于脚本/CI 使用\n";
    exit(0);
}

$envFile = support_env_file();
$envExists = is_file($envFile);
$checks = [];
$failed = false;

$printLine = static function (string $status, string $name, string $detail) use ($jsonOut): void {
    if ($jsonOut) {
        return;
    }
    $tag = $status === 'ok' ? '[ OK ]' : ($status === 'warn' ? '[WARN]' : '[FAIL]');
    echo $tag.' '.$name.($detail !== '' ? '：'.$detail : '')."\n";
};

try {
    $config = support_llm_config();
} catch (\Throwable $e) {
    if ($jsonOut) {
        echo json_encode([
            'ok' => false,
            'mode' => 'config-error',
            'error' => support_check_detail($e),
            'hints' => support_check_hints($e),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)."\n";
    } else {
        echo "[FAIL] 配置解析失败：".support_check_detail($e)."\n";
        foreach (support_check_hints($e) as $hint) {
            echo '  -> '.$hint."\n";
        }
    }
    exit(1);
}

if ($config['mode'] === 'demo') {
    $hints = [
        '还没有检测到真实模型配置：没有 LLM_API_KEY / DEEPSEEK_API_KEY（或设置了 SUPPORT_OFFLINE=1）。',
        '照抄配置：cp examples/support-service/env.example examples/support-service/.env',
        '编辑 examples/support-service/.env，保留一个厂商的配置块并填入 key（默认 DeepSeek），然后重跑本脚本。',
        '也可以不配 key，直接体验离线演示模式：php -S 127.0.0.1:8080 examples/support-service/server.php',
    ];
    if ($jsonOut) {
        echo json_encode([
            'ok' => false,
            'mode' => 'demo',
            'error' => 'offline demo mode (no API key configured)',
            'hints' => $hints,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)."\n";
    } else {
        echo "[FAIL] 当前是离线演示模式，无法自检真实模型。\n";
        foreach ($hints as $index => $hint) {
            echo ($index === 0 ? '  ' : '  -> ').$hint."\n";
        }
    }
    exit(1);
}

$summary = [
    'env_file' => $envFile,
    'env_file_exists' => $envExists,
    'protocol' => $config['protocol'],
    'model' => $config['model'],
    'base_uri' => $config['base_uri'],
    'api_key' => support_check_mask((string) $config['api_key']),
    'timeout' => $config['timeout'],
    'max_retries' => $config['max_retries'],
];

if (! $jsonOut) {
    echo "Relay 真实模型配置\n";
    echo '  .env     : '.$envFile.($envExists ? ' (已加载)' : ' (不存在，使用进程环境变量)')."\n";
    echo '  协议     : '.$config['protocol']."\n";
    echo '  model    : '.$config['model']."\n";
    echo '  base_uri : '.$config['base_uri']."\n";
    echo '  api_key  : '.$summary['api_key']."\n";
    echo '  timeout  : '.(int) $config['timeout']."s, max_retries: ".(int) $config['max_retries']."\n\n";
}

/** @var array<string, mixed> $aiConfig */
$aiConfig = $config['ai_config'];
try {
    $ai = AI::make($aiConfig);
} catch (\Throwable $e) {
    $error = 'AI 初始化失败：'.support_check_detail($e);
    if ($jsonOut) {
        echo json_encode([
            'ok' => false,
            'mode' => 'config-error',
            'config' => $summary,
            'error' => $error,
            'hints' => support_check_hints($e),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)."\n";
    } else {
        echo '[FAIL] '.$error."\n";
        foreach (support_check_hints($e) as $hint) {
            echo '  -> '.$hint."\n";
        }
    }
    exit(1);
}

$chatCheck = ['name' => 'chat', 'status' => 'fail', 'detail' => '', 'elapsed_ms' => 0];

try {
    $started = microtime(true);
    $traceResult = $ai->askWithTrace(
        '请只回复 OK 两个大写字母，不要输出任何其它内容。',
        '你是一个模型连通性检测助手。'
    );
    $chatCheck['elapsed_ms'] = (int) round((microtime(true) - $started) * 1000);
    $answer = trim(str_replace(["\r", "\n"], ' ', (string) $traceResult['answer']));
    if ($answer === '') {
        $chatCheck['detail'] = '模型返回了空内容';
    } else {
        $chatCheck['status'] = 'ok';
        $usage = $traceResult['trace']->usage;
        $chatCheck['detail'] = sprintf(
            '回答 "%s"（%d ms%s）',
            mb_substr($answer, 0, 60),
            $chatCheck['elapsed_ms'],
            $usage !== null ? sprintf('，tokens %d/%d', $usage->promptTokens, $usage->completionTokens) : ''
        );
    }
} catch (\Throwable $e) {
    $chatCheck['detail'] = support_check_detail($e);
    $chatCheck['hints'] = support_check_hints($e);
    $failed = true;
}
$checks[] = $chatCheck;
$printLine($chatCheck['status'], '模型连通性（chat）', $chatCheck['detail']);
if (isset($chatCheck['hints']) && ! $jsonOut) {
    foreach ($chatCheck['hints'] as $hint) {
        echo '  -> '.$hint."\n";
    }
}

if ($chatCheck['status'] === 'ok') {
    $toolCheck = ['name' => 'tools', 'status' => 'fail', 'detail' => '', 'elapsed_ms' => 0];
    $toolCalled = false;
    $toolArguments = [];

    try {
        $started = microtime(true);
        $runner = $ai->agent([
            'system' => '你是工具调用检测助手。收到天气问题时必须先调用 get_weather 工具获取实时天气，拿到工具结果后简短汇总。',
            'max_turns' => 3,
        ]);
        $runner->register(
            new Tool('get_weather', '查询指定城市的实时天气', [
                'type' => 'object',
                'properties' => [
                    'city' => ['type' => 'string', 'description' => '城市名，例如 北京'],
                ],
                'required' => ['city'],
            ]),
            static function (array $arguments) use (&$toolCalled, &$toolArguments): string {
                $toolCalled = true;
                $toolArguments = $arguments;
                $encoded = json_encode([
                    'city' => (string) ($arguments['city'] ?? ''),
                    'weather' => '晴',
                    'temperature' => '25℃',
                ], JSON_UNESCAPED_UNICODE);

                return $encoded === false ? '{}' : $encoded;
            }
        );
        $agentResult = $runner->run('请查询北京今天的天气。');
        $toolCheck['elapsed_ms'] = (int) round((microtime(true) - $started) * 1000);
        if ($toolCalled) {
            $toolCheck['status'] = 'ok';
            $answerText = trim(str_replace(["\r", "\n"], ' ', $agentResult->answer));
            $toolCheck['detail'] = sprintf(
                '模型调用 get_weather(%s)，%d 轮完成，最终回答 "%s"',
                json_encode($toolArguments, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                $agentResult->turns,
                mb_substr($answerText, 0, 70)
            );
        } else {
            $toolCheck['detail'] = '模型没有调用 get_weather：这个模型可能不支持 function calling，或没有按提示调用工具';
            $toolCheck['hints'] = [
                '客服服务的 search_kb / lookup_order / refund_order 都依赖工具调用；请换用支持 function calling 的模型（如 deepseek-chat、qwen-plus、gpt-4o-mini）。',
            ];
            $failed = true;
        }
    } catch (\Throwable $e) {
        $toolCheck['detail'] = support_check_detail($e);
        $toolCheck['hints'] = support_check_hints($e);
        $failed = true;
    }
    $checks[] = $toolCheck;
    $printLine($toolCheck['status'], '工具调用（function calling）', $toolCheck['detail']);
    if (isset($toolCheck['hints']) && ! $jsonOut) {
        foreach ($toolCheck['hints'] as $hint) {
            echo '  -> '.$hint."\n";
        }
    }
} else {
    if (! $jsonOut) {
        echo "[SKIP] 工具调用：模型连通性未通过，跳过\n";
    }
}

if ($runService) {
    if ($chatCheck['status'] !== 'ok') {
        if (! $jsonOut) {
            echo "[SKIP] 客服服务链路：模型连通性未通过，跳过\n";
        }
    } else {
        $serviceCheck = ['name' => 'service', 'status' => 'fail', 'detail' => '', 'elapsed_ms' => 0];
        try {
            $started = microtime(true);
            $service = support_service();
            $result = $service->chat(
                'check-llm-'.bin2hex(random_bytes(3)),
                '七天无理由退货怎么操作？'
            );
            $serviceCheck['elapsed_ms'] = (int) round((microtime(true) - $started) * 1000);
            if (($result['type'] ?? '') === 'answer') {
                $tools = isset($result['tools']) && is_array($result['tools']) ? $result['tools'] : [];
                $answer = trim(str_replace(["\r", "\n"], ' ', (string) ($result['answer'] ?? '')));
                $serviceCheck['status'] = 'ok';
                $serviceCheck['detail'] = sprintf(
                    '工具 %s，%d ms，回答 "%s"',
                    $tools === [] ? '(无)' : implode(',', $tools),
                    $serviceCheck['elapsed_ms'],
                    mb_substr($answer, 0, 90)
                );
                if (! in_array('search_kb', $tools, true)) {
                    $serviceCheck['status'] = 'warn';
                    $serviceCheck['hints'] = [
                        '这次回答没有调用 search_kb 工具：可能模型直接凭记忆作答，或服务端知识库检索没命中。生产环境应要求先检索再回答。',
                    ];
                }
            } else {
                $serviceCheck['detail'] = '意外返回类型：'.(string) ($result['type'] ?? 'unknown');
                $failed = true;
            }
        } catch (\Throwable $e) {
            $serviceCheck['detail'] = support_check_detail($e);
            $serviceCheck['hints'] = support_check_hints($e);
            $failed = true;
        }
        $checks[] = $serviceCheck;
        $printLine($serviceCheck['status'], '客服服务链路（--service）', $serviceCheck['detail']);
        if (isset($serviceCheck['hints']) && ! $jsonOut) {
            foreach ($serviceCheck['hints'] as $hint) {
                echo '  -> '.$hint."\n";
            }
        }
    }
}

if ($jsonOut) {
    echo json_encode([
        'ok' => ! $failed,
        'mode' => 'live',
        'config' => $summary,
        'checks' => $checks,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)."\n";
} else {
    echo "\n";
    if ($failed) {
        echo "自检未通过。修正上面的问题后重跑：php examples/support-service/check-llm.php --service\n";
    } else {
        echo "自检通过。启动服务：\n";
        echo "  php -S 127.0.0.1:8080 examples/support-service/server.php\n";
        echo "打开 http://127.0.0.1:8080/ （页面右上角会显示模型名，不再显示离线演示模式）\n";
    }
}

exit($failed ? 1 : 0);
