<?php

declare(strict_types=1);

namespace Relay\Tests;

use PHPUnit\Framework\TestCase;
use Relay\Context\MessageWindow;
use Relay\DTO\ChatRequest;
use Relay\DTO\Message;
use Relay\DTO\ToolCall;

final class MessageWindowTest extends TestCase
{
    public function testKeepLastAlwaysRetainsSystemMessages(): void
    {
        $messages = [
            Message::system('You are helpful.'),
            Message::user('one'),
            Message::assistant('one reply'),
            Message::user('two'),
        ];

        $trimmed = MessageWindow::keepLast($messages, 1);

        self::assertCount(2, $trimmed);
        self::assertSame('You are helpful.', $trimmed[0]->content);
        self::assertSame('two', $trimmed[1]->content);
    }

    public function testKeepLastReturnsOnlySystemWhenLimitIsZero(): void
    {
        $messages = [
            Message::system('sys'),
            Message::user('hi'),
        ];

        $trimmed = MessageWindow::keepLast($messages, 0);

        self::assertCount(1, $trimmed);
        self::assertSame('sys', $trimmed[0]->content);
    }

    public function testKeepLastPreservesOriginalOrder(): void
    {
        $messages = [
            Message::system('sys'),
            Message::user('a'),
            Message::assistant('b'),
            Message::user('c'),
            Message::assistant('d'),
        ];

        $trimmed = MessageWindow::keepLast($messages, 2);

        self::assertCount(3, $trimmed);
        self::assertSame('sys', $trimmed[0]->content);
        self::assertSame('c', $trimmed[1]->content);
        self::assertSame('d', $trimmed[2]->content);
    }

    public function testToolCallAndResultAreKeptTogether(): void
    {
        $call = new ToolCall('call_1', 'get_weather', '{"city":"Beijing"}');
        $messages = [
            Message::system('sys'),
            Message::user('weather?'),
            Message::assistantWithToolCalls([$call]),
            Message::toolResult('call_1', 'sunny'),
        ];

        // The most recent unit is the tool call/result pair; limit 1 must keep
        // the whole pair rather than only the tool result.
        $trimmed = MessageWindow::keepLast($messages, 1);

        $roles = array_map(static function (Message $m): string {
            return $m->role;
        }, $trimmed);
        self::assertSame(['system', 'assistant', 'tool'], $roles, 'tool call/result pair stays intact');
    }

    public function testToolResultIsNeverSplitFromItsAssistantMessage(): void
    {
        // Two tool-call units; keepLast(1) must keep the whole recent unit.
        $firstCall = new ToolCall('c1', 'fn', '{}');
        $secondCall = new ToolCall('c2', 'fn', '{}');
        $messages = [
            Message::system('sys'),
            Message::assistantWithToolCalls([$firstCall]),
            Message::toolResult('c1', 'r1'),
            Message::assistantWithToolCalls([$secondCall]),
            Message::toolResult('c2', 'r2'),
        ];

        $trimmed = MessageWindow::keepLast($messages, 1);

        self::assertCount(3, $trimmed);
        self::assertSame('c2', $trimmed[1]->toolCalls[0]->id);
        self::assertSame('r2', $trimmed[2]->content);
    }

    public function testFitCharsKeepsRecentMessagesWithinBudget(): void
    {
        // "sys" = 3 chars; budget 8 leaves 5 for non-system units.
        $messages = [
            Message::system('sys'),           // 3
            Message::user('aaaa'),            // 4
            Message::user('bbbbbbbbbb'),      // 10 — too big, skipped
            Message::user('ccccc'),           // 5 — fits
        ];

        $trimmed = MessageWindow::fitChars($messages, 8);

        $contents = array_map(static function (Message $m): string {
            return $m->content;
        }, $trimmed);
        self::assertSame(['sys', 'ccccc'], $contents);
    }

    public function testFitCharsCountsToolCallArguments(): void
    {
        $call = new ToolCall('c', 'fn', str_repeat('x', 20));
        $messages = [
            Message::assistantWithToolCalls([$call]),
            Message::toolResult('c', 'r'),
        ];

        // Unit cost is roughly 1 (name) + 20 (args) + 1 (result) = 22; 10 can't fit it.
        $trimmed = MessageWindow::fitChars($messages, 10);

        self::assertSame([], $trimmed);
    }

    public function testFitTokensUsesApproximateTokenBudget(): void
    {
        // Chinese chars count as one token each; ASCII ~1 per 4 chars.
        $messages = [
            Message::system('你是助手'),        // 4 tokens
            Message::user('one two three four'), // ~4 tokens
            Message::user(str_repeat('a', 100)), // 25 tokens — too big
            Message::user('你好'),              // 2 tokens — fits
        ];

        $trimmed = MessageWindow::fitTokens($messages, 7);

        $contents = array_map(static function (Message $m): string {
            return $m->content;
        }, $trimmed);
        self::assertSame(['你是助手', '你好'], $contents);
    }

    public function testEstimateTokensDistinguishesAsciiAndCjk(): void
    {
        self::assertSame(0, MessageWindow::estimateTokens(''));
        self::assertSame(1, MessageWindow::estimateTokens('abcd'));
        self::assertSame(2, MessageWindow::estimateTokens('abcde'));
        self::assertSame(3, MessageWindow::estimateTokens('你好吗'));
    }

    public function testWithMessagesReturnsImmutableCopy(): void
    {
        $original = new ChatRequest('deepseek-chat', [
            Message::system('sys'),
            Message::user('long history'),
        ], 0.5, 100);

        $trimmed = MessageWindow::keepLast($original->messages, 0);
        $copy = $original->withMessages($trimmed);

        self::assertCount(2, $original->messages, 'original request is untouched');
        self::assertCount(1, $copy->messages);
        self::assertSame('deepseek-chat', $copy->model);
        self::assertSame(0.5, $copy->temperature);
        self::assertSame(100, $copy->maxTokens);
    }
}
