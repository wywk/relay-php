<?php

declare(strict_types=1);

/**
 * AI 客服服务后端（示例应用，不是 Relay 包的一部分）。
 *
 * 组成：
 *  - SupportFileCacheStore：文件版 CacheStore，让 Session / CheckpointStore /
 *    ApprovalQueue / 检索缓存跨 HTTP 请求持久化（生产换 Redis/数据库即可）
 *  - SupportLocalEmbedder：零依赖字符 n-gram 哈希向量，离线也能跑混合检索
 *    （生产换 bge-m3 等真实 embedding）
 *  - SupportDemoProvider：没有配置模型 key 时的离线脚本化模型，按用户意图
 *    发起 search_kb / lookup_order / refund_order 工具调用，模拟真实 Agent
 *    循环与流式输出
 *  - SupportService：装配知识库、AgentRunner（session + checkpoints +
 *    defer_approvals）、退款审批队列，暴露 chat / decide / pendingApprovals
 *  - support_service()：按环境变量选择离线演示或真实 LLM
 *
 * 环境变量（完整模板与各厂商配置见同目录 env.example）：
 *   DEEPSEEK_API_KEY / LLM_API_KEY  配置后进入真实模型模式
 *   LLM_TYPE                        协议：openai（默认）/ anthropic / gemini / azure / ollama
 *   LLM_BASE_URI                    端点；按 LLM_TYPE 有默认值（默认 DeepSeek）
 *   LLM_MODEL                       模型名；默认随协议/厂商
 *   LLM_TIMEOUT                     请求超时秒数，默认 60
 *   LLM_MAX_RETRIES                 失败重试次数，默认 2
 *   LLM_HEADERS                     额外请求头 JSON，例如 {"X-Tenant":"acme"}
 *   LLM_AZURE_RESOURCE / LLM_AZURE_DEPLOYMENT / LLM_AZURE_API_VERSION
 *                                   LLM_TYPE=azure 时的资源名 / 部署名 / API 版本
 *   SUPPORT_ENV_FILE                自定义 .env 路径，默认同目录 .env
 *   SUPPORT_OFFLINE=1               强制离线演示模式
 *   SUPPORT_DATA_DIR                会话/审批/缓存目录，默认系统临时目录
 */

require_once __DIR__.'/../../vendor/autoload.php';

use Relay\AI;
use Relay\Agent\AgentRunner;
use Relay\Agent\ApprovalQueue;
use Relay\Agent\CheckpointStore;
use Relay\Agent\Session;
use Relay\Context\MessageWindow;
use Relay\Contracts\CacheStore;
use Relay\Contracts\EmbeddingProvider;
use Relay\Contracts\Provider;
use Relay\Contracts\Retriever;
use Relay\DTO\ChatRequest;
use Relay\DTO\ChatResponse;
use Relay\DTO\Document;
use Relay\DTO\EmbeddingResponse;
use Relay\DTO\StreamDelta;
use Relay\DTO\Tool;
use Relay\DTO\ToolCall;
use Relay\DTO\Usage;
use Relay\KnowledgeBase;
use Relay\Relay;
use Relay\RelayFactory;
use Relay\Retrieval\InMemoryVectorStore;
use Relay\Retrieval\MarkdownLoader;

/**
 * 文件版 CacheStore：一个 key 一个 JSON 文件，临时文件 + 原子 rename 写入，
 * TTL 过期自动清理。支持任意可 JSON 序列化的数组值（Session / checkpoint /
 * decisions / 检索缓存都是数组）。
 */
final class SupportFileCacheStore implements CacheStore
{
    private string $dir;

    public function __construct(string $dir)
    {
        $this->dir = rtrim($dir, '/');
        if (! is_dir($this->dir) && ! @mkdir($this->dir, 0700, true) && ! is_dir($this->dir)) {
            throw new RuntimeException('无法创建数据目录: '.$this->dir);
        }
    }

    public function directory(): string
    {
        return $this->dir;
    }

    public function get(string $key)
    {
        $path = $this->path($key);
        if (! is_file($path)) {
            return null;
        }
        $raw = @file_get_contents($path);
        if ($raw === false || $raw === '') {
            return null;
        }
        $row = json_decode($raw, true);
        if (! is_array($row) || ($row['key'] ?? null) !== $key) {
            return null;
        }
        $expires = $row['expires'] ?? null;
        if (is_int($expires) && $expires > 0 && $expires < time()) {
            @unlink($path);

            return null;
        }

        return $row['value'] ?? null;
    }

    public function set(string $key, $value, ?int $ttlSeconds = null): void
    {
        $row = [
            'key' => $key,
            'value' => $value,
            'expires' => $ttlSeconds !== null ? time() + $ttlSeconds : null,
        ];
        $encoded = json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($encoded === false) {
            throw new RuntimeException('缓存写入失败：值无法 JSON 编码 ('.json_last_error_msg().')');
        }
        $path = $this->path($key);
        $tmp = @tempnam($this->dir, '.cache-');
        if ($tmp === false) {
            throw new RuntimeException('无法创建临时缓存文件');
        }
        @chmod($tmp, 0600);
        if (@file_put_contents($tmp, $encoded) === false || ! @rename($tmp, $path)) {
            @unlink($tmp);
            throw new RuntimeException('缓存写入失败: '.$key);
        }
    }

