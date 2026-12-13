<?php

namespace ManualsChatbot\Console;

use Illuminate\Console\Command;
use ManualsChatbot\Services\CorpusManager;
use ManualsChatbot\Services\Settings;
use Throwable;

final class SyncManuals extends Command
{
    protected $signature = 'manuals:sync {corpus : Corpus slug} {directory : Declared Markdown source directory} {--language=ro : Corpus language (ro or en)} {--allow-empty : Explicitly publish an empty source} {--with-embeddings : Explicitly allow configured embedding requests}';

    protected $description = 'Publish a complete manuals generation; provider work requires both configuration and an explicit option';

    public function handle(CorpusManager $manager, Settings $settings): int
    {
        if ($settings->enabled('embeddings_enabled') && ! $this->option('with-embeddings')) {
            $this->error('Embedding requests require --with-embeddings. Disable embeddings_enabled to publish keyword-only manuals.');

            return self::FAILURE;
        }
        if ($this->option('with-embeddings') && ! $settings->enabled('embeddings_enabled')) {
            $this->error('Enable and explicitly configure embeddings before using --with-embeddings.');

            return self::FAILURE;
        }
        try {
            /** @var string $slug */
            $slug = $this->argument('corpus');
            /** @var string $directory */
            $directory = $this->argument('directory');
            $language = $this->option('language');
            if (! is_string($language)) {
                $this->error('Language must be ro or en.');

                return self::FAILURE;
            }
            $corpus = $manager->ensureCorpus($slug, $language);
            $result = $manager->sync($corpus, $directory, (bool) $this->option('allow-empty'));
            $this->info('Generation '.$result->generationId.': '.$result->status.' ('.$result->documents.' documents, '.$result->chunks.' chunks).');

            return self::SUCCESS;
        } catch (Throwable) {
            $this->error('Manuals sync failed. Existing published manuals remain available. Verify source files and package configuration.');

            return self::FAILURE;
        }
    }
}
