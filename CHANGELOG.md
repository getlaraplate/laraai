# Changelog

All notable changes to this project will be documented in this file.

## [5.0.0] - 2026-12-26

### 🐛 Bug Fixes

- *(ai)* Describe the feature module allowlist by the resolved module
- *(ai)* Find documentation and the AI vendor in the vendor layout
- *(ai)* Declare laravel/prompts, which its commands import (bootstrap Task 13, final review)

### 💼 Other

- *(ai)* Declare dependencies and the library type
- *(ai)* Declare the packages AI uses directly
- Require the new majors of the Laraplate modules

### 🚜 Refactor

- *(core)* Derive module classes through the namespace resolver
- [**breaking**] Move the module namespace to Laraplate\AI

### 📚 Documentation

- *(ai)* Drop the module installer instructions
- *(ai)* Document installing into an application
- Say the install enables the module in the modules table too (bootstrap global review, DOCS-I7)

### 🧪 Testing

- *(ai)* Derive the native modules of the path test from Core's suggest (bootstrap Task 4, follow-up)

## [4.0.1] - 2026-12-14

### 🧪 Testing

- *(ai)* Drop the media content_hash backfill test

## [4.0.0] - 2026-12-10

### 🐛 Bug Fixes

- *(ai)* Bound TranslateModelJob by time so throttled releases do not exhaust it
- *(ai)* Run the embeddings no-op check on the first attempt only
- *(ai)* Carry export links in reply metadata and stream, prove lock release paths
- *(ai)* Count JSON-only legacy siblings in the media analysis refcount
- *(ai)* Stable message paging and doc for the detail without messages
- *(ai)* Finish the embedding switch with unembeddable records, bounded stale scan, per-locale verify, capped rounds and a recoverable retired-vector delete
- *(ai)* Decide translated models by trait, compute a missing round cap and refuse prune --retired during a switch
- *(ai)* Cache only positive vector availability, size cap uses recorded size, keep existing analysis rows
- *(ai)* Bound the retired embeddings delete by an id ceiling, type the agent stream closure, document breaking assistant API changes

### ⚡ Performance

- *(ai)* Skip the embeddings limiter for no-op jobs and size retryUntil from the backlog
- *(ai)* Throttle and lock assistant turns, start the suggestion cooldown first, export by reference
- *(ai)* Look up media by the content_hash column instead of the JSON path
- *(ai)* Serve the conversation detail without its messages
- *(ai)* Count embedding switch progress with SQL aggregates and delete old vectors in chunks
- *(ai)* Cap media analysis size, batch translations per locale, stream translate-missing, cache vector availability

### 🧪 Testing

- *(ai)* Make the export flow test deterministic and assert the generator failure

## [3.6.0] - 2026-12-09

### 🚀 Features

- *(assistant)* Plan an analysis by perspectives
- *(assistant)* Retrieve the contents of each perspective
- *(assistant)* Write the analysis answer with sections and coverage
- *(assistant)* Answer by perspectives in analysis mode
- *(assistant)* Evaluate and document the perspective analysis

### 🐛 Bug Fixes

- *(assistant)* Record the unanchored degradation of every perspective
- *(assistant)* Fall back from a failed analysis and number its citations as cited
- *(assistant)* Write the analysis as sentences with structured sources
- *(assistant)* Skip coverage entities a perspective query already names
- *(assistant)* Give the analysis the conversation and a standalone question
- *(assistant)* Keep the cited sentence of every analysis text when shortening
- *(assistant)* Bound the standalone question of the analysis plan
- *(assistant)* Choose the analysis source from earlier questions on a follow-up
- *(assistant)* Match coverage entities to the queries as whole words

### 🚜 Refactor

- *(assistant)* Send a message through one respond call

### 📚 Documentation

- *(assistant)* Describe citation ranges as left in the analysis text

## [3.5.0] - 2026-12-03

### 🚀 Features

- *(search)* Let the intent parser propose query variants
- *(search)* Anchor query variants on the cross-encoder

### 🐛 Bug Fixes

- *(db2)* Portable raw SQL in the missing translations command
- *(search)* Read the intent variants without a redundant null coalesce
- *(models)* Declare is_deleted on AssistantTurn

### 🧪 Testing

- *(db2)* Tag the Db2 group

## [3.4.1] - 2026-11-30

### 🚀 Features

- *(ai)* No automatic translation for a revert (D36)

### 🐛 Bug Fixes

- *(ai)* Fold the write proposal columns into its create migration

### 📚 Documentation

- *(ai)* A revert is never translated

## [3.4.0] - 2026-11-27

### 🚀 Features

- *(ai)* Assistant turns on Neuron workflows: cached instructions, shared RAG pipeline, durable runs with native write approval, tool search, documentation search tool, live evaluation
- *(ai)* Conversation memory, the recent turns of a conversation as data in the authorized context

### 🎨 Styling

- *(ai)* Pint and PHPStan on the Neuron workflow changes

### 🧪 Testing

- *(ai)* The authorized context assertion reads the context, not the rule that names it

## [3.3.0] - 2026-11-25

### 🚀 Features

- *(ai)* The user documentation falls back to English and a translation wins over it

### 🐛 Bug Fixes

- *(phpstan)* Clear AI's backlog, fix two runtime bugs it was hiding
- *(phpstan)* Ask the translation contract instead of the trait
- *(phpstan)* Take searchable models by Core's contract

### 📚 Documentation

- *(ai)* The English fallback of the user documentation
- *(models)* Every model declares its columns as @property tags
- *(models)* Declare the json and array columns too

### 🎨 Styling

- *(ai)* Declare the types pest type-coverage was missing

### 🧪 Testing

