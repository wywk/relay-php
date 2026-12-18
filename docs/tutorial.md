# 实战教程：从零搭建一个电商客服助手

> 这篇教程用一个**真实场景**把 Relay 的能力串成一条线：从一个只会聊天的机器人，逐步演进成"懂自家商品、能查订单、会看图、答得有出处、还能省钱"的生产级客服助手。每一步都解释**为什么这么做**以及**不做的代价**，而不是罗列 API。
>
> 想直接看能跑的完整代码？见 [`examples/tutorial-support-bot.php`](../examples/tutorial-support-bot.php)——离线、零 API key，把本文所有阶段串在一个脚本里。

## 你会造出什么

一个客服助手，能处理四类问题：

1. **政策咨询**（"七天无理由怎么退？"）→ 从你自己的商品/售后文档里找答案，带 `[1]` 出处
2. **订单查询**（"订单 ORD-2024-8891 到哪了？"）→ 调用你的订单系统工具拿实时数据
3. **退款申请**（"商品破损，帮我退款"）→ 调用退款工具前**暂停等人工审批**，批准后从断点恢复执行
4. **看图问答**（用户上传商品截图："这个型号是哪款？"）→ 图片 + 文字一起发给视觉模型

沿途会依次加上：混合检索、Rerank 精排、检索缓存、Prompt Caching、上下文预算、工具/Agent 循环、流式输出、降级链与生产配置、**延迟审批与恢复**、**评测回归（基线对比 + CI 门禁）**。

## 前置约定

- PHP 7.4+，Composer 装好 `relay-php/relay`
- 教程里的"生产版"代码片段需要真实的 API key（DeepSeek / OpenAI / Anthropic 任选）；**配套示例用 MockHandler 离线模拟，不需要 key**
- 全程零第三方依赖——所有"额外能力"（缓存、向量库）都可用内置的纯 PHP 实现起步

---

## 第 0 步：最小可跑版本——先把"能聊天"跑通

任何 AI 应用的地基都是"模型能回话"。Relay 的最短路径是 `AI` 门面：

```php
use Relay\AI;

$ai = AI::preset('deepseek', getenv('DEEPSEEK_API_KEY'));
echo $ai->ask('用一句话介绍你自己。');
```

`AI::preset()` 用内置预设填好 base_uri 和协议类型，你只给 key。它内部就是 `RelayFactory::fromArray()` + 默认 provider 链，等于把网关、重试、降级都配好了。

**为什么先做这步**：后面所有能力（RAG、工具、视觉）最终都是"往请求里塞内容"，如果最朴素的请求都发不出去，问题会混在一起。先跑通它，确认 key 和网络没问题。

**不做的代价**：直接堆 RAG，报错时分不清是检索没命中、还是请求本身没发出去。

> 完全控制和降级链写法见 [getting-started.md](./getting-started.md) 的"第一个请求"与"降级链"。

---

## 第 1 步：让助手"懂你家业务"——接入知识库

通用模型不知道你的退货政策。把文档喂给它，这叫 RAG（检索增强生成）：

```php
use Relay\AI;
use Relay\RelayFactory;

// ① 知识库：embedding 负责把文字变成向量，向量库负责存和搜
$kb = RelayFactory::knowledgeBase([
    'embedder' => [
        'name' => 'siliconflow',
        'api_key' => getenv('SILICONFLOW_API_KEY'),
        'base_uri' => 'https://api.siliconflow.cn/v1',
        'model' => 'BAAI/bge-m3',   // 免费、中英双语、1024 维
    ],
    'index' => 'support',
    'top_k' => 5,
    'min_score' => 0.25,
]);

// ② 入库：文档加载器按 Markdown 标题切段，自动带 heading_path 出处
$kb->ingest(
    RelayFactory::documentLoader(['type' => 'directory'])->load(__DIR__.'/docs')
);

// ③ 接到 AI 门面
$ai = AI::make([
    'providers' => [
        ['name' => 'deepseek', 'api_key' => getenv('DEEPSEEK_API_KEY')],
    ],
    'model' => 'deepseek-chat',
    'knowledge_base' => $kb,
]);

$result = $ai->answerWithContext('七天无理由退货怎么操作？');
echo $result['answer'];
print_r($result['sources']);  // 带 id / text / metadata，可渲染"参考来源"
```

