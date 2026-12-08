<?php

namespace App\Ai;

use App\Support\Vault;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Throwable;

/**
 * A free-tier chat API that speaks the OpenAI chat-completions format
 * (Google Gemini's OpenAI-compatible endpoint, Groq). No money: these keys have
 * no billing attached, so going over a limit gets HTTP 429, never a charge.
 * Any failure throws ProviderUnavailable so ChatRouter can try the next provider.
 */
class OpenAiCompatClient implements ChatClient
{
    public function __construct(public readonly string $name, private array $cfg) {}

    public function configured(): bool
    {
        return $this->key() !== null && ($this->cfg['model'] ?? '') !== '';
    }

    private function key(): ?string
    {
        return Vault::get($this->cfg['vault_slug'] ?? $this->name, 'api_key', $this->cfg['key_env'] ?? null);
    }

    public function chat(string $system, array $messages, int $maxTokens, ?int $tripId = null): array
    {
        $key = $this->key() ?? throw new ProviderUnavailable("$this->name: no API key", 3600);
        $model = (string) $this->cfg['model'];
        $body = [
            'model' => $model,
            'messages' => [['role' => 'system', 'content' => $system], ...$messages],
            'max_tokens' => max(64, min($maxTokens, 8192)),
            'temperature' => 0.2,
        ];
        if (! empty($this->cfg['reasoning_effort'])) {
            $body['reasoning_effort'] = $this->cfg['reasoning_effort'];
        }

        $waited = 0;
        $maxWait = (int) config('planner.free_max_wait_seconds', 30);
        for ($attempt = 1; ; $attempt++) {
            try {
                $response = Http::baseUrl($this->cfg['base_url'])->withToken($key)->acceptJson()
                    ->timeout((int) ($this->cfg['timeout'] ?? 120))->connectTimeout(15)
                    ->post('/chat/completions', $body);
            } catch (ConnectionException $e) {
                throw new ProviderUnavailable("$this->name: connection failed", 120, $e);
            } catch (Throwable $e) {
                throw new ProviderUnavailable("$this->name: ".mb_substr($e->getMessage(), 0, 200), 120, $e);
            }
            // Briefly overloaded, or a per-minute limit: wait and retry (free) rather than move on.
            $status = $response->status();
            $wait = match (true) {
                $status === 429 && ! self::isDaily($response->body()) => (int) ceil((float) ($response->header('Retry-After') ?: 0)),
                in_array($status, [500, 502, 503, 504], true) => [5, 15][$attempt - 1] ?? 0,
                default => 0,
            };
            if ($attempt < 3 && $wait > 0 && $waited + $wait <= $maxWait) {
                Sleep::for($wait)->seconds();
                $waited += $wait;

                continue;
            }
            break;
        }

        if ($response->failed()) {
            $status = $response->status();
            $text = mb_substr($response->body(), 0, 400);
            $down = match (true) {
                // Out of free quota: per-day limits wait an hour, per-minute ones the Retry-After time.
                $status === 429 => self::isDaily($text)
                    ? 3600 : max(30, (int) ($response->header('Retry-After') ?: 60)),
                $status === 401, $status === 403 => 3600,
                $status >= 500 => 120,
                default => 0, // 400 etc: this request didn't suit this model; others may take it
            };
            throw new ProviderUnavailable("$this->name ($model): HTTP $status ".mb_substr(preg_replace('/\s+/', ' ', $text), 0, 200), $down);
        }

        $json = $response->json();
        $content = (string) ($json['choices'][0]['message']['content'] ?? '');
        if (trim($content) === '') {
            $why = $json['choices'][0]['finish_reason'] ?? 'empty reply';
            throw new ProviderUnavailable("$this->name ($model): no text ($why)", 0);
        }
        $input = (int) ($json['usage']['prompt_tokens'] ?? 0);
        $output = (int) ($json['usage']['completion_tokens'] ?? 0);

        // Same ledger as Fire, at $0, so every AI call of a plan can be counted in one place.
        DB::table('fire_calls')->insert([
            'trip_id' => $tripId, 'model' => mb_substr("$this->name/$model", 0, 80), 'status' => 'done',
            'reserved_usd' => 0, 'price_usd' => 0,
            'input_tokens' => $input, 'output_tokens' => $output,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return ['content' => $content, 'input' => $input, 'output' => $output, 'usd' => 0.0, 'model' => "$this->name/$model"];
    }

    /** A 429 for a per-day quota (waiting a minute won't help). */
    private static function isDaily(string $body): bool
    {
        return (bool) preg_match('/per.?day|PerDay|RPD|TPD|daily/i', $body);
    }
}