- *(chat)* Point the chat tests at the routes the module registers

## [3.2.0] - 2026-11-18

### 🚀 Features

- Send a request id to the self-hosted AI services
- Warn when the embedding service speaks an unknown API version
- *(assistant)* Summarize runs on the aggregate engine
- *(assistant)* Show_widget tool, widget objects collector and policy capability
- *(ai)* The in-app assistant has its own switch, apart from the documentation
- *(ai)* Cache query embeddings with a lock so parallel searches embed once
- *(ai)* Access context for a documentation search without a conversation
- *(ai)* Documentation search service returning citation-shaped passages
- *(ai)* Documentation search route for the command palette
- *(ai)* Documentation search also answers POST; query embedding cache keyed by user
- Declare the AI servers in configuration
- Add the OpenAI-compatible embeddings provider
- Identify the embedding server without a health convention
- Rerank through the tei and cohere dialects
- Transcribe through the OpenAI audio API
- Add ai:servers:check
- *(ai)* A machine translation is one revision of its own (D28)
- *(ai)* Search orchestration switch and timeout are settings
- *(ai)* AI answers the vector profile
- *(ai)* The LLM intent parser can supply a date interval
- *(ai)* Optional relevance judge
- *(ai)* Embedding drift reference in the probe
- *(ai)* Profiles declare their languages
- *(ai)* Profiles carry an optional similarity floor
- *(ai)* Chunk context header for application content
- *(ai)* Reuse the description of near-duplicate images
- *(ai)* Tokens per role in analytics and a data egress indicator
- *(ai)* Scout:rebuild refuses to run during an embedding switch
- *(assistant)* Emit widget objects in messages, stream and capabilities
- *(assistant)* Graph widget objects
- *(ai)* Documentation chunks carry their position and an opaque document key
- *(ai)* Documentation and content citations carry their kind and an opaque reference
- *(ai)* Read the chunks of a documentation document under the access rules of the search
- *(ai)* GET /app/crud/detail/{module}/documentation reads a documentation passage or document
- *(rag)* Ai:index-rag-docs shows a progress bar with the file being indexed
- *(rag)* Diff indexing, a safe full rebuild, and a documentation help that needs no model
- *(rag)* One source line per file in ai:help, and ai:index-rag-docs --diff --dry-run
- *(ai)* Derive the documentation requirements a set of permissions satisfies
- *(ai)* Documentation requirements are short-form patterns and mean any of them
- *(ai)* Find documentation requirements that match no permission
- *(ai)* Warn about documentation requirements that match no permission

### 🐛 Bug Fixes

- Harden the self-hosted AI client failure paths
- Close the review minors of the self-hosted AI clients
- *(assistant)* Summarize reports unexpected failures, ranks top groups and names refusals as the tool does
- *(assistant)* Summarize keeps the message of a refused permission
- *(assistant)* Show_widget validates its filters with the rules of the route
- *(ai)* Query embedding cache falls back on a failing re-read and stores only valid vectors
- *(ai)* Plain-text excerpts, uncached invalid-UTF-8 queries, uncached verify smoke embed
- *(ai)* The assistant receives the heading breadcrumb of documentation passages
- Keyed reranker /info, configured gate of openai_compatible, no error body in failures
- *(ai)* A negative search timeout reads as no limit
- *(ai)* Skip bodyless documentation files and give test documents content
- *(ai)* Keep setting descriptions within the core_settings column
- *(assistant)* Show_widget refuses a filter node whose filters are not a list
- *(assistant)* Build show_widget only for a person who may summarize and a type it shows
- *(assistant)* Offer exactly the widget types of the run and store the graph limits
- *(assistant)* Refuse a relation filter node in show_widget
- *(assistant)* Summarize answers a refused scope node as show_widget does
- *(ai)* Read and write Scout wheres through the public API and ScoutWheres
- *(ai)* Name not like among the filter operators of the CRUD tool
- *(ai)* The help without a model shows the first passages whole
- *(rag)* The index is created with its own mapping, and one that maps the source name as text is refused
- *(ai)* The help without a model shows every passage whole, in the order of the page
- The minors of the AI review (non-JSON answer, server inheritance, probe, repair guard, rerank info cache and 424)

### 🚜 Refactor

- Rename the self-hosted embeddings provider to openai_compatible
- *(ai)* The switch writes AI settings only
- *(ai)* Follow the offersVectorSearch rename in the recording engine stub

### 📚 Documentation

- Align the self-hosted service guides with the hardened services
- Mark the self-hosted services as experimental
- Point the links to the getlaraplate organization
- Fix a typo in the work in progress notice
- Use the Laraplate brand logo in the README
- Trace self-hosted AI service calls by request id
- *(ai)* Query embedding cache and the documentation search route
- *(ai)* The documentation search limiter counts every authenticated call
- Document the standard servers
- *(ai)* A machine translation is one revision of its own
- *(ai)* Draw the architecture and flow diagrams in Mermaid
- *(servers)* Install TEI with Docker, say that a source build needs a recent oneMKL
- *(servers)* Add the TEI reranker container and the nginx prefixes
- *(ai)* Vector search is owned by the AI module
- *(ai)* Retrieval improvements
- *(ai)* The index check command is scout:check-index
- *(ai)* Scout:rebuild during a switch
- *(assistant)* Document the widget tool and the aggregate-backed summarize
- *(assistant)* The application computes the figures, the assistant writes the title
- *(assistant)* Document the graph widget object
- *(assistant)* The widget types of the run and the limits of a graph object
- *(assistant)* Rankings of mixed-currency amounts and features.objects without enabled
- *(assistant)* Order the filter checks of the widget tool as the code runs them
- *(ai)* The documentation read route, the document key and the citation shape
- Require Laravel 13
- *(ai)* The permission patterns of documentation front matter
- *(ai)* Front matter for the user documentation index
- Infinity verified by a run, with what it showed

