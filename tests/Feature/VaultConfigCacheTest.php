<?php

namespace Tests\Feature;

use App\Ai\ChatRouter;
use App\Support\Vault;
use Tests\TestCase;

/** T-197: with config:cache, env() is null outside config files; keys must still be found via config. */
class VaultConfigCacheTest extends TestCase
{
    public function test_key_is_found_through_config_when_env_is_empty(): void
    {
        putenv('GEMINI_API_KEY');
        config(['planner.vault_enabled' => false, 'planner.env_keys.GEMINI_API_KEY' => 'from-config']);

        $this->assertSame('from-config', Vault::get('gemini', 'api_key', 'GEMINI_API_KEY'));
    }

    public function test_form_opens_on_keys_from_config_alone(): void
    {
        foreach (['GEMINI_API_KEY', 'GROQ_API_KEY', 'FIRE_API_KEY'] as $k) {
            putenv($k);
        }
        config(['planner.vault_enabled' => false, 'planner.providers' => ['gemini', 'fire'],
            'planner.env_keys' => ['GEMINI_API_KEY' => 'from-config']]);

        $this->assertTrue(ChatRouter::canStartPlan());
    }
}
