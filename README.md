# Laravel manuals chatbot

Host-independent Romanian and English product manuals, immutable corpus generations, scoped keyword/hybrid retrieval and an optional explanatory assistant. Requires PHP8.5, Laravel13, PostgreSQL with pgvector/unaccent, and Laravel AI0.11. No application UI or operational tools are included.

## Install and wire

Install this directory as the Composer path package `local/laravel-manuals-chatbot`. Laravel discovers `ManualsChatbotServiceProvider`, its migration and `manuals:sync` command. Publish configuration with `php artisan vendor:publish --tag=manuals-chatbot-config`. Apply migrations through the host's approved migration process; the migration enables vector and unaccent extensions and requires suitable database privileges. All package tables use the configured `manuals-chatbot.connection` (default `pgsql`).

Configure source directories and authorized corpus IDs in the host. The package never selects a company or grants access. Recheck host user/company authority for browsing, querying, assistant requests and every source-link request. Never construct CorpusScope from client-submitted IDs.

```php
$corpusId = $manager->ensureCorpus('product-manuals');
$result = $manager->sync($corpusId, $authorizedDirectory);
$scope = new \ManualsChatbot\Data\CorpusScope([$authorizedCorpusId]);
$documents = $repository->listDocuments($scope);
$evidence = $repository->search($scope, 'Cum invit un contabil?');
$document = $repository->readDocument($scope, $generationId, $documentId);
$answer = $assistant->ask($scope, $question, $boundedTransientHistory);
```

Services live under `ManualsChatbot\Services`, DTOs under `ManualsChatbot\Data`. `ensureCorpus` returns an integer ID. `findCorpus(string $slug): ?CorpusInfo` performs a read-only lookup for host configured corpus selection; the immutable result contains id, slug, language and nullable activeGenerationId. Missing corpus returns null without creating rows. `sync(int $corpusId, string $directory, bool $allowEmpty = false)` returns `SyncResult` with corpusId, generationId, status, documents and chunks. `prepare`, `build` and `publish` expose the same lifecycle for coordinated workers; a prepared generation contains frozen source data. Call provider-enabled build/search/ask outside an enclosing database transaction.

## Publication and source format

`php artisan manuals:sync product-manuals /explicit/source/directory` performs synchronous keyword-only indexing with the defaults. No queue worker is required. `--language=ro` (default) or `--language=en` declares corpus language. The host supplies a scope matching the selected locale; manuals and assistant replies follow that corpus language. The first successful preparation pins the canonical source-root hash to that corpus. A different root requires a different corpus rather than deleting unrelated content. `--allow-empty` explicitly permits empty publication. Unchanged source/config returns `unchanged`; reasserting current content still invalidates pending older intents.

Every request reserves the desired revision. Builds prepare all documents/chunks and optional embeddings before atomic publication. Only the latest desired complete generation may become active. Failure retains active content. Old published revisions remain readable; no automatic pruning exists. Renames and deletions affect only the new generation of that corpus. Runtime tables are prefixed `mc_`.

Embedding builds reuse validated vectors only from the published generation recorded as active when the new revision was reserved, within the same corpus and identical indexing configuration. Reuse matches the exact document title, section heading and chunk content sent to the provider. Metadata edits, renames, reordering and deletions still produce complete new immutable snapshots without regenerating unchanged embedding inputs; changed or invalid vectors are generated in batches of up to 32. Title, heading, content or indexing-configuration changes require fresh embeddings for the affected inputs. There is no cross-corpus cache or search through older generations. Enabled/configuration and transaction checks remain mandatory even when every vector is reused. Failed or superseded builds retain the existing publication and historical citations.

UTF-8 `.md` sources require YAML frontmatter: string `title`, quoted ISO `last_validated`, and string lists `code_refs`/`related`. Bodies have one H1 and semantic H2/H3 sections. README and underscore/dot-prefixed paths are excluded; links outside the root and symlink files are rejected. Editorial metadata grants no access. Sources are capped by `max_source_bytes`. Chunking preserves headings and repeated-heading identities and uses UTF-8 character boundaries; fenced blocks remain intact even when larger than `chunk_characters`, bounded by the source-size cap.

## Retrieval and providers

The default path uses corpus-language PostgreSQL full-text search (Romanian or English) after unaccent normalization, without API keys. Hybrid retrieval requires `embeddings_enabled=true`, explicit `embedding_provider`, `embedding_model`, `embedding_dimensions` and `embedding_config_version`. CLI provider work additionally requires `--with-embeddings`. Changing chunking/model/dimensions/config builds a fresh compatible generation; embeddings are never mixed. The unconstrained native vector column retains different old spaces safely while queries validate vectors and select only the matching generation configuration. Exact vector search is used; no ANN index is assumed.

Assistant generation independently requires `chat_enabled=true`, explicit `chat_provider` and `chat_model`; timeout, question/history and retrieval bounds are configured. Keys alone enable neither provider feature. `Answer.status` is `no_corpus`, `no_evidence`, `provider_unavailable` or `answer`. No evidence means no chat request. Provider output is structured and citations must exactly match retrieved evidence IDs. The named `ManualsChatbot\Providers\ManualsAgent` has no tools or persisted conversation. History is untrusted transient data; the host must clear it on user/company/generation changes and ignore stale responses.

Adapters call the installed Laravel AI seam: `Embeddings::for(...)->dimensions(...)->timeout(...)->generate(provider:, model:)` and `ManualsAgent::prompt(provider:, model:, timeout:)`. Use `Embeddings::fake` and `ManualsAgent::fake`/prevent-stray helpers when testing the adapters; these are the actual production seams. No provider calls are needed for routine verification.

## Evidence and presentation

`ManualDocument` returns frozen Markdown, IDs, title, slug, contentHash and section metadata. `Evidence` returns only real corpus/generation/document/chunk identity, document title, heading, sectionSlug and content. DTOs expose no source filesystem paths. Construct links in the host using generationId/documentId and the stable sectionSlug anchor; resolve through `readDocument` with fresh authorized scope. A missing retained revision returns null, never substituted current text. Section slugs use Laravel `Str::slug`, duplicate headings add `-2`, `-3` and so on.

Render manuals with raw HTML disabled/escaped, safe URL schemes and anchors from the supplied sections. Render assistant prose as text; construct clickable citations exclusively from validated evidence. Manuals and answers explain workflows and never authorize or execute them.

## Verification

Pure tests under `tests/` cover scopes, source validation, UTF-8/fenced chunking and vector validation. Run them through the host's isolated, coordinated PHPUnit suite; no fixture application is supplied. PostgreSQL integration belongs in the host suite and must cover scope before ranking and neighbors/source reads, Romanian full-text/vector retrieval, failed builds, latest-intent publication, historical citations, no-op reassertions, compatibility changes and the real Laravel AI fakes. Verify DB_DATABASE isolation and effective connections before every runner. Package PHP can be checked using installed Pint and host Larastan.