### 🧪 Testing

- Check the self-hosted AI clients against the service contracts
- *(ai)* The switch harness provider answers the verify smoke embed
- Check the AI clients against the OpenAPI documents of TEI, Infinity and speaches
- Drop the narrow env example check, the guard test of the application covers it
- *(ai)* The helper-roots index test asserts its source, not a batch cap
- *(assistant)* Stored widget requests round-trip through the routes
- *(ai)* Documentation reads before and after a full reindex
- *(ai)* The content citation of an answer carries its kind
- *(ai)* The two indexDocuments tests probe a fake, not the real service
- *(ai)* The hosted-provider repair test picks its profile through serving_model

### ⚙️ Miscellaneous Tasks

- Point repository links to the getlaraplate organization
- Rename the Composer package to the getlaraplate vendor
- Align the package description with the repository description
- Align the module description with the repository description
- Call the organization CLA workflow
- Rename the repository and package from laraplate-<module> to lara<module>
- *(seeders)* Report each seeding step with one summary line
- *(embeddings)* Ship one embedding profile, drop the MiniLM profile and its server
- Prefix evaluation and tuning commands with test:
- Drop the license-compliance-checker repository
- *(deps)* Require Laravel 13

## [3.1.0] - 2026-10-19

### 🚀 Features

- *(ai)* OPENAI_BASE_URL points the OpenAI provider at an OpenAI-compatible server

## [3.0.0] - 2026-10-19

### 🚀 Features

- *(ai)* Ai:tune-retrieval grid-searches fusion parameters against the application content evaluation
- *(ai)* Ai:tune-retrieval guards against overfitting its dataset
- *(ai)* Ai:tune-retrieval declares no winner for a gain within the noise
- *(ai)* The embeddings repair is scheduled, checks the model and jobs fail visibly
- *(ai)* Private evaluation datasets, cases run in their locale, reports record their context
- *(ai)* Report whether the reranker ran, and fail instead of faking scores
- *(ai)* The cross-encoder client posts to {url}/score, with the service key and no built-in address
- *(ai)* The evaluation reports say which reranker model they measured
- *(ai)* Embedding profiles declare their dimensions and can be overridden for one call
- *(ai)* Measure a profile's vector length with a probe, and expose it as ai:embeddings:probe
- *(ai)* Embed with an explicit profile, and refuse to store a vector of the wrong length
- *(ai)* The embedding model is a setting, with a managed active profile and switch state
- *(ai)* Preview what an embedding model switch costs
- *(ai)* Ai:embeddings:switch starts a guarded switch after a preflight
- *(ai)* Changing the embedding model asks for confirmation and starts a guarded switch
- *(ai)* Ai:embeddings:switch re-embeds, rebuilds the indexes, verifies and activates the new model
- *(search)* PostgreSQL stores vectors of any length, with one partial index per embedding profile
- *(ai)* Embedding switch writes index documents in chunk jobs
- *(ai)* Embedding switch writes the RAG documentation in chunk jobs
- *(ai)* The page a client reports becomes the assistant's application context only through one resolver
- *(ai)* GET /app/ai/capabilities tells a client what the in-app assistant offers
- *(ai)* The assistant proposes interface changes the user confirms, and never reports one as applied
- *(ai)* What the assistant stores goes with its owner: bounded suggestion context, retention, purge on user and conversation deletion
- *(ai)* Automatic conversation title as a Neuron structured output, and the streaming agent endpoint
- *(ai)* Trailing-wildcard tool names in assistant policy sets
- *(ai)* Governed_writes policy capability for the in-app profile
- *(ai)* Crud write offer fail-closed, no model votes, per-turn write budget
- *(ai)* Assistant writes are proposed and applied only on the person's confirmation
- *(ai)* The assistant reports proposed writes as such
- *(ai)* State the acting user and what the assistant may do for them
- *(ai)* Confine the assistant to the application and harden against injection
- *(ai)* Audit assistant writes
- *(ai)* Guard the graph tool results too, and log what is withheld
- *(ai)* Text generation, vector store, policy version and moderation queue are settings
- *(ai)* Normalize documentation chunk metadata and stop on an unknown audience
- *(ai)* Add RAG query analytics index and settings
- *(ai)* Add RAG query analytics writer
- *(ai)* Log answered RAG queries off the hot path
- *(ai)* Retention and erasure for RAG query analytics
- *(ai)* Mark the parts of a conversation for related-record authorization
- *(ai)* Overlay search through one strategy resolver
- *(ai)* Deep search allows two retries
- *(ai)* Note llm_unavailable when the planner or intent parser falls back
- *(ai)* Media analysis panel strings from the ai lang file
- *(ai)* Schema tool properties cast leniently (Neuron 4)

### 🐛 Bug Fixes