**为什么用 bge-m3**：它免费、支持中英文、原生 1024 维，且硅基流动提供 OpenAI-compatible `/embeddings` 端点，Relay 零改造接入。如果你的生成端用 DeepSeek（它自己没有 embeddings 接口），正好配一个独立 embedding 服务。（更多免费选择见 [embeddings.md](./rag/embeddings.md) 与 [getting-started.md](./getting-started.md)。）

**为什么要文档加载器而不是自己切**：`documentLoader` 按标题层级切段，每段保留 `heading_path` 祖先链，回答时能引用"《售后政策》> 退货流程"这样的真实出处，而不是一个没有上下文的字符串。见 [document-loaders.md](./rag/document-loaders.md)。

**不做的代价**：模型只会凭训练数据瞎猜你的政策，答错且无法追溯。

> 向量库默认纯内存，进程重启就没了。生产跨进程共享要换 Milvus，见 [milvus-deployment.md](./rag/milvus-deployment.md)。

---

## 第 2 步：让检索更准——混合检索 + Rerank

纯向量检索有一个典型失败：**订单号、型号这类精确字符串**。用户问"ORD-2024-8891 到哪了"，向量相似度对这种唯一编号几乎没有区分度。解决办法是再叠一路关键词检索（BM25），然后融合：

```php
// 把 RAG 默认链路换成"混合检索 + 可选精排"
$ai = AI::make([
    'providers' => [['name' => 'deepseek', 'api_key' => getenv('DEEPSEEK_API_KEY')]],
    'model' => 'deepseek-chat',
    'knowledge_base' => $kb,
    'rag' => [
        'hybrid' => ['top_k' => 5, 'over_fetch' => 4],   // 每路先召回 20 条再融合
        'reranker' => [
            'type' => 'cohere',
            'api_key' => getenv('SILICONFLOW_API_KEY'),
            'base_uri' => 'https://api.siliconflow.cn/v1',
            'model' => 'BAAI/bge-reranker-v2-m3',        // 免费，兼容 /rerank
        ],
        'rerank' => ['top_k' => 3, 'over_fetch' => 4],   // 精排后只留最相关的 3 条
    ],
]);
```

这行 `rag` 配置做了三件事（见第 4 步的性能说明）：

1. **向量召回**：语义相近的段落
2. **BM25 召回**：订单号、型号、专有名词的精确命中
3. **RRF 融合 + Rerank 精排**：按名次融合两路（免量纲归一化），再让交叉编码器重排一次，把最相关的 3 条喂给模型

**为什么 RRF 用名次而不是分数**：向量相似度和 BM25 分数是两个不可比的量纲，直接加权相加没有意义；按名次融合天然回避了归一化问题。这是 Relay `HybridRetriever` 的默认算法。

**为什么 rerank 要 over-fetch**：精排模型要在候选集里挑最好的，候选太少（比如只给 top 3）等于没得挑。先多召回（`top_k × over_fetch`），精排后再截断，质量才上得去。

**为什么 reranker 用硅基流动免费的 bge-reranker-v2-m3**：它兼容 Cohere `/rerank` 协议且长期免费，等于把精排环节也变成零成本。不想引入网络依赖？把 `reranker` 删掉，Relay 默认用零依赖的关键词精排兜底——只是质量弱一些。见 [rerank.md](./rag/rerank.md) 与 [hybrid-search.md](./rag/hybrid-search.md)。

