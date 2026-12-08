<?php

namespace App\Ai;

/** A text chat model. FireClient in production; tests use a scripted fake. */
interface ChatClient
{
    /**
     * @param  list<array{role: 'user'|'assistant', content: string}>  $messages
     * @return array{content: string, input: int, output: int, usd: float}
     *
     * @throws BudgetExceeded
     */
    public function chat(string $system, array $messages, int $maxTokens, ?int $tripId = null): array;
}
