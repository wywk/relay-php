<?php

declare(strict_types=1);

/**
 * Custom HTTP transport: wrap Relay's transport to add your own concerns
 * (audit log, header signing, mTLS, request counting) without giving up
 * streaming or concurrency.
 *
 * The trick is decoration, not reimplementation: implement the three-method
 * Transport contract and delegate to an inner transport. Every provider,
 * embedder, reranker and vector store then goes through your code.
 *
 * This example runs offline: the inner transport is a stub that returns canned
 * responses, so nothing here needs an API key or network. In real code the
 * inner transport is `new CurlTransport()` (default, zero dependencies) or
 * `new GuzzleTransport($client)`.
 *
 * Run with: php examples/custom-transport.php
 */

require __DIR__.'/../vendor/autoload.php';

use Relay\Async\Promise;
use Relay\Async\PromiseInterface;
use Relay\DTO\ChatRequest;
use Relay\DTO\Message;
use Relay\Http\HttpRequest;
use Relay\Http\HttpResponse;
use Relay\Http\StreamingResponse;
use Relay\Http\Transport;
use Relay\Providers\OpenAICompatibleProvider;

/**
 * 你要加的那一层：记录 / 签名 / 计数。
 */
final class AuditingTransport implements Transport
{
    /** @var Transport */
    private $inner;

    /** @var list<array{method: string, uri: string, stream: bool}> */
    public array $log = [];

    public function __construct(Transport $inner)
    {
        $this->inner = $inner;
    }

    public function send(HttpRequest $request): HttpResponse
    {
        return $this->inner->send($this->record($request, false));
    }

    public function stream(HttpRequest $request): StreamingResponse
    {
        return $this->inner->stream($this->record($request, true));
    }

    public function sendAsync(HttpRequest $request): PromiseInterface
    {
        return $this->inner->sendAsync($this->record($request, false));
    }

    /**
     * 真正的业务：这里可以加 trace header、记审计日志、改超时。
     */
    private function record(HttpRequest $request, bool $stream): HttpRequest
    {
        $headers = $request->headers();
        $headers['X-Audit-Id'] = bin2hex(random_bytes(4));

        $this->log[] = [
            'method' => $request->method(),
            'uri' => $request->uri(),
            'stream' => $stream,
        ];

        return new HttpRequest(
            $request->method(),
            $request->uri(),
            $headers,
            $request->body(),
            $request->timeout(),
            $request->connectTimeout()
        );
    }
}

/**
 * 只用于本示例：返回固定响应，让脚本离线可跑。
 * 真实场景换成 new CurlTransport() 即可，其余代码一行都不用改。
 */
final class StubTransport implements Transport
{
    public function send(HttpRequest $request): HttpResponse
    {
        return new HttpResponse(200, ['content-type' => 'application/json'], json_encode([
            'id' => 'chatcmpl-stub',
            'model' => 'stub-model',
            'choices' => [[
                'index' => 0,
                'message' => ['role' => 'assistant', 'content' => 'hi from the stub transport'],
                'finish_reason' => 'stop',
            ]],
            'usage' => ['prompt_tokens' => 6, 'completion_tokens' => 4, 'total_tokens' => 10],
        ]));
    }

    public function stream(HttpRequest $request): StreamingResponse
    {
        $state = new \stdClass();
        $state->status = 200;
        $state->headers = ['content-type' => 'text/event-stream'];

        $factory = static function (): \Generator {
            foreach (['hi', ' from', ' the', ' stub'] as $piece) {
                yield 'data: '.json_encode([
                    'id' => 'chatcmpl-stub',
                    'model' => 'stub-model',
                    'choices' => [['index' => 0, 'delta' => ['content' => $piece], 'finish_reason' => null]],
                ]);
            }
            yield 'data: [DONE]';
        };

        return new StreamingResponse($factory, $state);
    }

    public function sendAsync(HttpRequest $request): PromiseInterface
    {
        return Promise::value($this->send($request));
    }
}

$auditing = new AuditingTransport(new StubTransport());

// 第 4 个参数就是「用哪个 HTTP 客户端」。null（或省略）＝ 内建 cURL。
// 这里传自定义 transport，所以所有请求都会经过 AuditingTransport。
$provider = new OpenAICompatibleProvider('stub', 'sk-noop', 'https://api.example.com/v1', $auditing);

$request = new ChatRequest('stub-model', [Message::user('hello')]);

echo "-- chat --".PHP_EOL;
echo $provider->chat($request)->content.PHP_EOL;

echo PHP_EOL."-- stream --".PHP_EOL;
foreach ($provider->stream($request) as $delta) {
    echo $delta->content;
}
echo PHP_EOL;

echo PHP_EOL."-- transport log --".PHP_EOL;
foreach ($auditing->log as $i => $entry) {
    echo sprintf(
        '%d. %s %s%s'.PHP_EOL,
        $i + 1,
        $entry['method'],
        $entry['uri'],
        $entry['stream'] ? '  (streaming)' : ''
    );
}

echo PHP_EOL.'同一个 transport 也可以直接交给 RelayFactory：'.PHP_EOL;
echo "  RelayFactory::fromArray(['providers' => [...], 'client' => \$auditing]);".PHP_EOL;
