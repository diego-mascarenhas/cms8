<?php

namespace Tests\Feature;

use App\Enums\EmailFolder;
use App\Livewire\MailInbox;
use App\Models\Email;
use App\Models\Mailbox;
use App\Models\Team;
use App\Models\User;
use App\Services\GameExperienceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MailInboxComposeActionsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    }

    public function test_reply_to_selected_dispatches_compose_payload(): void
    {
        $user = $this->userWithTeam();
        $email = $this->createEmail($user->currentTeam, [
            'from_address' => 'Partner <partner@example.com>',
            'subject' => 'Hola',
            'body_text' => 'Mensaje de prueba',
        ]);

        Livewire::actingAs($user)
            ->test(MailInbox::class)
            ->call('selectEmail', $email->id)
            ->assertSet('selectedEmailId', $email->id)
            ->call('replyToSelected')
            ->assertDispatched('open-mail-compose', recipients: ['partner@example.com'], subject: 'Re: Hola', replyToId: $email->id);
    }

    public function test_only_a_sent_reply_to_the_visible_original_sender_earns_experience(): void
    {
        config(['mail.default' => 'array']);
        $user = $this->userWithTeam();
        $email = $this->createEmail($user->currentTeam, [
            'from_address' => 'Partner <partner@example.com>',
            'message_date' => now()->subMinutes(2),
        ])->refresh();
        $other = $this->createEmail($this->userWithTeam()->currentTeam, ['from_address' => $email->from_address]);
        $xp = $this->mock(GameExperienceService::class);
        $xp->shouldReceive('award')->once()->with(
            $email->team_id,
            $user->id,
            'email_reply',
            'email:'.$email->id,
            \Mockery::on(fn ($date): bool => $email->message_date->equalTo($date)),
        );

        $compose = ['to' => ['partner@example.com'], 'subject' => 'Re: Question', 'body' => 'Thanks'];
        $reply = ['reply_to_id' => $email->id] + $compose;
        $url = route('mail.compose-send');
        $this->actingAs($user)->postJson($url, $compose)->assertOk();
        $this->postJson($url, ['reply_to_id' => $other->id] + $compose)->assertOk();
        $this->postJson($url, ['to' => ['different@example.com']] + $reply)->assertOk();
        $this->postJson($url, $reply)->assertOk();
        Event::listen(MessageSending::class, fn (): bool => false);
        $this->postJson($url, $reply)->assertOk();
    }

    public function test_archive_and_spam_only_credit_actual_inbox_transitions(): void
    {
        $user = $this->userWithTeam();
        $team = $user->currentTeam;
        $email = $this->createEmail($team);
        $spam = $this->createEmail($team);
        $other = $this->createEmail($this->userWithTeam()->currentTeam);
        $xp = $this->mock(GameExperienceService::class);
        foreach ([$email, $spam] as $item)
        {
            $xp->shouldReceive('award')->once()->with($team->id, $user->id, 'email_archive', 'email:'.$item->id);
        }

        Livewire::actingAs($user)->test(MailInbox::class)
            ->set('selectedIds', [$email->id, $other->id])
            ->call('archiveSelected')
            ->call('archiveSingle', $email->id)
            ->call('moveSingleToSpam', $spam->id);

        $this->assertSame(EmailFolder::Archive, $email->refresh()->folder);
        $this->assertSame(EmailFolder::Spam, $spam->refresh()->folder);
        $this->assertSame(EmailFolder::Inbox, $other->refresh()->folder);
    }

    private function userWithTeam(): User
    {
        $user = User::factory()->withPersonalTeam()->create();
        $user->assignRole('admin');

        return $user;
    }

    private function createEmail(Team $team, array $attributes = []): Email
    {
        $mailbox = Mailbox::factory()->create([
            'team_id' => $team->id,
            'user_id' => null,
        ]);

        return Email::factory()->create(array_merge([
            'team_id' => $team->id,
            'mailbox_id' => $mailbox->id,
        ], $attributes));
    }
}
