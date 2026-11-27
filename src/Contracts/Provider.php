<?php

declare(strict_types=1);

namespace Relay\Contracts;

use Relay\DTO\ChatRequest;
use Relay\DTO\ChatResponse;

interface Provider
{
    public function name(): string;

    public function chat(ChatRequest $request): ChatResponse;
}
