<?php

namespace Tests\Feature;

use App\Models\Message;
use App\Models\MessageVersion;
use App\Models\Team;
use Database\Seeders\MessageVersionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MessageVersionTest extends TestCase
{
    use RefreshDatabase;

    public function test_versions_preserve_content_and_the_subject_used_for_a_delivery(): void
    {
        $team = Team::factory()->create();
        $message = Message::query()->create([
            'team_id' => $team->id,
            'type_id' => 1,
            'name' => 'Original',
            'text' => 'Preview',
            'mail_html' => '<p>Original</p>',
            'metadata' => ['subjects' => ['A' => 'Original', 'B' => 'Hello {{name}}']],
        ]);
        $delivery = $message->deliveries()->create([
            'team_id' => $team->id,
            'contact_id' => 1,
        ]);
        $this->assertNull($delivery->messageVersion);
        $this->assertNull($delivery->subject);

        $this->seed(MessageVersionSeeder::class);
        $message->update(['mail_html' => '<p>Changed</p>', 'metadata' => null]);
        $this->seed(MessageVersionSeeder::class);
        $original = $message->versions()->sole();
        $this->assertSame('<p>Original</p>', $original->mail_html);
        $this->assertSame('Hello {{name}}', $original->metadata['subjects']['B']);
        $this->assertNull($message->fresh()->metadata);

        $latest = $message->versions()->create([
            'team_id' => $team->id,
            'version' => 2,
            'subject' => 'Changed',
            'mail_html' => $message->mail_html,
            'creator_id' => $team->user_id,
        ]);
        $delivery->update([
            'message_version_id' => $original->id,
            'subject_variant' => 'B',
            'subject' => 'Hello Alex',
        ]);

        $this->assertSame([2, 1], $message->versions()->pluck('version')->all());
        $this->assertTrue($latest->creator->is($team->owner));
        $this->assertTrue($delivery->fresh()->messageVersion->is($original));
        $this->assertSame('Hello Alex', $original->deliveries()->sole()->subject);
        $this->assertSame('B', $delivery->fresh()->subject_variant);
    }

    public function test_version_numbers_are_unique_per_message(): void
    {
        $version = MessageVersion::factory()->create();

        $this->expectException(QueryException::class);
        $version->replicate()->save();
    }

    public function test_a_version_must_belong_to_the_message_team(): void
    {
        $version = MessageVersion::factory()->create();
        $otherTeam = Team::factory()->create();

        $this->expectException(QueryException::class);
        $version->update(['team_id' => $otherTeam->id]);
    }

    public function test_deliveries_cannot_reference_another_message_version(): void
    {
        $version = MessageVersion::factory()->create();
        $other = MessageVersion::factory()->create(['team_id' => $version->team_id]);

        $this->expectException(QueryException::class);
        $version->message->deliveries()->create([
            'team_id' => $version->team_id,
            'message_version_id' => $other->id,
            'contact_id' => 1,
        ]);
    }
}
