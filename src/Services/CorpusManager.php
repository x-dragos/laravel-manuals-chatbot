<?php

namespace ManualsChatbot\Services;

use Illuminate\Support\Carbon;
use InvalidArgumentException;
use LogicException;
use ManualsChatbot\Contracts\EmbeddingProvider;
use ManualsChatbot\Data\CorpusInfo;
use ManualsChatbot\Data\PreparedGeneration;
use ManualsChatbot\Data\SourceDocument;
use ManualsChatbot\Data\SyncResult;
use RuntimeException;
use Throwable;

final class CorpusManager
{
    public function __construct(
        private readonly PackageDatabase $database,
        private readonly Settings $settings,
        private readonly SourceReader $sources,
        private readonly MarkdownChunker $chunker,
        private readonly EmbeddingProvider $embeddings,
        private readonly VectorValidator $vectors,
    ) {}

    public function findCorpus(string $slug): ?CorpusInfo
    {
        $corpus = $this->database->connection()->table('mc_corpora')->where('slug', $slug)->first();

        return $corpus === null ? null : new CorpusInfo(
            (int) $corpus->id,
            $corpus->slug,
            $corpus->language,
            $corpus->active_generation_id === null ? null : (int) $corpus->active_generation_id,
        );
    }

    public function ensureCorpus(string $slug, string $language = 'ro'): int
    {
        if (! preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $slug) || strlen($slug) > 200 || ! in_array($language, ['ro', 'en'], true)) {
            throw new InvalidArgumentException('A valid corpus slug and supported language (ro or en) are required.');
        }
        $db = $this->database->connection();
        $db->table('mc_corpora')->insertOrIgnore(['slug' => $slug, 'language' => $language, 'created_at' => Carbon::now(), 'updated_at' => Carbon::now()]);
        $corpus = $db->table('mc_corpora')->where('slug', $slug)->first();
        if ($corpus === null || $corpus->language !== $language) {
            throw new RuntimeException('The requested corpus configuration conflicts with its existing identity.');
        }

