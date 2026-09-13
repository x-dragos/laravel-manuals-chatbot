<?php

return [
    'connection' => env('MANUALS_DB_CONNECTION', 'pgsql'),
    'embeddings_enabled' => env('MANUALS_EMBEDDINGS_ENABLED', false),
    'embedding_provider' => env('MANUALS_EMBEDDING_PROVIDER', 'openai'),
    'embedding_model' => env('MANUALS_EMBEDDING_MODEL', 'text-embedding-3-small'),
    'embedding_dimensions' => (int) env('MANUALS_EMBEDDING_DIMENSIONS', 1536),
    'embedding_config_version' => (string) env('MANUALS_EMBEDDING_CONFIG_VERSION', '1'),
    'chat_enabled' => env('MANUALS_CHAT_ENABLED', false),
    'chat_provider' => env('MANUALS_CHAT_PROVIDER', 'openai'),
    'chat_model' => env('MANUALS_CHAT_MODEL', 'gpt-5.4-mini'),
    'provider_timeout' => 30,
    'chunk_characters' => 2400,
    'max_source_bytes' => 1048576,
    'max_question_characters' => 2000,
    'max_history_messages' => 8,
    'max_history_characters' => 8000,
    'retrieval_limit' => 8,
    'min_vector_similarity' => 0.55,
];
