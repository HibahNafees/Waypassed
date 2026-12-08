<?php

return [
    // Chat model on the Fire API gateway. gpt-4o-mini: ~$0.0002/1k in, ~$0.0009/1k out.
    'model' => env('PLANNER_MODEL', 'gpt-4o-mini'),
    // Model calls per plan (T-188): research asks for data in batches, compose writes the plan
    // (extra compose rounds only for repairs). Hard stops, so a confused run can't spend forever.
    'max_research_rounds' => (int) env('PLANNER_MAX_RESEARCH_ROUNDS', 3),
    'max_compose_rounds' => (int) env('PLANNER_MAX_COMPOSE_ROUNDS', 4),
    // Rebuild rounds after the fact checker finds failures.
    'max_fix_rounds' => (int) env('PLANNER_MAX_FIX_ROUNDS', 1),

    'fire' => [
        'base_url' => env('FIRE_BASE_URL', 'https://fire.prosaga.net'),
        // Hard ceiling for all Fire spend in one calendar month (1st to last day).
        'monthly_budget_usd' => (float) env('FIRE_MONTHLY_BUDGET_USD', 2.00),
        // One plan may not cost more than this; a new plan only starts if this much is left.
        'max_usd_per_plan' => (float) env('FIRE_MAX_USD_PER_PLAN', 0.15),
        // Which calendar the "month" follows.
        'budget_timezone' => env('FIRE_BUDGET_TIMEZONE', 'America/New_York'),
    ],

    // Read secrets from the devbox vault (firecontrol.ai_providers, peer auth) when env is empty.
    'vault_enabled' => (bool) env('VAULT_DB_ENABLED', false),

    'user_agent' => 'trip-planner-prototype/0.1',
];
