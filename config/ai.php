<?php

return [
    "key" => env("GEMINI_API_KEY", ""),
    "chat_model" => env("AI_CHAT_MODEL", ""),
    "session_ttl" => (int) env("AI_CHAT_SESSION_TTL", 3600),
    "context_limit" => (int) env("AI_CHAT_CONTEXT_LIMIT", 10),
    "request_timeout" => (int) env("AI_REQUEST_TIMEOUT", 50),
    "http_timeout" => (int) env("AI_HTTP_TIMEOUT", 12),
    "max_tokens" => (int) env("AI_MAX_OUTPUT_TOKENS", 1800),
    "per_minute" => (int) env("AI_CHAT_PER_MINUTE", 12),
    "per_day" => (int) env("AI_CHAT_PER_DAY", 150),
    "cache_store" => env("AI_CACHE_STORE", "database"),
];