    public function delete(string $key): void
    {
        @unlink($this->path($key));
    }

    public function clear(): void
    {
        foreach (glob($this->dir.'/*.json') ?: [] as $file) {
            @unlink($file);
        }
    }

    private function path(string $key): string
    {
        return $this->dir.'/'.sha1($key).'.json';
    }
}

/**
 * 零依赖本地嵌入：字符 unigram + bigram + trigram 哈希到 96 维并 L2 归一化。
 * 只用于离线示例让向量检索可跑；中文业务知识用 BM25 + 向量混合已够演示，
 * 生产请换成 bge-m3 / text-embedding-3 等真实 embedding。
 */
final class SupportLocalEmbedder implements EmbeddingProvider
{
    private const DIM = 96;

    public function name(): string
    {
        return 'support-local-hash';
    }

    public function embed(array $texts): EmbeddingResponse
    {
        $vectors = [];
        foreach ($texts as $text) {
            $vector = array_fill(0, self::DIM, 0.0);
            $normalized = mb_strtolower(preg_replace('/\s+/u', '', $text) ?? $text);
            $chars = preg_split('//u', $normalized, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $count = count($chars);
            for ($i = 0; $i < $count; $i++) {
                $grams = [
                    $chars[$i],
                    $chars[$i].($chars[$i + 1] ?? ''),
                    $chars[$i].($chars[$i + 1] ?? '').($chars[$i + 2] ?? ''),
                ];
                foreach ($grams as $position => $gram) {
                    if ($gram === '') {
                        continue;
                    }
                    $hash = crc32($gram);
                    $index = $hash % self::DIM;
                    $sign = ($hash & 1) === 0 ? 1.0 : -1.0;
                    $vector[$index] += $sign * (1.0 / (1 + $position));
                }
            }
            $norm = sqrt(array_sum(array_map(static function (float $value): float {
                return $value * $value;
            }, $vector)));
            if ($norm > 0.0) {
                foreach ($vector as $index => $value) {
                    $vector[$index] = $value / $norm;
                }
            }
            $vectors[] = $vector;
        }

        return new EmbeddingResponse($vectors, 'support-local', $this->name());
    }
}

/**
 * 离线演示模型：按最后一条用户消息的意图发起工具调用，工具结果回来后用
 * 确定性模板回答；支持流式分片与 tool_calls 流式片段。接入真实模型后此类
 * 不再使用（环境变量配了 key 即切换为真实 OpenAI-compatible provider）。
 */
final class SupportDemoProvider implements Provider
{
    public function name(): string
    {
        return 'support-demo';
    }

    public function chat(ChatRequest $request): ChatResponse
    {
        $messages = $request->messages;
        $lastUserIndex = -1;
        $lastUserText = '';
        foreach ($messages as $index => $message) {
            if ($message->role === 'user') {
                $lastUserIndex = $index;
                $lastUserText = (string) $message->content;
            }
        }
        if ($lastUserIndex < 0) {
            return $this->text('您好，请问有什么可以帮您？');
        }

        // 本轮是否已有工具结果（Agent 工具循环的第二次模型调用）。
        $toolResults = [];
        $callNames = [];
        for ($i = $lastUserIndex + 1, $n = count($messages); $i < $n; $i++) {
            $message = $messages[$i];
            if ($message->role === 'assistant' && is_array($message->toolCalls)) {
                foreach ($message->toolCalls as $call) {
                    $callNames[$call->id] = $call->name;
                }
            } elseif ($message->role === 'tool') {
                $name = $message->toolCallId !== null && isset($callNames[$message->toolCallId])
                    ? $callNames[$message->toolCallId]
                    : 'tool';
                $toolResults[] = ['name' => $name, 'content' => (string) $message->content];
            }
        }

        if ($toolResults !== []) {
            $last = $toolResults[count($toolResults) - 1];

            return $this->text($this->answerFromTool($last['name'], $last['content'], $lastUserText));
        }

        // 第一轮：识别意图并调用工具。
        $orderId = $this->findOrderId($messages, $lastUserIndex, $lastUserText);

        if ($this->isRefundRequest($lastUserText)) {
            if ($orderId === null) {
                return $this->text('可以帮您申请退款，请提供订单号（例如 ORD-2024-8891）。');
            }

            return $this->toolCall('refund_order', [
                'order_id' => $orderId,
                'reason' => mb_substr(trim($lastUserText), 0, 80),
            ]);
        }

        if (preg_match('/ORD-\d{4}-\d{4}/', $lastUserText) === 1
            || $this->containsAny($lastUserText, ['订单', '物流', '快递', '到哪', '签收', '到货'])) {
            if ($orderId === null) {
                return $this->text('请提供订单号（例如 ORD-2024-8891），我来帮您查询订单状态。');
            }

            return $this->toolCall('lookup_order', ['order_id' => $orderId]);
        }

        if ($this->containsAny($lastUserText, [
            '退货', '退款', '运费', '保修', '质保', '配送', '发货', '多久', '型号',
            'SKU', 'sku', '七天', '无理由', '政策', '流程', '怎么', '换货', '发票', '什么时候',
        ])) {
            return $this->toolCall('search_kb', ['query' => trim($lastUserText)]);
        }

        return $this->text('您好，我是 Relay 优选的 AI 客服助手。您可以问我退换货政策、查询订单物流，或者提交退款申请（需主管审批）。');
    }

