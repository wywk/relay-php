<?php

declare(strict_types=1);

/**
 * ResponseCache extensions example (v2.8.0) — fully offline, no API key.
 *
 * Shows the opt-in features on top of chat() caching:
 *  - chat_json => true   cache chatJson() results (schema + repair state are
 *                        not re-validated on hit; validated data is replayed)
 *  - stream    => true   cache stream() output and replay it as deltas, so
 *                        streamResponse() / AI::askStream() / runStreamed()
 *                        share the same cache key as chat()
 *  - forgetModel() / forgetChain() / forgetAll() batch invalidation via index
 *
 * Run with: php examples/response-cache-ext.php
 */

require __DIR__.'/../vendor/autoload.php';

use Relay\Cache\ResponseCache;
use Relay\Contracts\Provider;
use Relay\DTO\ChatRequest;
use Relay\DTO\ChatResponse;
use Relay\DTO\Message;
use Relay\DTO\StreamDelta;
use Relay\DTO\Usage;
use Relay\Observability\CallTrace;
use Relay\Relay;
use Relay\Retrieval\ArrayCache;

final class DemoCacheProvider implements Provider
{
    /** @var list<ChatResponse> */
    private array $chatScript;

    /** @var list<list<StreamDelta>> */
    private array $streamScript;

    public int $calls = 0;

    /**
     * @param list<ChatResponse> $chatScript
     * @param list<list<StreamDelta>> $streamScript
     */
    public function __construct(array $chatScript, array $streamScript)
    {
        $this->chatScript = array_values($chatScript);
        $this->streamScript = array_values($streamScript);
    }

    public function name(): string
    {
        return 'demo';
    }

    public function chat(ChatRequest $request): ChatResponse
    {
        $this->calls++;
        if ($this->chatScript === []) {
            throw new \RuntimeException('chat script exhausted');
        }

        return array_shift($this->chatScript);
    }

    public function stream(ChatRequest $request): \Generator
    {
        $this->calls++;
        if ($this->streamScript === []) {
            throw new \RuntimeException('stream script exhausted');
        }
        foreach (array_shift($this->streamScript) as $delta) {
            yield $delta;
        }
    }
}

$provider = new DemoCacheProvider(
    [
        new ChatResponse('{"ok":true,"ticket":"T-1"}', 'demo-model', 'demo', new Usage(20, 8, 28), null, [], 'stop'),
        new ChatResponse('{"ok":true,"ticket":"T-1"}', 'demo-model', 'demo', new Usage(20, 8, 28), null, [], 'stop'),
    ],
    [[
        new StreamDelta('Hello ', 'assistant', null, null, 'demo'),
        new StreamDelta('world', null, 'stop', new Usage(5, 4, 9), 'demo'),
    ]]
);

$cache = new ResponseCache(new ArrayCache(), [
    'ttl' => 3600,
    'chat_json' => true,          // opt-in (default false)
    'stream' => true,             // opt-in (default false)
    'stream_replay_chunk_size' => 4,
]);
$relay = (new Relay(0, 0))->addProvider($provider)->responseCache($cache);

$schema = [
    'type' => 'object',
    'properties' => [
        'ok' => ['type' => 'boolean'],
        'ticket' => ['type' => 'string'],
    ],
    'required' => ['ok', 'ticket'],
];

echo "== chatJson() cache ==\n";
$jsonRequest = new ChatRequest('demo-model', [Message::user('extract ticket')], 0.0);
echo '  call 1: '.json_encode($relay->chatJson(['demo'], $jsonRequest, $schema), JSON_UNESCAPED_UNICODE)."\n";
$trace = new CallTrace();
echo '  call 2: '.json_encode($relay->chatJson(['demo'], $jsonRequest, $schema, $trace), JSON_UNESCAPED_UNICODE)."\n";
echo '  cache_hit='.($trace->wasCacheHit() ? 'yes' : 'no').', provider_used='.$trace->providerUsed
    .', upstream calls='.$provider->calls."\n\n";

echo "== stream() replay ==\n";
$streamRequest = new ChatRequest('demo-model', [Message::user('say hi')], 0.0);
$gen = $relay->streamResponse(['demo'], $streamRequest);
$chunks = [];
foreach ($gen as $delta) {
    if ($delta->content !== null) {
        $chunks[] = $delta->content;
    }
}
echo '  call 1 chunks: '.json_encode($chunks).', content='.$gen->getReturn()->content
    .', upstream calls='.$provider->calls."\n";

$trace2 = new CallTrace();
$gen2 = $relay->streamResponse(['demo'], $streamRequest, $trace2);
$replayed = [];
foreach ($gen2 as $delta) {
    if ($delta->content !== null) {
        $replayed[] = $delta->content;
    }
}
$assembled = $gen2->getReturn();
echo '  call 2 chunks: '.json_encode($replayed).', content='.$assembled->content
    .', usage='.($assembled->usage !== null ? $assembled->usage->totalTokens : 'null')
    .', cache_hit='.($trace2->wasCacheHit() ? 'yes' : 'no')
    .', upstream calls='.$provider->calls."\n\n";

echo "== batch invalidation ==\n";
echo '  forgetModel("demo-model") removed '.$cache->forgetModel('demo-model')." entries\n";
$after = new CallTrace();
$relay->chatJson(['demo'], $jsonRequest, $schema, $after);
echo '  chatJson after invalidation: cache_hit='.($after->wasCacheHit() ? 'yes' : 'no')
    .', upstream calls='.$provider->calls."\n";
echo '  forgetAll() removed '.$cache->forgetAll()." entries\n";
