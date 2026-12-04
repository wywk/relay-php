<?php

declare(strict_types=1);

/**
 * Prompt Caching —— 提示词缓存的观测与省钱。
 *
 * 三个厂商的缓存行为：
 *  - OpenAI / DeepSeek：自动缓存。只要提示词前缀稳定（system 在最前、
 *    内容逐字节一致）且达到最小长度（OpenAI ≥1024 tokens），命中部分
 *    自动按缓存价计费，无需任何请求参数。
 *  - Anthropic (Claude)：显式缓存。用 Message::cachedSystem() 在 system
 *    提示词上打 cache_control 断点，Relay 自动映射为
 *    cache_control: {"type": "ephemeral"}。
 *
 * Relay 统一了三家返回的缓存指标：
 *  - $usage->cachedTokens     缓存命中 tokens（OpenAI cached_tokens /
 *                             DeepSeek prompt_cache_hit_tokens / Anthropic
 *                             cache_read_input_tokens）
 *  - $usage->cacheWriteTokens 缓存写入 tokens（仅 Anthropic 有，按写入价计费）
 *
 * 本示例用 Mock 完全离线演示：请求带稳定 system 前缀 → 读取缓存指标 →
 * 按 DeepSeek 缓存折扣价算出实际省钱金额。
 *
 * 运行：php examples/prompt-caching.php（离线，无需 API key）
 */

require __DIR__.'/../vendor/autoload.php';

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Relay\DTO\ChatRequest;
use Relay\DTO\Message;
use Relay\Providers\OpenAICompatibleProvider;
use Relay\Providers\AnthropicProvider;

// ---------------------------------------------------------------------------
// 单价表（元 / 1M tokens，DeepSeek 示例值，请核对官网）。
// 缓存命中价约为原价的 1/10 —— 这是 Prompt Caching 省钱的来源。
// ---------------------------------------------------------------------------
$pricing = [
    'input' => 2.0,        // 未命中输入
    'input_cached' => 0.2, // 缓存命中输入
    'output' => 8.0,
];

// ---------------------------------------------------------------------------
// 1) OpenAI 兼容协议（DeepSeek 等）：缓存指标在 usage 里，relay 已统一解析
// ---------------------------------------------------------------------------
echo "=== 1) OpenAI 兼容协议：读取缓存命中指标 ===\n";

$requests = [];
$mock = new MockHandler([
    // 模拟 DeepSeek 第二次调用同一稳定前缀的响应：1800 输入里 1024 命中缓存
    new Response(200, [], (string) json_encode([
        'id' => 'chatcmpl-demo',
        'model' => 'deepseek-chat',
        'choices' => [['message' => ['content' => '退款流程：进入订单详情页…']]],
        'usage' => [
            'prompt_tokens' => 1800,
            'completion_tokens' => 120,
            'total_tokens' => 1920,
            'prompt_cache_hit_tokens' => 1024,
            'prompt_cache_miss_tokens' => 776,
        ],
    ])),
]);
$stack = HandlerStack::create($mock);
$stack->push(Middleware::history($requests));

$deepseek = new OpenAICompatibleProvider(
    'deepseek', 'sk-xxx', 'https://api.deepseek.com/v1',
    new Client(['handler' => $stack])
);

// 关键实践：system 放最前、内容逐字节稳定（不要拼时间戳/随机 ID）。
// 请求侧无需任何缓存参数 —— 自动缓存协议只认稳定前缀。
$request = new ChatRequest('deepseek-chat', [
    Message::system("你是 ACME 客服助手。知识库如下：\n（这里放几千 tokens 的 RAG 检索上下文，多轮对话中保持不变）"),
    Message::user('退款流程是什么？'),
]);
$response = $deepseek->chat($request);
$usage = $response->usage;

printf(
    "  prompt=%d cached=%d 未命中=%d\n",
    $usage->promptTokens,
    $usage->cachedTokens,
    $usage->promptTokens - $usage->cachedTokens
);

// ---------------------------------------------------------------------------
// 2) Anthropic (Claude)：Message::cachedSystem() 打显式缓存断点
// ---------------------------------------------------------------------------
echo "\n=== 2) Anthropic：cachedSystem → cache_control 断点 ===\n";

$anthropicRequests = [];
$anthropicMock = new MockHandler([
    new Response(200, [], (string) json_encode([
        'content' => [['type' => 'text', 'text' => '好的，已收到。']],
        'usage' => [
            'input_tokens' => 200,
            'output_tokens' => 30,
            'cache_read_input_tokens' => 1500,
            'cache_creation_input_tokens' => 0,
        ],
    ])),
]);
$anthropicStack = HandlerStack::create($anthropicMock);
$anthropicStack->push(Middleware::history($anthropicRequests));

$claude = new AnthropicProvider(
    'anthropic', 'sk-ant-xxx', 'https://api.anthropic.com/v1',
    new Client(['handler' => $anthropicStack])
);

$claude->chat(new ChatRequest('claude-3-5-haiku-20241022', [
    Message::cachedSystem('你是 ACME 客服助手。（长系统提示词 + RAG 上下文）'),
    Message::user('你好'),
]));

$body = json_decode((string) $anthropicRequests[0]['request']->getBody(), true);
echo "  wire 请求的 system 变为带 cache_control 的文本块：\n";
echo '  '.json_encode($body['system'], JSON_UNESCAPED_UNICODE)."\n";
echo "  （Message::system() 普通用法仍是字符串，不受影响）\n";

// ---------------------------------------------------------------------------
// 3) 账单对比：缓存命中省了多少钱
// ---------------------------------------------------------------------------
echo "\n=== 3) 按缓存折扣价计费（元，单价为示例值） ===\n";

// OpenAI 口径：prompt_tokens 已包含 cachedTokens
$uncached = $usage->promptTokens - $usage->cachedTokens;
$cost = $uncached / 1e6 * $pricing['input']
      + $usage->cachedTokens / 1e6 * $pricing['input_cached']
      + $usage->completionTokens / 1e6 * $pricing['output'];
$costNoCache = $usage->promptTokens / 1e6 * $pricing['input']
             + $usage->completionTokens / 1e6 * $pricing['output'];

printf("  本次调用成本（含缓存折扣）: %.6f 元\n", $cost);
printf("  同调用若无缓存           : %.6f 元\n", $costNoCache);
printf("  节省                     : %.4f%%\n", ($costNoCache - $cost) / $costNoCache * 100);

// 计费口径注意（详见 docs/prompt-caching.md）：
//  - OpenAI/DeepSeek：prompt_tokens 已包含缓存命中 tokens，
//    未命中 = prompt_tokens - cachedTokens
//  - Anthropic：input_tokens 不含缓存 tokens，三者分开计费
//    （input_tokens + cache_read_input_tokens + cache_creation_input_tokens）

// 生产建议：
//  - 稳定前缀越靠前越好：system → RAG 上下文 → 历史消息 → 当前问题
//  - RAG 场景把检索上下文放进 system（cachedSystem），而不是每轮变化的 user 消息
//  - Anthropic 的 cacheWriteTokens 按写入价计费（比原价贵 25%），长前缀复用
//    次数 ≥2 次才值得打断点
echo "\n提示：完整说明见 docs/prompt-caching.md；真实 provider 用 AI::preset(...)\n";
