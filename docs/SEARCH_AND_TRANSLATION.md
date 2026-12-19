# Search indexing, embeddings, and translations

This module implements **AI-side** listeners and jobs for Core’s search orchestration. Core never imports AI; integration is event-only.

**Canonical overview (diagrams + comparison with moderation):** [Modules/Core/docs/EVENT_ORCHESTRATION.md](../../Core/docs/EVENT_ORCHESTRATION.md).

---

## Events listened by AI

| Core event | AI listener | Job |
|------------|-------------|-----|
| `ModelRequiresIndexing` | `HandleModelIndexingListener` | `GenerateEmbeddingsJob` |
| `TranslatedModelSaved` | `HandleModelTranslationListener` | `TranslateModelJob` |
| `ModelPreProcessingCompleted` | — (handled by Core `FinalizeModelIndexingListener`) | — |

Registration order: AI module priority **999** so AI listeners run before Core fallback listeners.

---

## 1. Embeddings → Elasticsearch / Typesense

### When AI handles indexing

`HandleModelIndexingListener` runs only if:

- `config('ai.features.embeddings.enabled')` is true
- Model uses `Searchable`
- Model has non-empty `$embed` and `isEmbeddable()` is true (it holds while a vector profile exists, that is while `features.embeddings.enabled` is on and the serving model is a valid profile)

### Flow

```mermaid
sequenceDiagram
    participant M as Model
    participant C as Core Searchable
    participant E as ModelRequiresIndexing
    participant AI as HandleModelIndexingListener
    participant J as GenerateEmbeddingsJob
    participant P as ModelPreProcessingCompleted
    participant F as FinalizeModelIndexingListener
    participant I as IndexInSearchJob

    M->>C: queueMakeSearchable()
    C->>E: dispatch
    AI->>E: addRequiredPreProcessing(embeddings)
    AI->>J: dispatch
    AI->>E: markAsHandled()
    J->>J: EmbeddingService::embedDocument()
    J->>P: embeddings
    F->>I: when all pre-processing complete
```

### Embeddings job

- **Class:** `Laraplate\AI\Jobs\GenerateEmbeddingsJob`
- **Service:** `Laraplate\AI\Contracts\IEmbeddingService` / `EmbeddingService`
- **Output:** Vectors stored for the model; chunks for long documents
- **Chunking and context header:** `EmbeddingService::chunksFor()` splits the text of a record first, while its line structure (paragraphs, headings, tables, code fences) is intact, and collapses whitespace to single spaces inside each chunk afterwards. A model may declare a one-line header with `Searchable::embedHeader(?string $locale = null)` (Core, default `null`); `ModelEmbeddingSynchronizer` collapses it to one line, cuts it at 300 characters (`HEADER_LIMIT`) and the service prepends it, followed by a newline, to every chunk of that text. The header is embedding input only: the chunk text is not stored and the header is not in the indexed document. The content hash is `sha256(text)` without a header and `sha256(header . "\0" . text)` with one, so a new, changed or removed header re-embeds the record on its next save, on a reindex (the bulk path skips records whose hash is unchanged) and by a model switch (`EmbeddingSwitchCorpus` hashes the same way). `ai:embeddings:repair` does not: it never compares hashes. A blank text yields no chunk.
- **Completion:** `event(new ModelPreProcessingCompleted($model, 'embeddings'))`
- **Idempotent regeneration:** existing embeddings are deleted before the new set is written, so a retry or repair never appends duplicate `ModelEmbedding` rows.
- **Permanent failure (degrade):** `failed()` still emits `ModelPreProcessingCompleted($model, 'embeddings')`, so the document is indexed **keyword-only** rather than kept out of the index entirely.
- **Late-retry recovery:** the finalize step reads a `model_indexing` cache entry (10-min TTL). If it has expired (e.g. a manual `queue:retry` hours after the job failed), `FinalizeModelIndexingListener` dispatches `IndexInSearchJob` directly so the regenerated embedding still patches the document. Re-running `->searchable()` on the model achieves the same via the normal flow.
- **Rate-limit resilience:** the `embeddings` rate limiter (`RateLimiter::for('embeddings')`, 10/min) releases jobs beyond the limit during a mass backfill; a job whose embeddings are already fresh skips the limiter (checked on its first attempt only). `retryUntil()` (a floor of 24h via `ai.features.embeddings.retry_until_minutes`, raised at dispatch to the `embeddings` queue backlog divided by the rate limit plus an hour, so a large backfill drains instead of expiring) takes precedence over the `tries` count — including Horizon's supervisor `tries` — so released jobs wait for their slot instead of dying with `MaxAttemptsExceeded`. Real errors remain bounded by `$maxExceptions` (5): nothing on the way catches an embedding error (the job has no `ThrottlesExceptions`), so it reaches the worker, counts against that budget and, once spent, fails the job: a `failed_jobs` row, and `failed()` degrades the document to keyword-only. The five tries are spaced by `$backoff` (30, 60, 120 and 240 seconds, seven and a half minutes in all, inside the ten minutes the indexing coordination event lives in cache), so an outage longer than that degrades the document instead of holding it out of the index. `ai:embeddings:repair` brings those documents back, hourly on its own (below), and refuses to start while the service cannot embed. The equivalent for the `indexing` queue lives in Core (`SCOUT_QUEUE_RETRY_UNTIL_MINUTES`, `SCOUT_QUEUE_MAX_EXCEPTIONS`).

