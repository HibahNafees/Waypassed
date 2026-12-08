<?php

namespace App\Ai;

use App\Support\Vault;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Picks the AI provider for each call, in the order of planner.providers
 * (owner, 2026-12-08: gemini free tier, then groq free tier, then paid Fire
 * as the last resort under its $2/month cap). A provider that fails is
 * skipped for a while and the next one answers the same call.
 */
class ChatRouter implements ChatClient
{
    /** @var array<string, ChatClient|null> */
    private array $clients = [];

    /** @return list<string> */
    public static function order(): array
    {
        return array_values(array_unique((array) config('planner.providers', ['fire'])));
    }

    public function chat(string $system, array $messages, int $maxTokens, ?int $tripId = null): array
    {
        $names = array_values(array_filter(self::order(), fn ($n) => $this->client($n) !== null));
        // Recently failed providers go last (still tried: they may be back).
        $names = [...array_filter($names, fn ($n) => ! self::isDown($n)), ...array_filter($names, fn ($n) => self::isDown($n))];

        $errors = [];
        $budget = null;
        foreach ($names as $name) {
            try {
                return $this->client($name)->chat($system, $messages, $maxTokens, $tripId);
            } catch (ProviderUnavailable $e) {
                if ($e->downSeconds > 0) {
                    Cache::put('ai:down:'.$name, true, $e->downSeconds);
                }
                $errors[] = $e->getMessage();
            } catch (BudgetExceeded $e) {
                $budget = $e; // Fire's cap: never pass it
                $errors[] = "$name: budget cap";
            } catch (Throwable $e) {
                $errors[] = "$name: ".mb_substr($e->getMessage(), 0, 200);
            }
            Log::warning('AI provider failed, trying the next one', ['provider' => $name, 'error' => end($errors)]);
        }

        if ($names === []) {
            throw new RuntimeException('No AI provider is set up (no API keys found).');
        }
        if ($budget !== null && count($errors) === count($names)) {
            throw new BudgetExceeded('The free AI services are busy and this month\'s paid AI budget is used up. Try again later.', 0, $budget);
        }

        throw new RuntimeException('All AI services are busy right now. Try again in a few minutes.');
    }

    /** Can a new plan start? Yes if a free provider is set up and not out of quota, or Fire's budget has room. */
    public static function canStartPlan(): bool
    {
        foreach (self::order() as $name) {
            if ($name === 'fire') {
                if (Vault::get('fireapi', 'api_key', 'FIRE_API_KEY') !== null && (new FireBudget)->canStartPlan()) {
                    return true;
                }
            } elseif (self::freeClient($name)?->configured() && ! self::isDown($name)) {
                return true;
            }
        }

        return false;
    }

    public static function isDown(string $name): bool
    {
        return Cache::has('ai:down:'.$name);
    }

    private function client(string $name): ?ChatClient
    {
        if (! array_key_exists($name, $this->clients)) {
            $this->clients[$name] = match ($name) {
                'fire' => Vault::get('fireapi', 'api_key', 'FIRE_API_KEY') !== null ? new FireClient : null,
                default => ($c = self::freeClient($name)) && $c->configured() ? $c : null,
            };
        }

        return $this->clients[$name];
    }

    private static function freeClient(string $name): ?OpenAiCompatClient
    {
        $cfg = config("planner.free.$name");

        return is_array($cfg) ? new OpenAiCompatClient($name, $cfg) : null;
    }
}