- *(ai)* Moderation votes as the seeded system user
- *(ai)* Documentation reindex batches never split a source
- *(ai)* Ai:embeddings:repair reaches hidden rows and reports --sync failures
- *(ai)* Keep moderation votes coherent with the required quorum
- *(ai)* Act as the moderation system user without logging in and out
- *(ai)* Fail closed when the prompt injection check cannot give a verdict
- *(ai)* Retry a failed vision analysis instead of storing it empty
- *(ai)* Run DocumentationAgent's parent constructor
- *(ai)* Keep a queue worker's job timeout instead of refusing the content deadline
- *(ai)* Measure the suggestion cooldown from the last suggestion forward
- *(ai)* Read search.reranker.enabled without a default of its own
- *(ai)* The cross-encoder client gives up connecting after 2 seconds
- *(ai)* Keep the repair probe's original failure messages and tidy the probe tests
- *(ai)* Repair --stale selects records with no row of the active key, so it converges
- *(ai)* The vector guard answers no_vectors when no active embedding profile resolves
- *(ai)* Report a refused confirmed switch, roll back an unqueued start, bound the preview probe
- *(ai)* Record a switch failure only under the start lock, flush the suspension after commit
- *(ai)* The switch empties equal-dimension indexes, refreshes documents before verifying, and counts only fresh target rows
- *(search)* A failing index drop no longer fails an embedding switch activation
- *(ai)* Embedding switch fix wave: own queue, resume re-embeds, profile model per provider, abandon checks the service
- *(ai)* Embedding switch review fixes for the chunked index phases
- *(ai)* Read the stored serving model as a full Setting row
- *(ai)* Embeddings dimensions, one file for the documentation vector store, dead keys and stubs removed
- *(ai)* Documentation answers cite the documents they used and apply the retrieval that is evaluated
- *(ai)* Documentation chunks are embedded as passages, through one embeddings decorator
- *(ai)* A tool that fails or runs too often does not refuse the whole turn
- *(ai)* Derive the write proposal transactions from the model connection
- *(ai)* Read the default locale through LocaleContext
- *(ai)* Keep the 60-second request timeout on Neuron 4 providers
- *(ai)* Every agent runs with its own workflow id (Neuron 4)
- *(ai)* Structured outputs keep tolerating the sections a model leaves out (Neuron 4)
- *(ai)* Static analysis follows the Neuron 4 types
- *(ai)* A partial vision analysis is stored, as on Neuron 3
- *(ai)* The review's minor findings

### 💼 Other

- Own AI runtime setting definition tests

Moved from Core so Core tests no longer depend on AI.

Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>
Claude-Session: https://claude.ai/code/session_016bQ9UWLJjnRQA6sGEYNGPL

### 🚜 Refactor

- *(ai)* Name the cross-encoder settings like sentence_transformers
- *(ai)* The serving embedding model is Core's search.vector.model; drop features.embeddings.active
- *(ai)* One copy of the evaluation statistics, the dataset reader and the report writer
- *(ai)* The model's JSON goes through Neuron's structured output
- *(ai)* Agents are built in one place and the tests use Neuron's fakes
- *(ai)* Remove the unfed ActionRequest approval path
- *(ai)* One gate for embeddings and one for translation
- *(ai)* Remove the duplicated message route, the methods only tests call and IntelligentSearchAction
- *(ai)* Remove UnknownToolException, unused since the global tool registry went
- *(ai)* Remove the guardrails path that nothing called
- *(ai)* Tools are built as a CallbackTool class (Neuron 4)
- *(ai)* Tool errors and fake tool calls use Neuron 4's ToolCall
- *(ai)* The Elasticsearch RAG store implements the Neuron 4 search contract
- *(ai)* Documents are read and written through Neuron 4 accessors
- *(ai)* Instructions are system messages (Neuron 4)

### 📚 Documentation

- *(ai)* The SAO evaluation gate moved to the application tests
- *(ai)* The CMS evaluation gate moved to the application tests
- *(ai)* The evaluation locale is the language the results are requested in
- *(ai)* The sentencetransformer service reranks with a default model
- Embedding profiles, the model switch and its commands; drop the removed embedding env vars
- *(ai)* The adaptive assistance contract, what the assistant stores, and the stream endpoint
- *(ai)* The shared evaluation code and the report writer are documented
- *(ai)* Governed assistant writes
- *(ai)* Remove the documentation of the chat path that is gone
- *(ai)* AI_SEARCH_ORCHESTRATION_ENABLED stays an env variable (read at boot)
- *(ai)* Record the measured RAG retrieval decision (vector-only; hybrid, reranking and graph deferred)
- *(ai)* Privacy review of the RAG query analytics log
- *(ai)* Document RAG query analytics
- *(ai)* Search is overlaid through one strategy resolver
- Verbatim AGPL-3.0 licence text, copyright in the README
- *(ai)* Neuron 4 in the glossaries; the structured output required rule

### 🧪 Testing

- *(ai)* Moderation analysis verdicts, retry and the AI-then-human rejection
- *(ai)* Comment source translation test follows the factory's default body
- *(ai)* Own media analysis fixtures by a Core model, not CMS content
- *(ai)* Cover translation triggers and sources without CMS comments
- *(ai)* Moderate a stub model through Core's approval flow, not CMS comments
- *(ai)* Expect a malformed Lakera response to be rejected
- *(ai)* Evaluation cases for assistant proposals, with proposal and pending-report metrics
- *(ai)* Restore the translation stub that HasTranslations finds by naming convention
- *(ai)* One construction of the in-app service for the assistant tests
- *(ai)* The detail tool fetches a record for a permitted user and refuses the rest
- *(ai)* The CRUD list tool refuses an ACL-only scope filter (scope filters task 4 review)
- *(ai)* The recording HTTP client follows the Neuron 4 contract
- *(ai)* A tool called without a required argument gets Neuron's error output
- *(ai)* Drop the reflection on the removed workflow executor
- *(ai)* Fakes and provider calls follow Neuron 4
- *(ai)* ChatService instructions are read as a system message

### ⚙️ Miscellaneous Tasks

- *(ai)* Module priority 10, first tier after Core
- *(ai)* Update command descriptions to include module reference
- *(ai)* Update TuneRetrievalCommand description to include module reference
- *(ai)* Require AWS SDK and Google auth for Bedrock and Vertex providers
- *(ai)* Remove the unused nwidart module scaffold
- *(ai)* Require neuron-ai 4.1

