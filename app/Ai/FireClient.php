<?php

namespace App\Ai;

use App\Support\Vault;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Fire API chat client (https://fire.prosaga.net, POST /v1/chat).
 * Every call goes through FireBudget: reserved before sending, settled with
 * Fire's reported price (meta.price.usd) afterwards. The key never leaves
 * the server and is never logged.
 */
class FireClient implements ChatClient
{
    private string $key;

    public function __construct(private FireBudget $budget = new FireBudget)
    {
        $this->key = Vault::get('fireapi', 'api_key', 'FIRE_API_KEY')
            ?? throw new RuntimeException('No Fire API key: vault row "fireapi" (auth.api_key) or FIRE_API_KEY.');
    }

    /**
     * @param  list<array{role: 'user'|'assistant', content: string}>  $messages
     * @return array{content: string, input: int, output: int, usd: float}
     *
     * @throws BudgetExceeded
     */
    public function chat(string $system, array $messages, int $maxTokens, ?int $tripId = null): array
    {
        $maxTokens = max(64, min($maxTokens, 8192));
        $models = $this->models();
        $last = null;
        foreach ($models as $i => $model) {
            try {
                return $this->chatWith($model, $system, $messages, $maxTokens, $tripId);
            } catch (ProviderUnavailable $e) {
                // Upstream refused, nothing billed: skip this model for a while, try the next (T-187).
                Cache::put('fire:down:'.$model, true, max(60, (int) config('planner.model_down_seconds', 600)));
                $last = $e;
            }
        }

        throw new RuntimeException('The AI service is unavailable right now (all models refused). Try again later.', 0, $last);
    }

    /** The main model, then fallbacks; models refused recently go last (still tried, in case they're back). */
    private function models(): array
    {
        $all = array_values(array_unique(array_filter([
            (string) config('planner.model'),
            ...(array) config('planner.fallback_models', []),
        ])));
        $up = array_filter($all, fn ($m) => ! Cache::has('fire:down:'.$m));
        $down = array_diff($all, $up);

        return array_values([...$up, ...$down]);
    }

    /** @return array{content: string, input: int, output: int, usd: float, model: string} */
    private function chatWith(string $model, string $system, array $messages, int $maxTokens, ?int $tripId): array
    {
        $worstCase = $this->worstCase($model, $system, $messages, $maxTokens);
        $ledgerId = $this->budget->reserve($model, $worstCase, $tripId);

        try {
            $response = Http::baseUrl(config('planner.fire.base_url'))
                ->withToken($this->key)
                ->acceptJson()
                ->timeout(180)
                ->connectTimeout(15)
                ->post('/v1/chat', [
                    'species_name' => $model,
                    'system_prompt' => $system,
                    'messages' => $messages,
                    'max_tokens' => $maxTokens,
                    'temperature' => 0.2,
                ]);
        } catch (ConnectionException $e) {
            // Can't tell whether Fire ran (and billed) it: count the worst case.
            $this->budget->settle($ledgerId, 'unknown', null, ['error' => 'connection: '.mb_substr($e->getMessage(), 0, 200)]);
            throw new RuntimeException('Could not reach the AI service. Try again in a few minutes.');
        } catch (Throwable $e) {
            $this->budget->settle($ledgerId, 'unknown', null, ['error' => mb_substr($e->getMessage(), 0, 250)]);
            throw $e;
        }

        if ($response->failed()) {
            $status = $response->status();
            $code = (string) ($response->json('error_code') ?? '');
            // 4xx, or the upstream provider refusing (PROVIDER_UNAVAILABLE): not run, not billed
            // (Fire's /v1/usage shows these as errors with $0 cost). Other 5xx: may have been billed, count it.
            $notRun = $status < 500 || $code === 'PROVIDER_UNAVAILABLE';
            $this->budget->settle($ledgerId, $notRun ? 'failed' : 'unknown', null, ['error' => mb_substr("HTTP $status $code", 0, 250)]);
            if ($code === 'PROVIDER_UNAVAILABLE') {
                throw new ProviderUnavailable("$model: HTTP $status $code");
            }
            throw new RuntimeException("The AI service returned an error (HTTP $status".($code !== '' ? ", $code" : '').').');
        }

        $json = $response->json();
        $usd = $json['meta']['price']['usd'] ?? null;
        $this->budget->settle(
            $ledgerId,
            is_numeric($usd) ? 'done' : 'unknown',
            is_numeric($usd) ? (float) $usd : null,
            [
                'input_tokens' => $json['usage']['input'] ?? null,
                'output_tokens' => $json['usage']['output'] ?? null,
                'call_id' => isset($json['call_id']) ? mb_substr((string) $json['call_id'], 0, 64) : null,
            ]
        );

        return [
            'content' => (string) ($json['content'] ?? ''),
            'input' => (int) ($json['usage']['input'] ?? 0),
            'output' => (int) ($json['usage']['output'] ?? 0),
            'usd' => is_numeric($usd) ? (float) $usd : 0.0,
            'model' => $model,
        ];
    }

    /**
     * Upper bound on one call's price: ~3 characters per token (generous), plus ~1,000 tokens Fire adds
     * to every call (measured 2026-12-08: a 10-token prompt billed 951 input tokens), full max_tokens out, +25%.
     */
    private function worstCase(string $model, string $system, array $messages, int $maxTokens): float
    {
        [$in, $out] = $this->rates($model);
        $chars = strlen($system) + array_sum(array_map(fn ($m) => strlen($m['content']) + 16, $messages));
        $inputTokens = (int) ceil($chars / 3) + 1200;

        return 1.25 * ($inputTokens / 1000 * $in + $maxTokens / 1000 * $out);
    }

    /** [input $/1k, output $/1k] as Fire charges them (markup included), from Fire's public model list. */
    private function rates(string $model): array
    {
        $price = Cache::remember('fire:price:'.$model, 3600 * 6, function () use ($model) {
            $models = Http::baseUrl(config('planner.fire.base_url'))->withToken($this->key)->acceptJson()
                ->timeout(20)->get('/v1/models')->throw()->json('models') ?? [];
            foreach ($models as $m) {
                if (($m['species_name'] ?? null) === $model && isset($m['price']['input_per_1k'], $m['price']['output_per_1k'])) {
                    return [(float) $m['price']['input_per_1k'], (float) $m['price']['output_per_1k']];
                }
            }

            return null;
        });
        if ($price === null) {
            Cache::forget('fire:price:'.$model);
            throw new RuntimeException("Fire lists no price for model '$model', so its cost can't be capped. Pick a priced model.");
        }

        return $price;
    }
}
