# Vision — 图片多模态输入

> 让一次请求同时携带文本和一张或多张图片。Relay 的 `Message` 从「纯字符串 content」扩展为「可携带图片内容块」，并在各 Provider 里映射成对应协议的原生格式——OpenAI 的 `image_url`、Anthropic 的 `image` source。**零第三方依赖**，图片来源、mime 推断都在包内完成。

## 一、三种图片来源

`Relay\DTO\ImagePart` 提供四个工厂，覆盖常见输入：

| 工厂 | 输入 | 渲染给 Provider |
|---|---|---|
| `fromPath($path, $mime = null)` | 本地文件路径 | 读取并 base64 编码，mime 从扩展名推断（可显式覆盖） |
| `fromBase64($b64, $mime)` | 原始 base64 字符串 | 加 `data:` 前缀（OpenAI）/ base64 source（Anthropic） |
| `fromUrl($url)` | `http(s)` 远程地址 | URL 原样透传，**Relay 不发起下载**，由厂商服务端拉取 |
| `fromDataUri($uri)` | 完整 `data:<type>;base64,<data>` | 解析出 mime 与数据 |

支持的扩展名（推断 mime）：`png` `jpg` `jpeg` `gif` `webp` `bmp`。无法推断时（未知扩展名、无扩展名）抛 `RelayException`，此时用 `fromPath($path, 'image/png')` 显式指定即可。

```php
use Relay\DTO\ImagePart;

$img = ImagePart::fromPath('/tmp/chart.png');
$img = ImagePart::fromBase64($base64, 'image/jpeg');
$img = ImagePart::fromUrl('https://example.com/photo.jpg');
$img = ImagePart::fromDataUri('data:image/png;base64,iVBOR...');
```

## 二、构造带图请求

### 便捷入口：`AI::askVision()`

最短路径，走默认 provider 链：

```php
use Relay\AI;
use Relay\DTO\ImagePart;

$ai = AI::make([
    'providers' => [
        ['name' => 'openai', 'api_key' => getenv('OPENAI_API_KEY'), 'base_uri' => 'https://api.openai.com/v1'],
    ],
    'model' => 'gpt-4o',
]);

$answer = $ai->askVision(
    '图里是什么？',
    [ImagePart::fromPath('/tmp/photo.jpg')],
    '请用中文简短回答。'  // 可选 system
);
```

### 手动构造：`Message::withImages()` / `Prompt::image()`

需要更多控制（temperature、max_tokens、多轮）时自己拼 DTO：

```php
use Relay\DTO\Message;
use Relay\DTO\ImagePart;
use Relay\Prompt;

// 单条消息
$message = Message::withImages('比较这两张图', [
    ImagePart::fromPath('/tmp/a.png'),
    ImagePart::fromPath('/tmp/b.png'),
]);

// 直接得到 ChatRequest（含可选 system / temperature / max_tokens）
$request = Prompt::image('gpt-4o', '图中文字是什么？', [
    ImagePart::fromUrl('https://example.com/receipt.jpg'),
], '你是 OCR 助手。', 0.2, 1024);

$answer = $ai->send($request)->content;
```

`withImages()` 第一个参数是文本说明；图片按传入顺序追加在文本块之后。文本为空时只发图片块。

## 三、协议映射（内部行为，无需关心但便于理解）

同一条 `Message` 在不同 Provider 下渲染成各自格式：

**OpenAI 兼容**（含 DeepSeek 等走 `/chat/completions` 的服务）：

```json
{"role":"user","content":[
  {"type":"text","text":"图里是什么？"},
  {"type":"image_url","image_url":{"url":"data:image/png;base64,..."}}
]}
```

**Anthropic**（`/messages`）：

```json
{"role":"user","content":[
  {"type":"text","text":"图里是什么？"},
  {"type":"image","source":{"type":"base64","media_type":"image/png","data":"..."}}
]}
```

`fromUrl()` 在 Anthropic 下渲染为 `source: {"type":"url","url":"..."}`。同步 `chat()`、异步 `chatAsync()`、流式 `stream()` 共用同一序列化逻辑，视觉输入在三条路径下一致生效。

## 四、注意事项

1. **模型能力**：是否能读图取决于你配置的模型（如 `gpt-4o`、`claude-3-5-sonnet`）。Relay 只负责正确发送多模态内容，不校验模型是否支持 vision；模型不支持时由厂商返回错误，经既有 `ProviderErrorMapper` 归一为 `ProviderException`。
2. **体积与 token**：base64 会让图片膨胀约 33%，大图建议走 `fromUrl()` 或先压缩。图片 token 计费由厂商按分辨率计算，Relay 不做预估。
3. **零依赖**：mime 仅按扩展名推断，不调用 `fileinfo`/`mbstring` 扩展；base64 使用 PHP 内置函数。因此本地文件方案在没有额外扩展的环境也能工作。
4. **兼容**：`Message` 构造函数新增第 6 个可选参数 `$parts`，`Prompt` 新增 `image()`，`AI` 新增 `askVision()`——均为追加式，现有代码零改动、行为不变。普通纯文本消息仍渲染为字符串 content。

## 五、完整示例

见 [`examples/vision.php`](../examples/vision.php)（离线，用内置 fake 演示协议映射，不发起真实请求）。
