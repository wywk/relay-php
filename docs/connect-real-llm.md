# 接入真实模型：照着配

> v2.16.1 · 配套模板：[`examples/support-service/env.example`](../examples/support-service/env.example) · 自检脚本：[`examples/support-service/check-llm.php`](../examples/support-service/check-llm.php)
> 前置阅读：[AI 客服端到端教程](./tutorial-ai-service.md)、[Provider 接入](./providers.md)、[配置参考](./configuration.md) · 最小代码示例：[`examples/quickstart.php`](../examples/quickstart.php)

这篇不讲原理，只给**可以直接照抄的配置**：先让示例 AI 客服接上真实模型并验证，再给出在你自己的 PHP 项目里接同一个模型的最小代码。

## 1. 接上 AI 客服服务

### 一键交互式（推荐）

```bash
php examples/support-service/setup.php
```

脚本会读取 `env.example`，把 **12 家厂商配置逐条列出来**（协议 / 端点 / 默认模型 / 是否要 key）；输入编号（或 id）、粘贴 key，就自动生成 `examples/support-service/.env`（权限 0600）并询问是否立即启动服务；Azure 会额外问资源名和部署名，火山方舟会问推理接入点 ID。

非交互写法（适合脚本/CI）与只看配置：

```bash
# 逐条列出 12 家厂商配置，不写文件
php examples/support-service/setup.php --list

# 直接生成 .env 并启动
php examples/support-service/setup.php --provider=deepseek --key=sk-xxx --start

# 换厂商 / 换端口 / 写指定文件 / 覆盖已有 .env
php examples/support-service/setup.php --provider=qwen --key=sk-xxx --port=8081 --force
php examples/support-service/setup.php --provider=ollama --start          # 本地 Ollama 无需 key
php examples/support-service/setup.php --provider=azure --key=az-key \
    --azure-resource=my-resource --azure-deployment=gpt-4o-mini --start
```

可用 `--provider`：`deepseek` / `qwen` / `kimi` / `zhipu` / `siliconflow` / `openai` / `openrouter` / `ark` / `ollama` / `anthropic` / `gemini` / `azure`（或直接写编号 1–12）；完整参数见 `setup.php --help`。

### 手动三步（想自己控制 .env 内容时）

```bash
# 1) 复制配置模板（.env 已加入 .gitignore，不会被提交）
cp examples/support-service/env.example examples/support-service/.env

# 2) 编辑 .env：默认已选 DeepSeek，只需把 LLM_API_KEY=sk-xxx 换成你的 key
#    换其它厂商：保留对应那一组，注释掉默认的 DeepSeek 块

# 3) 先自检，再启动
php examples/support-service/check-llm.php --service
php -S 127.0.0.1:8080 examples/support-service/server.php
```

`check-llm.php --service` 全部是 `[ OK ]` 再启动；浏览器打开 `http://127.0.0.1:8080/`，右上角徽章会显示模型名（`/api/health` 里 `mode` 为 `live`）。

最简 `examples/support-service/.env` 其实只要四行（其余都有默认值）：

```ini
LLM_TYPE=openai
LLM_API_KEY=sk-你的key
LLM_BASE_URI=https://api.deepseek.com/v1
LLM_MODEL=deepseek-chat
```

> 不创建 `.env`、也不设任何 key 时，服务自动用内置脚本模型离线演示，无需外部依赖。
> 进程环境变量优先于 `.env`，临时切模型可直接命令行覆盖：`LLM_MODEL=deepseek-chat php -S 127.0.0.1:8080 examples/support-service/server.php`。

## 2. 常见厂商配置速查

把 `.env` 里对应的几行取消注释、填 key 即可（`env.example` 里已按顺序写好 12 个配置块）：

