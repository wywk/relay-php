<?php

declare(strict_types=1);

namespace Relay\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Relay\Contracts\TraceSink;
use Relay\DTO\ChatRequest;
use Relay\DTO\Message;
use Relay\Middleware\PiiRules;
use Relay\Middleware\RedactionMiddleware;
use Relay\Observability\CallTrace;
use Relay\Observability\RedactingTraceSink;
use Relay\Providers\OpenAICompatibleProvider;
use Relay\Relay;
use Relay\RelayFactory;

final class PiiRedactionTest extends TestCase
{
    // ---- PiiRules -------------------------------------------------------------

    public function testCommonRulesRedactsPhoneEmailId(): void
    {
        $rules = PiiRules::commonRules();

        $text = 'call 13812345678 or email alice@example.com, id 110101199003071234';
        $out = PiiRules::redact($text, $rules);

        self::assertStringNotContainsString('13812345678', $out);
        self::assertStringNotContainsString('alice@example.com', $out);
        self::assertStringNotContainsString('110101199003071234', $out);
        self::assertStringContainsString('[REDACTED_PHONE]', $out);
        self::assertStringContainsString('[REDACTED_EMAIL]', $out);
        self::assertStringContainsString('[REDACTED_ID]', $out);
    }

    public function testCommonRulesBackwardCompatibleWithMiddleware(): void
    {
        // RedactionMiddleware::commonRules must stay identical to PiiRules'.
        self::assertSame(PiiRules::commonRules(), RedactionMiddleware::commonRules());
    }

    public function testPiiRulesAlsoRedactsBankCardAndShortId(): void
    {
        $rules = PiiRules::piiRules();

        $out = PiiRules::redact('card 4111 1111 1111 1111 and id 110101900307123', $rules);
        self::assertStringContainsString('[REDACTED_CARD]', $out);
        self::assertStringNotContainsString('4111 1111 1111 1111', $out);
        self::assertStringContainsString('[REDACTED_ID]', $out);
    }

    public function testRedactIgnoresMalformedPattern(): void
    {
        $out = PiiRules::redact('safe text', ['/(unclosed/' => 'x']);
        self::assertSame('safe text', $out);
    }

    // ---- RedactingTraceSink ---------------------------------------------------

    public function testTraceSinkRedactsErrorAndEventErrors(): void
    {
        $captured = null;
        $sink = new RedactingTraceSink(static function (CallTrace $trace) use (&$captured): void {
            $captured = $trace;
        });

        $trace = new CallTrace();
        $trace->start('chat', ['deepseek']);
        $trace->recordAttemptFailed('deepseek', 1, new \RuntimeException('failed for 13812345678'), 0);
        $trace->finishError(new \RuntimeException('gave up on alice@example.com'));

        $sink->write($trace);

        self::assertNotNull($captured);
        self::assertStringNotContainsString('13812345678', $captured->error);
        self::assertStringContainsString('[REDACTED_EMAIL]', $captured->error);
        self::assertStringNotContainsString('13812345678', $captured->events[0]['error']);
        self::assertStringContainsString('[REDACTED_PHONE]', $captured->events[0]['error']);
    }

    public function testTraceSinkDoesNotMutateOriginalTrace(): void
    {
        $sink = new RedactingTraceSink(static function (CallTrace $t): void {
        });

        $trace = new CallTrace();
        $trace->start('chat', ['deepseek']);
        $trace->finishError(new \RuntimeException('phone 13812345678'));

        $sink->write($trace);

        // Caller inspecting the live trace still sees the raw value.
        self::assertStringContainsString('13812345678', $trace->error);
    }

    public function testTraceSinkAcceptsInnerTraceSink(): void
    {
        $inner = new CapturingTraceSink();
        $sink = new RedactingTraceSink($inner);

        $trace = new CallTrace();
        $trace->start('chat', ['p']);
        $trace->finishError(new \RuntimeException('id 110101199003071234'));

        $sink->write($trace);

        self::assertNotNull($inner->last);
        self::assertStringNotContainsString('110101199003071234', $inner->last->error);
    }

    public function testTraceSinkCustomRulesOverridePreset(): void
    {
        $captured = null;
        $sink = new RedactingTraceSink(
            static function (CallTrace $t) use (&$captured): void {
                $captured = $t;
            },
            ['/secret-\d+/' => '[X]']
        );

        $trace = new CallTrace();
        $trace->start('chat', ['p']);
        $trace->finishError(new \RuntimeException('leak secret-42 and 13812345678'));

        $sink->write($trace);

        self::assertStringContainsString('[X]', $captured->error);
        // custom rules replace the preset, so the phone is NOT masked
        self::assertStringContainsString('13812345678', $captured->error);
    }

    // ---- Factory wiring -------------------------------------------------------

    public function testFactoryWrapsJsonlSinkWithRedaction(): void
    {
        $dir = sys_get_temp_dir().'/relay-pii-'.bin2hex(random_bytes(4));
        mkdir($dir);

        $relay = RelayFactory::fromArray([
            'providers' => [
                ['name' => 'deepseek', 'api_key' => 'k', 'base_uri' => 'https://a.example.com/v1', 'client' => new Client(['handler' => HandlerStack::create(new MockHandler([
                    new Response(200, [], json_encode(['model' => 'x', 'choices' => [['message' => ['role' => 'assistant', 'content' => 'hi']]]])),
                ]))])],
            ],
            'trace_sinks' => [
                ['type' => 'jsonl', 'directory' => $dir, 'redact' => true],
            ],
        ]);

        // Directly exercise a trace that carries PII and confirm the persisted
        // line is masked.
        $relay->onTrace(new class { public function __invoke(CallTrace $t) {} }); // no-op, keeps contract
        $trace = new CallTrace();
        $trace->start('chat', ['deepseek']);
        $trace->finishError(new \RuntimeException('user phone 13812345678'));

        // Use reflection to invoke the registered sink hooks (they are private).
        $ref = new \ReflectionObject($relay);
        $prop = $ref->getProperty('traceHooks');
        $prop->setAccessible(true);
        foreach ($prop->getValue($relay) as $hook) {
            $hook($trace);
        }

        $files = glob($dir.'/*.jsonl');
        self::assertNotEmpty($files, 'a jsonl file was written');
        $content = (string) file_get_contents($files[0]);
        self::assertStringNotContainsString('13812345678', $content);
        self::assertStringContainsString('[REDACTED_PHONE]', $content);

        array_map('unlink', $files);
        @rmdir($dir);
    }

    // ---- helpers --------------------------------------------------------------

    private function request(): ChatRequest
    {
        return new ChatRequest('deepseek-chat', [Message::user('hi')]);
    }

    private function provider(MockHandler $mock): OpenAICompatibleProvider
    {
        return new OpenAICompatibleProvider('deepseek', 'k', 'https://a.example.com/v1', new Client(['handler' => HandlerStack::create($mock)]));
    }
}

/**
 * TraceSink double that keeps the last trace passed to it.
 */
final class CapturingTraceSink implements TraceSink
{
    /** @var CallTrace|null */
    public $last = null;

    public function write(CallTrace $trace): void
    {
        $this->last = $trace;
    }
}