    public function stream(ChatRequest $request): \Generator
    {
        $response = $this->chat($request);
        if ($response->toolCalls !== null && $response->toolCalls !== []) {
            $fragments = [];
            foreach ($response->toolCalls as $index => $call) {
                $fragments[] = [
                    'index' => $index,
                    'id' => $call->id,
                    'type' => 'function',
                    'function' => ['name' => $call->name, 'arguments' => $call->arguments],
                ];
            }
            yield new StreamDelta('', 'assistant', 'tool_calls', $response->usage, 'support-demo', $fragments);

            return;
        }

        $text = (string) $response->content;
        $chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $step = max(1, (int) ceil(count($chars) / 12));
        $groups = array_chunk($chars, $step);
        $total = count($groups);
        foreach ($groups as $index => $group) {
            $last = $index === $total - 1;
            yield new StreamDelta(
                implode('', $group),
                $index === 0 ? 'assistant' : null,
                $last ? 'stop' : null,
                $last ? $response->usage : null,
                'support-demo'
            );
            if (! $last) {
                usleep(12000); // 让离线演示也能看到打字机效果
            }
        }
    }

    private function answerFromTool(string $toolName, string $content, string $userText): string
    {
        $payload = json_decode($content, true);
        $payload = is_array($payload) ? $payload : [];

        if ($toolName === 'search_kb') {
            $results = isset($payload['results']) && is_array($payload['results']) ? $payload['results'] : [];
            if ($results === []) {
                return '抱歉，我在知识库里没有找到相关说明，建议您转人工客服进一步确认。';
            }
            $best = $results[0];
            $source = (string) ($best['source'] ?? '知识库');
            $snippet = trim(preg_replace('/\s+/u', ' ', (string) ($best['text'] ?? '')) ?? '');
            if (mb_strlen($snippet) > 180) {
                $snippet = mb_substr($snippet, 0, 180).'…';
            }

            return '根据《'.$source.'》的说明：'.$snippet.' [来源: '.$source.']';
        }

        if ($toolName === 'lookup_order') {
            if (isset($payload['error'])) {
                return '没有查到该订单：'.$payload['error'].'。请核对订单号是否正确。';
            }

            return sprintf(
                '订单 %s 当前状态：%s，%s（%s：%s）。',
                (string) ($payload['order_id'] ?? ''),
                (string) ($payload['status'] ?? '未知'),
                (string) ($payload['eta'] ?? ''),
                (string) ($payload['carrier'] ?? '物流'),
                (string) ($payload['latest'] ?? '暂无节点')
            );
        }

        if ($toolName === 'refund_order') {
            if (isset($payload['error'])) {
                return '退款申请未通过审批：'.$payload['error'].'。如需继续处理，我可以为您转人工客服。';
            }

            return sprintf(
                '已为您提交订单 %s 的退款申请（退款单号 %s），预计 3-7 个工作日原路退回。',
                (string) ($payload['order_id'] ?? ''),
                (string) ($payload['refund_id'] ?? '')
            );
        }

        return '工具执行完成。';
    }

    /**
     * @param list<\Relay\DTO\Message> $messages
     */
    private function findOrderId(array $messages, int $lastUserIndex, string $text): ?string
    {
        if (preg_match('/ORD-\d{4}-\d{4}/', $text, $match) === 1) {
            return $match[0];
        }
        for ($i = $lastUserIndex - 1; $i >= 0; $i--) {
            if ($messages[$i]->role === 'user' && preg_match('/ORD-\d{4}-\d{4}/', (string) $messages[$i]->content, $match) === 1) {
                return $match[0];
            }
        }

        return null;
    }

    private function isRefundRequest(string $text): bool
    {
        return preg_match('/(帮我|我要|申请|办理|提交).{0,10}退款|退款申请|商品破损/u', $text) === 1;
    }

    /**
     * @param list<string> $needles
     */
    private function containsAny(string $text, array $needles): bool
    {
        foreach ($needles as $needle) {
            if (strpos($text, $needle) !== false) {
                return true;
            }
        }

        return false;
    }

