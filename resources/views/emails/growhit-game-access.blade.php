@include('emails.partials.growhit-game-shell-start')

@php
    $kind = $kind ?? 'access';
    $headline = match ($kind) {
        'referral' => ($inviterName ?: 'Alguien').' te invita a Growhit Game',
        'teammate' => ($inviterName ?: 'Tu equipo').' te suma a la oficina',
        default => '¡La oficina ya está prendida!',
    };
    $body = match ($kind) {
        'referral' => 'Te recomendaron para armar tu propia oficina jugable: avatar, equipo, leads y energía. Cuando aceptes, ambos suman créditos de IA.',
        'teammate' => 'Te invitan a sumarte a '.($teamName ?: 'la empresa').' en Growhit Game'
            .($positionName ? ' como '.$positionName : '')
            .($areaName ? ' en '.$areaName : '')
            .'. Tocá el botón para validar tu correo y ocupar tu puesto.',
        default => 'Validá tu correo y entrá a armar tu avatar, tu equipo y tu jornada. Hay leads por atender, XP por sumar y una barra de energía que no se llena sola.',
    };
    $cta = match ($kind) {
        'teammate' => 'Unirme a la oficina',
        'referral' => 'Aceptar invitación',
        default => '¡Tocá para jugar!',
    };
@endphp

<tr>
    <td style="padding:18px 22px 6px;">
        <p style="margin:0 0 12px;font-size:22px;line-height:1.25;font-weight:800;color:#fff7dc;text-align:center;">
            {{ $headline }}
        </p>
        <p style="margin:0 0 16px;font-size:15px;line-height:1.55;color:#d5e0f5;text-align:center;">
            {{ $body }}
        </p>
    </td>
</tr>

@if ($kind === 'access')
<tr>
    <td style="padding:0 18px 18px;">
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
            <tr>
                @foreach ([
                    ['people', 'Armá tu equipo'],
                    ['projects', 'Liderá proyectos'],
                    ['orders', 'Prepará pedidos'],
                    ['credits', 'Sumá XP'],
                ] as [$key, $label])
                    <td width="25%" align="center" valign="top" style="padding:4px;">
                        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#10192d;border:1px solid #2a3f66;border-radius:10px;">
                            <tr>
                                <td align="center" style="padding:10px 6px;">
                                    <img src="{{ $sprites[$key] }}" alt="" width="40" height="40" style="display:block;margin:0 auto 6px;border:0;image-rendering:pixelated;">
                                    <span style="display:block;font-size:11px;line-height:1.3;font-weight:700;color:#c0d2ec;">{{ $label }}</span>
                                </td>
                            </tr>
                        </table>
                    </td>
                @endforeach
            </tr>
        </table>
    </td>
</tr>
@elseif ($kind === 'referral')
<tr>
    <td style="padding:0 18px 18px;">
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#10192d;border:1px solid #2a3f66;border-radius:12px;">
            <tr>
                <td align="center" style="padding:14px;">
                    <img src="{{ $sprites['credits'] }}" alt="" width="48" height="48" style="display:block;margin:0 auto 8px;border:0;image-rendering:pixelated;">
                    <p style="margin:0;font-size:14px;line-height:1.45;color:#c0d2ec;">
                        Al aceptar, vos y quien te invitó reciben <strong style="color:#ffdb50;">créditos de IA</strong>.
                    </p>
                </td>
            </tr>
        </table>
    </td>
</tr>
@else
<tr>
    <td style="padding:0 18px 18px;">
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#10192d;border:1px solid #2a3f66;border-radius:12px;">
            <tr>
                <td align="center" style="padding:14px;">
                    <img src="{{ $sprites['people'] }}" alt="" width="48" height="48" style="display:block;margin:0 auto 8px;border:0;image-rendering:pixelated;">
                    <p style="margin:0;font-size:14px;line-height:1.45;color:#c0d2ec;">
                        Vas a entrar al mismo equipo de <strong style="color:#fff7dc;">{{ $teamName ?: 'la empresa' }}</strong>
                        @if ($positionName)
                            en el puesto <strong style="color:#36f1cd;">{{ $positionName }}</strong>
                        @endif
                        .
                    </p>
                </td>
            </tr>
        </table>
    </td>
</tr>
@endif

<tr>
    <td align="center" style="padding:4px 22px 18px;">
        <a href="{{ $link }}"
           style="display:inline-block;padding:14px 26px;background:#ffda68;color:#281933 !important;text-decoration:none;border:3px solid #fff1a2;border-radius:8px;font-size:18px;font-weight:800;letter-spacing:0.3px;box-shadow:0 5px #ba572e, 0 8px #321d35;">
            {{ $cta }}
        </a>
        <p style="margin:14px 0 0;font-size:13px;line-height:1.45;color:#8c99b9;text-align:center;">
            Si ya tenés cuenta, el mismo enlace te lleva a iniciar sesión.
        </p>
    </td>
</tr>

@include('emails.partials.growhit-game-shell-end')
