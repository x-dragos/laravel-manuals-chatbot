# Laravel manuals chatbot

Host-independent Romanian and English product manuals, immutable corpus generations, scoped keyword/hybrid retrieval and an optional explanatory assistant. Requires PHP8.5, Laravel13, PostgreSQL with pgvector/unaccent, and Laravel AI0.11. No application UI or operational tools are included.

## Install and wire

The public GitHub repository uses the Composer name `local/laravel-manuals-chatbot`. The package license remains proprietary. For the first tagged release (`v1.0.0`), add the following repository entry to the host's `composer.json` and use the constraint `"local/laravel-manuals-chatbot": "^1.0"` in `require`.

```json
{
    "type": "github",
    "url": "https://github.com/x-dragos/laravel-manuals-chatbot",
    "only": ["local/laravel-manuals-chatbot"],
    "allow-git-fallback": false
}
```

Use Composer 2.11.3 with the GitHub API enabled. No private repository access is required. Replace any previous path entry for this package. Once the tag is available, run `composer update local/laravel-manuals-chatbot --no-install --no-scripts --no-plugins` in the host. Verify both locked references against the full SHA-256 release commit and keep the host lockfile. Install with `composer install --prefer-dist`.

Laravel discovers `ManualsChatbotServiceProvider` and the `manuals:migrate` and `manuals:sync` commands. The package does not register its migrations with the application's normal migrator or copy them into the host's migration directory. Publishing configuration is optional:

```sh
php artisan vendor:publish --tag=manuals-chatbot-config
```

Define a PostgreSQL connection in the host's `config/database.php` and select its connection name using `MANUALS_DB_CONNECTION`. The default is the host's named `pgsql` connection. Database names, credentials, connection URLs and corpus configuration belong to the host; this package does not create databases or roles. The migration enables vector and unaccent extensions, which must be available on the PostgreSQL server with suitable database privileges.

Fresh installation and each deployment require both migration commands, before publishing manuals:

```sh
php artisan migrate
php artisan manuals:migrate
```

For approved unattended production deployment, use `--force` on both commands. `manuals:migrate` uses Laravel's production confirmation, runs only this package's migration directory on the configured PostgreSQL connection, and records applied filenames/batches in that database's standard migration repository (`database.migrations.table`, normally `migrations`). It is safe to repeat after success: only pending migrations run. Failures propagate as failed commands; deploy orchestration must stop before sync on failure. The host's default connection and migrator remain available after the command finishes or fails.

`manuals:migrate --pretend` prints pending migration SQL without applying the package schema or recording migrations. Like native Laravel migrate, it may create an empty migration repository when none exists. `--step` gives each pending migration its own batch. There is no `--database` or `--path` override: configure the manuals connection explicitly. The command never loads host schema dumps, executes host migrations or seeds data. It does not modify native application migration commands.

### Independent database lifecycle

Use a physically separate database when manuals and paid embeddings must survive application resets. A separate connection name pointing at the same physical database does not provide isolation. With a dedicated database, ordinary application migrate/rollback/reset does not discover the package migration or reach the manuals ledger. Explicitly targeting the manuals database with destructive database tools can still destroy it. Back up its tables, sequences and migration repository together.

Sharing the host's PostgreSQL connection is supported, and still requires the two migration commands. In that configuration the standard ledger is shared and an application database reset deletes the manuals too; run `manuals:migrate` again to rebuild their schema. Do not publish or manually copy package migrations into the host's migration directory. Host schema dumps or old copied migrations containing package tables require operator review when changing the database layout.

### Upgrading an existing installation

After upgrading from automatic migration registration, add `manuals:migrate` to deployment and test setup even if you keep the same connection. Existing correctly recorded package migrations on that connection remain applied. Preserve any published configuration deliberately: old `null` model/provider overrides take precedence over the new defaults below; update or remove those overrides as appropriate and rebuild the host's configuration cache through its usual deployment process.

