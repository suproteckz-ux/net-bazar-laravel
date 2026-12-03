<?php

return [

    // ── AI Provider ──────────────────────────────────────────────────────────
    'ai' => [
        'provider'    => env('SEO_AI_PROVIDER', 'mock'), // 'mock' | 'openai'
        'api_key'     => env('OPENAI_API_KEY', ''),       // stored in .env, never logged
        'model'       => env('SEO_AI_MODEL', 'gpt-4o-mini'),
        'max_tokens'  => (int) env('SEO_AI_MAX_TOKENS', 800),
        'temperature' => (float) env('SEO_AI_TEMPERATURE', 0.4),
        'timeout'     => (int) env('SEO_AI_TIMEOUT', 30),
        'retries'     => (int) env('SEO_AI_RETRIES', 2),
    ],

    // ── Cost guard ───────────────────────────────────────────────────────────
    'cost_limit_usd' => (float) env('SEO_AI_COST_LIMIT_USD', 0), // 0 = disabled until set
    'batch_size'     => (int) env('SEO_AI_BATCH_SIZE', 50),

    // ── Queue ────────────────────────────────────────────────────────────────
    'queue'       => env('SEO_AI_QUEUE', 'default'),
    'rate_limit'  => (int) env('SEO_AI_RATE_LIMIT', 20), // requests per minute

    // ── Site identity (injected into AI prompts) ─────────────────────────────
    'site_name'   => 'NetBazar',
    'site_market' => 'Казахстан, г. Алматы',
    'site_url'    => env('NETBAZAR_SITE_URL', 'https://net-bazar.kz'),
];
