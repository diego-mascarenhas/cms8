@php
    $bulbs = ['#ffb339', '#36f1cd', '#ffda68', '#70dcff', '#ff846a', '#6ef5b1', '#ffb339', '#36f1cd', '#ffda68', '#70dcff', '#ff846a', '#6ef5b1', '#ffb339', '#36f1cd'];
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Growhit Game</title>
</head>
<body style="margin:0;padding:0;background:#080e20;font-family:'Segoe UI',Roboto,Helvetica,Arial,sans-serif;">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#080e20;padding:24px 10px;">
        <tr>
            <td align="center">
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="max-width:560px;border:2px solid #2a3f66;border-radius:18px;overflow:hidden;background:#0a1428;">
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
                                <img src="{{ $logoUrl }}" alt="Growhit Game" width="246" height="48" style="width:246px;max-width:80%;height:auto;display:block;margin:0 auto;border:0;outline:none;-ms-interpolation-mode:bicubic;">
                            </a>
                            <p style="margin:12px 0 0;font-size:12px;font-weight:700;letter-spacing:0.4px;color:#8c99b9;">
                                Growhit Game · Tu empresa, jugable
                            </p>
                        </td>
                    </tr>
                    <tr>
                        <td align="center" style="padding:22px 20px 0;background:#0a1428;">
                            <img src="{{ $sprites['office'] }}" alt="Oficina Growhit" width="120" height="120" style="display:block;margin:0 auto;border:0;image-rendering:pixelated;">
                        </td>
                    </tr>