**版本提示**：BM25 索引在 v1.18 起会随 `ingest()` 写进缓存后端（Redis / 框架缓存都行）。生产环境务必给 `knowledgeBase` 配一个 `bm25_store`，否则进程重启后关键词那一路会静默失效，混合检索悄悄退化成纯向量。见 [knowledge-base.md](./rag/knowledge-base.md)。

---

## 第 3 步：答得有出处、不啰嗦——上下文预算与引用

把检索到的段落拼进 Prompt 时，有两个坑：

- **无预算**：top_k=5 × 每段 800 字，很容易顶爆模型上下文窗口
- **有编号没引用**：段落被标成 `[1] [2]`，但 system prompt 没要求模型用编号引用，前端的"参考来源"就成了摆设

v1.18 起这两个都内置了：

```php
$result = $ai->answerWithContext(
    '七天无理由退货怎么操作？',
    null,   // system：null 用内置指令（要求用 [n] 引用，中英自动）
    null,   // model：null 用默认
    [],     // retrievalOptions
    ['max_context_tokens' => 2000, 'locale' => 'zh']  // contextOptions
);
// $result['sources'] 已按实际注入的段落截断，编号与 prompt 一一对应
```

`max_context_tokens` 按相关性顺序累加，超预算就停（至少保留 1 条），并对保留段落**连续重编号**——不会出现 `[1][3]` 的跳号。返回的 `sources` 同步截成实际注入的子集，所以前端渲染的引用编号与模型看到的编号严格对应。

**为什么这一步不能省**：这是投入产出比最高的一处改动——既防了上下文溢出报错，又让"带出处回答"真正闭环。英文项目把 `locale` 设为 `en`，内置指令自动切换成英文版。

> 底层实现：`AI::formatContext()` 复用 `MessageWindow::estimateTokens()`（CJK 1 字 ≈ 1 token / ASCII 4 字 ≈ 1 token）做粗估。见 [context-window.md](./context-window.md)。

---

## 第 4 步：省钱与提速——两层缓存

客服场景高频重复问题（"怎么退货"一天问几百次）非常适合缓存。Relay 有两层，各管一段：

**① 检索缓存**——命中时连 embedding 和向量库都不调用：

```php
use Relay\RelayFactory;
use Relay\Retrieval\ArrayCache;   // 生产换 Redis / 框架缓存

$store = new ArrayCache();
$retriever = RelayFactory::ragRetriever($kb, [
    'hybrid' => ['top_k' => 5],
    'cache' => ['store' => $store, 'ttl' => 300],  // 缓存放最外层
]);
$ai = $ai->withRetriever($retriever);
```

缓存放在**最外层**是关键：命中直接返回已排好序的结果，跳过向量检索、BM25、以及（如果开了）按次计费的 rerank 调用。见 [retrieval-cache.md](./rag/retrieval-cache.md) 与 [cache-integrations.md](./rag/cache-integrations.md)。

**② Prompt Caching**——缓存稳定的系统提示词 + 长 RAG 上下文前缀，命中部分按缓存价（通常 1/10）计费：

```php
use Relay\DTO\Message;

// Anthropic 需要显式断点；OpenAI / DeepSeek 自动缓存，无需打点
$ai->ask($question, Message::cachedSystem($longSystemPrompt)->content);
```

更稳妥的做法是把缓存断点直接放进请求里的 system 消息。`Message::cachedSystem()` 在 Anthropic 协议下会生成 `cache_control: ephemeral` 断点，让长系统提示 + RAG 前缀跨调用命中缓存。见 [prompt-caching.md](./prompt-caching.md)。

**为什么两层都要**：检索缓存省的是"检索这段计算"，Prompt Caching 省的是"模型读前缀的钱"。前者省时间、后者省钱，互不替代。

**不做的代价**：每次重复提问都全量跑一遍检索 + 全价读一遍长 Prompt，成本和延迟都翻倍。

---

## 第 5 步：让助手能"干活"——工具调用与 Agent 循环