## [2.20.0] - 2026-09-29

### 🚀 Features

- *(ai)* Make Sentence Transformers timeout and batch size configurable
- *(models)* Add IDE helper mixins to ActionRequest, ContextualSuggestion, Conversation, ConversationSummary, and Message models
- *(ai)* Evaluate the developer documentation index
- *(ai)* Send the active embedding model per request (multi-model service)
- *(ai)* Add a min-similarity floor so documentation retrieval can abstain
- *(ai)* Adaptive batching for the Sentence Transformers embedding calls
- *(ai)* Batch model embedding calls across models in one request
- *(ai)* Batch-embed the bulk indexing chunk in one pass
- *(ai)* Single-locale re-embeds join a deferred indexing run
- *(ai)* CRUD tools report writes sent for approval
- *(ai)* Per-feature model choice with defaults in code
- *(ai)* List the models of OpenAI, Anthropic, Mistral and Ollama
- *(ai)* Build per-feature model choices from the configured providers
- *(ai)* Seed model settings and refresh their choices from the providers
- *(ai)* Every chat-family feature uses its own model setting
- *(ai)* Media analysis reads its settings; seeded master switch; whisper_local becomes whisper
- *(ai)* Translation picks DeepL or an AI model, with no fallback; failures retry
- *(ai)* Embed an identical text once and reuse its vectors per model (M15)
- *(ai)* Reindex the media owner once its analysis completes (media M9, M14)
- *(docs)* Update README with PHP version badge and adjust logo size
- *(ai)* Refcount the shared media analysis by content hash (M19)
- *(filament)* AI media analysis panel + re-analyze action (media analysis Task 13d, M22)

### 🐛 Bug Fixes

- *(docs)* Restore the test seam Pint's protected_to_private removed
- *(ai)* Apply the e5 query prefix in documentation retrieval
- *(rag)* A validator that could not reject, and two mixed values cast blind
- *(ai)* Do not announce completion on the bulk embedding path
- *(ai)* Implement embedDocumentsBatch on the documentation test stub
- *(ai)* Mock embedDocumentsBatch in RepairEmbeddingsTest
- *(ai)* An unset Ollama URL means Ollama is not configured
- *(ai)* Review fixes for model selection and translation

### 💼 Other

- Add media-analysis config, model registry and master-switch gate

Task 1 of the media AI analysis plan (M18, M21): a features.media_analysis config
block mirroring embeddings (runtime master switch default + per-capability model
registry), MediaAnalysisModelProfile/MediaAnalysisModelRegistry resolving the
active vision/transcription profile, and MediaAnalysisGate reading the runtime
Settings row media_analysis.enabled with config fallback plus the per-module
FeatureModuleGate. Unit + feature tests (7).

Co-Authored-By: Claude Opus 4.8 <noreply@anthropic.com>
- Add AI-owned media analysis table keyed by content hash

Task 3 of the media AI analysis plan (M3b, M15): the ai_media_analyses table and
MediaAnalysis model, keyed uniquely by content_hash so duplicated media share one
analysis row (entities/idea/intent/ocr/transcript, analysis bag, provenance,
status, model version). Soft deletes are forced off on this model (not the
dynamic per-model setting) because a soft-deleted row would keep the unique index
occupied; refcount cleanup purges outright. Factory with pending/failed states.
Feature tests (5).

Co-Authored-By: Claude Opus 4.8 <noreply@anthropic.com>
- Wire media analysis into the indexing pipeline (M6, M11, M12, M14)

Task 6. HandleMediaAnalysisListener intercepts ModelRequiresIndexing for a
claimed Media when the master switch allows: registers the media_analysis pre
-processing step, dispatches AnalyzeMediaJob, and marks the event handled so
Core's fallback stands down and finalize indexes once analysis completes; off/
draft/non-media are no-ops so the deterministic fallback indexes (M12).
HandleModelIndexingListener now skips Media so the generic embeddings path does
not race the media pipeline. AnalyzeMediaJob is a skeleton emitting the pre
-processing completion (Task 7 fills the analysis + embeddings chaining). Tests.

Co-Authored-By: Claude Opus 4.8 <noreply@anthropic.com>
- Implement AnalyzeMediaJob and media search contribution (M6, M11, M15, M20, M21)

Task 7. AnalyzeMediaJob analyzes a claimed media behind the MediaVisionAnalyzer /
MediaTranscriber contracts (neuron-ai vision default, null transcriber until
Task 8), keyed by content_hash with lookup-before-work reuse; per-mime handling
for image/audio/video/pdf; writes the AI-owned MediaAnalysis row with provenance,
fills empty Core custom_properties (M3c), chains GenerateEmbeddingsJob after the
analysis persists (M11), and emits/degrades the pre-processing completion (M12).
MediaAnalysisSearchContributor surfaces the analysis (idea/intent/entities +
transcript/OCR) into the media document and vector via Core's contributor seam,
looked up by content_hash. Contracts, DTO, registry bindings, and fakes; feature
tests.

Co-Authored-By: Claude Opus 4.8 <noreply@anthropic.com>
- Add self-hosted Whisper transcription backend (M21, Task 8)

WhisperTranscriber posts the media file to a self-hosted Whisper service
(ai.providers.whisper.url/api_key/timeout), bound over the null default; a no-op
when unconfigured or on error so media still index without a transcript (M12).
The standalone service (faster-whisper + FastAPI + Docker) lives at the stack
root whisper-service/. Http::fake feature tests.

Co-Authored-By: Claude Opus 4.8 <noreply@anthropic.com>
- Document the self-hosted Whisper service instead of vendoring it

