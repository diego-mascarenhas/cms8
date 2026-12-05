<?php

namespace App\Http\Controllers\Homes;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreGrowhitLandingLeadRequest;
use App\Mail\GrowhitLandingLeadMail;
use App\Models\Contact;
use App\Models\Team;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class GrowhitLandingLeadController extends Controller
{
    public function store(StoreGrowhitLandingLeadRequest $request): RedirectResponse
    {
        if (filled($request->input('leave_blank')))
        {
            return $this->sent('demo_form');
        }

        $intent = (string) $request->input('intent');
        $name = trim((string) $request->input('name'));
        $surname = trim((string) $request->input('surname', ''));
        $email = strtolower(trim((string) $request->input('email', '')));
        $phone = trim((string) $request->input('phone', ''));
        $business = trim((string) $request->input('business', ''));
        $source = $intent === 'call' ? 'Que lo llamemos (Growhit)' : 'Pedí una demo (Growhit)';
        $submittedAt = now()->timezone((string) config('app.timezone'))->format('Y-m-d H:i:s');

        $notified = $this->notify($name, $surname, $email, $phone, $business, $source, $submittedAt);
        $stored = $this->rememberContact($name, $surname, $email, $phone, $business, $source);

        if (! $notified && ! $stored)
        {
            return redirect()
                ->to(route('growhit').'#landingContact')
                ->withInput()
                ->with('growhit_lead_error', 'No pudimos enviar la consulta. Intentalo de nuevo.');
        }

        Log::channel('leads')->info(sprintf(
            '[%s] Growhit landing lead - Name: %s %s, Email: %s, Phone: %s, Business: %s, Source: %s',
            $submittedAt,
            $name,
            $surname !== '' ? $surname : '—',
            $email !== '' ? $email : '—',
            $phone !== '' ? $phone : '—',
            $business !== '' ? $business : '—',
            $source,
        ));

        return $this->sent($intent === 'call' ? 'call_me' : 'demo_form');
    }

    private function sent(string $label): RedirectResponse
    {
        return redirect()
            ->to(route('growhit').'#landingContact')
            ->with('growhit_lead_sent', true)
            ->with('growhit_lead_label', $label);
    }

    private function notify(
        string $name,
        string $surname,
        string $email,
        string $phone,
        string $business,
        string $source,
        string $submittedAt,
    ): bool {
        $recipient = trim((string) config('growhit.lead_notify_email'));

        if ($recipient === '' || ! str_contains($recipient, '@'))
        {
            return false;
        }

        Mail::to($recipient)->send(new GrowhitLandingLeadMail(
            $name,
            $source,
            $submittedAt,
            $surname !== '' ? $surname : null,
            $email !== '' ? $email : null,
            $phone !== '' ? $phone : null,
            $business !== '' ? $business : null,
        ));

        return true;
    }

    private function rememberContact(
        string $name,
        string $surname,
        string $email,
        string $phone,
        string $business,
        string $source,
    ): bool {
        $teamId = (int) config('growhit.lead_team_id');

        if ($teamId < 1)
        {
            return false;
        }

        $team = Team::query()->find($teamId);

        if (! $team)
        {
            Log::channel('leads')->warning('Growhit landing lead contact skipped: team not found.', [
                'team_id' => $teamId,
            ]);

            return false;
        }

        $digits = preg_replace('/\D/', '', $phone) ?? '';

        try
        {
            Contact::query()->create([
                'team_id' => $team->id,
                'name' => $name,
                'surname' => $surname !== '' ? $surname : null,
                'email' => $email !== '' ? $email : null,
                'phone' => $digits !== '' ? (int) $digits : null,
                'status_id' => 1,
                'creator_id' => $team->user_id,
                'responsible_id' => $team->user_id,
                'data' => [
                    'enterprise' => $business !== '' ? $business : 'Growhit',
                    'notes' => trim(implode("\n", array_filter([
                        'Nombre: '.$name,
                        $surname !== '' ? 'Apellido: '.$surname : null,
                        $email !== '' ? 'Email: '.$email : null,
                        $digits !== '' ? 'Teléfono: +'.$digits : null,
                        $business !== '' ? 'Negocio: '.$business : null,
                        'Origen: '.$source,
                    ]))),
                    'source' => $source,
                ],
            ]);
        } catch (\Throwable $exception)
        {
            Log::channel('leads')->error('Growhit landing lead contact was not stored.', [
                'team_id' => $team->id,
                'message' => $exception->getMessage(),
            ]);

            return false;
        }

        return true;
    }
}