客服不止要回答，还要**查订单、改地址**。模型本身不能执行任何操作，它只返回"我要调用工具"的意图，执行权始终在你手里——这是 Relay 的安全边界。

定义工具 + 交给 AgentRunner 自动跑完循环：

```php
use Relay\DTO\Tool;
use Relay\Agent\AgentRunner;

$lookup = new Tool(
    'get_order_status',
    '根据订单号查询配送状态',
    [
        'type' => 'object',
        'properties' => ['order_id' => ['type' => 'string', 'description' => '订单号']],
        'required' => ['order_id'],
    ]
);

// AgentRunner：模型调工具 → 你执行 → 结果回填 → 模型继续，带最大轮数与循环检测
$agent = (new AgentRunner($ai->relay(), ['deepseek'], 'deepseek-chat', null, [
    'max_turns' => 5,      // 最多 5 轮模型调用
    'max_repeats' => 3,    // 同一工具重复 3 次就停，防止烧钱
]))->register($lookup, static function (array $args): string {
    // 真正的查询在你的业务代码里；Relay 绝不替你执行工具
    return json_encode(['status' => '运输中', 'eta' => '明天'], JSON_UNESCAPED_UNICODE);
});

$result = $agent->run('帮我查一下订单 ORD-2024-8891 到哪了');
echo $result->answer;
```

**为什么用 AgentRunner 而不是手写 while 循环**：它内置了最大轮数、循环检测（防止模型反复调同一个工具烧钱）、并行工具执行（v1.14 起支持，多个独立工具同时发）、以及结果严格按原调用顺序回填。见 [agent.md](./agent.md) 与 [function-calling.md](./function-calling.md)。

**并行提示**：如果一轮里模型要查多个订单，`AgentRunner` 默认并行执行（`parallel_tools: true`）。工具执行器实现 `AsyncToolExecutor` 契约并返回 Guzzle Promise 即可真并发；普通同步工具会被自动包装，安全但串行。

---

## 第 6 步：看懂图片——Vision

用户会直接甩商品截图问"这个型号是哪款"。v1.19 起图片是一等公民：

```php
use Relay\DTO\ImagePart;

$answer = $ai->askVision(
    '这是什么型号？',
    [ImagePart::fromPath('/tmp/product.jpg')],   // 也可 fromBase64 / fromUrl / fromDataUri
    '你是商品识别助手。'
);
```

同一条消息在 OpenAI 协议下渲染成 `image_url` 块、在 Anthropic 下渲染成 `image` source 块，同步/异步/流式三条路径都一致。本地文件按扩展名推断 mime（零依赖），远程 URL 交给厂商服务端拉取。

**为什么用 fromUrl 传大图**：base64 会让体积膨胀约 33%，且图片 token 按分辨率计费。能公网访问的图片直接给 URL，省带宽。见 [vision.md](./vision.md)。

---

## 第 7 步：像聊天一样流式输出

客服场景首字延迟比总耗时更影响体验。`askStream()` 只产出非空文本块：

```php
foreach ($ai->askStream('退货流程是什么？') as $chunk) {
    echo $chunk;  // 直接 flush 给前端（SSE）
    flush();
}
```

要拿完整的增量信息（role、finish_reason、usage），用底层的 `$ai->relay()->stream()`。一个可直接用 `php -S` 起的 SSE 端点见 `examples/sse-endpoint.php`。见 [getting-started.md](./getting-started.md) 的"流式输出"。

---

## 第 8 步：上生产——可靠性、安全与框架集成

本地跑通后，把这几件事配齐（全用数组配置，无需改代码）：

