<?php

return [
    'connection' => 'pgsql',
    'embeddings_enabled' => false,
    'embedding_provider' => null,
    'embedding_model' => null,
    'embedding_dimensions' => null,
    'embedding_config_version' => '1',
    'chat_enabled' => false,
    'chat_provider' => null,
    'chat_model' => null,
    'provider_timeout' => 30,
    'chunk_characters' => 2400,
    'max_source_bytes' => 1048576,
    'max_question_characters' => 2000,
    'max_history_messages' => 8,
    'max_history_characters' => 8000,
    'retrieval_limit' => 8,
    'min_vector_similarity' => 0.55,
];