> **Do not** rely on `queue:retry` alone to re-index a document whose embed had failed: it regenerates the embedding but only patches the search document thanks to the late-retry recovery above. To backfill many degraded documents, use `ai:embeddings:repair` (below).

### Configuration

Embeddings use the profile chosen in the setting `features.embeddings.model` (`provider:model`), not an env var (and not `AI_PROVIDER`). The model whose vectors the indexes hold, and that serves search, is the managed setting `features.embeddings.serving_model` (read-only in the settings form); it changes only when `ai:embeddings:switch` activates the chosen model. Core has no `search.vector.*` setting: the vector length (`dimensions`) and `similarity` are properties of the serving model's profile in `ai.features.embeddings.models`, and the module answers them to Core through `ActiveEmbeddingProfileProvider`. Profiles, the switch, its commands and the vector length of each profile (`dimensions`, measured with `ai:embeddings:probe`): [rag/MODULE.md](rag/MODULE.md), section *Embedding model and model switch*. Servers for embeddings, reranking and transcription: [STANDARD_SERVERS_INSTALLATION.md](STANDARD_SERVERS_INSTALLATION.md).

Query variants: a `deep` search proposes variant queries and the cross-encoder (`RerankerVariantAnchorScorer`, on the `ai.servers.rerank` server) anchors them: a hit found only by a variant is admitted only when it is rated pertinent to the original query. With no rerank server (`AI_RERANK_URL` empty) no variant is run, and the search is the original one; a reranker failure during scoring is logged once at notice level and leaves the original result unfused.

`features.embeddings.enabled` in Filament > Settings, group `ai` (seeded off; no env variable) is the single switch of vector search: on, embeddings are generated and search is hybrid; off, nothing is embedded or repaired, no vector field is indexed and search is keyword-only. Core has no second switch. The server is env (root URL, without `/v1`; the profiles use the provider `openai_compatible`):

```env
AI_EMBEDDINGS_URL=http://embedding-host:8080
AI_EMBEDDINGS_API_KEY=
```

Other providers (example: Ollama embeddings):

```env
# select the `ollama:...` profile in the setting `features.embeddings.model`
OLLAMA_API_URL=http://localhost:11434
OLLAMA_MODEL=nomic-embed-text
```

Core / Scout (see Core README):

```env
SCOUT_DRIVER=elasticsearch
```

No Core setting is needed: turning on `features.embeddings.enabled` is enough.

---

## 2. Automatic translation

### When AI handles translation

`HandleModelTranslationListener` runs when:

- `config('ai.features.translation.enabled')` is true
- Model uses `HasTranslations`
- `autoTranslateEnabledBySettings()` is true (setting `translations.auto.{table}` or model property)
- the event is not from a revert (`fromRevert` false): a revert restores the translations and must not have them redone

### Flow

```mermaid
sequenceDiagram
    participant M as Translatable model
    participant C as HasTranslations
    participant E as TranslatedModelSaved
    participant AI as HandleModelTranslationListener
    participant J as TranslateModelJob
    participant Cache as model_indexing cache
    participant P as ModelPreProcessingCompleted

    M->>C: save translations
    C->>E: dispatch
    AI->>AI: shouldHandle?
    opt model is Searchable and indexing pending
        AI->>Cache: addRequiredPreProcessing(translation)
    end
    AI->>J: dispatch
    J->>J: TranslationService / DeepL (one batched call per locale)
    opt searchable + indexing coordinated
        J->>P: translation
    end
```