```php
use Relay\RelayFactory;

$ai = AI::make([
    'providers' => [
        ['name' => 'primary', 'api_key' => getenv('PRIMARY_KEY'), 'base_uri' => '...'],
        ['name' => 'fallback', 'api_key' => getenv('FALLBACK_KEY'), 'base_uri' => '...'],
    ],
    'max_retries' => 2,
    'retry_strategy' => 'exponential',        // 指数退避 + jitter，429 优先听 Retry-After
    'failure_threshold' => 3,                  // 连续 3 次失败熔断 primary
    'reset_timeout_ms' => 30000,
    'middleware' => [
        ['type' => 'redaction', 'preset' => 'common', 'include_system' => false],  // 抹掉手机号/邮箱/身份证
    ],
    'on_retry' => function (string $p, int $attempt, Throwable $e, int $delay): void {
        // 上报监控
    },
    'logger' => $psr3Logger,                   // relay.chat.ok / relay.chat.retry / relay.circuit.*
]);
```

要点：

- **降级链**：primary 挂了自动切 fallback，用户无感。见 [reliability.md](./reliability.md)。
- **脱敏中间件**：请求离开进程前抹掉 PII，避免把用户手机号发给模型。见 [middleware-and-batch.md](./middleware-and-batch.md)。
- **框架集成**：Laravel / Hyperf / ThinkPHP / Symfony 都有 ServiceProvider / ConfigProvider 自动发现，配置文件填 key 即用。见 [frameworks.md](./frameworks.md) 与 [rag/framework-integration.md](./rag/framework-integration.md)。

**上线前清单**（完整版见 README 的 Production checklist）：

- [ ] embedding 维度与向量库 dimension 一致（bge-m3 = 1024）
- [ ] BM25 索引配了跨进程共享的 `bm25_store`
- [ ] 检索缓存与 Prompt Caching 都开了
- [ ] 上下文预算 `max_context_tokens` 按模型窗口设好
- [ ] 降级链 + 熔断 + 脱敏 + 日志钩子齐全

---

## 第 9 步：涉及钱的操作用人工审批——延迟审批与恢复

前面第 5 步里，模型说查订单就直接查了——查询是只读的，自动执行没问题。但**退款**不一样：一旦 `refund_order` 执行就真的产生业务副作用，不能让模型一句话直接拍板。

Relay 提供两种审批方式，选一种即可：

- **同步钩子 `on_approval`**：同一进程里立刻决定（返回 `true` 允许 / `false` 或字符串理由拒绝），适合"金额小于 100 元自动过、否则转人工"这类轻量规则或 CLI 交互。
- **延迟审批（生产推荐）**：`defer_approvals => true` 时，模型请求工具后 Runner **先不执行任何工具**，把待审批调用写进 `CheckpointStore` 并返回 `stopReason = 'awaiting_approval'`；等工单系统/主管异步审批后，再 `resumeRun()` 从断点继续：

```php
use Relay\Agent\AgentRunner;
use Relay\Agent\ApprovalQueue;
use Relay\Agent\CheckpointStore;
use Relay\Retrieval\ArrayCache;

$checkpoints = new CheckpointStore(new ArrayCache(), 3600);   // 生产换 Redis/数据库 CacheStore
$runner = new AgentRunner($ai->relay(), ['deepseek'], 'deepseek-chat', null, [
    'checkpoints'     => $checkpoints,      // runResumable/resumeRun 必需
    'defer_approvals' => true,               // 有工具调用就暂停，等人工决定
    'approval_timeout' => 3600,              // 超时未审批 → 全部按拒绝处理（fail closed）
    'max_turns'       => 4,
    'on_awaiting_approval' => function (string $runId, $result): void {
        // 发工单 / 企业微信 / 邮件通知审批人
    },
]);
$runner->register($refundTool, $refundHandler);   // refund_order 真正执行退款申请

$queue = new ApprovalQueue($checkpoints);
$paused = $runner->runResumable('refund:ORD-2024-8891', '订单商品破损，帮我申请退款');
// $paused->stopReason === 'awaiting_approval'，refundHandler 还没执行
// $paused->pendingToolCalls 列出待审批调用（每个都有 id）

$queue->approve('refund:ORD-2024-8891', $paused->pendingToolCalls[0]->id);
// 拒绝：$queue->reject($runId, $callId, '超出 7 天无理由退货期限')
$finished = $queue->resume($runner, 'refund:ORD-2024-8891');   // 执行获批工具 → 模型基于结果收尾
echo $finished->answer;
```

