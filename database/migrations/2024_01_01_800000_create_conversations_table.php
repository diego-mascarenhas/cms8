<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('conversations', function (Blueprint $table)
        {
            $table->id();
            $table->string('message_sid')->nullable()->unique();
            $table->string('channel')->default('whatsapp'); // whatsapp, sms, email, etc.
            $table->string('from');
            $table->string('to');
            $table->text('body');
            $table->string('status')->default('received');
            $table->string('direction')->default('inbound');
            $table->json('media')->nullable();
            $table->json('metadata')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->onDelete('set null');
            $table->timestamps();
            $table->softDeletes();

            $table->index(['channel', 'from', 'to']);
            $table->index(['direction', 'status']);
            $table->index('created_at');
            $table->index(['channel', 'direction', 'created_at'], 'conversations_channel_direction_created_idx');
            $table->index(['channel', 'direction', 'from'], 'conversations_channel_direction_from_idx');
            $table->index(['channel', 'direction', 'to'], 'conversations_channel_direction_to_idx');
        });

        // Inbox list groups the team's messages by the other phone and reads MAX(created_at).
        // "from" and "to" stay quoted: both are reserved words.
        DB::statement('create index conversations_inbound_party_idx on conversations (channel, direction, "to", "from", created_at) where deleted_at is null');
        DB::statement('create index conversations_outbound_party_idx on conversations (channel, direction, "from", "to", created_at) where deleted_at is null');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('conversations');
    }
};
