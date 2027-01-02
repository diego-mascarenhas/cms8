<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $driver = Schema::getConnection()->getDriverName();

        if ($driver === 'pgsql')
        {
            DB::statement('CREATE EXTENSION IF NOT EXISTS vector');
        }

        Schema::create('knowledge_sources', function (Blueprint $table)
        {
            $table->id();
            $table->foreignId('team_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('source_type', 40);
            $table->string('source_key', 191);
            $table->string('title');
            $table->string('url', 500)->nullable();
            $table->string('locale', 20)->nullable();
            $table->string('permission', 20)->default('team');
            $table->string('content_hash', 64)->nullable();
            $table->timestamp('indexed_at')->nullable();
            $table->timestamps();

            $table->index(['team_id', 'source_type']);
            $table->unique(['team_id', 'source_type', 'source_key'], 'knowledge_sources_team_type_key_unique');
        });

        Schema::create('knowledge_documents', function (Blueprint $table)
        {
            $table->id();
            $table->foreignId('team_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('knowledge_source_id')->constrained('knowledge_sources')->cascadeOnDelete();
            $table->string('title');
            $table->longText('body');
            $table->string('content_hash', 64);
            $table->text('metadata')->nullable();
            $table->timestamps();

            $table->index(['team_id', 'knowledge_source_id']);
        });

        Schema::create('knowledge_chunks', function (Blueprint $table) use ($driver)
        {
            $table->id();
            $table->foreignId('team_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('knowledge_source_id')->constrained('knowledge_sources')->cascadeOnDelete();
            $table->foreignId('knowledge_document_id')->constrained('knowledge_documents')->cascadeOnDelete();
            $table->unsignedInteger('position')->default(0);
            $table->text('content');
            if ($driver !== 'pgsql')
            {
                $table->text('embedding')->nullable();
            }
            $table->unsignedInteger('token_count')->nullable();
            $table->timestamps();

            $table->index(['team_id', 'knowledge_source_id']);
        });

        if ($driver === 'pgsql')
        {
            $dimensions = (int) config('knowledge.embedding_dimensions', 1536);
            DB::statement('ALTER TABLE knowledge_chunks ADD COLUMN embedding vector('.$dimensions.')');
            DB::statement('CREATE INDEX knowledge_chunks_embedding_hnsw ON knowledge_chunks USING hnsw (embedding vector_cosine_ops)');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('knowledge_chunks');
        Schema::dropIfExists('knowledge_documents');
        Schema::dropIfExists('knowledge_sources');
    }
};