**为什么用延迟审批而不是在请求里同步等**：退款的审批人可能十分钟后才处理，不能让 PHP-FPM 请求一直挂着；`runResumable()` 把状态落盘后立刻返回，Web 层可以渲染"待审批"、审批接口调 `approve()/reject()`，后台 worker 定时跑 `$queue->resumeAll($runner)` 和 `$queue->expireOverdue($runner)`。同一次运行被暂停、恢复、甚至恢复中途进程崩溃，都不会重复执行已获批或已完成的工具（每个工具结果落盘一次检查点），也不会被两个 worker 同时恢复（运行租约）。

**审批超时是 fail-closed**：`approval_timeout` 过期后，即使有人后来点了批准也会被忽略，所有待审批调用按拒绝处理，模型会收到"工具被拒绝"的结果并据此改口（比如提示用户转人工）。被拒绝的工具输出形如 `{"error":"Tool \"refund_order\" was rejected by the approval policy: 超出 7 天无理由退货期限"}`，和其他工具错误一样回填给模型。

**不做的代价**：让模型直接触发退款/删数据/发短信，一次误判就是真实资损；审批逻辑混在业务回调里，失败了无法续跑、进程重启就丢状态。

> 完整状态机与并发租约细节见 [断点续跑与延迟审批](./checkpointing.md) 和 [异步审批队列](./approval-queue.md)。

---

## 第 10 步：改 Prompt / 换模型后怎么不翻车——评测回归

上线后总要改：换 cheaper 模型、调 system prompt、改 chunk 大小、换 rerank 配置。肉眼看起来"应该没问题"，但很可能某类问题悄悄答错了。评测回归就是给客服机器人建一套**固定用例集 + 自动断言**，每次改动跑一遍并与上次基线对比。

配套的离线评测套件 [`examples/support-bot-eval.php`](../examples/support-bot-eval.php) 覆盖三条真实链路：

```php
use Relay\Evaluation\EvalCase;
use Relay\Evaluation\EvalChecks;
use Relay\Evaluation\EvalSuite;

$suite = new EvalSuite('support-bot-regression', [
    // 1) 普通 FAQ：答案要点 + 不允许推给人工
    new EvalCase('faq-refund', '退款多久到账？', [
        EvalChecks::contains(['7 个工作日', '原路退回']),
        EvalChecks::notContains(['人工客服', '不知道']),
    ], ['mode' => 'text', 'tags' => ['faq']]),

    // 2) RAG：答案要点 + 出处文件正确
    new EvalCase('rag-return-policy', '七天无理由退货怎么操作？', [
        EvalChecks::contains(['申请退货', '原路退款']),
        EvalChecks::sourcesContain('售后政策.md'),
    ], ['mode' => 'rag', 'tags' => ['rag']]),

    // 3) Agent：必须查订单工具、不能误调退款、答案包含物流结果
    new EvalCase('agent-order-lookup', '帮我查订单 A-1001 的物流', [
        EvalChecks::toolsUsed(['lookup_order']),
        EvalChecks::toolsNotUsed(['refund_order']),
        EvalChecks::contains('已发货'),
    ], [
        'mode' => 'agent',
        'agent' => ['max_turns' => 4],
        'tools' => static function (AgentRunner $runner): void {
            $runner->register($lookupOrderTool, $lookupOrderHandler);
        },
        'tags' => ['agent'],
    ]),
], ['system' => '你是电商客服助手，只依据资料和工具返回回答。']);

return [
    'ai' => $ai,                    // 接真实项目时换成真实 provider 的 AI
    'suite' => $suite,
    'evaluator' => ['temperature' => 0.0],   // 低温保证可复现
];
```

