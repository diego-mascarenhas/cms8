<?php

namespace Tests\Feature\Homes;

use App\Mail\GrowhitLandingLeadMail;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class GrowhitLandingLeadTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.public_home_route' => 'growhit',
            'app.public_home_path' => null,
            'growhit.lead_notify_email' => 'leads@growhit.test',
            'growhit.lead_team_id' => 0,
        ]);
    }

    public function test_demo_lead_sends_notification_and_redirects(): void
    {
        Mail::fake();

        $this->from(route('growhit'))
            ->post(route('growhit.lead.store'), [
                'intent' => 'demo',
                'name' => 'Ana',
                'surname' => 'Ruiz',
                'email' => 'ana@example.com',
                'phone' => '+34 613 194 131',
                'business' => 'Taller Norte',
            ])
            ->assertRedirect(route('growhit').'#landingContact')
            ->assertSessionHas('growhit_lead_sent', true)
            ->assertSessionHas('growhit_lead_label', 'demo_form');

        Mail::assertSent(GrowhitLandingLeadMail::class, function (GrowhitLandingLeadMail $mail): bool
        {
            return $mail->hasTo('leads@growhit.test')
                && $mail->leadName === 'Ana'
                && $mail->leadSurname === 'Ruiz'
                && $mail->leadEmail === 'ana@example.com'
                && $mail->leadPhone === '+34 613 194 131'
                && $mail->leadBusiness === 'Taller Norte'
                && $mail->sourceLabel === 'Pedí una demo (Growhit)';
        });
    }

    public function test_call_lead_sends_notification(): void
    {
        Mail::fake();

        $this->from(route('growhit'))
            ->post(route('growhit.lead.store'), [
                'intent' => 'call',
                'name' => 'Luis',
                'phone' => '+34613194131',
            ])
            ->assertRedirect(route('growhit').'#landingContact')
            ->assertSessionHas('growhit_lead_label', 'call_me');

        Mail::assertSent(GrowhitLandingLeadMail::class, function (GrowhitLandingLeadMail $mail): bool
        {
            return $mail->leadName === 'Luis'
                && $mail->leadEmail === null
                && $mail->sourceLabel === 'Que lo llamemos (Growhit)';
        });
    }

    public function test_demo_lead_requires_a_valid_email(): void
    {
        Mail::fake();

        $this->from(route('growhit'))
            ->post(route('growhit.lead.store'), [
                'intent' => 'demo',
                'name' => 'Ana',
                'surname' => 'Ruiz',
                'email' => 'not-an-email',
                'business' => 'Taller Norte',
            ])
            ->assertRedirect(route('growhit'))
            ->assertSessionHasErrors('email');

        Mail::assertNothingSent();
    }

    public function test_honeypot_does_not_send_mail(): void
    {
        Mail::fake();

        $this->from(route('growhit'))
            ->post(route('growhit.lead.store'), [
                'intent' => 'demo',
                'name' => 'Bot',
                'leave_blank' => 'filled',
            ])
            ->assertRedirect(route('growhit').'#landingContact')
            ->assertSessionHas('growhit_lead_sent', true);

        Mail::assertNothingSent();
    }
}