        return (int) $corpus->id;
    }

    public function sync(int $corpusId, string $directory, bool $allowEmpty = false): SyncResult
    {
        $prepared = $this->prepare($corpusId, $directory, $allowEmpty);
        if ($prepared->unchanged) {
            return $this->result($prepared->generationId, 'unchanged');
        }
        $built = $this->build($prepared);

        return $built->status === 'ready' ? $this->publish($prepared->generationId) : $built;
    }

    public function prepare(int $corpusId, string $directory, bool $allowEmpty = false): PreparedGeneration
    {
        $rootHash = hash('sha256', $this->sources->root($directory));
        $documents = $this->sources->read($directory);
        if ($documents === [] && ! $allowEmpty) {
            throw new InvalidArgumentException('An empty corpus requires explicit allowEmpty confirmation.');
        }
        $configuration = $this->settings->generation();
        $configHash = $this->settings->hash($configuration);
        $sourceHash = hash('sha256', json_encode(array_map(fn (SourceDocument $document): array => [$document->relativePath, $document->contentHash], $documents), JSON_THROW_ON_ERROR));
        $db = $this->database->connection();

        return $db->transaction(function () use ($db, $corpusId, $rootHash, $documents, $configuration, $configHash, $sourceHash): PreparedGeneration {
            $corpus = $db->table('mc_corpora')->where('id', $corpusId)->lockForUpdate()->first();
            if ($corpus === null || ($corpus->source_root_hash !== null && $corpus->source_root_hash !== $rootHash)) {
                throw new InvalidArgumentException('The corpus does not exist or its declared source root differs.');
            }
            $revision = (int) $corpus->revision + 1;
            $active = $corpus->active_generation_id === null ? null : $db->table('mc_generations')->where('id', $corpus->active_generation_id)->first();
            if ($active !== null && $active->source_hash === $sourceHash && $active->config_hash === $configHash) {
                // Reasserting current content is a newer intent too: invalidate outstanding builds.
                $db->table('mc_corpora')->where('id', $corpusId)->update(['revision' => $revision, 'desired_generation_id' => $active->id, 'source_root_hash' => $rootHash, 'updated_at' => Carbon::now()]);

                return new PreparedGeneration($corpusId, (int) $active->id, $revision, $documents, $configuration, $configHash, true);
            }
            $id = $db->table('mc_generations')->insertGetId([
                'corpus_id' => $corpusId, 'revision' => $revision, 'expected_previous_generation_id' => $corpus->active_generation_id,
                'source_hash' => $sourceHash, 'config_hash' => $configHash, 'configuration' => json_encode($configuration, JSON_THROW_ON_ERROR),
                'status' => 'building', 'embedding_provider' => $configuration['embedding_provider'], 'embedding_model' => $configuration['embedding_model'],
                'embedding_dimensions' => $configuration['embedding_dimensions'], 'chunker_version' => $configuration['chunker_version'], 'created_at' => Carbon::now(), 'updated_at' => Carbon::now(),
            ]);
            $db->table('mc_corpora')->where('id', $corpusId)->update(['revision' => $revision, 'desired_generation_id' => $id, 'source_root_hash' => $rootHash, 'updated_at' => Carbon::now()]);

            return new PreparedGeneration($corpusId, $id, $revision, $documents, $configuration, $configHash);
        });
    }

    public function build(PreparedGeneration $prepared): SyncResult
    {
        if ($prepared->unchanged) {
            return $this->result($prepared->generationId, 'unchanged');
        }
        $db = $this->database->connection();
        try {
            $chunksByDocument = [];
            $texts = [];
            foreach ($prepared->documents as $document) {
                $chunks = $this->chunker->chunk($document->markdown, $prepared->configuration['chunk_characters']);
                $chunksByDocument[] = $chunks;
                foreach ($chunks as $chunk) {
                    $texts[] = $document->title."\n".$chunk->heading."\n".$chunk->content;
                }
            }
            $vectors = [];
            if ($prepared->configuration['embedding_provider'] !== null && $texts !== []) {
                if ($db->transactionLevel() !== 0) {
                    throw new LogicException('Embedding generation must execute outside an enclosing database transaction.');
                }
                if (! $this->settings->enabled('embeddings_enabled') || $this->settings->hash($this->settings->generation()) !== $prepared->configHash) {
                    throw new LogicException('Embedding configuration changed; prepare a new generation.');
                }
                foreach (array_chunk($texts, 32) as $batch) {
                    $generated = $this->embeddings->embed($batch, $prepared->configuration['embedding_provider'], $prepared->configuration['embedding_model'], $prepared->configuration['embedding_dimensions'], $this->settings->integer('provider_timeout', 1, 120));
                    array_push($vectors, ...$this->vectors->validate($generated, count($batch), $prepared->configuration['embedding_dimensions']));
                }
            }

            return $db->transaction(function () use ($db, $prepared, $chunksByDocument, $vectors): SyncResult {
                $corpus = $db->table('mc_corpora')->where('id', $prepared->corpusId)->lockForUpdate()->first();
                $generation = $db->table('mc_generations')->where('id', $prepared->generationId)->where('corpus_id', $prepared->corpusId)->lockForUpdate()->first();
                if ($generation === null || $generation->status !== 'building' || $generation->built_at !== null || $generation->config_hash !== $prepared->configHash) {
                    throw new LogicException('Only an unbuilt reserved generation can be built.');
                }
                if ($corpus === null || (int) $corpus->revision !== $prepared->revision || (int) $corpus->desired_generation_id !== $prepared->generationId) {
                    $db->table('mc_generations')->where('id', $prepared->generationId)->update(['status' => 'superseded', 'updated_at' => Carbon::now()]);

                    return $this->result($prepared->generationId);
                }
                $sequence = 0;
                foreach ($prepared->documents as $index => $document) {
                    $documentId = $db->table('mc_documents')->insertGetId([
                        'corpus_id' => $prepared->corpusId, 'generation_id' => $prepared->generationId, 'source_path' => $document->relativePath, 'slug' => $document->slug,
                        'title' => $document->title, 'content_hash' => $document->contentHash, 'markdown' => $document->markdown, 'frontmatter' => json_encode($document->frontmatter, JSON_THROW_ON_ERROR), 'created_at' => Carbon::now(), 'updated_at' => Carbon::now(),
                    ]);
                    foreach ($chunksByDocument[$index] as $chunk) {
                        $db->table('mc_chunks')->insert([
                            'corpus_id' => $prepared->corpusId, 'generation_id' => $prepared->generationId, 'document_id' => $documentId,
                            'section_slug' => $chunk->sectionSlug, 'section_index' => $chunk->sectionIndex, 'heading' => $chunk->heading, 'content' => $chunk->content, 'sequence' => $chunk->sequence,
                            'embedding' => isset($vectors[$sequence]) ? json_encode($vectors[$sequence], JSON_THROW_ON_ERROR) : null,
                            'config_hash' => $prepared->configHash, 'embedding_dimensions' => $prepared->configuration['embedding_dimensions'], 'created_at' => Carbon::now(), 'updated_at' => Carbon::now(),
                        ]);
                        $sequence++;
                    }
                }
                $db->table('mc_generations')->where('id', $prepared->generationId)->update(['documents' => count($prepared->documents), 'chunks' => $sequence, 'built_at' => Carbon::now(), 'updated_at' => Carbon::now()]);

                return $this->result($prepared->generationId, 'ready');
            });
        } catch (Throwable $exception) {
            $db->table('mc_generations')->where('id', $prepared->generationId)->where('status', 'building')->whereNull('built_at')->update(['status' => 'failed', 'error' => 'build_failed', 'updated_at' => Carbon::now()]);
            throw $exception;
        }
    }

    public function publish(int $generationId): SyncResult
    {
        $db = $this->database->connection();
        $candidate = $db->table('mc_generations')->where('id', $generationId)->first();
        if ($candidate === null) {
            throw new InvalidArgumentException('Unknown generation.');
        }

        return $db->transaction(function () use ($db, $candidate, $generationId): SyncResult {
            $corpus = $db->table('mc_corpora')->where('id', $candidate->corpus_id)->lockForUpdate()->first();
            $generation = $db->table('mc_generations')->where('id', $generationId)->lockForUpdate()->first();
            if ($generation === null || $corpus === null) {
                throw new RuntimeException('Generation unavailable.');
            }
            if ($generation->published_at !== null || $generation->status !== 'building') {
                return $this->result($generationId);
            }
            if ($generation->built_at === null) {
                throw new LogicException('A generation must finish building before publication.');
            }
            if ((int) $corpus->revision !== (int) $generation->revision || (int) $corpus->desired_generation_id !== $generationId) {
                $db->table('mc_generations')->where('id', $generationId)->update(['status' => 'superseded', 'updated_at' => Carbon::now()]);

                return $this->result($generationId);
            }
            $db->table('mc_generations')->where('id', $generationId)->update(['status' => 'published', 'published_at' => Carbon::now(), 'updated_at' => Carbon::now()]);
            $db->table('mc_corpora')->where('id', $corpus->id)->update(['active_generation_id' => $generationId, 'updated_at' => Carbon::now()]);

            return $this->result($generationId);
        });
    }

    private function result(int $generationId, ?string $status = null): SyncResult
    {
        $generation = $this->database->connection()->table('mc_generations')->where('id', $generationId)->first();
        if ($generation === null) {
            throw new InvalidArgumentException('Unknown generation.');
        }

        return new SyncResult((int) $generation->corpus_id, $generationId, $status ?? $generation->status, (int) $generation->documents, (int) $generation->chunks);
    }
}
