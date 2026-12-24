<?php

return [
    // Which AI answers, in order (owner, 2026-12-08): free Gemini, then free Groq, then paid Fire as the
    // last resort under its $2/month cap. A provider without a key is skipped. Comma-separated.
    'providers' => array_values(array_filter(array_map('trim', explode(',', (string) env('PLANNER_PROVIDERS', 'gemini,gemini-lite,groq,fire'))))),

    // Free tiers (OpenAI-compatible APIs). Keys: vault slugs 'gemini' / 'groq' (auth.api_key), or env.
    // Never attach billing to these accounts: then going over a limit is a 429, not a charge.
    'free' => [
        'gemini' => [
            'base_url' => env('GEMINI_BASE_URL', 'https://generativelanguage.googleapis.com/v1beta/openai'),
            // Main model (owner, 2026-12-08): 3.5 Flash wrote the best test plans; Flash-Lite left days thin.
            // Verified on the owner's free key (gemini-2.5-flash is closed to new users).
            'model' => env('GEMINI_MODEL', 'gemini-3.5-flash'),
            // Keep thinking minimal: it would eat into max_tokens. ('none' is rejected by 3.x models.)
            'reasoning_effort' => env('GEMINI_REASONING_EFFORT', 'minimal'),
            'vault_slug' => 'gemini',
            'key_env' => 'GEMINI_API_KEY',
        ],
        // Same free key, different model with its own quota: the backup, since one Gemini model can be
        // overloaded (503) or out of daily quota while the other answers. Verified 2026-12-08.
        'gemini-lite' => [
            'base_url' => env('GEMINI_BASE_URL', 'https://generativelanguage.googleapis.com/v1beta/openai'),
            'model' => env('GEMINI_BACKUP_MODEL', 'gemini-3.5-flash-lite'),
            'reasoning_effort' => env('GEMINI_REASONING_EFFORT', 'minimal'),
            'vault_slug' => 'gemini',
            'key_env' => 'GEMINI_API_KEY',
        ],
        // Free Groq allows only 8,000 tokens/minute (input + max_tokens), smaller than a planning call
        // (15-18k tokens), so it can only take small calls; larger ones get 413 and move on at once.
        'groq' => [
            'base_url' => env('GROQ_BASE_URL', 'https://api.groq.com/openai/v1'),
            // Verified 2026-12-08 (Llama is gone for new accounts). Free: 1,000 requests/day, 8,000 tokens/minute.
            'model' => env('GROQ_MODEL', 'openai/gpt-oss-120b'),
            'reasoning_effort' => env('GROQ_REASONING_EFFORT', 'low'),
            'vault_slug' => 'groq',
            'key_env' => 'GROQ_API_KEY',
        ],
    ],

    // A free provider that is briefly overloaded (5xx) or asks to wait (429 with a short Retry-After) is
    // retried, waiting up to this long in total, before moving on: plans build in the background, and
    // waiting is free while a later stop may be paid Fire.
    'free_max_wait_seconds' => (int) env('PLANNER_FREE_MAX_WAIT_SECONDS', 30),

    // Chat model on the Fire API gateway (paid, last resort). gpt-4o-mini: ~$0.0002/1k in, ~$0.0009/1k out.
    'model' => env('PLANNER_MODEL', 'gpt-4o-mini'),
    // Tried in order when Fire's upstream refuses a model (502 PROVIDER_UNAVAILABLE, not billed), e.g.
    // its EdenAI credit running out (T-187). Comma-separated. Every attempt is still under the caps below.
    'fallback_models' => array_values(array_filter(array_map('trim', explode(',', (string) env('PLANNER_FALLBACK_MODELS', ''))))),
    // How long a refused model is skipped before it is tried first again.
    'model_down_seconds' => (int) env('PLANNER_MODEL_DOWN_SECONDS', 600),
    // Model calls per plan (T-188): research asks for data in batches, compose writes the plan
    // (extra compose rounds only for repairs). Hard stops, so a confused run can't spend forever.
    'max_research_rounds' => (int) env('PLANNER_MAX_RESEARCH_ROUNDS', 3),
    'max_compose_rounds' => (int) env('PLANNER_MAX_COMPOSE_ROUNDS', 4),
    // Rebuild rounds after the fact checker finds failures (2 since free models do the work: T-194).
    'max_fix_rounds' => (int) env('PLANNER_MAX_FIX_ROUNDS', 2),
    // A day with more driving than this fails the timing check (T-194).
    'max_drive_minutes_per_day' => (int) env('PLANNER_MAX_DRIVE_MINUTES_PER_DAY', 480),
    // Road trips (T-234): warn when a day's route has a stretch this long with no gas station near the road,
    // and only look for one on days with at least this much driving.
    'fuel_gap_miles' => (float) env('PLANNER_FUEL_GAP_MILES', 100),
    'fuel_check_min_miles' => (float) env('PLANNER_FUEL_CHECK_MIN_MILES', 60),
    // Park order fails when it costs this much more driving than the shortest order (both must hold).
    'park_order_slack_pct' => (float) env('PLANNER_PARK_ORDER_SLACK_PCT', 8),
    'park_order_slack_minutes' => (int) env('PLANNER_PARK_ORDER_SLACK_MINUTES', 45),

    'fire' => [
        'base_url' => env('FIRE_BASE_URL', 'https://fire.prosaga.net'),
        // Hard ceiling for all Fire spend in one calendar month (1st to last day).
        'monthly_budget_usd' => (float) env('FIRE_MONTHLY_BUDGET_USD', 2.00),
        // One plan may not cost more than this; a new plan only starts if this much is left.
        'max_usd_per_plan' => (float) env('FIRE_MAX_USD_PER_PLAN', 0.15),
        // Which calendar the "month" follows.
        'budget_timezone' => env('FIRE_BUDGET_TIMEZONE', 'America/New_York'),
    ],

    // API keys from .env, read HERE so they survive `php artisan config:cache` (after which env() returns
    // null anywhere outside config files: T-197). Keyed by env var name; Vault::get looks here first.
    'env_keys' => [
        'FIRE_API_KEY' => env('FIRE_API_KEY'),
        'NPS_API_KEY' => env('NPS_API_KEY'),
        'GEMINI_API_KEY' => env('GEMINI_API_KEY'),
        'GROQ_API_KEY' => env('GROQ_API_KEY'),
        'ADMIN_PASSWORD' => env('ADMIN_PASSWORD'),
        'ORS_API_KEY' => env('ORS_API_KEY'),
        'RIDB_API_KEY' => env('RIDB_API_KEY'),
    ],

    // T-244 bike mode: OpenRouteService on HeiGIT's host (api.openrouteservice.org is being retired). Key: vault row `ors`.
    'ors_url' => env('ORS_URL', 'https://api.heigit.org/openrouteservice'),
    // Riding limits per day when the traveler gives none.
    'bike_max_minutes_per_day' => (int) env('BIKE_MAX_MINUTES_PER_DAY', 360),
    'bike_max_climb_m_per_day' => (int) env('BIKE_MAX_CLIMB_M_PER_DAY', 1500),

    // T-245 camping: Recreation.gov RIDB. Key: vault row `ridb`.
    'ridb_url' => env('RIDB_URL', 'https://ridb.recreation.gov/api/v1'),

    // Read secrets from the devbox vault (firecontrol.ai_providers, peer auth) when env is empty.
    'vault_enabled' => (bool) env('VAULT_DB_ENABLED', false),

    'user_agent' => 'Waypassed/1.0',
];
