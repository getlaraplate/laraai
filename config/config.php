<?php

declare(strict_types=1);

return [
    // Rimappato automaticamente come ai.* quando il modulo è attivo
    // Se il modulo è disattivato, questa config non è disponibile

    // TODO: Future - User/Tenant-selectable AI provider
    // Implement a system where users or tenants can select their preferred AI provider.
    // This would involve:
    // 1. Storing provider preferences in user/tenant settings
    // 2. Creating a ProviderResolver service that checks user preferences
    // 3. Allowing per-conversation provider override
    // 4. Implementing provider capability detection (not all providers support tools, streaming, etc.)
    //
    // Example future config structure:
    // 'user_selectable_provider' => [
    //     'enabled' => env('AI_USER_SELECTABLE_PROVIDER', false),
    //     'allowed_providers' => ['ollama', 'openai', 'mistral', 'anthropic'],
    //     'default_for_new_users' => 'ollama', // Privacy-first default (local)
    // ],

    // In-app assistant guards: calls per minute per signed-in user (the `assistant` rate limiter on the agent,
    // message and suggestion routes), and where CRUD exports are stored. The model gets a reference to the
    // file, never its contents; the signed download link lives `export_link_minutes`.
    'assistant' => [
        'rate_per_minute' => 20,
        'export_disk' => 'local',
        'export_link_minutes' => 60,
    ],

    'features' => [
        'embeddings' => [
            // Optional per-module allowlist. Empty = every module (default).
            // When non-empty, only models whose owning module is listed are embedded,
            // e.g. ['cms']. Matched case-insensitively against the model's Modules\{Name}\ namespace.
            'modules' => [],

            // Records per chunk when an embedding model switch writes the search indexes
            // (`indexes` and `verify` phases): one IndexDocumentsChunkJob per model and key range
            // of this many records, on the `embeddings-index` queue. Not a setting. Below 1 or not a
            // number falls back to 250; above 2000 is capped.
            'index_chunk_size' => env('AI_EMBEDDINGS_INDEX_CHUNK_SIZE', 250),

            // Documentation source files per chunk when a switch rebuilds the Elasticsearch
            // documentation (RAG) indexes: one IndexDocumentsChunkJob per documentation profile and
            // range of this many files, on the `embeddings-index` queue. Below 1 or not a number
            // falls back to 20; above 200 is capped.
            'rag_chunk_size' => env('AI_EMBEDDINGS_RAG_CHUNK_SIZE', 20),

            // Seconds a chunked switch phase waits on a non-empty `embeddings-index` queue with no
            // chunk written before it fails naming the queue (a missing or dead worker). Default 900,
            // above the 760 s one chunk may take over its 3 tries. Below 1 or not a number: 900.
            'index_chunk_stall_seconds' => env('AI_EMBEDDINGS_INDEX_CHUNK_STALL_SECONDS', 900),

            // Records one round of an embedding model switch dispatches to `embeddings` at most: the
            // `embeddings` phase walks the records still missing a row of the target, collects this
            // many with embeddable text, dispatches them, and walks on once the queue is empty, until
            // none is missing. It is also the most records one round scans for stale rows. Below 1 or
            // not a number: 2000.
            'switch_dispatch_batch' => env('AI_EMBEDDINGS_SWITCH_DISPATCH_BATCH', 2000),

            // Seconds a writer of the switch state waits for the state lock before it fails (and its
            // job is retried). Below 1 or not a number: 10.
            'state_lock_wait_seconds' => env('AI_EMBEDDINGS_STATE_LOCK_WAIT_SECONDS', 10),

            // Minutes a job that the `embeddings` rate limiter keeps releasing may wait for its slot
            // before it dies: the time bound that replaces the number of tries (see
            // GenerateEmbeddingsJob::retryUntil()). A fixed value, not a setting.
            'retry_until_minutes' => 1440,

            // Lowest cosine `ai:embeddings:probe --reference=compare` accepts between the saved
            // reference vectors and the freshly embedded sample of a profile. Config only. Lower it
            // when a deliberate runtime change moves vectors a little; below it the probe fails.
            'drift_floor' => 0.999,

            // The model choice is the setting `features.embeddings.model` (overlaid as
            // `ai.features.embeddings.model`); the model that serves search is the managed setting
            // `features.embeddings.serving_model`. EmbeddingModelRegistry falls back to the first
            // configured profile below. Profiles are keyed `provider:service_model`, split at the
            // first colon. Each declares the dimensions and the similarity of its vectors, which
            // ActiveEmbeddingProfileProvider hands to Core as the vector profile.
            // Optional `languages` key: the language codes the model is declared to handle, as a list
            // (`['it', 'en']`; case and region are ignored, `it_IT` and `it-IT` are `it`) or `['*']` for
            // any language. Left out or empty means unknown and warns nothing. When a profile declares
            // languages and the installation has enabled locales (`app.available_locales`) outside them,
            // the model setting confirmation and `ai:embeddings:probe` show a warning, never an error.
            // `ai:embeddings:probe --cross-language` also reports the cosine of one sentence in Italian
            // and English, as information.
            // Optional `min_similarity` key: the similarity floor of the profile, the lowest similarity a
            // vector hit needs to count. It is on the scale of the similarity function itself, which is
            // what an Elasticsearch kNN `similarity` expects: the cosine for `cosine`, the dot product of
            // unit vectors for `dot_product`. It is not the engine `_score` (a cosine of 0.6 scores 0.8 in
            // Elasticsearch) nor the scale of `features.faq.min_similarity`, which filters documentation
            // passages by the score their store returns. A number from 0 to 1; anything else, or leaving
            // it out, means no floor. `l2_norm` is a distance and takes no floor. On the database engine
            // the floor applies to `cosine` profiles only and replaces the built-in cosine cut of 0.7 on
            // MySQL and SQLite. It belongs to the profile because score scales change with the model:
            // re-measure it after a model switch. `test:ai:tune-retrieval` prints a recommended value
            // and never writes it.
            'models' => [
                'openai_compatible:intfloat/multilingual-e5-small' => [
                    'dimensions' => 384,
                    'query_prefix' => 'query: ',
                    'passage_prefix' => 'passage: ',
                    'normalize' => true,
                ],
            ],
        ],
        // Seconds a search of the application content may take for one answer of the assistant,
        // clamped between 1 and 30 (ApplicationContentToolProvider).
        'application_content' => [
            'timeout_seconds' => 2,
        ],

        // Messages of a conversation after which MemoryService summarises it. The summary is enabled by
        // the setting `features.chat.summary.enabled`; MemoryService is not reached by the assistant today.
        'chat' => [
            'summary_threshold' => 20,
            // A turn of the in-app assistant runs durably (Neuron's EloquentPersistence and EloquentMessageStore
            // on the module's tables) and replays no earlier turn. `summarization.max_tokens` is the size its
            // conversation (the question, the tool calls and their results) may reach before the older messages
            // are replaced by a summary (Neuron's Summarization middleware); 0 leaves it to the context window,
            // which drops the oldest messages. `messages_to_keep` are the latest messages never summarized.
            'summarization' => [
                'max_tokens' => (int) env('AI_CHAT_SUMMARIZATION_MAX_TOKENS', 0),
                'messages_to_keep' => (int) env('AI_CHAT_SUMMARIZATION_MESSAGES_TO_KEEP', 5),
            ],
            // The earlier turns the assistant reads before answering (ConversationHistory). `enabled` and `turns`
            // are the settings `features.chat.history.*`; these are the defaults until they are seeded. Off, and
            // off for a conversation whose `memory_enabled` is false. Only the texts the person saw are replayed,
            // each cut at `max_chars` (config only); see docs/rag/ASSISTANT_HISTORY_SECURITY_REVIEW.md.
            'history' => [
                'enabled' => false,
                'turns' => 6,
                'max_chars' => 2000,
            ],
        ],

        // Media LLM analysis (M1-M21 in the media spec). The master switch is the
        // setting `features.media_analysis.enabled` and the models are the settings
        // `features.media_analysis.{vision,transcription}.model`; only the
        // per-module allowlist is config.
        'media_analysis' => [
            // Optional per-module allowlist. Empty = every module (default).
            // Matched by FeatureModuleGate against the model's Modules\{Name}\ namespace.
            'modules' => [],
            // Near-duplicate images. `near_duplicate_distance` is the setting
            // `features.media_analysis.near_duplicate_distance`; this is the default until it is seeded.
            // It is the largest Hamming distance (of 64 bits) between the perceptual fingerprints of two
            // images for the later one to reuse the earlier one's analysis instead of calling the model:
            // 0 = off, about 4 = the same picture resized or re-encoded, above 10 = different pictures
            // start to match.
            'near_duplicate_distance' => 0,
            // The most recent analyses (newest first) one near-duplicate lookup compares against. The
            // lookup is linear in this number, once per new image that is not an exact duplicate, in a
            // queue job; rows past the limit are not considered, so an old duplicate may be analysed again.
            'near_duplicate_scan_limit' => 50000,
            // The largest file, per kind of media, that is sent to an analysis model, in bytes (0 = no cap). A larger
            // file is recorded with the status `skipped_too_large` and indexes on the deterministic layer only.
            'max_bytes' => [
                'image' => 20 * 1024 * 1024,
                'audio' => 50 * 1024 * 1024,
                'video' => 50 * 1024 * 1024,
            ],
            // The transcription models the dropdown offers for the transcription server (`ai.servers.transcription`),
            // as the server names them (a Hugging Face id for speaches); the installer adds the ones it serves.
            'transcription' => [
                'models' => ['Systran/faster-whisper-base'],
            ],
        ],

        'translation' => [
            // Optional per-module allowlist. Empty = every module (default).
            // When non-empty, only models whose owning module is listed are translated,
            // e.g. ['cms']. Matched case-insensitively against the model's Modules\{Name}\ namespace.
            'modules' => [],

            // Minutes a job that the `translations` rate limiter keeps releasing may wait for its
            // slot before it dies: the time bound that replaces the number of tries (see
            // TranslateModelJob::retryUntil()). A fixed value, not a setting.
            'retry_until_minutes' => 1440,

            // Texts sent to the translation provider in one request: a model's translatable strings are
            // collected per locale and sent in batches of this size (TranslationService::translateBatch()).
            // DeepL accepts at most 50 texts per request: keep this at or below 50.
            'batch_size' => 40,
        ],
        // Optional one-shot text generation answering Core's
        // AiTextGenerationRequested event (e.g. SAO ownership-suggestion
        // phrasing). Opt-in: off unless explicitly enabled. Any failure or a
        // guard tripping leaves the request unfulfilled so the caller falls back.
        // Every value is the setting `features.text_generation.*` (AIDatabaseSeeder);
        // these are the defaults used until the settings are seeded.
        'text_generation' => [
            'enabled' => false,

            // Hard cap on the returned text; longer generations are truncated on
            // a word boundary rather than rejected.
            'max_output_chars' => 500,

            // Optional short-TTL cache keyed by (purpose, prompt hash). 0 = off.
            'cache_ttl_seconds' => 0,

            // Per-purpose rate limit; when exhausted the listener no-ops so a
            // burst cannot run up cost.
            'rate_limit' => [
                'max' => 60,
                'per_seconds' => 60,
            ],
        ],
        'faq' => [
            // Optional extra root for app-level custom docs. Default scan always includes `docs/rag` and active `Modules/*/docs/rag` (see `docs/README.md`).
            'documentation_path' => env('AI_FAQ_DOCS_PATH'),
            // The setting `features.faq.vector_store` (elasticsearch or filesystem); `memory` is for tests only.
            'vector_store' => 'elasticsearch',
            'vector_store_path' => env('AI_FAQ_VECTOR_STORE_PATH'), // null = storage_path('app/ai/faq-vectorstore.store'); the store writes exactly this file
            'elasticsearch' => [
                'developer_index' => env(
                    'AI_FAQ_DEVELOPER_ES_INDEX',
                    env('AI_FAQ_ES_INDEX', Str::slug(config('app.name')) . '_rag_docs'),
                ),
                'user_index' => env('AI_FAQ_USER_ES_INDEX', Str::slug(config('app.name')) . '_rag_user_docs'),
                // The vector length is the active embedding profile's `dimensions`
                // (ai.features.embeddings.models); a model switch rebuilds these indexes.
            ],
            // The setting `features.faq.policy_classification_version`.
            'policy_classification_version' => 'in-app-docs-v1',
            // The documentation search of the command palette (`GET /app/crud/search/{module}/documentation`):
            // every call costs an embedding, so each signed-in user has this many per minute.
            'search' => [
                'rate_per_minute' => 60,
            ],
            // The reading of one documentation document (`GET /app/crud/detail/{module}/documentation`): an
            // index query and no embedding, so each signed-in user has more of these per minute.
            'read' => [
                'rate_per_minute' => 120,
            ],
            // Analytics of answered in-app documentation questions (docs/rag/query-analytics-privacy-review.md).
            // `enabled`, `query_text_mode` (raw or off) and `retention_days` are the settings
            // `features.faq.query_logging.*`; the index name is deployment.
            'query_logging' => [
                'enabled' => false,
                'query_text_mode' => 'raw',
                'retention_days' => 30,
                'index' => env('AI_FAQ_QUERY_LOG_INDEX', Str::slug(config('app.name')) . '_rag_queries'),
            ],
        ],
        'tools' => [
            // Tool search (Neuron's ToolSearchMiddleware): above `threshold` tools offered in one turn, the tools
            // that act on one entity wait in a pool the model searches with `tool_search`, a local keyword
            // search with no model call, and `top_n` is how many a search returns. 0 offers every tool directly.
            'search' => [
                'threshold' => (int) env('AI_TOOLS_SEARCH_THRESHOLD', 30),
                'top_n' => (int) env('AI_TOOLS_SEARCH_TOP_N', 5),
            ],
            // Default CRUD tools exposed to the in-app assistant, opt-in per entity.
            // Empty = no CRUD tools (default). Each key is "module.entity"; the value
            // lists the allowed operations. A tool is exposed only for an operation
            // the acting user is actually permitted to perform (otherwise it is not
            // offered at all). Every call is authorized and ACL-scoped by Core's
            // CrudService as the acting user. Moderation belongs to the model:
            // HasApprovals entities capture writes for approval on save unless the
            // writer holds the `approve` credit — the provider does not add its own
            // approval step. list/search accept structured `filters` and `sort`
            // (the CRUD request format), and every result echoes the executed
            // `request` (verb/module/entity/filters/sort/page/limit) so a client can
            // reapply the same filters to its tables. The `view` operation is
            // "configure mode": it returns only the request spec (apply=true) and
            // does NOT fetch data — the UI applies the filters and loads them itself.
            // Operations: view, list, detail, search, summarize, export, create,
            // update, delete, bulk_update, bulk_delete, plus the approval verbs
            // pending_approvals, approve, disapprove (gated by the `approve`
            // permission). `summarize` (gated by `select`) groups records and
            // returns per-group counts plus optional sum/avg/min/max metrics.
            // `export` (gated by `select`) returns an ACL-scoped, filtered
            // recordset as an inline base64 CSV or PDF file. `bulk_update`/
            // `bulk_delete` change many filter-matched records at once; they are
            // gated by `select` plus the write ability (`update`/`forceDelete`),
            // always preview first (confirm=false returns the match count and a
            // sample without changing anything), and refuse to apply above a
            // hard cap of 200 records.
            'crud' => [
                'entities' => [
                    // 'cms.content' => ['list', 'detail', 'search', 'create', 'update', 'delete'],
                ],
                // Entities whose model has no approvals, and on which the assistant may nonetheless
                // write. Empty = none (default). Listing one says "a write is applied directly, no
                // vote": the person still confirms it in the conversation, nobody else reviews it.
                // Entities with approvals need no entry here. `approve` and `disapprove` are never
                // offered to the assistant.
                'unmoderated_writes' => [
                    // 'cms.tag',
                ],
                // How long a write the assistant proposed can still be confirmed, in minutes.
                'proposal_ttl_minutes' => 30,
            ],
        ],
        // Limits and policy version of the in-app assistance guardrails (AssistanceGuardrailPipeline,
        // AssistantPolicyCatalog). They are mandatory and have no switch.
        'guardrails' => [
            'in_app_policy_version' => 'in-app-v1',
            'in_app_max_input_length' => 4000,
            'in_app_max_output_length' => 8000,
        ],
        'search_orchestration' => [
            // The settings `features.search_orchestration.enabled` and `.timeout`; these are the defaults
            // until they are seeded. `enabled` is whether `deep` and `balanced` searches may use the AI
            // overlay at all (read per request by AiSearchStrategyResolver; when false they are served as
            // `fast`). `timeout` is the seconds one LLM call of a `deep` search may take (intent parsing,
            // planning) before the search falls back to its rule-based answer; 0 means no limit.
            'enabled' => true,
            'timeout' => 10.0,
        ],
        'analysis' => [
            // The settings `features.analysis.*`, the analysis of a question by perspectives in the in-app
            // assistant; these are the defaults until they are seeded. `enabled` is its own switch, apart
            // from search orchestration. `queries_per_perspective` and `proposed_max` bound the plan the
            // model writes; `results_per_perspective` and `min_per_perspective` the contents kept per
            // perspective and the count under which one more round runs; `perspective_anchor` and
            // `request_floor` the rerank thresholds against the perspective query and the original request;
            // `timeout` the seconds each of its two model calls, the planner and the writer, may take
            // (0 means no limit). The model is the setting `features.analysis.model`.
            'enabled' => false,
            'queries_per_perspective' => 3,
            'proposed_max' => 4,
            'results_per_perspective' => 8,
            'min_per_perspective' => 3,
            'perspective_anchor' => 0.5,
            'request_floor' => 0.2,
            'timeout' => 20.0,
        ],
        'rag' => [
            // The optional relevance judge between documentation retrieval and the answer of the in-app
            // assistant (RelevanceJudgeStage). `enabled`, `max_rounds`, `min_sources` and `excerpt_chars`
            // are the settings `features.rag.judge.*`; these are the defaults until they are seeded. The
            // model is the setting `features.rag.judge.model`. `timeout` is the seconds one judge call may
            // take before the unjudged documents are used (not a setting; 0 means no limit).
            'judge' => [
                'enabled' => false,
                'max_rounds' => 3,
                'min_sources' => 3,
                'excerpt_chars' => 600,
                'timeout' => 10.0,
            ],
            // The documentation search the model calls itself during the answer of the in-app assistant
            // (Neuron's RetrievalTool, as `search_documentation`), besides the retrieval that runs before it:
            // the same scoped retrieval, each passage guarded like a tool result and cited. Off by default;
            // `max_runs` is how many searches one turn may make.
            'retrieval_tool' => [
                'enabled' => (bool) env('AI_RAG_RETRIEVAL_TOOL_ENABLED', false),
                'max_runs' => (int) env('AI_RAG_RETRIEVAL_TOOL_MAX_RUNS', 3),
            ],
        ],
        'moderation' => [
            // The setting `features.moderation.queue`, read when the job is dispatched.
            'queue' => 'default',
        ],
    ],

    /*
    | The servers that run embeddings, reranking and transcription, declared by whoever installs. URL and key
    | come from `.env`; settings only choose among them. An embeddings server without a URL falls back to the
    | `embeddings` one, so one process per model (TEI) and one process for every model (Infinity, Ollama) both
    | fit: a profile names its server in `ai.features.embeddings.models`. Rerank and transcription do not fall back.
    */
    'servers' => [
        'embeddings' => [
            'url' => env('AI_EMBEDDINGS_URL'),
            'api_key' => env('AI_EMBEDDINGS_API_KEY'),
            // Per-request HTTP timeout (seconds) and documents per request. A CPU-bound server is slow, so keep the
            // batch small enough that one request completes within the timeout; TEI refuses more than its
            // --max-client-batch-size (32 by default).
            'timeout' => (int) env('AI_EMBEDDINGS_TIMEOUT', 30),
            'batch_size' => (int) env('AI_EMBEDDINGS_BATCH_SIZE', 32),
        ],
        // Dialect `tei` (POST /rerank {query, texts}) or `cohere` (POST /rerank {model, query, documents}, Infinity, vLLM).
        // `model` is required for the `cohere` dialect.
        'rerank' => [
            'url' => env('AI_RERANK_URL'),
            'api_key' => env('AI_RERANK_API_KEY'),
            'dialect' => env('AI_RERANK_DIALECT', 'tei'),
            'model' => env('AI_RERANK_MODEL'),
        ],
        // An OpenAI-style POST /v1/audio/transcriptions server (speaches, LocalAI). Unset URL = no transcript.
        'transcription' => [
            'url' => env('AI_TRANSCRIPTION_URL'),
            'api_key' => env('AI_TRANSCRIPTION_API_KEY'),
            'timeout' => (int) env('AI_TRANSCRIPTION_TIMEOUT', 120),
        ],
    ],

    'providers' => [
        'openai' => [
            'api_key' => env('OPENAI_API_KEY'),
            // Optional: base URL of an OpenAI-compatible server (e.g. http://localhost:8080/v1). Chat only.
            'base_url' => env('OPENAI_BASE_URL'),
            'model' => env('OPENAI_MODEL'),
        ],

        'ollama' => [
            'api_url' => env('OLLAMA_API_URL'),
            'model' => env('OLLAMA_MODEL', 'llama3.2:3b'),
        ],

        'voyageai' => [
            'api_key' => env('VOYAGEAI_API_KEY'),
            'model' => env('VOYAGEAI_MODEL', 'voyage-3-lite'),
        ],

        'mistral' => [
            'api_key' => env('MISTRAL_API_KEY'),
            'model' => env('MISTRAL_MODEL', 'mistral-large-latest'),
        ],

        'anthropic' => [
            'api_key' => env('ANTHROPIC_API_KEY'),
        ],
    ],
];
