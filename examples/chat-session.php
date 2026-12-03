<?php

declare(strict_types=1);

/**
 * 多轮对话会话：Conversation 记历史 + MessageWindow 控上下文 + 流式回复。
 *
 * 演示三个真实聊天机器人必须解决的问题：
 *  1. 历史怎么记 —— Conversation builder 只追加不手动拼数组
 *  2. 历史怎么裁 —— MessageWindow::fitTokens 按预算保留最近轮次，
 *     system 提示永远保留，超预算的旧轮次整轮丢弃
 *  3. 回复怎么吐 —— 流式输出，逐 chunk 打印
 *
 * 运行：php examples/chat-session.php
 * 需要 DEEPSEEK_API_KEY 环境变量。
 */

require __DIR__.'/../vendor/autoload.php';

use Relay\AI;
use Relay\Context\MessageWindow;
use Relay\Conversation;
use Relay\DTO\ChatRequest;

$key = getenv('DEEPSEEK_API_KEY');
if ($key === false || $key === '') {
    fwrite(STDERR, "请先设置 DEEPSEEK_API_KEY：export DEEPSEEK_API_KEY=sk-xxx\n");
    exit(1);
}

$ai = AI::preset('deepseek', $key);
$relay = $ai->relay();

$model = 'deepseek-chat';
$historyBudgetTokens = 4000;   // 发给模型的对话历史预算（不含本次提问的回复空间）

$conversation = Conversation::create('你是一名简洁的中文助手，回答不超过三句话。');

echo "多轮对话演示 —— 输入问题回车发送，exit 退出。\n";
echo "提示：聊到 10 轮以上后，最早的对话会被自动裁剪掉（看 [history] 行）。\n";

$turn = 0;

while (true) {
    echo "\n你> ";
    $line = fgets(STDIN);
    if ($line === false) {
        break;                      // Ctrl-D / EOF
    }

    $line = trim($line);
    if ($line === '') {
        continue;
    }
    if (in_array(strtolower($line), ['exit', 'quit', 'q'], true)) {
        break;
    }

    $turn++;
    $conversation->user($line);

    // 裁剪历史：system 保留 + 尽量多的最近轮次，总量控制在预算内。
    $trimmed = MessageWindow::fitTokens($conversation->toMessages(), $historyBudgetTokens);
    $request = new ChatRequest($model, $trimmed);

    printf("[history] %d 条消息（原始 %d 条，budget %d tokens）\n",
        count($trimmed), count($conversation->toMessages()), $historyBudgetTokens);

    // 流式输出；usage 出现在最后一个 delta。
    echo "助手> ";
    $answer = '';
    foreach ($relay->stream(['deepseek'], $request) as $delta) {
        if ($delta->content !== null) {
            $answer .= $delta->content;
            echo $delta->content;
        }
        if ($delta->usage !== null) {
            printf("\n[tokens] prompt=%d completion=%d total=%d\n",
                $delta->usage->promptTokens, $delta->usage->completionTokens,
                $delta->usage->totalTokens);
        }
    }

    // 把完整回复写回历史，下一轮模型才能"记得"自己说过什么。
    $conversation->assistant($answer);
}

echo "\n再见！共 $turn 轮。\n";
