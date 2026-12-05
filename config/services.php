<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    // Chatbot Assistance Module (2.2.1.13) — free-tier hosted API, no billing account required.
    // Get a key at https://console.groq.com/keys. If unset, the chatbot falls back to the
    // built-in rule-based responder automatically, so the feature never goes offline.
    'groq' => [
        'key' => env('GROQ_API_KEY') ?: null, // an empty value in .env means no key
        // Groq retires models regularly and llama-3.1-8b-instant now 404s, so
        // this default was as good as unset. Check what a key can actually
        // reach with GET https://api.groq.com/openai/v1/models before changing it.
        'model' => env('GROQ_MODEL', 'openai/gpt-oss-20b'),
    ],

    /*
     * Pretrained text-embedding model for the "similar-place swap" feature
     * (nomic-embed-text, served locally by Ollama, inference only). It is only
     * needed to build destination vectors (php artisan embeddings:build); the
     * vectors ship in database/data/destination-embeddings.json, so a server
     * without Ollama still ranks swap suggestions from the stored numbers.
     */
    'embeddings' => [
        'url' => env('EMBEDDINGS_URL', 'http://localhost:11434'),
        'model' => env('EMBEDDINGS_MODEL', 'nomic-embed-text'),
        'timeout' => env('EMBEDDINGS_TIMEOUT', 120),
        // Embed a destination by itself when it is added or edited (see PendingDestinationEmbeddings). On in production
        // only unless EMBEDDINGS_AUTO says otherwise: a computer without Ollama, and the tests, should not try to reach it.
        'auto' => filter_var(env('EMBEDDINGS_AUTO', env('APP_ENV') === 'production'), FILTER_VALIDATE_BOOLEAN),
    ],

    /*
     * Address autocomplete for the trip planner's starting-point field.
     *
     * Geoapify has a free tier and, unlike Google Places, does not require a
     * billing account. With no key set the lookup falls back to OpenStreetMap's
     * Nominatim, which is keyless but not built for per-keystroke typeahead --
     * so the feature degrades rather than disappearing.
     */
    'geoapify' => [
        'key' => env('GEOAPIFY_KEY'),
    ],

];