Per operator preference (mirrors sentence-transformers): no service code in the
repo. Modules/AI/docs/WHISPER_INSTALLATION.md gives the HTTP contract, a
reference faster-whisper + FastAPI implementation, and Docker/systemd install
steps for a Proxmox guest. Config comment points to the doc.

Co-Authored-By: Claude Opus 4.8 <noreply@anthropic.com>
- Point Whisper docs at the canonical repo and port 8001

The service is deployed on the ai host on :8001 (kept in the 800x range next to
embeddings on :8000) from github.com/swolley/whisper-api (Flask + faster-whisper,
systemd, shared /opt/ai-env). Doc now references that repo and the integration +
sizing note rather than a divergent inline implementation.

Co-Authored-By: Claude Opus 4.8 <noreply@anthropic.com>

### 🚜 Refactor

- *(ai)* Remove the superseded chat message path
- *(docs)* Inject the rag_paths resolver instead of exposing a seam
- Narrow findOrFail to a single record with whereKey()->firstOrFail()
- *(ai)* Extract ModelEmbeddingSynchronizer from GenerateEmbeddingsJob
- *(ai)* Own the per-entity moderation switches and follow the core.* setting keys
- *(ai)* Moderation switches named without the module prefix
- *(ai)* Domain-first moderation setting names

### 📚 Documentation

- *(rag)* Describe how the module is released from the application
- *(ai)* Add self-hosted Sentence Transformers installation guide
- *(ai)* Document the module perimeters and correct the superseded references
- Name the embedding providers this module actually uses
- *(ai)* Developer RAG retrieval eval dataset + vector-only report
- *(ai)* Link external sentence-transformers-api repo instead of inlining service code
- Approvals cover deletes and restores
- *(ai)* Per-feature model selection and translation without fallback
- *(ai)* Media analysis user and developer guides
- Media analysis Filament panel + re-analyze action (media analysis Task 14)

### ⚡ Performance

- *(migrations)* Index all foreign-key and row-scoping columns
- *(ai)* Skip re-embedding unchanged locales in GenerateEmbeddingsJob
- *(ai)* Reuse eager-loaded embeddings on the bulk path

### 🧪 Testing

- *(stubs)* Declare the search contract on the stubs that use the Core trait
- *(ai)* Commit the Core developer documentation retrieval baseline
- *(ai)* Make the stub embedder prefix-agnostic after the query-prefix fix
- *(ai)* Modification fixtures carry an operation

### ⚙️ Miscellaneous Tasks

- Rimuove docblock ide-helper generati dai model
- *(ai)* Drop commented config entries and env docs moved to runtime settings

## [2.19.0] - 2026-09-15

### 🚀 Features

- *(eval)* Add precision@k, recall@k, nDCG@k to application-content evaluation
- *(module)* Add color attribute to module.json for improved UI representation
- *(eval)* Add per-strategy retrieval ranking evaluation service
- *(ai)* Add per-strategy retrieval evaluation command
- *(embeddings)* Add embedding-model registry and active profile
- *(embeddings)* Apply query/passage prefixes from the active model profile
- *(jobs)* Generate embeddings per locale, stamped with locale + model_key
- *(events)* Listen for TranslationRequiresReembedding
- *(embeddings)* Repair per-locale with model_key stamp and /health cross-check

### 🐛 Bug Fixes

- *(embeddings)* Survive rate-limit releases with retryUntil + maxExceptions
- *(ai)* Per-strategy denominator in retrieval strategy eval metrics
- *(ai)* Namespace engine ids before comparing per-strategy hits
- *(listeners)* Gate TranslationRequiresReembedding dispatch behind embeddings feature flags
- *(console)* Point ai:help at the command that exists

### 🚜 Refactor

- *(ai)* Extract IR @k metric math into shared IrMetrics helper

### 📚 Documentation

- *(eval)* Document application-content @k ranking metrics and baselines
- *(ai)* Document per-strategy retrieval quality breakdown (R3 Phase 2)
- *(changelog)* Regenerate with the corrected git-cliff configuration
- Releases are run from the application

### 🎨 Styling

- Format with the application's Pint configuration
- Apply the module's own mb_str_functions rule

### 🧪 Testing

- *(eval)* Assert @k metrics in evaluate-application-content command
- *(eval)* Cover ground-truth larger than k in @k metrics

### ⚙️ Miscellaneous Tasks

- The module carries functionality, not the toolchain

## [2.18.0] - 2026-09-09

### 🚀 Features

- *(ai)* Assistant evaluation case value object
- *(ai)* Assistant evaluation dataset loader
- *(ai)* Assistant evaluation scoring service
- *(embeddings)* Add ai:embeddings:repair to backfill missing embeddings

### 🐛 Bug Fixes

- *(ai)* Degrade to a soft deadline when POSIX signals are unsafe
- *(ai)* Call parent constructor in ChatAgent so NeuronAI workflow executor is initialised
- *(ai)* Degrade search intent/plan to the raw query when the LLM fails instead of breaking retrieval
- *(ai)* Use model isEmbeddable() in the indexing listener so embeddings are actually generated (was blocked by protected $embed / private check)
- *(embeddings)* Degrade to keyword-only on permanent embed failure + idempotent regeneration

### 🚜 Refactor

- *(ai)* Centralize module-key regex + document dataAccess seam

### 📚 Documentation

- *(ai)* Assistant evaluation guide
- *(ai)* Mark ai:evaluate-assistant command as deferred (Level 2)
- *(ai)* Correct assistant-evaluation guide (module_key, slug pattern, gate name, thresholds, metrics)
- *(embeddings)* Document keyword-only degrade, late-retry recovery, ai:embeddings:repair

### 🧪 Testing