| 厂商 / 服务 | `LLM_TYPE` | `LLM_BASE_URI` | `LLM_MODEL` 示例 | 备注 |
| --- | --- | --- | --- | --- |
| DeepSeek | `openai` | `https://api.deepseek.com/v1` | `deepseek-chat` | 默认配置，支持工具调用 |
| 通义千问（DashScope） | `openai` | `https://dashscope.aliyuncs.com/compatible-mode/v1` | `qwen-plus` | OpenAI 兼容模式 |
| Moonshot Kimi | `openai` | `https://api.moonshot.cn/v1` | `moonshot-v1-8k` | |
| 智谱 GLM | `openai` | `https://open.bigmodel.cn/api/paas/v4` | `glm-4` | 注意 `/api/paas/v4` 路径 |
| 硅基流动 SiliconFlow | `openai` | `https://api.siliconflow.cn/v1` | `deepseek-ai/DeepSeek-V3` | 模型名带厂商前缀 |
| OpenAI 官方 | `openai` | `https://api.openai.com/v1` | `gpt-4o-mini` | |
| OpenRouter | `openai` | `https://openrouter.ai/api/v1` | `openai/gpt-4o-mini` | 模型名用 `厂商/模型` |
| 火山方舟 / 豆包 | `openai` | `https://ark.cn-beijing.volces.com/api/v3` | `ep-xxxxxxxx` | 填推理接入点 ID 或模型名 |
| 本地 Ollama | `ollama` | `http://127.0.0.1:11434/v1` | `qwen2.5` | 无需 key；先 `ollama pull qwen2.5` |
| Anthropic Claude | `anthropic` | `https://api.anthropic.com/v1` | `claude-3-5-sonnet-latest` | 原生协议，`x-api-key` 鉴权 |
| Google Gemini | `gemini` | `https://generativelanguage.googleapis.com` | `gemini-2.5-flash` | 原生协议 |
| Azure OpenAI | `azure` | 可留空，用下方资源名推导 | 默认取部署名 | 需 `LLM_AZURE_RESOURCE` + `LLM_AZURE_DEPLOYMENT` |

Azure 单独一组变量（`LLM_BASE_URI` 可留空）：

```ini
LLM_TYPE=azure
LLM_API_KEY=azure-key
LLM_AZURE_RESOURCE=my-resource
LLM_AZURE_DEPLOYMENT=gpt-4o-mini
LLM_AZURE_API_VERSION=2024-10-21
LLM_MODEL=gpt-4o-mini
```

完整环境变量表：

| 变量 | 默认 | 作用 |
| --- | --- | --- |
| `LLM_TYPE` | `openai` | 协议：`openai` / `anthropic` / `gemini`（`google` 别名）/ `azure` / `ollama` |
| `LLM_API_KEY` | — | 模型服务 key；也兼容旧变量 `DEEPSEEK_API_KEY` |
| `LLM_BASE_URI` | 按 `LLM_TYPE` | 端点地址；`openai` 默认 `https://api.deepseek.com/v1` |
| `LLM_MODEL` | 按 `LLM_TYPE` | 模型 ID；`openai` 默认 `deepseek-chat` |
| `LLM_TIMEOUT` | `60` | 单次请求超时（秒） |
| `LLM_MAX_RETRIES` | `2` | 失败重试次数（指数退避 + 抖动） |
| `LLM_HEADERS` | — | 额外请求头 JSON，企业网关/租户路由用：`{"X-Tenant":"acme"}` |
| `LLM_AZURE_RESOURCE` / `LLM_AZURE_DEPLOYMENT` / `LLM_AZURE_API_VERSION` | — | `LLM_TYPE=azure` 用 |
| `SUPPORT_ENV_FILE` | 同目录 `.env` | 想用别的 env 文件时指定路径 |
| `SUPPORT_OFFLINE=1` | — | 配了 key 也强制离线演示 |
| `SUPPORT_DATA_DIR` | 系统临时目录 | 会话 / 审批 / 缓存目录 |

> 业务需要 **function calling**（`search_kb` / `lookup_order` / `refund_order`），请选择支持工具调用的模型，例如 `deepseek-chat`、`qwen-plus`、`gpt-4o-mini`。`glm-4`、`moonshot-v1-8k` 等按厂商当前文档确认；自检的第 2 步会直接验证这一点。

## 3. 用自检脚本确认配对了

```bash
php examples/support-service/check-llm.php             # 配置 + 连通性 + 工具调用
php examples/support-service/check-llm.php --service   # 再加一步：走完整客服链路（search_kb）
php examples/support-service/check-llm.php --json      # 机器可读，适合脚本/CI
```

正常输出示例（key 会被打码）：

