<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function getConnection(): ?string
    {
        return config('manuals-chatbot.connection', 'pgsql');
    }

    public function up(): void
    {
        $schema = Schema::connection($this->getConnection());
        $schema->ensureVectorExtensionExists();
        DB::connection($this->getConnection())->statement('CREATE EXTENSION IF NOT EXISTS unaccent');
        $schema->create('mc_corpora', function (Blueprint $table): void {
            $table->id();
            $table->string('slug')->unique();
            $table->string('language', 8);
            $table->string('source_root_hash', 64)->nullable();
            $table->unsignedBigInteger('active_generation_id')->nullable();
            $table->unsignedBigInteger('desired_generation_id')->nullable();
            $table->unsignedBigInteger('revision')->default(0);
            $table->timestamps();
        });
        $schema->create('mc_generations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('corpus_id')->constrained('mc_corpora');
            $table->unsignedBigInteger('revision');
            $table->foreignId('expected_previous_generation_id')->nullable()->constrained('mc_generations');
            $table->string('source_hash', 64);
            $table->string('config_hash', 64);
            $table->json('configuration');
            $table->string('status', 20);
            $table->string('embedding_provider')->nullable();
            $table->string('embedding_model')->nullable();
            $table->unsignedInteger('embedding_dimensions')->nullable();
            $table->string('chunker_version', 32);
            $table->string('error')->nullable();
            $table->unsignedInteger('documents')->default(0);
            $table->unsignedInteger('chunks')->default(0);
            $table->timestamp('built_at')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
            $table->unique(['corpus_id', 'revision']);
        });
        $schema->table('mc_corpora', function (Blueprint $table): void {
            $table->foreign('active_generation_id')->references('id')->on('mc_generations');
            $table->foreign('desired_generation_id')->references('id')->on('mc_generations');
        });
        $schema->create('mc_documents', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('corpus_id')->constrained('mc_corpora');
            $table->foreignId('generation_id')->constrained('mc_generations');
            $table->text('source_path');
            $table->text('slug');
            $table->text('title');
            $table->string('content_hash', 64);
            $table->text('markdown');
            $table->json('frontmatter');
            $table->timestamps();
            $table->unique(['generation_id', 'source_path']);
        });
        $schema->create('mc_chunks', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('corpus_id')->constrained('mc_corpora');
            $table->foreignId('generation_id')->constrained('mc_generations');
            $table->foreignId('document_id')->constrained('mc_documents');
            $table->text('section_slug');
            $table->unsignedInteger('section_index');
            $table->text('heading');
            $table->text('content');
            $table->unsignedInteger('sequence');
            // Unconstrained dimensions preserve old published embedding spaces during reindex.
            $table->vector('embedding')->nullable();
            $table->string('config_hash', 64);
            $table->unsignedInteger('embedding_dimensions')->nullable();
            $table->timestamps();
            $table->unique(['document_id', 'sequence']);
            $table->index(['corpus_id', 'generation_id']);
        });
    }

    public function down(): void
    {
        $schema = Schema::connection($this->getConnection());
        $schema->dropIfExists('mc_chunks');
        $schema->dropIfExists('mc_documents');
        $schema->table('mc_corpora', function (Blueprint $table): void {
            $table->dropForeign(['active_generation_id']);
            $table->dropForeign(['desired_generation_id']);
        });
        $schema->dropIfExists('mc_generations');
        $schema->dropIfExists('mc_corpora');
    }
};