命令行跑基线并保存 JSON 报告：

```bash
# 1) 基线：3/3 用例通过，退出码 0
php tools/eval.php examples/support-bot-eval.php --json=baseline.json

# 2) 正常改动后对比：无回归，退出码 0
php tools/eval.php examples/support-bot-eval.php --baseline=baseline.json

# 3) 模拟"换模型把退款 FAQ 答坏了"：检测到回归，退出码 3
SUPPORT_BOT_MODE=bad php tools/eval.php examples/support-bot-eval.php \
    --baseline=baseline.json --markdown=report.md
```

回归时报告会直接指出哪个用例、哪条断言退化：

```
- pass rate (common cases): -33.3%
- regressions: faq-refund
  - faq-refund: contains("7 个工作日", "原路退回") — missing "7 个工作日", "原路退回"
  - faq-refund: notContains("人工客服", "不知道") — unexpected "人工客服"
```

也可以不经过 CLI，在 PHP 里直接对比（教程脚本第 10 步就是这么跑的）：

```php
$report = (new Evaluator($ai))->run($suite);
$baseline = EvalReport::fromJson(file_get_contents('baseline.json'));
$diff = $report->compare($baseline);
if ($diff['has_regressions']) {
    // 阻止发布 / 告警
}
```

**为什么值得做**：`Evaluator` 支持 `text / json / rag / agent / custom` 五种链路，断言能用 `contains / notContains / schema / jsonPath / sourcesContain / toolsUsed / toolsNotUsed / custom` 组合出业务规则；`compare()` 只在**共同用例**上算通过率、平均分、成本与 p95 延迟差值，新增/删除用例不会伪装成回归，并同时给出用例级与断言级退化。`tools/eval.php` 的退出码 `0/1/2/3` 可以直接作为 CI 门禁：改 Prompt 的 PR 必须先过评测。用例里还可以挂 `custom()` 接 LLM-as-judge 或 embedding 相似度，按需加深。

**不做的代价**：每次"小改动"靠人工抽测，回归往往等客户投诉才发现；没有基线 diff，也无法判断改动是变好还是变差。

> 更多断言、成本/延迟统计、tag 分组与报告格式见 [评测回归](./evaluation.md)。

---

## 完整代码与运行

配套示例 [`examples/tutorial-support-bot.php`](../examples/tutorial-support-bot.php) 把上面所有 11 个阶段串成一个离线脚本——用 MockHandler 模拟模型、用关键词 embedder 代替 bge-m3，**不需要任何 API key**：

```bash
php examples/tutorial-support-bot.php
```

你会看到分阶段输出：建库 → 混合检索命中订单号 → 精排 → 缓存命中 → 带 [n] 引用的回答 → 工具调用 → 看图问答 → 流式 → 生产降级 → 退款审批暂停与恢复 → 评测回归基线对比。它是理解整条链路最快的方式，也是你改造自己项目时的骨架。

配套评测套件 [`examples/support-bot-eval.php`](../examples/support-bot-eval.php) 可直接交给 `tools/eval.php` 在 CI 里跑基线对比（见第 10 步）；离线脚本里的脚本化 Provider 换成 `RelayFactory` 构建的真实 `AI` 即可复用到生产。

## 下一步

- 想把这套客服机器人真正上线（Web 聊天页 + SSE + 真实模型 + 跨请求会话 + 审批接口）？继续 [实战教程（二）：AI 客服服务](./tutorial-ai-service.md)。
- 想深挖某一环？从 [文档索引](../README.md#documentation) 进入对应专题。
- 想知道哪些能力是"零依赖默认、哪些需要外部服务"？见各专题文档开头的说明。
- 所有能力都是**追加式 API**（v1.0 冻结），升级不会破坏你已写的代码。