```
Relay 真实模型配置
  .env     : .../examples/support-service/.env (已加载)
  协议     : openai
  model    : deepseek-chat
  base_uri : https://api.deepseek.com/v1
  api_key  : sk-***abcd
  timeout  : 60s, max_retries: 2

[ OK ] 模型连通性（chat）：回答 "OK"（842 ms，tokens 12/2）
[ OK ] 工具调用（function calling）：模型调用 get_weather({"city":"北京"})，2 轮完成，最终回答 "北京今天晴，25℃。"
[ OK ] 客服服务链路（--service）：工具 search_kb，1530 ms，回答 "根据《售后政策.md》的说明：..."
```

脚本做三件事：

1. **连通性**：用 `AI::make()` 发一条最小 chat，确认 key、端点、模型名与计费余额都没问题；
2. **工具调用**：注册一个 `get_weather` 工具，跑一次 `AgentRunner` 两轮循环，确认模型真的会发起 function call（客服服务的三个工具都依赖它）；
3. **`--service`（可选）**：通过 `SupportService::chat()` 问"七天无理由退货怎么操作？"，确认知识库检索工具 `search_kb` 被调用、答案带来源。

退出码 `0` 全部通过、`1` 配置或调用失败、`2` 参数错误。失败时会打印可操作的排查提示。

## 4. 在自己项目里接真实模型（最小代码）

### 4.1 最快：一行预设

```php
use Relay\AI;

$ai = AI::preset('deepseek', getenv('DEEPSEEK_API_KEY'));
echo $ai->ask('用一句话介绍 PHP');

// 预设名：deepseek / qwen / kimi / zhipu / siliconflow / openai / claude / ollama / gemini
// 换模型：AI::preset('deepseek', $key, 'deepseek-reasoner')
// 透传其它选项：AI::preset('deepseek', $key, null, ['timeout' => 60, 'max_retries' => 2])
```

### 4.2 推荐：显式配置（和 `env.example` 一一对应）

```php
use Relay\AI;

$ai = AI::make([
    'providers' => [[
        'name' => 'llm',
        'type' => getenv('LLM_TYPE') ?: 'openai',   // openai | anthropic | gemini | azure | ollama
        'api_key' => getenv('LLM_API_KEY'),
        'base_uri' => getenv('LLM_BASE_URI') ?: 'https://api.deepseek.com/v1',
        // 企业网关 / 租户路由需要额外请求头时：
        // 'headers' => ['X-Tenant' => 'acme'],
    ]],
    'chain' => ['llm'],
    'model' => getenv('LLM_MODEL') ?: 'deepseek-chat',
    'timeout' => 60,
    'max_retries' => 2,
    'retry_strategy' => 'exponential',
    'retry_delay_ms' => 300,
]);

echo $ai->ask('用一句话介绍 PHP');

foreach ($ai->askStream('写一段 50 字的产品文案') as $chunk) {
    echo $chunk;
    flush();
}
```

`examples/support-service/app.php` 里的 `support_llm_config()` 就是把上面的逻辑按环境变量拼出来，`check-llm.php` 与 `support_service()` 共用它——照抄那一段即可得到与本教程完全一致的配置解析（多协议、`.env`、超时、重试、自定义头）。

### 4.3 Claude / Gemini / Azure / Ollama 的 provider 写法

```php
// Claude（原生协议）
['name' => 'claude', 'type' => 'anthropic', 'api_key' => $key, 'base_uri' => 'https://api.anthropic.com/v1']
// Gemini（原生协议）
['name' => 'gemini', 'type' => 'gemini', 'api_key' => $key]   // base_uri 默认 https://generativelanguage.googleapis.com
// Azure OpenAI（资源名 + 部署名 + API 版本）
['name' => 'azure', 'type' => 'azure', 'api_key' => $key,
 'resource' => 'my-resource', 'deployment' => 'gpt-4o-mini', 'api_version' => '2024-10-21']
// 本地 Ollama（不需要 key）
['name' => 'ollama', 'type' => 'ollama', 'base_uri' => 'http://127.0.0.1:11434/v1']
```

以及两种常见部署形态：

```php
// 企业内网代理 / 私有 CA（内置 cURL 传输层，零依赖）
'providers' => [[
    'name' => 'gateway',
    'api_key' => $key,
    'base_uri' => 'https://gateway.corp.example/v1',
    'headers' => ['X-Tenant' => 'acme'],
    'client' => [
        'proxy' => 'http://10.0.0.1:8080',
        'ca_bundle' => '/etc/ssl/certs/corp.pem',
        'timeout' => 60,
    ],
]],
```

