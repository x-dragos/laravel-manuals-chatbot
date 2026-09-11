<?php

namespace ManualsChatbot\Services;

use Illuminate\Database\Query\Builder;
use InvalidArgumentException;
use LogicException;
use ManualsChatbot\Contracts\EmbeddingProvider;
use ManualsChatbot\Data\CorpusScope;
use ManualsChatbot\Data\Evidence;
use ManualsChatbot\Data\ManualDocument;
use stdClass;

final class ManualRepository
{
    public function __construct(
        private readonly PackageDatabase $database,
        private readonly Settings $settings,
        private readonly EmbeddingProvider $embeddings,
        private readonly VectorValidator $vectors,
        private readonly MarkdownChunker $chunker,
    ) {}

    /** @return list<ManualDocument> */
    public function listDocuments(CorpusScope $scope): array
    {
        return array_values($this->documents($scope)->join('mc_corpora as p', function ($join): void {
            $join->on('p.id', '=', 'd.corpus_id')->on('p.active_generation_id', '=', 'd.generation_id');
        })->orderBy('d.title')->orderBy('d.id')->get()->map(fn (stdClass $row): ManualDocument => $this->document($row))->all());
    }

    public function hasPublishedCorpus(CorpusScope $scope): bool
    {
        return $this->database->connection()->table('mc_corpora as p')->join('mc_generations as g', function ($join): void {
            $join->on('g.id', '=', 'p.active_generation_id')->on('g.corpus_id', '=', 'p.id');
        })->whereIn('p.id', $scope->ids)->whereNotNull('g.published_at')->where('g.status', 'published')->exists();
    }

    public function readDocument(CorpusScope $scope, int $generationId, int $documentId): ?ManualDocument
    {
        $row = $this->documents($scope)->where('d.generation_id', $generationId)->where('d.id', $documentId)->first();

        return $row === null ? null : $this->document($row);
    }

    /** @return list<Evidence> */
    public function search(CorpusScope $scope, string $question, int $limit = 8): array
    {
        $question = trim($question);
        if (! mb_check_encoding($question, 'UTF-8') || mb_strlen($question) > $this->settings->integer('max_question_characters', 1, 20000) || $limit < 1 || $limit > 30) {
            throw new InvalidArgumentException('Search input exceeds the configured bounds.');
        }
        if ($question === '') {
            return [];
        }
        $dictionary = "CASE p.language WHEN 'en' THEN 'english'::regconfig ELSE 'romanian'::regconfig END";
        $textVector = 'to_tsvector('.$dictionary.", unaccent(d.title || ' ' || c.heading || ' ' || c.content))";
        $query = 'plainto_tsquery('.$dictionary.', unaccent(?))';
        $keyword = $this->chunks($scope, true)->whereRaw($textVector.' @@ '.$query, [$question])
            ->selectRaw('ts_rank_cd('.$textVector.', '.$query.') AS rank', [$question])
            ->orderByDesc('rank')->orderBy('c.id')->limit($limit)->get();
        $ranked = [];
        foreach ($keyword as $index => $row) {
            $ranked[(int) $row->id] = ['row' => $row, 'score' => 1 / (60 + $index + 1)];
        }
        if ($this->settings->enabled('embeddings_enabled')) {
            $configuration = $this->settings->generation();
            $configHash = $this->settings->hash($configuration);
            $dimensions = $configuration['embedding_dimensions'];
            if ($dimensions === null) {
                throw new LogicException('Explicit embedding dimensions are required.');
            }
            $compatible = $this->chunks($scope, true)->where('g.config_hash', $configHash)->where('g.embedding_dimensions', $dimensions)->where('c.config_hash', $configHash)->where('c.embedding_dimensions', $dimensions)->whereNotNull('c.embedding');
            if ($compatible->exists()) {
                if ($this->database->connection()->transactionLevel() !== 0) {
                    throw new LogicException('Query embedding generation must execute outside a database transaction.');
                }
                $generated = $this->embeddings->embed([$question], $configuration['embedding_provider'], $configuration['embedding_model'], $dimensions, $this->settings->integer('provider_timeout', 1, 120));
                $vector = $this->vectors->validate($generated, 1, $dimensions)[0];
                // CASE keeps incompatible vectors out of the distance expression even if PostgreSQL inlines the subquery.
                $compatible->selectRaw('CASE WHEN c.config_hash = ? AND c.embedding_dimensions = ? THEN c.embedding ELSE NULL END AS search_embedding', [$configHash, $dimensions]);
                $semantic = $this->database->connection()->query()->fromSub($compatible, 'authorized_chunks')
                    ->whereVectorSimilarTo('search_embedding', $vector, $this->settings->similarity())
                    ->orderBy('id')->limit($limit)->get();
                foreach ($semantic as $index => $row) {
                    $id = (int) $row->id;
                    $ranked[$id] = ['row' => $row, 'score' => ($ranked[$id]['score'] ?? 0) + 1 / (60 + $index + 1)];
                }
            }
        }
        uasort($ranked, fn (array $left, array $right): int => ($right['score'] <=> $left['score']) ?: ($left['row']->id <=> $right['row']->id));

        return array_map(fn (array $entry): Evidence => $this->evidence($entry['row']), array_slice(array_values($ranked), 0, $limit));
    }

