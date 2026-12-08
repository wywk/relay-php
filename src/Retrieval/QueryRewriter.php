<?php

declare(strict_types=1);

namespace Relay\Retrieval;

use Relay\AI;
use Relay\Exceptions\RelayException;

/**
 * Rewrites a follow-up question into a standalone query for retrieval.
 *
 * Multi-turn questions like "它多少钱？" carry no retrievable nouns — feeding
 * them verbatim to a vector/BM25 search returns noise. A rewriter folds the
 * recent conversation into a self-contained question ("iPhone 16 多少钱？")
 * before retrieval.
 *
 * Zero dependency by design: the actual rewrite is a callable
 *   fn(string $question, list<array{role:string,content:string}> $history): string
 * so any generator (or a hand-written rule) can drive it. {@see fromAI()} wires
 * it to an AI instance with a sensible system prompt. Failures degrade to the
 * original question by the caller (RewritingRetriever).
 */
final class QueryRewriter
{
    /** @var callable(string, list<array<string, mixed>>): string */
    private $generator;

    private string $systemPrompt;

    /**
     * @param callable(string, list<array<string, mixed>>): string $generator
     */
    public function __construct(callable $generator, ?string $systemPrompt = null)
    {
        $this->generator = $generator;
        $this->systemPrompt = $systemPrompt ?? self::defaultSystemPrompt('zh');
    }

    /**
     * Build a rewriter backed by an AI instance (one extra chat call per rewrite).
     *
     * @param array<string, mixed> $options locale, model, system, max_history
     */
    public static function fromAI(AI $ai, array $options = []): self
    {
        $locale = isset($options['locale']) ? (string) $options['locale'] : 'zh';
        $system = isset($options['system']) && is_string($options['system'])
            ? $options['system']
            : self::defaultSystemPrompt($locale);
        $model = isset($options['model']) && is_string($options['model']) ? $options['model'] : null;
        $maxHistory = isset($options['max_history']) ? max(0, (int) $options['max_history']) : 6;

        $generator = static function (string $question, array $history) use ($ai, $system, $model, $maxHistory): string {
            $lines = [];
            $recent = $maxHistory > 0 ? array_slice($history, -$maxHistory) : [];
            foreach ($recent as $turn) {
                if (! is_array($turn)) {
                    continue;
                }
                $role = isset($turn['role']) && is_string($turn['role']) ? $turn['role'] : 'user';
                $content = isset($turn['content']) && is_string($turn['content']) ? $turn['content'] : '';
                if ($content === '') {
                    continue;
                }
                $lines[] = ($role === 'assistant' ? '助手' : '用户').': '.$content;
            }
            $conversation = $lines === [] ? '(无历史对话)' : implode("\n", $lines);

            $prompt = "对话历史：\n{$conversation}\n\n当前问题：{$question}\n\n改写后的独立问题：";

            return trim($ai->ask($prompt, $system, $model));
        };

        return new self($generator, $system);
    }

    /**
     * @param list<array<string, mixed>> $history
     */
    public function rewrite(string $question, array $history = []): string
    {
        $result = ($this->generator)($question, $history);
        if (! is_string($result) || trim($result) === '') {
            throw new RelayException('QueryRewriter generator returned an empty rewrite.');
        }

        return trim($result);
    }

    public function systemPrompt(): string
    {
        return $this->systemPrompt;
    }

    public static function defaultSystemPrompt(string $locale): string
    {
        if (strtolower($locale) === 'en' || strpos(strtolower($locale), 'en') === 0) {
            return 'Rewrite the current question into a standalone one using the conversation history. Replace pronouns and shorthand with the full nouns. Output only the rewritten question, nothing else.';
        }

        return '根据对话历史，把当前问题改写成一个不依赖上下文、可独立检索的完整问题。把"它/这个/那个"等代词和简写替换为具体名词。只输出改写后的问题，不要解释。';
    }
}