> 多 provider 降级链：`providers` 里放多个条目、`chain` 按顺序列出即可。注意**同一次请求发往所有 provider 的是同一个 `model` 字段**，所以跨厂商组链时要么模型名在各端点都可用（或网关做了映射），要么按调用显式传 `$ai->ask($prompt, null, 'model-name')` / 自建 `Relay::chat()` 请求。详见 [可靠性：重试、降级与熔断](./reliability.md)。

## 5. 常见报错对照

| 现象 / 自检提示 | 原因 | 处理 |
| --- | --- | --- |
| `401` / `403` / `unauthorized` / `invalid api key` | key 错、没开通模型、或复制时带了引号/空格 | 核对 `.env` 里 `LLM_API_KEY`；重新生成 key；确认控制台已开通该模型 |
| `404` / `not found` / `model not exist` | `LLM_BASE_URI` 路径不对，或 `LLM_MODEL` 不是该端点接受的 ID | OpenAI 兼容端点通常以 `/v1` 结尾；模型 ID 大小写、前缀（如 `deepseek-ai/`）要完全一致 |
| `400`，提示不支持 `tools` | 模型不支持 function calling | 换 `deepseek-chat` / `qwen-plus` / `gpt-4o-mini` 等支持工具调用的模型 |
| `429` / `insufficient quota` | 限流或余额不足 | 等一会重试，或到厂商控制台充值 / 提升额度 |
| `cURL error 7` / `Could not resolve host` / SSL 错误 | 服务器访问不到端点，或需要代理/私有 CA | 检查 DNS、防火墙、代理；自建项目可用 `client` 选项配 `proxy` / `ca_bundle` |
| `timed out` / `cURL error 28` | 网络慢或响应太长 | 提高 `LLM_TIMEOUT`；检查代理；流式场景确认反代没有缓冲 |
| `[ OK ] chat` 但 `[FAIL] 工具调用`（提示模型没调用 `get_weather`） | 模型不支持工具，或行为不稳定 | 换支持 function calling 的模型；确认 `temperature` 不要过高 |
| 页面仍显示"离线演示模式" | `.env` 没放对位置 / 未重启服务 / 设置了 `SUPPORT_OFFLINE=1` | 确认 `examples/support-service/.env` 存在且 `LLM_API_KEY` 非空；重启 `php -S`；看 `GET /api/health` 的 `mode` |
| 自检通过但 SSE 不是逐字出现 | Nginx / 反代缓冲了流式响应 | 关闭 `proxy_buffering` / `fastcgi_buffering` 并设置 `X-Accel-Buffering: no`（见教程二第 6 节） |

想绕过 Relay 判断是模型侧还是应用侧问题，可以用 curl 直接测一次端点：

```bash
curl -s https://api.deepseek.com/v1/chat/completions \
  -H "Authorization: Bearer $LLM_API_KEY" \
  -H "Content-Type: application/json" \
  -d '{"model":"deepseek-chat","messages":[{"role":"user","content":"hi"}]}'
```

## 6. 安全提醒

- **不要把 key 提交进 Git**：`examples/support-service/.env` 与根目录 `/.env` 已在 `.gitignore` 中；生产环境用系统环境变量 / 密钥管理服务注入。
- **key 只留在服务端**：示例里 `.env` 仅被 PHP 进程读取，前端页面与 `/api/health` 都不会返回 key。
- 排查问题时注意 `check-llm.php` 只打印打码后的 key（`sk-***1234`），但异常消息可能包含厂商返回的响应体，贴日志前先确认是否含敏感信息。
- 上线前给客服接口加登录鉴权、HTTPS 与限流；日志脱敏可用 `Relay\Middleware\RedactionMiddleware`（见 [中间件与批处理](./middleware-and-batch.md)）。

## 相关文档

- [实战教程（二）：AI 客服服务](./tutorial-ai-service.md) — 整套服务、SSE 与审批接口
- [Provider 接入](./providers.md) — 自定义头、Gemini / Azure 细节与请求映射
- [配置参考](./configuration.md) — `RelayFactory` / `config/relay.php` 全部配置键
- [快速上手](./getting-started.md) — 安装与第一个请求
- 模板与脚本：[`examples/support-service/env.example`](../examples/support-service/env.example)、[`examples/support-service/setup.php`](../examples/support-service/setup.php)、[`examples/support-service/check-llm.php`](../examples/support-service/check-llm.php)