Moving existing manuals to another database is a one-time operator transfer, not a migration-command feature. Back up the source first and prevent concurrent manuals publication/migration writers during the copy and cutover. Provision the destination and required extensions, then copy the four `mc_*` tables with their constraints and owned sequences, preserving all rows, IDs, vectors, generation pointers and historical evidence. Initialize the destination's standard migration repository with only the verified package migration filenames and original batches corresponding to that restored schema; do not copy unrelated host migration history. Do not run schema-creating migrations before restoring those existing tables.

Verify source/destination data, vectors, sequence state and old citation reads before changing `MANUALS_DB_CONNECTION`, then refresh cached configuration and long-lived workers through the host's controlled release process. Retain the untouched source as a fallback until cutover is verified. Finally, `manuals:migrate` should report no pending migrations for the restored package version. The package performs no automatic transfer, imports no schema dump and makes no embedding requests during migration; copying existing data does not require re-embedding.

### Configuration defaults and environment overrides

These defaults work without published package configuration. Both provider features remain disabled until explicitly enabled. Group these keys together in the host's environment file and configure provider credentials separately through Laravel AI.

| Configuration key | Environment variable | Default |
| --- | --- | --- |
| `connection` | `MANUALS_DB_CONNECTION` | `pgsql` |
| `embeddings_enabled` | `MANUALS_EMBEDDINGS_ENABLED` | `false` |
| `embedding_provider` | `MANUALS_EMBEDDING_PROVIDER` | `openai` |
| `embedding_model` | `MANUALS_EMBEDDING_MODEL` | `text-embedding-3-small` |
| `embedding_dimensions` | `MANUALS_EMBEDDING_DIMENSIONS` | `1536` (integer) |
| `embedding_config_version` | `MANUALS_EMBEDDING_CONFIG_VERSION` | `1` (string) |
| `chat_enabled` | `MANUALS_CHAT_ENABLED` | `false` |
| `chat_provider` | `MANUALS_CHAT_PROVIDER` | `openai` |
| `chat_model` | `MANUALS_CHAT_MODEL` | `gpt-5.4-mini` |

Use `true` or `false` for enable flags. Provider names/models and credentials alone never enable calls. To enable embeddings, set `MANUALS_EMBEDDINGS_ENABLED=true` and configure credentials for the selected provider; CLI publication additionally requires `--with-embeddings`. Chat is enabled independently with `MANUALS_CHAT_ENABLED=true`. Other package limits, timeouts and chunking defaults remain in `config/manuals-chatbot.php` and can be overridden in the host's published configuration. Environment changes take effect only after refreshing any cached host configuration.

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

The default path uses corpus-language PostgreSQL full-text search (Romanian or English) after unaccent normalization, without API keys. Hybrid retrieval requires `embeddings_enabled=true` and valid `embedding_provider`, `embedding_model`, `embedding_dimensions` and `embedding_config_version`; the defaults above supply a pinned configuration. CLI provider work additionally requires `--with-embeddings`. Changing chunking/model/dimensions/config builds a fresh compatible generation; embeddings are never mixed. The unconstrained native vector column retains different old spaces safely while queries validate vectors and select only the matching generation configuration. Exact vector search is used; no ANN index is assumed.

Assistant generation independently requires `chat_enabled=true`, valid `chat_provider` and `chat_model`; timeout, question/history and retrieval bounds are configured. Keys alone enable neither provider feature. `Answer.status` is `no_corpus`, `no_evidence`, `provider_unavailable` or `answer`. No evidence means no chat request. Provider output is structured and citations must exactly match retrieved evidence IDs. The named `ManualsChatbot\Providers\ManualsAgent` has no tools or persisted conversation. History is untrusted transient data; the host must clear it on user/company/generation changes and ignore stale responses.

Adapters call the installed Laravel AI seam: `Embeddings::for(...)->dimensions(...)->timeout(...)->generate(provider:, model:)` and `ManualsAgent::prompt(provider:, model:, timeout:)`. Use `Embeddings::fake` and `ManualsAgent::fake`/prevent-stray helpers when testing the adapters; these are the actual production seams. No provider calls are needed for routine verification.

