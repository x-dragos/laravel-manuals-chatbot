<?php

namespace ManualsChatbot\Services;

use Illuminate\Support\Carbon;
use InvalidArgumentException;
use JsonException;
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
                $reusable = $this->reusableVectors($prepared);
                $missing = [];
                foreach ($texts as $sequence => $text) {
                    if (isset($reusable[$text])) {
                        $vectors[$sequence] = $reusable[$text];
                    } else {
                        $missing[$sequence] = $text;
                    }
                }
                foreach (array_chunk($missing, 32, true) as $batch) {
                    $generated = $this->embeddings->embed(array_values($batch), $prepared->configuration['embedding_provider'], $prepared->configuration['embedding_model'], $prepared->configuration['embedding_dimensions'], $this->settings->integer('provider_timeout', 1, 120));
                    $validated = $this->vectors->validate($generated, count($batch), $prepared->configuration['embedding_dimensions']);
                    foreach (array_keys($batch) as $index => $sequence) {
                        $vectors[$sequence] = $validated[$index];
                    }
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

    /** @return array<string, list<float>> */
    private function reusableVectors(PreparedGeneration $prepared): array
    {
        $db = $this->database->connection();
        $ancestor = $db->table('mc_generations as reservation')
            ->join('mc_generations as ancestor', 'ancestor.id', '=', 'reservation.expected_previous_generation_id')
            ->where('reservation.id', $prepared->generationId)
            ->where('reservation.corpus_id', $prepared->corpusId)
            ->whereColumn('ancestor.corpus_id', 'reservation.corpus_id')
            ->where('ancestor.config_hash', $prepared->configHash)
            ->where('ancestor.status', 'published')
            ->whereNotNull('ancestor.built_at')
            ->whereNotNull('ancestor.published_at')
            ->value('ancestor.id');
        if ($ancestor === null) {
            return [];
        }

        $chunks = $db->table('mc_chunks as chunks')
            ->join('mc_documents as documents', 'documents.id', '=', 'chunks.document_id')
            ->where('chunks.corpus_id', $prepared->corpusId)
            ->where('chunks.generation_id', $ancestor)
            ->whereColumn('documents.corpus_id', 'chunks.corpus_id')
            ->whereColumn('documents.generation_id', 'chunks.generation_id')
            ->where('chunks.config_hash', $prepared->configHash)
            ->where('chunks.embedding_dimensions', $prepared->configuration['embedding_dimensions'])
            ->whereNotNull('chunks.embedding')
            ->select(['documents.title', 'chunks.heading', 'chunks.content', 'chunks.embedding'])
            ->get();
        $reusable = [];
        foreach ($chunks as $chunk) {
            try {
                $vector = json_decode($chunk->embedding, true, 512, JSON_THROW_ON_ERROR);
                $validated = $this->vectors->validate([$vector], 1, $prepared->configuration['embedding_dimensions']);
            } catch (JsonException|InvalidArgumentException) {
                // Corrupt or incompatible stored vectors are misses, never provider authority.
                continue;
            }
            $reusable[$chunk->title."\n".$chunk->heading."\n".$chunk->content] = $validated[0];
        }

        return $reusable;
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
