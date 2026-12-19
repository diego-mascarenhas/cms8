<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('meeting_polls', function (Blueprint $table)
        {
            $table->id();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('title');
            $table->string('template', 64);
            $table->string('status', 16)->default('open');
            $table->foreignId('calendar_event_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->index(['team_id', 'status', 'id'], 'meeting_polls_team_status');
        });

        Schema::create('meeting_poll_slots', function (Blueprint $table)
        {
            $table->id();
            $table->foreignId('meeting_poll_id')->constrained()->cascadeOnDelete();
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->timestamps();
        });

        Schema::create('meeting_poll_guests', function (Blueprint $table)
        {
            $table->id();
            $table->foreignId('meeting_poll_id')->constrained()->cascadeOnDelete();
            $table->foreignId('contact_id')->constrained()->cascadeOnDelete();
            $table->json('available_slot_ids')->nullable();
            $table->timestamp('responded_at')->nullable();
            $table->timestamps();

            $table->unique(['meeting_poll_id', 'contact_id'], 'meeting_poll_guest_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('meeting_poll_guests');
        Schema::dropIfExists('meeting_poll_slots');
        Schema::dropIfExists('meeting_polls');
    }
};
