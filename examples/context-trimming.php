<?php

declare(strict_types=1);

/**
 * Context window trimming with MessageWindow.
 *
 * Long conversations eventually blow the model's context window and the
 * provider answers with a 400. MessageWindow trims history locally — always
 * keeping system messages and never splitting an assistant tool-call from
 * its tool results — by count, characters or (approximate) tokens.
 *
 * This example is fully offline: no API key needed, just run it.
 *
 * Run with: php examples/context-trimming.php
 */

require __DIR__.'/../vendor/autoload.php';

use Relay\Context\MessageWindow;
use Relay\DTO\ChatRequest;
use Relay\DTO\Message;

// Simulate a long multi-turn conversation.
$history = [Message::system('You are a helpful assistant.')];

foreach (range(1, 8) as $i) {
    $history[] = Message::user('Question '.$i.': some reasonably long user text...');
    $history[] = Message::assistant('Answer '.$i.': a detailed assistant reply goes here...');
}
$history[] = Message::user('And the actual latest question.');

echo 'original history: '.count($history).' messages, ~'
    .MessageWindow::estimateTokens(implode('', array_map(static function (Message $m): string {
        return $m->content;
    }, $history))).' tokens estimated'.PHP_EOL;

// Strategy 1: keep system + the 4 most recent messages (tool pairs count as one).
$trimmed = MessageWindow::keepLast($history, 4);
echo 'keepLast(4): '.count($trimmed).' messages, first non-system role: '.$trimmed[1]->role.PHP_EOL;

// Strategy 2: fit into a character budget (system always kept).
$trimmed = MessageWindow::fitChars($history, 400);
echo 'fitChars(400): '.count($trimmed).' messages'.PHP_EOL;

// Strategy 3: fit into an approximate token budget.
$trimmed = MessageWindow::fitTokens($history, 120);
echo 'fitTokens(120): '.count($trimmed).' messages'.PHP_EOL;

// Trimmed results are plain message lists — put them back via withMessages().
$request = new ChatRequest('deepseek-chat', $history);
$request = $request->withMessages(MessageWindow::fitTokens($history, 120));

echo 'final request carries '.count($request->messages).' messages '
    .'(system + as many recent turns as fit the budget).'.PHP_EOL;