## Optional paragraph streaming

`Assistant::stream($scope, $question, $history, $cancelled)` yields `AnswerStreamEvent` objects. A `paragraph` event carries one validated `Answer` paragraph and its evidence; a `complete` event carries the final aggregate answer/status. The optional cancellation callback returns a boolean. Retain only normally completed turns as future conversation history.

The existing injected `ChatProvider` may also implement `StreamingChatProvider`. The Laravel adapter supports both contracts; custom nonstream providers keep working and yield one validated completion. `Assistant::ask()` and the structured `ManualsAgent` contract remain available.

Laravel AI 0.11 cannot stream structured agents. `StreamingManualsAgent` therefore produces newline-delimited paragraph records through the normal text stream. Each complete record is validated for encoding, size and exact evidence IDs before publication. Missing/abnormal termination, malformed records or invalid citations fail without an automatic repair request. Small answers may fit one record; this is paragraph streaming, not simulated token animation.

The package does not own HTTP or authorization. The host must authorize scope and admit its request budget before starting provider work, recheck its current authority/context before releasing each paragraph, and stop further delivery when access changes. Already delivered authorized text cannot be recalled. Pre-stream HTTP errors and in-stream terminal errors belong to the host transport; browser abort alone is not authority.

Use the actual `StreamingManualsAgent::fake()` seam for integration tests. Decoder tests cover split UTF-8/JSON records, bounds and citations. No live provider calls are needed for routine verification.

## Evidence and presentation

`ManualDocument` returns frozen Markdown, IDs, title, slug, contentHash and section metadata. `Evidence` returns only real corpus/generation/document/chunk identity, document title, heading, sectionSlug and content. DTOs expose no source filesystem paths. Construct links in the host using generationId/documentId and the stable sectionSlug anchor; resolve through `readDocument` with fresh authorized scope. A missing retained revision returns null, never substituted current text. Section slugs use Laravel `Str::slug`, duplicate headings add `-2`, `-3` and so on.

Render manuals with raw HTML disabled/escaped, safe URL schemes and anchors from the supplied sections. Render assistant prose as text; construct clickable citations exclusively from validated evidence. Manuals and answers explain workflows and never authorize or execute them.

## Verification

The standalone suite uses PHP 8.5 CLI with mbstring, DOM and XML. It covers scopes, source validation, UTF-8 and fenced chunking, vector validation and streamed answers. Start from a clean package checkout with its tracked lockfile. No application, database, provider key or sibling checkout is needed. Before running the tests, confirm `phpunit.xml` loads only `vendor/autoload.php`, forces `APP_ENV=testing`, sets the database and username to `manuals_chatbot_unit_tests` and clears `DB_URL` and `DB_PASSWORD`.

```sh
composer validate --strict --check-lock
composer install --prefer-dist --no-interaction --no-progress --no-plugins --no-scripts
composer check-platform-reqs
vendor/bin/pint --test src config database tests
vendor/bin/phpstan analyse --level=7 --no-progress --memory-limit=1G src
vendor/bin/phpunit --configuration phpunit.xml --do-not-cache-result --fail-on-empty-test-suite --fail-on-all-issues
```

CI runs on pushes to `main` and manual requests on `main`. It checks that Composer files stay unchanged and compares the PHPUnit report with direct discovery under `tests/`, including data sets. The initial suite has 45 cases in five files.

Keep database, Larastan and provider integration tests in the host. Verify its effective application and manuals test connections before each run. Host integration setup must run both its application fixture migrations and `manuals:migrate` against verified isolated test connections. PostgreSQL integration belongs in the host suite and must cover scope before ranking and neighbors/source reads, Romanian full-text/vector retrieval, failed builds, latest-intent publication, historical citations, no-op reassertions, compatibility changes and the real Laravel AI fakes.