### Translation after comment approval

Separate path: `ModificationApproved` → `HandleModificationApprovedTranslationListener` → `TranslateModelJob` when `auto_translate` is enabled for comments.

See [MODERATION.md](./MODERATION.md#post-approval-translation).

### Configuration

The provider is the setting `features.translation.model` in Filament > Settings: `deepl`, or an AI model
as `provider:model` (choices refreshed by `ai:models:refresh`). `DEEPL_API_KEY` configures DeepL. There is
no fallback: a failing provider saves and caches nothing for that locale, and the job is retried.

```env
DEEPL_API_KEY=
```

Per-model: `translations.auto.{table}` in group `translations` (seeded by Core for `HasTranslations` models).

Rate-limit resilience: the `translations` rate limiter releases jobs beyond the limit during a bulk translation. `TranslateModelJob::retryUntil()` (default 24h via `ai.features.translation.retry_until_minutes`, a fixed value, not a setting) replaces the tries count, so released jobs wait for their slot instead of failing after three releases. Real errors stay bounded by `$maxExceptions` (3).

---

## 3. Combined pipeline (searchable + auto-translate)

```mermaid
stateDiagram-v2
    [*] --> IndexingRequested: ModelRequiresIndexing
    IndexingRequested --> EmbeddingsQueued: AI handles
    EmbeddingsQueued --> EmbeddingsDone: GenerateEmbeddingsJob
    IndexingRequested --> TranslationRegistered: TranslatedModelSaved (parallel)
    TranslationRegistered --> TranslationDone: TranslateModelJob
    EmbeddingsDone --> ReadyToIndex: all pre-processing complete
    TranslationDone --> ReadyToIndex: all pre-processing complete
    ReadyToIndex --> Indexed: IndexInSearchJob
    IndexingRequested --> IndexedDirect: AI skipped (fallback)
    IndexedDirect --> [*]
    Indexed --> [*]
```

---

## 4. Fallback behaviour

| Scenario | Behaviour |
|----------|-----------|
| AI module disabled | `IndexModelFallbackListener` indexes without embeddings |
| `features.embeddings.enabled` off (no vector profile) | Same fallback; the document carries no vector field and search is keyword-only |
| Model without `$embed` | AI listener returns early; fallback indexes |
| Embedding job fails permanently | Document indexed **keyword-only** (degraded); backfill later with `ai:embeddings:repair` |
| Pre-processing completes after cache expiry | `FinalizeModelIndexingListener` indexes the model directly (late-retry recovery) |
| Translation disabled | Indexing may still run with embeddings only |
| Translation without pending indexing | `TranslateModelJob` runs standalone |
| Translation provider fails | Nothing is saved or cached for that locale; the other locales are translated; the job retries (up to 3 real exceptions via `$maxExceptions`, backoff 30/60/120 s); indexing proceeds when the job succeeds or gives up |

---

## 5. Repairing missing or stale embeddings

A document degraded to keyword-only (permanent embed failure) has no embedding row. A document that has embeddings but none of the active model (for example a model removed from config, or rows written before the `provider:model` keys) is stale. Repair both with (changing the model needs no repair: `ai:embeddings:switch` re-embeds the corpus itself and deletes the previous model's rows at activation):

```bash
php artisan ai:embeddings:repair "Laraplate\CMS\Models\Content" [--chunk=100] [--sync] [--stale]
php artisan ai:embeddings:repair --all [--if-idle]
```

- Default: scans the model for records that have **no** `ModelEmbedding` and carry embeddable text (`prepareDataToEmbed()` non-empty). It scans the same population `scout:import` indexes (`makeAllSearchableQuery()`), not `query()`: content with no translation in the current locale, which `LocaleScope` hides, is repaired too. Records the search index would not hold (`shouldBeSearchable()` false, such as media drafts) are skipped: an embedding nobody indexes is wasted.
- `--stale`: instead targets records that have embeddings but **no** row stamped with the active profile's key (`EmbeddingModelRegistry::active()->key`). Rows of other models are kept until a switch activation deletes them, so a record that has a row of the active key is not stale however many other rows it keeps.
- `--all` repairs every embeddable model instead of one: searchable, `isEmbeddable()` (vector search on and an `$embed` list) and allowed by the `ai.features.embeddings.modules` allowlist, the predicates the indexing listener applies. It does nothing while `ai.features.embeddings.enabled` is off. `--if-idle` skips the run while embeddings jobs are still queued: a record keeps lacking its embedding until its job has run, so a backlog would otherwise be dispatched twice. The AI module schedules `ai:embeddings:repair --all --if-idle` hourly, one at a time and on one server: it brings back the records an outage degraded to keyword-only.
- Either way, regeneration dispatches `GenerateEmbeddingsJob` per record with `locale = null` (or runs it inline with `--sync`), which performs a full per-locale regenerate — all locales, stamped with the active `model_key` — through the finalize flow. The command itself does not stamp `model_key`.
- Queued runs are paced by the `embeddings` rate limiter (`EMBEDDINGS_QUEUE_RATE_PER_MINUTE`, default 10 jobs per minute): the jobs wait for their slot. A `--sync` run is not throttled, because a sync queue cannot release a job back, so the limiter would drop it silently. A record whose embedding fails under `--sync` is reported, the others still run, and the command exits with failure.
- Preflight on the embeddings server of the active profile, before scanning, checks that abort the command with failure **before it dispatches anything**. The server must embed: a `POST /v1/embeddings` with a probe text (`model`, `input`, the bearer token when configured) must answer with a vector of the active profile's dimensions (and of norm 1 when the profile declares `normalize`), so a server that is up but returns 500 on `/v1/embeddings` stops the run instead of losing every job. And it must run the model of the active profile, because embeddings of another model stored under the profile's `model_key` look right, are invisible to `--stale` and quietly degrade the semantic search: the model the probe answer names is authoritative (a multi-model server answers for the model the request asked for), `GET /info` of a TEI server, when it answers, must agree, and names are compared by their last path segment, without case, so `sentence-transformers/all-MiniLM-L6-v2` is `all-MiniLM-L6-v2`. A server that names no model cannot be checked: a warning, and the run goes on. An unavailable `/info` is not a problem; the probe is what gates. The embeddings provider applies the same comparison to every `/v1/embeddings` answer that names its model (an `EmbeddingsException`, so the job fails visibly), not only in the repair.
- Repair does not re-embed a record whose embedding context header changed, because it never compares content hashes; save the record again, reindex it, or switch the model (see *Chunking and context header* above).
- Requires `features.embeddings.enabled` on (a vector profile in force) and a searchable, embeddable model (non-empty `$embed`). With the feature off the command does nothing, except while a model switch pins its target profile.

---

## 6. Query embedding cache and the documentation search route

### Query embedding cache

`EmbeddingService::embedText()` (the query side: Core search through `SearchEmbedder`, documentation retrieval) goes through `QueryEmbeddingCache`, so the parallel requests of the command palette embed the same text once. Document embeddings (`embedDocument`, `embedDocumentsBatch`) are never cached, and neither is a service built with an injected provider factory.

- Key: `ai:query-embedding:` plus the sha256 of the active profile (key, provider, service model, dimensions, query prefix) and the text with whitespace collapsed to single spaces. Spacing shares a key, case does not. A model switch changes the key, so no stale vector is read.
- Partition: the key includes the signed-in user (`auth()->id()`), or a fixed shared partition when there is none (CLI, jobs), so one user cannot tell by timing whether another searched the same text. The parallel requests of one user's palette still share an entry.
- Stored: the vector only, for 300 seconds. The text is never stored. An empty or non-numeric vector is not stored.
- Lock: the first caller takes `Cache::lock(key:lock, 30)`; the others wait up to 5 seconds (`Lock::block()`), then read the stored vector. A caller re-reads the cache after taking the lock.
- Failure: a cache or lock error, or a wait that times out, computes the vector uncached. The cache is an optimization and never fails a search.

### Documentation search route

`GET` or `POST /app/crud/search/{module}/documentation` (`q` in the query string, or in the JSON or form body of a POST) returns passages of the end-user documentation for the command palette. Retrieval only: no language model is called, so the relevance judge (below) does not run here. It is a `/app` route (session), not exposed under `/api/v1`.

- Gate, in this order: the `auth` middleware (an unauthenticated call is refused there, before the limiter and the controller; the controller's own 401 is a backstop), not a guest (403), `AssistantCapabilities::help()` i.e. `features.faq.enabled` (403 `{"code":"FEATURE_DISABLED"}`), then the module. The chat switch `features.chat.enabled` and the chat provider do not gate it.
- Module scope: `{module}` is the documentation scope, resolved through `AssistantScopeResolver` as the assistant does. A module that is unknown, disabled or not shaped `[a-z][a-z0-9_]{0,63}` answers 404 (the route takes any segment and the controller decides, so a malformed one never reaches Core as an entity).
- `q`: trimmed, 3 to 200 characters, else 422. Validation runs after the gate and the module check, so a refused caller computes no embedding.
- Access: each user gets only the passages their own tenant, locale and permissions allow (the locale is the user's own, or English when the guide has no translation: `docs/rag/MODULE.md`, *Language of a user document*; `AssistantAccessContextFactory::forDocumentationSearch`, no conversation). Two users never share a cached vector or results.
- Response: the standard envelope, `data` a list of `{kind, label, reference, excerpt, heading_breadcrumb?, module?, section?}`; `kind` is `documentation`, `excerpt` is cut at 300 characters, `reference` is the opaque key of the document (below) and `section` the position of the passage in it. A passage indexed before the key existed has the `label` as its `reference` and no `section`, until the next full reindex. A retrieval failure (embedding provider or index down) answers 503.
- Rate limit: 60 requests per minute per signed-in user, limiter `documentation-search`, key `ai.features.faq.search.rate_per_minute`; 429 beyond. The limiter is route middleware that runs after `auth` and before the controller, so every authenticated call counts whatever its outcome (403, `FEATURE_DISABLED`, 404, 422, 503 or 200).
- Reserved name: `documentation` is a reserved entity name for GET and POST. The route answers both methods, like Core's `search/{module}/{entity?}`, and is registered ahead of it, so an entity called `documentation` is unreachable through search.

### Documentation read route

`GET /app/crud/detail/{module}/documentation?reference={key}[&section={n}]` returns the text of one documentation document, or of the section a search found, so a client can read it in full. Retrieval only, no language model, a `/app` route (session) and not exposed under `/api/v1`. Registered before Core's generic `detail/{module}/{entity}`; `documentation` is reserved for it as for the search.

- **The key.** Every chunk of the user index carries `document_key` and `section`, written at indexing by `DocumentationMetadata::markPositions()` for any splitter: the key is `d_` and 32 lowercase hex characters, a hash of `module`, `locale` and `canonical_source`, so the path never leaves the server and the same file in two locales is two documents. `section` counts the chunks of the document from 0. The key and the section reach a search item and an assistant citation as `reference` and `section`; the citation also carries `kind` (`documentation` or `content`).
- Gate, in the order of the search: `auth`, not a guest (403), `features.faq.enabled` (403 `FEATURE_DISABLED`), then the module (404). Then the input: `reference` required (at most 200 characters) and `section` an integer from 0, else 422.
- Access: the index is queried with the filter of the search (`DocumentationRetrievalContext::elasticsearchFilter()`: audience, locale, classification, permissions, tenant, module scope) and a term on `metadata.document_key`, and the chunks go through the same safe projection. The source file is never read. A document the person cannot retrieve, one of another module, locale or tenant, one that does not exist, a `reference` that is not a document key (for example the label of an item indexed before the key) and a document indexed before the key existed all answer the same 404, so the route does not tell that a document exists.
- Response: `data` is `{reference, label, module?, total, from, sections}`; `sections` is a list of `{section, heading_breadcrumb?, content}` in order, the `content` being the text as stored without the `> Section:` line of the splitter. With `section` the read returns that section and one neighbour on each side (fewer at the ends); without it every section, capped at 200 (`ElasticsearchRagVectorStore::MAX_READ_SECTIONS`). `total` is the section count of the whole document and `from` the position of the first section returned. A retrieval failure answers 503.
- Rate limit: 120 requests per minute per signed-in user, limiter `documentation-read`, key `ai.features.faq.read.rate_per_minute` (config only), apart from the search limiter: a read costs an index query and no embedding.
- Mapping: `indexMappings()` declares `metadata.document_key` as `keyword` and `metadata.section` as `integer`. An index created before that maps them dynamically on the first write (`long` and analysed `text`); the key format (lowercase `d_<hex>`) stays one token, so the term filter matches on both. The mapping changes on the next `ai:create-rag-index --force` or model switch; no recreate is needed for the read to work.

---

## 7. Relevance judge, similarity floor and embedding checks

**Relevance judge.** An optional stage of the in-app assistant between the retrieval of the user documentation and the answer (`InAppAssistanceService::respond()`, through `RelevanceJudgeStage`). It is off by default (setting `features.rag.judge.enabled`). A model (setting `features.rag.judge.model`) reads the title, the date and the first `features.rag.judge.excerpt_chars` characters of each candidate and returns the relevant ones plus an optional next query. Rounds after the first retrieve again with that query, under the same access and scope; the stage stops after `features.rag.judge.max_rounds` rounds, when `features.rag.judge.min_sources` documents are kept, when no next query is proposed or when a round brings nothing new. A document is judged once. If a judge call fails or times out (`ai.features.rag.judge.timeout`, 10 seconds) or nothing is kept, the unjudged candidates of the first retrieval are used. The command palette route above, `ai:help` (`DocumentationAgent`) and the search of application content are not judged. Each judged answer adds `judge_*` fields to the query log: recreate its index with `ai:create-rag-query-index --force` before enabling the judge (see `rag/query-analytics-privacy-review.md`). Compare on and off with `test:ai:evaluate-documentation --index=user` before enabling it; a model smaller than a mid-size instruction-tuned one usually makes judging worse.

**Similarity floor.** A profile of `ai.features.embeddings.models` may carry `min_similarity` (0 to 1), carried by Core's `VectorProfile` and applied by the engines in the vector query, on the scale of the profile's similarity function and not the engine score. `test:ai:tune-retrieval` prints a recommended floor measured on the vector hits of the dataset and never writes it. Profile keys, scale and engine behaviour: [rag/MODULE.md](rag/MODULE.md), section *Embedding model and model switch*.

**Embedding checks.** `ai:embeddings:probe <profile> --reference=save|compare` guards against the same model name producing different vectors on another server, runtime or precision (`ai.features.embeddings.drift_floor`); `--cross-language` reports the cosine of one sentence in two languages; a profile's `languages` produce a warning, never an error, when the installation enables locales the model does not declare.

---

## Class reference

| Component | Path |
|-----------|------|
| Indexing listener | `app/Listeners/HandleModelIndexingListener.php` |
| Translation listener | `app/Listeners/HandleModelTranslationListener.php` |
| Embeddings job | `app/Jobs/GenerateEmbeddingsJob.php` |
| Translation job | `app/Jobs/TranslateModelJob.php` |
| Repair command | `app/Console/RepairMissingEmbeddingsCommand.php` |
| Probe, drift reference, language check | `app/Console/EmbeddingsProbeCommand.php`, `app/Ai/Embeddings/EmbeddingDriftReference.php`, `EmbeddingLanguageCheck.php` |
| Chunking and context header | `app/Services/EmbeddingService.php` (`chunksFor()`), `app/Services/ModelEmbeddingSynchronizer.php` |
| Relevance judge | `app/Ai/Rag/Judge/RelevanceJudgeStage.php`, `RelevanceJudge.php`, `JudgeVerdict.php` |
| Finalize listener (Core) | `Modules/Core/app/Listeners/FinalizeModelIndexingListener.php` |
| Event registration | `app/Providers/EventServiceProvider.php` |
| Query embedding cache | `app/Ai/Embeddings/QueryEmbeddingCache.php` |
| Documentation search route | `app/Http/Controllers/DocumentationSearchController.php`, `app/Http/Requests/DocumentationSearchRequest.php` |
| Documentation search service | `app/Services/Documentation/Search/DocumentationSearch.php`, `DocumentationPassage.php` |
| Documentation read route and service | `app/Http/Controllers/DocumentationSearchController.php` (`read`), `app/Http/Requests/DocumentationReadRequest.php`, `app/Services/Documentation/Search/DocumentationReader.php`, `DocumentationRead.php`, `DocumentationSection.php`; the read of the index in `ElasticsearchRagVectorStore::chunksOfDocument()` and `InAppDocumentationRetrieval::readDocument()` |
