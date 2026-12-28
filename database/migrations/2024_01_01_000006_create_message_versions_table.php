<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('message_versions'))
        {
            return;
        }

        Schema::table('messages', function (Blueprint $table): void
        {
            $table->unique(['id', 'team_id'], 'msg_id_team_uq');
        });

        Schema::create('message_versions', function (Blueprint $table): void
        {
            $table->id();
            $table->foreignId('team_id');
            $table->foreignId('message_id');
            $table->unsignedInteger('version');
            $table->text('subject');
            $table->longText('mail_html');
            $table->jsonb('metadata')->nullable();
            $table->foreignId('creator_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->foreign(['message_id', 'team_id'], 'mv_message_team_fk')
                ->references(['id', 'team_id'])->on('messages')->cascadeOnDelete();
            $table->unique(['message_id', 'version'], 'mv_message_version_uq');
            $table->unique(['id', 'message_id', 'team_id'], 'mv_delivery_ref_uq');
            $table->index('team_id', 'mv_team_idx');
        });

        if (Schema::hasColumn('message_deliveries', 'message_version_id'))
        {
            Schema::table('message_deliveries', function (Blueprint $table): void
            {
                $table->foreign(['message_version_id', 'message_id', 'team_id'], 'md_version_fk')
                    ->references(['id', 'message_id', 'team_id'])->on('message_versions');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('message_deliveries', 'message_version_id'))
        {
            Schema::table('message_deliveries', function (Blueprint $table): void
            {
                $table->dropForeign(Schema::getConnection()->getDriverName() === 'sqlite'
                    ? ['message_version_id', 'message_id', 'team_id']
                    : 'md_version_fk');
            });
        }

        Schema::dropIfExists('message_versions');
        Schema::table('messages', function (Blueprint $table): void
        {
            $table->dropUnique('msg_id_team_uq');
        });
    }
};
