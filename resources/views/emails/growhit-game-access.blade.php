<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Growhit Game</title>
</head>
<body style="margin:0;padding:0;background:#080e20;font-family:'Segoe UI',Roboto,Helvetica,Arial,sans-serif;">
@php
    $bulbs = ['#ffb339', '#36f1cd', '#ffda68', '#70dcff', '#ff846a', '#6ef5b1', '#ffb339', '#36f1cd', '#ffda68', '#70dcff', '#ff846a', '#6ef5b1', '#ffb339', '#36f1cd'];
@endphp
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#080e20;padding:24px 10px;">
        <tr>
            <td align="center">
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width:560px;border:2px solid #2a3f66;border-radius:18px;overflow:hidden;background:#0a1428;">
                    {{-- Arcade marquee + logo (one continuous board) --}}
                    <tr>
                        <td align="center" style="background:#12203c;padding:10px 16px 16px;">
                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
                                <tr>
                                    @foreach ($bulbs as $color)
                                        <td align="center" style="padding:2px 0 12px;">
                                            <span style="display:inline-block;width:10px;height:10px;border-radius:50%;background:{{ $color }};box-shadow:0 0 6px {{ $color }};font-size:0;line-height:0;">&nbsp;</span>
                                        </td>
                                    @endforeach
                                </tr>
                            </table>
                            <a href="{{ $gameUrl }}" style="text-decoration:none;">
                                <img src="{{ $logoUrl }}" alt="Growhit Game" height="44" style="height:44px;width:auto;display:block;margin:0 auto;border:0;">
                            </a>
                            <p style="margin:12px 0 0;font-size:12px;font-weight:700;letter-spacing:2.2px;text-transform:uppercase;color:#8c99b9;">
                                Arcade · Oficina · Equipo
                            </p>
                        </td>
                    </tr>

                    {{-- Office hero sprite --}}
                    <tr>
                        <td align="center" style="padding:8px 20px 0;background:#0a1428;">
                            <img src="{{ $sprites['office'] }}" alt="Oficina Growhit" width="120" height="120" style="display:block;margin:0 auto;border:0;image-rendering:pixelated;">
                        </td>
                    </tr>

                    <tr>
                        <td style="padding:18px 22px 6px;">
                            <p style="margin:0 0 12px;font-size:22px;line-height:1.25;font-weight:800;color:#fff7dc;text-align:center;">
                                ¡La oficina ya está prendida!
                            </p>
                            <p style="margin:0 0 16px;font-size:15px;line-height:1.55;color:#d5e0f5;text-align:center;">
                                Validá tu correo y entrá a armar tu avatar, tu equipo y tu jornada.
                                Hay leads por atender, XP por sumar y una barra de energía que no se llena sola.
                            </p>
                        </td>
                    </tr>

                    {{-- Prompt chips from attract mode --}}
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

                    {{-- Arcade CTA --}}
                    <tr>
                        <td align="center" style="padding:4px 22px 18px;">
                            <a href="{{ $link }}"
                               style="display:inline-block;padding:14px 26px;background:#ffda68;color:#281933 !important;text-decoration:none;border:3px solid #fff1a2;border-radius:8px;font-size:18px;font-weight:800;letter-spacing:0.3px;box-shadow:0 5px #ba572e, 0 8px #321d35;">
                                ¡Tocá para jugar!
                            </a>
                            <p style="margin:14px 0 0;font-size:13px;line-height:1.45;color:#8c99b9;text-align:center;">
                                Si ya tenés cuenta, el mismo enlace te lleva a iniciar sesión.
                            </p>
                        </td>
                    </tr>

                    <tr>
                        <td style="padding:0 22px 18px;">
                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#0d1830;border:1px solid #2a3f66;border-radius:12px;">
                                <tr>
                                    <td style="padding:12px 14px;font-size:13px;line-height:1.45;color:#c0d2ec;text-align:center;">
                                        Este pase vence en <strong style="color:#ffdb50;">30 minutos</strong>.
                                        Si no pediste entrar, podés ignorar este mensaje.
                                    </td>
                                </tr>
                            </table>
                        </td>
                    </tr>

                    <tr>
                        <td style="padding:10px 16px 20px;background:#12203c;">
                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
                                <tr>
                                    @foreach (array_reverse($bulbs) as $color)
                                        <td align="center" style="padding:2px 0 12px;">
                                            <span style="display:inline-block;width:10px;height:10px;border-radius:50%;background:{{ $color }};box-shadow:0 0 6px {{ $color }};font-size:0;line-height:0;">&nbsp;</span>
                                        </td>
                                    @endforeach
                                </tr>
                            </table>
                            <p style="margin:0 0 8px;font-size:12px;line-height:1.5;color:#8c99b9;text-align:center;">
                                Si el botón no abre, copiá y pegá este enlace:
                            </p>
                            <p style="margin:0;font-size:12px;line-height:1.5;word-break:break-all;text-align:center;">
                                <a href="{{ $link }}" style="color:#36f1cd;">{{ $link }}</a>
                            </p>
                            <p style="margin:16px 0 0;font-size:12px;color:#64748b;text-align:center;">
                                Growhit Game · Tu empresa, jugable
                            </p>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