- *(ai)* Scripted assistant runner fixture over real respond()
- *(ai)* CMS assistant baseline regression gate

## [2.17.0] - 2026-08-25

### 🚀 Features

- *(ai)* Per-module allowlist for embeddings and translation
- *(ai)* Default CRUD tools for the in-app assistant
- *(ai)* Structured filters/sort and request echo for CRUD tools
- *(ai)* Configure-mode `view` CRUD tool (propose filters without fetching)
- *(ai)* Approval verbs (pending_approvals/approve/disapprove) for CRUD tools
- *(ai)* Summarize CRUD tool (group-by count + sum/avg/min/max)
- *(ai)* Export CRUD tool (CSV/PDF) via Core tabular exporters
- *(ai)* Bulk_update/bulk_delete CRUD tools with mandatory preview and cap
- *(ai)* Optional listener answering Core's AI text-generation request
- *(ai)* Production-ready live text generation behind its flag
- *(ai)* Bind text generation to a configurable model

### 🐛 Bug Fixes

- *(ai)* No-module in-app assistance stays generic (data still available)
- *(ai)* Gate CRUD tools by permission, drop approval-for-unpermitted

### 📚 Documentation

- *(ai)* Assistant scope model + cross_cutting_user marker convention
- *(ai)* Record verified HasApprovals moderation behavior for CRUD tools
- *(ai)* Add user RAG guide for assistant CRUD data tools

## [2.16.0] - 2026-08-07

### 🚀 Features

- *(ai)* Integrate AssistantScopeResolver for enhanced documentation retrieval and add tests for module-scoped assistance

### 🧪 Testing

- *(ai)* Fixture honors module-or-cross-cutting doc scope

## [2.15.0] - 2026-08-06

### 🚀 Features

- *(ai)* Documentation evaluation scoring service
- *(ai)* Ai:evaluate-documentation command
- *(ai)* Assistant scope value object (module/dataAccess/docScope)
- *(ai)* Resolve assistant scope from profile + module context
- *(ai)* Module-scope documentation retrieval via AssistantScope

### 🐛 Bug Fixes

- *(ai)* Unique eval test helper name + assert zero unavailable in gate

### 📚 Documentation

- *(ai)* Document ai:evaluate-documentation baseline
- *(ai)* User + developer guides for documentation evaluation baseline

### 🧪 Testing

- *(ai)* Deterministic documentation retrieval fixtures
- *(ai)* Exercise module-mismatch guard in evaluate-documentation
- *(ai)* Add baseline evaluation tests for Core user documentation

## [2.14.0] - 2026-08-05

### 🚀 Features

- *(ai)* Documentation evaluation case value object
- *(ai)* Documentation evaluation dataset loader

### 🐛 Bug Fixes

- *(tests)* Use distinct author for approve-modification fixtures
- *(ai)* Correct slice length cap and refusal test in documentation case

## [2.13.1] - 2026-08-03

### 🐛 Bug Fixes

- *(testing/ai)* Extract inline test providers into PSR-4 stubs
- *(ai)* Exclude guest from in-app assistance

### 🚜 Refactor

- *(ai)* Seed definitions via SeedReconciler, stamped AI-owned

### 🧪 Testing

- *(ai)* Add route override tests for module-specific handling

### ⚙️ Miscellaneous Tasks

- *(ai)* Mark module as laraplate_owned

## [2.13.0] - 2026-07-21

### 🚀 Features

- *(ai)* Add server-owned assistant profiles
- *(ai)* Isolate developer and user RAG corpora
- *(ai)* Enforce scoped in-app documentation retrieval
- *(ai)* Enforce fail-closed in-app guardrails
- *(ai)* Add contextual read-only graph tools
- *(ai)* Integrate protected in-app assistance
- *(ai)* Add authenticated application content tool
- *(ai)* Ground in-app answers in module evidence
- *(ai)* Evaluate application content retrieval

### 🐛 Bug Fixes

- *(ai)* Clarify ambiguous content requests

### 🚜 Refactor

- *(ai)* Integrate HasModuleTablesUtils into AITables enum

### 📚 Documentation

- *(ai)* Lock evidence-gated RAG retrieval strategy
- *(ai)* Document module evidence retrieval

### 🧪 Testing

- *(ai)* Align developer help profile mocks
- *(ai)* Gate application content retrieval security

## [2.12.8] - 2026-07-13

### 🚜 Refactor

- *(ai)* Update command signatures and descriptions for clarity
- *(ai)* Optimize translation commands for efficiency

## [2.12.7] - 2026-07-09

### 🚜 Refactor

- *(ai)* Improve helper roots logic and add tests for indexing behavior

### 🧪 Testing

- *(ai)* Enhance moderation listener tests and add caching logic
- *(ai)* Add ApproveModificationJob and LaraplateHelp coverage

## [2.12.6] - 2026-07-09

### 🐛 Bug Fixes

- *(ai)* Align ActionRequest tool_args validation and extend coverage tests

### 📚 Documentation

- *(ai)* Clarify RAG audiences and FAQ configuration in README

## [2.12.5] - 2026-07-07

### 🚜 Refactor

- *(ai)* Enhance translation job method checks

## [2.12.4] - 2026-07-01

### 🧪 Testing

- *(ai)* Streamline translation job and documentation splitter logic

## [2.12.3] - 2026-06-30

### 🐛 Bug Fixes

- *(config)* Update default vector store to elasticsearch and adjust index naming convention
- *(ai)* Harden suggestion flow and translation job error handling

### 📚 Documentation

- *(ai)* Update RAG module documentation

## [2.12.2] - 2026-06-27

### 🧪 Testing

- *(ai)* Add elasticsearch response test helper bootstrap
- *(ai)* Simplify elasticsearch RAG test setup

