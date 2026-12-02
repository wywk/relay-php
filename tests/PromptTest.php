<?php

declare(strict_types=1);

namespace Relay\Tests;

use PHPUnit\Framework\TestCase;
use Relay\Conversation;
use Relay\DTO\Message;
use Relay\Exceptions\RelayException;
use Relay\Prompt;

final class PromptTest extends TestCase
{
    // ---------- Prompt::chat ----------

    public function testChatWithSystemBuildsSystemAndUser(): void
    {
        $request = Prompt::chat('deepseek-chat', '你好', '你是一名助手', 0.7, 512);

        self::assertSame('deepseek-chat', $request->model);
        self::assertSame(0.7, $request->temperature);
        self::assertSame(512, $request->maxTokens);

        self::assertCount(2, $request->messages);
        self::assertSame('system', $request->messages[0]->role);
        self::assertSame('你是一名助手', $request->messages[0]->content);
        self::assertSame('user', $request->messages[1]->role);
        self::assertSame('你好', $request->messages[1]->content);
    }

    public function testChatWithoutSystemOnlyHasUserTurn(): void
    {
        $request = Prompt::chat('m', 'hello');

        self::assertCount(1, $request->messages);
        self::assertSame('user', $request->messages[0]->role);
        self::assertSame('hello', $request->messages[0]->content);
    }

    public function testChatPassesExtraThrough(): void
    {
        $request = Prompt::chat('m', 'hi', null, null, null, ['top_p' => 0.9]);

        self::assertSame(['top_p' => 0.9], $request->extra);
    }

    // ---------- Prompt::fewShot ----------

    public function testFewShotBuildsSystemPairsAndInstruction(): void
    {
        $messages = Prompt::fewShot(
            'Translate "cat"',
            [
                ['dog', '狗'],
                ['bird', '鸟'],
            ],
            '你是翻译器'
        );

        $roles = array_map(static function (Message $m): string {
            return $m->role;
        }, $messages);

        self::assertSame(['system', 'user', 'assistant', 'user', 'assistant', 'user'], $roles);
        self::assertSame('你是翻译器', $messages[0]->content);
        self::assertSame('dog', $messages[1]->content);
        self::assertSame('狗', $messages[2]->content);
        self::assertSame('bird', $messages[3]->content);
        self::assertSame('鸟', $messages[4]->content);
        self::assertSame('Translate "cat"', $messages[5]->content);
    }

    public function testFewShotWithoutSystemStartsWithPairs(): void
    {
        $messages = Prompt::fewShot('q', [['a', 'b']]);

        self::assertCount(3, $messages);
        self::assertSame('user', $messages[0]->role);
    }

    public function testFewShotRejectsEmptyExamples(): void
    {
        $this->expectException(RelayException::class);
        Prompt::fewShot('q', []);
    }

    public function testFewShotRejectsMalformedPair(): void
    {
        $this->expectException(RelayException::class);
        $this->expectExceptionMessage('#1');

        Prompt::fewShot('q', [
            ['a', 'b'],
            ['only-one'],
        ]);
    }

    public function testFewShotRejectsNonStringPairElement(): void
    {
        $this->expectException(RelayException::class);

        Prompt::fewShot('q', [['a', 42]]);
    }

    // ---------- Prompt::template ----------

    public function testTemplateInterpolatesSimplePlaceholders(): void
    {
        $text = Prompt::template('你好 {{name}}，今天 {{day}}', ['name' => '小明', 'day' => '周三']);

        self::assertSame('你好 小明，今天 周三', $text);
    }

    public function testTemplateAllowsSpacesInsideBraces(): void
    {
        $text = Prompt::template('Hi {{ name }}!', ['name' => 'Ada']);

        self::assertSame('Hi Ada!', $text);
    }

    public function testTemplateCastsNumericValues(): void
    {
        $text = Prompt::template('{{count}} items', ['count' => 3]);

        self::assertSame('3 items', $text);
    }

    public function testTemplateThrowsOnMissingVariable(): void
    {
        $this->expectException(RelayException::class);
        $this->expectExceptionMessage('missing_var');

        Prompt::template('Hi {{name}}, {{missing_var}}', ['name' => 'x']);
    }

    public function testTemplateLeavesUnknownSyntaxUntouched(): void
    {
        // Single braces and malformed placeholders are not treated as variables.
        $text = Prompt::template('JSON: {a: 1}, literal {{}}', []);

        self::assertSame('JSON: {a: 1}, literal {{}}', $text);
    }

    // ---------- Conversation builder ----------

    public function testConversationBuildsMultiTurnHistory(): void
    {
        $messages = Conversation::create('你是一名翻译助手')
            ->user('hello')
            ->assistant('你好')
            ->user('goodbye')
            ->toMessages();

        self::assertCount(4, $messages);
        self::assertSame('system', $messages[0]->role);
        self::assertSame('你是一名翻译助手', $messages[0]->content);
        self::assertSame('user', $messages[1]->role);
        self::assertSame('assistant', $messages[2]->role);
        self::assertSame('goodbye', $messages[3]->content);
    }

    public function testConversationWithoutSystemStartsWithFirstTurn(): void
    {
        $messages = Conversation::create()->user('hi')->toMessages();

        self::assertCount(1, $messages);
        self::assertSame('user', $messages[0]->role);
    }

    public function testConversationFromMessagesContinuesHistory(): void
    {
        $history = [Message::system('sys'), Message::user('q'), Message::assistant('a')];

        $messages = Conversation::fromMessages($history)->user('next')->toMessages();

        self::assertCount(4, $messages);
        self::assertSame('sys', $messages[0]->content);
        self::assertSame('next', $messages[3]->content);
    }

    public function testConversationAppendAddsPrebuiltMessages(): void
    {
        $messages = Conversation::create()
            ->user('weather?')
            ->append([Message::assistantWithToolCalls([]), Message::toolResult('call_1', 'sunny')])
            ->toMessages();

        self::assertCount(3, $messages);
        self::assertSame('tool', $messages[2]->role);
        self::assertSame('call_1', $messages[2]->toolCallId);
    }

    public function testConversationRequestWrapsHistoryIntoChatRequest(): void
    {
        $request = Conversation::create('sys')
            ->user('q')
            ->request('deepseek-chat', 0.2, 256, ['user' => 'u1']);

        self::assertSame('deepseek-chat', $request->model);
        self::assertSame(0.2, $request->temperature);
        self::assertSame(256, $request->maxTokens);
        self::assertSame(['user' => 'u1'], $request->extra);
        self::assertCount(2, $request->messages);
    }

    public function testConversationRequestReusesSameMessageInstances(): void
    {
        $builder = Conversation::create('sys')->user('q');
        $request = $builder->request('m');
        $again = $builder->user('more')->request('m');

        self::assertCount(2, $request->messages);
        self::assertCount(3, $again->messages);
        self::assertSame($builder->toMessages(), $again->messages);
    }
}
