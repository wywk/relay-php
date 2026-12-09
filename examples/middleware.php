<?php

declare(strict_types=1);

/**
 * Request middleware pipeline.
 *
 * Middlewares transform the ChatRequest before it leaves the process.
 * They run on chat() / stream() / chatJson() / batch() alike. This example
 * demonstrates:
 *  - RedactionMiddleware: scrub phones / emails / ID numbers from text
 *  - CallbackMiddleware: inject or rewrite anything with a plain closure
 *
 * Run with: php examples/middleware.php
 * Requires DEEPSEEK_API_KEY in the environment (or adjust the provider).
 */

require __DIR__.'/../vendor/autoload.php';

use Relay\DTO\ChatRequest;
use Relay\DTO\Message;
use Relay\Middleware\CallbackMiddleware;
use Relay\Middleware\RedactionMiddleware;
use Relay\Providers\OpenAICompatibleProvider;
use Relay\Relay;

// null = Relay's built-in cURL transport, so nothing extra has to be installed.
$http = null;

$relay = new Relay(2, 300);

$relay
    ->addProvider(new OpenAICompatibleProvider(
        'deepseek',
        getenv('DEEPSEEK_API_KEY') ?: 'sk-xxx',
        'https://api.deepseek.com/v1',
        $http,
    ))
    // Built-in redaction: regex => replacement pairs applied to every
    // message. Set the second arg to false to skip system messages.
    ->addMiddleware(new RedactionMiddleware(RedactionMiddleware::commonRules()))
    // Plain closure middleware — here we stamp a stable per-process tag
    // into the system prompt for traceability. Order: first registered
    // runs first (onion style, outermost layer first).
    ->addMiddleware(new CallbackMiddleware(function (ChatRequest $request, callable $next): ChatRequest {
        $messages = [];
        foreach ($request->messages as $message) {
            if ($message->role === 'system') {
                $message = new Message(
                    'system',
                    $message->content.' [trace-tag: '.getmypid().']',
                    $message->toolCallId,
                    $message->toolCalls
                );
            }
            $messages[] = $message;
        }

        return $next($request->withMessages($messages));
    }));

// The user text contains a phone number and an email — they will be
// redacted before the request leaves the process.
$request = new ChatRequest(
    'deepseek-chat',
    [
        Message::system('You are a support assistant.'),
        Message::user('请帮忙查询我的账单。我的手机号是 13812345678，邮箱是 foo.bar@example.com。'),
    ]
);

$response = $relay->chat(['deepseek'], $request);

echo $response->content.PHP_EOL;