    /** @return list<Evidence> */
    public function neighbors(CorpusScope $scope, Evidence $evidence, int $radius = 1): array
    {
        if ($radius < 0 || $radius > 3) {
            throw new InvalidArgumentException('Neighbor radius must be between zero and three.');
        }
        $origin = $this->chunks($scope)->where('c.generation_id', $evidence->generationId)->where('c.document_id', $evidence->documentId)->get()->first(fn (stdClass $row): bool => $this->evidence($row)->id === $evidence->id);
        if ($origin === null) {
            return [];
        }

        return array_values($this->chunks($scope)->where('c.generation_id', $evidence->generationId)->where('c.document_id', $evidence->documentId)
            ->whereBetween('c.sequence', [(int) $origin->sequence - $radius, (int) $origin->sequence + $radius])->orderBy('c.sequence')->get()
            ->map(fn (stdClass $row): Evidence => $this->evidence($row))->all());
    }

    private function documents(CorpusScope $scope): Builder
    {
        return $this->database->connection()->table('mc_documents as d')->join('mc_generations as g', function ($join): void {
            $join->on('g.id', '=', 'd.generation_id')->on('g.corpus_id', '=', 'd.corpus_id');
        })->whereIn('d.corpus_id', $scope->ids)->where('g.status', 'published')->whereNotNull('g.published_at')->select('d.*');
    }

    private function chunks(CorpusScope $scope, bool $activeOnly = false): Builder
    {
        $query = $this->database->connection()->table('mc_chunks as c')->join('mc_generations as g', function ($join): void {
            $join->on('g.id', '=', 'c.generation_id')->on('g.corpus_id', '=', 'c.corpus_id');
        })->join('mc_documents as d', function ($join): void {
            $join->on('d.id', '=', 'c.document_id')->on('d.generation_id', '=', 'c.generation_id')->on('d.corpus_id', '=', 'c.corpus_id');
        })->whereIn('c.corpus_id', $scope->ids)->where('g.status', 'published')->whereNotNull('g.published_at')
            ->select('c.id', 'c.corpus_id', 'c.generation_id', 'c.document_id', 'c.section_slug', 'c.heading', 'c.content', 'c.sequence', 'd.title as document_title');
        if ($activeOnly) {
            $query->join('mc_corpora as p', function ($join): void {
                $join->on('p.id', '=', 'c.corpus_id')->on('p.active_generation_id', '=', 'c.generation_id');
            });
        }

        return $query;
    }

    private function document(stdClass $row): ManualDocument
    {
        $rows = $this->database->connection()->table('mc_chunks')->where('generation_id', $row->generation_id)->where('corpus_id', $row->corpus_id)->where('document_id', $row->id)
            ->select('section_slug', 'heading', 'section_index')->distinct()->orderBy('section_index')->get();
        $sourceSections = $this->chunker->sections($row->markdown);
        $sections = [];
        foreach ($rows as $section) {
            $index = (int) $section->section_index;
            $source = $sourceSections[$index] ?? null;
            if ($source === null || $source['heading'] !== $section->heading) {
                throw new LogicException('Published section metadata does not match its frozen source.');
            }
            $sections[] = ['slug' => $section->section_slug, 'heading' => $section->heading, 'index' => $index, 'content' => $source['content']];
        }

        return new ManualDocument((int) $row->id, (int) $row->corpus_id, (int) $row->generation_id, $row->slug, $row->title, $row->markdown, $row->content_hash, $sections);
    }

    private function evidence(stdClass $row): Evidence
    {
        return new Evidence('g'.$row->generation_id.'-d'.$row->document_id.'-c'.$row->id, (int) $row->corpus_id, (int) $row->generation_id, (int) $row->document_id, $row->document_title, $row->section_slug, $row->heading, $row->content);
    }
}