## [2.12.1] - 2026-06-27

### 🚀 Features

- *(ai)* Add RAG elasticsearch index command and coverage

## [2.12.0] - 2026-06-27

### 🚀 Features

- *(ai)* Expand AI services and introduce domain exceptions

## [2.11.1] - 2026-06-23

### 🚜 Refactor

- *(ai)* Update Core model concern imports

## [2.11.0] - 2026-06-11

### 🚀 Features

- *(docs)* Added swagger documentation definition inside the module

### 📚 Documentation

- *(docs)* Add glossaries for AI module and RAG documentation

### 🧪 Testing

- *(integration)* Enable vector search in fallbackPlan test

## [2.10.0] - 2026-05-28

### 🚀 Features

- *(config)* Update AIServiceProvider and configuration settings

### 🚜 Refactor

- *(tests)* Add integration tests and enhance testing structure for AI module

## [2.9.0] - 2026-05-17

### 🚀 Features

- Implement AI moderation and translation workflows

## [2.8.1] - 2026-05-15

### 🚜 Refactor

- Improve string handling and condition checks in helper and splitter classes

## [2.7.0] - 2026-05-15

### 🚀 Features

- Enhance AI module with new enums, migrations, and updates to models and routes

## [2.6.0] - 2026-05-09

### 🚀 Features

- Enhance HandleModelIndexingListener to handle sync events differently based on context

### 📚 Documentation

- Enhance MODULE.md with detailed module boundaries and RAG workflows

## [2.5.0] - 2026-05-08

### 🚀 Features

- Introduce Markdown-aware splitter and update documentation services

### 🐛 Bug Fixes

- Update module priority for improved configuration

### 🚜 Refactor

- Remove unused email verification configuration method

### ⚙️ Miscellaneous Tasks

- Remove deprecated AI module rules and add module context file

## [2.4.0] - 2026-05-01

### 🚀 Features

- Implement translatable model class names interface and update translation commands

## [2.3.0] - 2026-05-01

### 🚀 Features

- Add Laraplate help command for interactive RAG assistance

## [2.2.0] - 2026-05-01

### 🚀 Features

- Introduce chat and embedding service contracts with implementations

## [2.1.1] - 2026-04-23

### 🚜 Refactor

- Enhance models and migrations for improved structure and functionality

## [2.1.0] - 2026-04-16

### 🚀 Features

- Implement AI-powered search orchestration and related services

### 💼 Other

- Update README.md

### 🚜 Refactor

- Enhance ActionRequest model with validation rules

## [2.0.1] - 2026-04-01

### 🐛 Bug Fixes

- Align summary snapshot signatures across service and tests

### 🚜 Refactor

- Reorganize test structure and introduce stubs for improved testing
- Update arrow function syntax for consistency and clarity

## [2.0.0] - 2026-03-16

### 🚀 Features

- Introduce comprehensive rules for AI module development

### 💼 Other

- Set composer package type as laravel-module

### 🚜 Refactor

- Enhance command structure and improve response handling
- Update Pest test case references to use core module
- Replace LLPhant with Neuron AI v3 and achieve 100% coverage
- Streamline model factory usage in AI module

### 📚 Documentation

- Add comprehensive usage example for sendMessageWithTools

### ⚙️ Miscellaneous Tasks

- Update license to AGPL-3.0 and add compliance checker
- Add .gitignore file to exclude unnecessary files and directories
- Add Filament package to composer.json

## [1.3.0] - 2026-01-30

### 🚀 Features

- Introduce Conversation and Message models with migrations for AI module. Implement relationships and methods for managing conversations and messages, enhancing the chat functionality.
- *(chat)* Add chat system with streaming and conversation management
- *(tools)* Add tool system with risk-based ActionRequest workflow
- *(suggestions)* Add contextual AI suggestions service
- *(memory)* Add conversation memory and summarization
- *(rag)* Add RAG/FAQ documentation service
- *(guardrails)* Add input validation and prompt injection detection
- Enhance AI Module with new features and architecture documentation

### 🚜 Refactor

- Remove AIController and enhance EmbeddingService

### 🧪 Testing

- Add feature tests for chat endpoints

### ⚙️ Miscellaneous Tasks

- Bump version to v1.2.0 in composer.json to reflect the latest updates and improvements in the AI module.
- *(db)* Add database migrations for AI features
- Update routes and configuration for AI features

## [1.2.0] - 2026-01-22

### 📚 Documentation

- Update README.md to enhance caution notice with emoji for better visibility. Clarified the work in progress status of the package.

## [1.1.0] - 2026-01-21

### 💼 Other

- Add README.md for AI Module: Include comprehensive documentation covering installation, configuration, features, and architecture. Highlight AI capabilities such as embeddings generation and automatic translation, along with usage instructions and contribution guidelines.

### 🚜 Refactor

- Remove ModelEmbedding and related migration: Deleted the ModelEmbedding model, its migration file, and the MoveEmbeddingTable command to streamline the AI module. This change simplifies the embedding management process.

## [1.0.1] - 2026-01-15

### 💼 Other

- Enhance version update process in version.sh: clarify comments regarding staging files, ensure single commit for version and changelog updates, and improve error handling for git push operations.

## [1.0.0] - 2026-01-15

### 💼 Other

- Repo initialization
- Refactor AI module: Update composer.json, add embedding and translation services, implement commands for model translation and embedding generation, and create necessary database migrations. Enhance configuration for AI features and integrate event listeners for model processing.
- Update version handling in composer.json and improve version script logic. Change version field to execute a script for dynamic versioning and ensure proper file handling in version.sh for composer.json updates.

<!-- generated by git-cliff -->