    private function text(string $answer): ChatResponse
    {
        return new ChatResponse(
            $answer,
            'support-demo',
            'support-demo',
            new Usage(120, max(1, (int) ceil(mb_strlen($answer) / 2)), 120 + (int) ceil(mb_strlen($answer) / 2)),
            null,
            [],
            'stop'
        );
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function toolCall(string $name, array $arguments): ChatResponse
    {
        $encoded = json_encode($arguments, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return new ChatResponse(
            '',
            'support-demo',
            'support-demo',
            new Usage(100, 20, 120),
            null,
            [new ToolCall('demo_'.bin2hex(random_bytes(4)), $name, $encoded === false ? '{}' : $encoded)],
            'tool_calls'
        );
    }
}

/**
 * 客服核心服务：装配知识库 / AgentRunner / 审批队列，提供业务方法。
 */
final class SupportService
{
    private const SYSTEM_PROMPT = <<<'TXT'
你是「Relay 优选」电商的 AI 客服助手。请用用户的语言、礼貌简洁地回答。

工具使用规则：
1. 售后政策、退换货流程、运费、退款到账、保修、配送时效、发货时间、商品型号、发票等业务知识，必须先调用 search_kb 检索；只依据检索结果回答，并在答案末尾注明 [来源: 文件名]；检索不到时如实说明并建议转人工。
2. 用户询问订单状态或物流时调用 lookup_order；不要编造订单信息。
3. 用户提出退款申请时调用 refund_order（该工具需要客服主管人工审批）；调用后等待审批结果，不要假设已经批准。
4. 不要承诺检索结果或工具返回之外的事情；金额、时效等以检索结果与工具返回为准。
TXT;

    private AI $ai;

    private CacheStore $cache;

    private CheckpointStore $checkpoints;

    private Retriever $retriever;

    private bool $demo;

    private string $providerLabel;

    private string $model;

    private int $knowledgeDocs;

    /** @var array<string, array<string, mixed>> */
    private array $orders;

    /**
     * @param array<string, mixed> $options demo (bool), provider_label,
     *        model, knowledge_dir, orders
     */
    public function __construct(AI $ai, CacheStore $cache, array $options = [])
    {
        $this->ai = $ai;
        $this->cache = $cache;
        $this->demo = (bool) ($options['demo'] ?? false);
        $chain = $ai->chainNames();
        $this->providerLabel = isset($options['provider_label']) && is_string($options['provider_label'])
            ? $options['provider_label']
            : (string) ($chain[0] ?? 'demo');
        $this->model = isset($options['model']) && is_string($options['model'])
            ? $options['model']
            : (string) ($ai->model() ?? 'unknown');

        $this->checkpoints = new CheckpointStore($cache, 3600);
        $this->orders = isset($options['orders']) && is_array($options['orders'])
            ? $options['orders']
            : self::defaultOrders();

        $knowledgeDir = isset($options['knowledge_dir']) && is_string($options['knowledge_dir'])
            ? $options['knowledge_dir']
            : __DIR__.'/knowledge';
        $built = $this->buildRetriever($knowledgeDir, $cache);
        $this->retriever = $built[0];
        $this->knowledgeDocs = $built[1];
    }

    /**
     * 处理一轮用户消息。
     *
     * @param callable|null $onDelta fn(StreamDelta $delta, int $turn): void（仅流式）
     * @return array<string, mixed>
     */
    public function chat(string $sessionId, string $message, bool $stream = false, ?callable $onDelta = null): array
    {
        $sessionId = $this->sanitizeSessionId($sessionId);
        $message = trim($message);
        if ($message === '') {
            throw new InvalidArgumentException('消息不能为空');
        }
        if (mb_strlen($message) > 2000) {
            throw new InvalidArgumentException('消息过长（最多 2000 字）');
        }

        $sources = [];
        $runner = $this->makeRunner($sessionId, $sources);
        $runId = 'support:'.$sessionId.':'.bin2hex(random_bytes(6));

        $result = $stream
            ? $runner->runResumableStreamed($runId, $message, [], $onDelta)
            : $runner->runResumable($runId, $message);

        if ($result->awaitingApproval()) {
            $this->cache->set('support:run:'.$runId, ['session_id' => $sessionId, 'created_at' => time()], 3600);

            return [
                'type' => 'awaiting_approval',
                'session_id' => $sessionId,
                'answer' => '',
                'sources' => [],
                'tools' => $this->toolNames($result),
                'approval' => [
                    'run_id' => $runId,
                    'calls' => array_map(static function (ToolCall $call): array {
                        return [
                            'id' => $call->id,
                            'name' => $call->name,
                            'arguments' => $call->argumentsArray(),
                        ];
                    }, $result->pendingToolCalls),
                ],
            ];
        }

        return [
            'type' => 'answer',
            'session_id' => $sessionId,
            'answer' => $result->answer,
            'sources' => array_values($sources),
            'tools' => $this->toolNames($result),
        ];
    }

    /**
     * 主管审批：approve / reject 后恢复该运行并返回最终结果。
     *
     * @return array<string, mixed>
     */
    public function decide(string $runId, string $callId, string $decision, string $reason = ''): array
    {
        $runId = trim($runId);
        $callId = trim($callId);
        if ($runId === '' || $callId === '') {
            throw new InvalidArgumentException('run_id 和 call_id 不能为空');
        }
        $meta = $this->cache->get('support:run:'.$runId);
        $sessionId = is_array($meta) && isset($meta['session_id']) ? (string) $meta['session_id'] : 'default';

        $queue = new ApprovalQueue($this->checkpoints);
        if ($decision === 'approve') {
            $queue->approve($runId, $callId);
        } elseif ($decision === 'reject') {
            $queue->reject($runId, $callId, $reason !== '' ? $reason : '主管拒绝了退款申请');
        } else {
            throw new InvalidArgumentException('decision 必须是 approve 或 reject');
        }

        $sources = [];
        $runner = $this->makeRunner($sessionId, $sources);
        $result = $queue->resume($runner, $runId);
        $this->cache->delete('support:run:'.$runId);

        if ($result->awaitingApproval()) {
            $this->cache->set('support:run:'.$runId, ['session_id' => $sessionId, 'created_at' => time()], 3600);

            return [
                'type' => 'awaiting_approval',
                'session_id' => $sessionId,
                'answer' => '',
                'sources' => [],
                'tools' => $this->toolNames($result),
                'approval' => [
                    'run_id' => $runId,
                    'calls' => array_map(static function (ToolCall $call): array {
                        return [
                            'id' => $call->id,
                            'name' => $call->name,
                            'arguments' => $call->argumentsArray(),
                        ];
                    }, $result->pendingToolCalls),
                ],
            ];
        }

        return [
            'type' => 'answer',
            'session_id' => $sessionId,
            'answer' => $result->answer,
            'sources' => [],
            'tools' => $this->toolNames($result),
            'run_id' => $runId,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function pendingApprovals(): array
    {
        $queue = new ApprovalQueue($this->checkpoints);
        $out = [];
        foreach ($queue->pending() as $entry) {
            $out[] = [
                'run_id' => $entry['run_id'],
                'since' => $entry['since'],
                'deadline' => $entry['deadline'],
                'expired' => (bool) $entry['expired'],
                'calls' => array_map(static function (ToolCall $call): array {
                    return [
                        'id' => $call->id,
                        'name' => $call->name,
                        'arguments' => $call->argumentsArray(),
                    ];
                }, $entry['pending_calls']),
            ];
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    public function health(): array
    {
        return [
            'status' => 'ok',
            'mode' => $this->demo ? 'demo' : 'live',
            'provider' => $this->providerLabel,
            'model' => $this->model,
            'knowledge_docs' => $this->knowledgeDocs,
            'pending_approvals' => count($this->pendingApprovals()),
            'server_time' => date('c'),
        ];
    }

    public function systemPrompt(): string
    {
        return self::SYSTEM_PROMPT;
    }

    /**
     * @param list<array{source: string, title: string, score: float}> $sources captured search_kb hits
     */
    private function makeRunner(string $sessionId, array &$sources): AgentRunner
    {
        $session = new Session(
            $this->cache,
            'support:'.$sessionId,
            86400,
            static function (array $messages): array {
                return MessageWindow::fitTokens($messages, 3500);
            }
        );

        $runner = $this->ai->agent([
            'system' => self::SYSTEM_PROMPT,
            'session' => $session,
            'checkpoints' => $this->checkpoints,
            'defer_approvals' => true,
            // 只有退款工具需要人工审批；search_kb / lookup_order 只读工具在同一轮里直接执行。
            'approval_required' => static function (Tool $tool, array $arguments): bool {
                return $tool->name === 'refund_order';
            },
            'approval_timeout' => 1800,
            'max_turns' => 6,
            'max_repeats' => 2,
            'max_result_chars' => 4000,
        ]);

        $runner->register(
            new Tool('search_kb', '检索内部知识库（售后政策、配送说明、商品目录）；回答政策/流程/时效类问题前必须先调用', [
                'type' => 'object',
                'properties' => [
                    'query' => ['type' => 'string', 'description' => '用户问题或检索关键词'],
                ],
                'required' => ['query'],
            ]),
            function (array $arguments) use (&$sources): string {
                $query = trim((string) ($arguments['query'] ?? ''));
                if ($query === '') {
                    return (string) json_encode(['results' => []], JSON_UNESCAPED_UNICODE);
                }
                $rows = $this->retriever->retrieve($query);
                $results = [];
                foreach (array_slice($rows, 0, 3) as $row) {
                    $metadata = isset($row['metadata']) && is_array($row['metadata']) ? $row['metadata'] : [];
                    $source = isset($metadata['file']) && is_string($metadata['file'])
                        ? $metadata['file']
                        : (string) preg_replace('/#.*$/', '', (string) ($metadata['source'] ?? '知识库'));
                    $title = (string) ($metadata['heading_path'] ?? $metadata['title'] ?? $source);
                    $text = trim((string) ($row['text'] ?? ''));
                    if ($text === '') {
                        continue;
                    }
                    $results[] = [
                        'source' => $source,
                        'title' => $title,
                        'text' => $text,
                        'score' => round((float) ($row['score'] ?? 0.0), 4),
                    ];
                }
                foreach ($results as $item) {
                    $sources[] = ['source' => $item['source'], 'title' => $item['title'], 'score' => $item['score']];
                }

                return (string) json_encode(['query' => $query, 'results' => $results], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
        );

        $runner->register(
            new Tool('lookup_order', '根据订单号查询订单状态与物流进度', [
                'type' => 'object',
                'properties' => [
                    'order_id' => ['type' => 'string', 'description' => '订单号，例如 ORD-2024-8891'],
                ],
                'required' => ['order_id'],
            ]),
            function (array $arguments): string {
                $orderId = strtoupper(trim((string) ($arguments['order_id'] ?? '')));
                if ($orderId === '' || ! isset($this->orders[$orderId])) {
                    return (string) json_encode(['error' => '未找到订单 '.$orderId], JSON_UNESCAPED_UNICODE);
                }

                return (string) json_encode($this->orders[$orderId], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
        );

        $runner->register(
            new Tool('refund_order', '为订单提交退款申请（需要客服主管人工审批后才会执行）', [
                'type' => 'object',
                'properties' => [
                    'order_id' => ['type' => 'string', 'description' => '订单号'],
                    'reason' => ['type' => 'string', 'description' => '退款原因'],
                ],
                'required' => ['order_id'],
            ]),
            function (array $arguments): string {
                $orderId = strtoupper(trim((string) ($arguments['order_id'] ?? '')));
                if ($orderId === '' || ! isset($this->orders[$orderId])) {
                    return (string) json_encode(['error' => '未找到订单 '.$orderId], JSON_UNESCAPED_UNICODE);
                }
                $record = [
                    'refund_id' => 'RF-'.date('Ymd').'-'.strtoupper(bin2hex(random_bytes(2))),
                    'order_id' => $orderId,
                    'reason' => trim((string) ($arguments['reason'] ?? '')),
                    'status' => 'accepted',
                    'created_at' => date('c'),
                ];
                $existing = $this->cache->get('support:refunds');
                if (! is_array($existing)) {
                    $existing = [];
                }
                $existing[] = $record;
                $this->cache->set('support:refunds', $existing, 86400);

                return (string) json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
        );

        return $runner;
    }

    /**
     * @return array{0: Retriever, 1: int} [hybrid cached retriever, document count]
     */
    private function buildRetriever(string $knowledgeDir, CacheStore $cache): array
    {
        $files = glob(rtrim($knowledgeDir, '/').'/*.md') ?: [];
        sort($files);
        $documents = [];
        foreach ($files as $file) {
            $loaded = (new MarkdownLoader())->load($file);
            $fileName = basename($file);
            foreach ($loaded as $document) {
                if (! $document instanceof Document) {
                    continue;
                }
                // KnowledgeBase 用 (index, source, chunk_index) 生成向量 id，
                // 同一个 source 下每个 Document 的 chunk_index 都从 0 开始会互相覆盖；
                // 这里给每个 Markdown 小节一个唯一 source，并单独保留展示用的文件名。
                $sectionIndex = isset($document->metadata['section_index']) ? (int) $document->metadata['section_index'] : count($documents);
                $document->metadata['file'] = $fileName;
                $document->metadata['source'] = $fileName.'#'.$sectionIndex;
                // MarkdownLoader 只返回标题下的正文；把标题路径拼进索引文本，
                // 让 BM25 / 向量检索能命中"七天无理由退货"这类小节标题。
                $heading = isset($document->metadata['heading_path']) && is_string($document->metadata['heading_path'])
                    ? $document->metadata['heading_path']
                    : (isset($document->metadata['title']) && is_string($document->metadata['title']) ? $document->metadata['title'] : '');
                if ($heading !== '' && strpos($document->content, $heading) === false) {
                    $document = new Document($heading."\n".$document->content, $document->metadata);
                }
                $documents[] = $document;
            }
        }
        if ($documents === []) {
            throw new RuntimeException('知识库目录没有 Markdown 文档: '.$knowledgeDir);
        }

        $kb = new KnowledgeBase(
            new SupportLocalEmbedder(),
            new InMemoryVectorStore(),
            null,
            'support-service',
            4,
            0.01
        );
        $kb->ingest($documents);

        $retriever = RelayFactory::ragRetriever($kb, [
            'hybrid' => ['top_k' => 4, 'over_fetch' => 4, 'vector_weight' => 0.35, 'bm25_weight' => 1.0],
            // 零依赖关键词精排：让同时命中多个查询词的段落排到前面（生产可换 bge-reranker）
            'reranker' => ['type' => 'keyword'],
            'rerank' => ['top_k' => 3, 'over_fetch' => 1],
            'cache' => ['store' => $cache, 'ttl' => 300],
        ]);

        return [$retriever, count($documents)];
    }

    private function sanitizeSessionId(string $sessionId): string
    {
        $clean = preg_replace('/[^A-Za-z0-9_-]+/', '', $sessionId);
        if (! is_string($clean) || $clean === '') {
            return 'anon-'.bin2hex(random_bytes(6));
        }

        return substr($clean, 0, 64);
    }

    /**
     * @return list<string>
     */
    private function toolNames(\Relay\DTO\AgentResult $result): array
    {
        $names = [];
        foreach ($result->toolCalls as $call) {
            if ($call instanceof ToolCall && $call->name !== '') {
                $names[$call->name] = true;
            }
        }

        return array_keys($names);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function defaultOrders(): array
    {
        return [
            'ORD-2024-8891' => [
                'order_id' => 'ORD-2024-8891',
                'status' => '运输中',
                'eta' => '预计明天送达',
                'carrier' => '顺丰速运',
                'tracking_no' => 'SF1234567890',
                'latest' => '快件已到达上海转运中心',
                'items' => ['SKU-7788 旗舰版机械键盘 x1'],
            ],
            'ORD-2024-8892' => [
                'order_id' => 'ORD-2024-8892',
                'status' => '已签收',
                'eta' => '已于今天 10:24 签收',
                'carrier' => '京东物流',
                'tracking_no' => 'JD9876543210',
                'latest' => '本人签收',
                'items' => ['SKU-9901 轻量降噪耳机 x1'],
            ],
            'ORD-2024-8890' => [
                'order_id' => 'ORD-2024-8890',
                'status' => '已退款',
                'eta' => '退款已于 3 个工作日原路退回',
                'carrier' => '顺丰速运',
                'tracking_no' => 'SF1234500000',
                'latest' => '退货已签收，退款完成',
                'items' => ['SKU-5566 标准版机械键盘 x1'],
            ],
        ];
    }
}

/**
 * 可选的本地 .env 文件路径（默认同目录 .env；可用 SUPPORT_ENV_FILE 覆盖）。
 */
function support_env_file(): string
{
    $custom = getenv('SUPPORT_ENV_FILE');
    if (is_string($custom) && trim($custom) !== '') {
        return trim($custom);
    }

    return __DIR__.'/.env';
}

/**
 * 极简 .env 读取：KEY=value、export KEY=value、单双引号、# 注释。
 * 已存在于进程环境的变量优先，不会被 .env 覆盖（方便命令行临时覆盖）。
 */
function support_load_dotenv(?string $path = null): void
{
    static $loaded = [];
    $path = $path ?? support_env_file();
    if (isset($loaded[$path])) {
        return;
    }
    $loaded[$path] = true;
    if (! is_file($path) || ! is_readable($path)) {
        return;
    }
    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if (! is_array($lines)) {
        return;
    }
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#') {
            continue;
        }
        if (stripos($line, 'export ') === 0) {
            $line = trim(substr($line, 7));
        }
        $eq = strpos($line, '=');
        if ($eq === false) {
            continue;
        }
        $name = trim(substr($line, 0, $eq));
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name) !== 1) {
            continue;
        }
        $value = trim(substr($line, $eq + 1));
        if ($value !== '' && ($value[0] === '"' || $value[0] === "'")) {
            $quote = $value[0];
            $value = substr($value, 1);
            $end = strpos($value, $quote);
            if ($end !== false) {
                $value = substr($value, 0, $end);
            }
        } elseif (($hash = strpos($value, ' #')) !== false) {
            $value = rtrim(substr($value, 0, $hash));
        }
        $existing = getenv($name);
        if ($existing !== false && $existing !== '') {
            continue;
        }
        putenv($name.'='.$value);
        $_ENV[$name] = $value;
    }
}

/**
 * 读取配置：进程环境 > .env > 默认值。
 */
function support_env(string $name, ?string $default = null): ?string
{
    support_load_dotenv();
    $value = getenv($name);
    if (! is_string($value) || $value === '') {
        return $default;
    }

    return $value;
}

/**
 * 根据环境变量拼出真实模型配置（demo 模式下 ai_config 为 null）。
 * check-llm.php 与 support_service() 共用同一份解析，改一处即可。
 *
 * @return array<string, mixed>
 */
function support_llm_config(): array
{
    $type = strtolower((string) support_env('LLM_TYPE', 'openai'));
    if ($type === 'google') {
        $type = 'gemini';
    }
    $apiKey = support_env('LLM_API_KEY');
    if ($apiKey === null) {
        $apiKey = support_env('DEEPSEEK_API_KEY', '');
    }
    if (! is_string($apiKey)) {
        $apiKey = '';
    }
    $forceOffline = support_env('SUPPORT_OFFLINE', '0') === '1';

    if ($forceOffline || ($apiKey === '' && $type !== 'ollama')) {
        return [
            'mode' => 'demo',
            'provider' => 'offline-demo',
            'protocol' => 'demo',
            'base_uri' => '',
            'model' => 'support-demo',
            'api_key' => '',
            'timeout' => 0.0,
            'max_retries' => 0,
            'ai_config' => null,
        ];
    }

    $baseUri = (string) support_env('LLM_BASE_URI', '');
    $model = (string) support_env('LLM_MODEL', '');
    $timeout = (float) support_env('LLM_TIMEOUT', '60');
    $maxRetries = max(0, (int) support_env('LLM_MAX_RETRIES', '2'));
    if ($timeout <= 0) {
        $timeout = 60.0;
    }

    $headers = [];
    $rawHeaders = support_env('LLM_HEADERS');
    if ($rawHeaders !== null) {
        $decoded = json_decode($rawHeaders, true);
        if (! is_array($decoded)) {
            throw new InvalidArgumentException(
                'LLM_HEADERS 必须是 JSON 对象，例如 {"X-Tenant":"acme","X-Gateway-Signature":"sig"}'
            );
        }
        foreach ($decoded as $headerName => $headerValue) {
            if (! is_string($headerName) || trim($headerName) === '') {
                continue;
            }
            $headers[$headerName] = $headerValue === null ? null : (string) $headerValue;
        }
    }

    $provider = ['name' => 'llm', 'type' => $type, 'api_key' => $apiKey];
    if ($type === 'anthropic') {
        $baseUri = $baseUri !== '' ? $baseUri : 'https://api.anthropic.com/v1';
        $model = $model !== '' ? $model : 'claude-3-5-sonnet-latest';
    } elseif ($type === 'gemini') {
        $baseUri = $baseUri !== '' ? $baseUri : 'https://generativelanguage.googleapis.com';
        $model = $model !== '' ? $model : 'gemini-2.5-flash';
    } elseif ($type === 'azure') {
        $resource = (string) support_env('LLM_AZURE_RESOURCE', '');
        $deployment = (string) support_env('LLM_AZURE_DEPLOYMENT', '');
        $apiVersion = (string) support_env('LLM_AZURE_API_VERSION', '');
        if ($baseUri === '') {
            if ($resource === '') {
                throw new InvalidArgumentException(
                    'LLM_TYPE=azure 需要设置 LLM_AZURE_RESOURCE（或直接设置完整的 LLM_BASE_URI）'
                );
            }
            $baseUri = 'https://'.$resource.'.openai.azure.com';
            $provider['resource'] = $resource;
        }
        if ($deployment !== '') {
            $provider['deployment'] = $deployment;
        }
        if ($apiVersion !== '') {
            $provider['api_version'] = $apiVersion;
        }
        $model = $model !== '' ? $model : $deployment;
        if ($model === '') {
            throw new InvalidArgumentException('LLM_TYPE=azure 需要设置 LLM_AZURE_DEPLOYMENT 或 LLM_MODEL');
        }
    } elseif ($type === 'ollama') {
        $baseUri = $baseUri !== '' ? $baseUri : 'http://127.0.0.1:11434/v1';
        $model = $model !== '' ? $model : 'qwen2.5';
        if ($apiKey === '') {
            $provider['api_key'] = 'ollama';
            $apiKey = 'ollama';
        }
    } elseif ($type === 'openai') {
        $baseUri = $baseUri !== '' ? $baseUri : 'https://api.deepseek.com/v1';
        $model = $model !== '' ? $model : 'deepseek-chat';
    } else {
        throw new InvalidArgumentException(
            '不支持的 LLM_TYPE "'.$type.'"（可选 openai / anthropic / gemini / azure / ollama）'
        );
    }

    if ($model === '') {
        throw new InvalidArgumentException('请设置 LLM_MODEL（例如 deepseek-chat、qwen-plus、gpt-4o-mini）');
    }
    $provider['base_uri'] = $baseUri;
    if ($headers !== []) {
        $provider['headers'] = $headers;
    }

    $aiConfig = [
        'providers' => [$provider],
        'chain' => ['llm'],
        'model' => $model,
        'timeout' => $timeout,
        'max_retries' => $maxRetries,
        'retry_strategy' => 'exponential',
        'retry_delay_ms' => 300,
    ];

    return [
        'mode' => 'live',
        'provider' => 'llm',
        'protocol' => $type,
        'base_uri' => $baseUri,
        'model' => $model,
        'api_key' => $apiKey,
        'timeout' => $timeout,
        'max_retries' => $maxRetries,
        'ai_config' => $aiConfig,
    ];
}

/**
 * 按环境变量装配服务（单进程内复用实例）。
 */
function support_service(): SupportService
{
    static $service = null;
    if ($service instanceof SupportService) {
        return $service;
    }

    $dataDir = support_env('SUPPORT_DATA_DIR', sys_get_temp_dir().'/relay-support-service');
    $cache = new SupportFileCacheStore((string) $dataDir);
    $config = support_llm_config();

    if ($config['mode'] === 'demo') {
        $provider = new SupportDemoProvider();
        $relay = (new Relay(0, 0))->addProvider($provider);
        $ai = new AI($relay, ['support-demo'], 'support-demo');

        return $service = new SupportService($ai, $cache, [
            'demo' => true,
            'provider_label' => 'offline-demo',
            'model' => 'support-demo',
            'knowledge_dir' => __DIR__.'/knowledge',
        ]);
    }

    /** @var array<string, mixed> $aiConfig */
    $aiConfig = $config['ai_config'];
    $ai = AI::make($aiConfig);

    return $service = new SupportService($ai, $cache, [
        'demo' => false,
        'provider_label' => 'llm',
        'model' => (string) $config['model'],
        'knowledge_dir' => __DIR__.'/knowledge',
    ]);
}
