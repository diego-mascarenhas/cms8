@include('emails.partials.growhit-game-shell-start')

<tr>
    <td style="padding:18px 22px 6px;">
        <p style="margin:0 0 12px;font-size:22px;line-height:1.25;font-weight:800;color:#fff7dc;text-align:center;">
            ¡Hola, {{ $displayName }}!
        </p>
        @if ($showBrandLine)
            <p style="margin:0 0 12px;font-size:15px;line-height:1.55;color:#d5e0f5;text-align:center;">
                <strong style="color:#fff7dc;">{{ $brand }}</strong><br>
                Ya tienes cuenta. Solo falta <strong style="color:#ffdb50;">tu contraseña</strong> (un clic).
            </p>
        @else
            <p style="margin:0 0 12px;font-size:15px;line-height:1.55;color:#d5e0f5;text-align:center;">
                Ya tienes cuenta. Solo falta <strong style="color:#ffdb50;">tu contraseña</strong> (un clic).
            </p>
        @endif
    </td>
</tr>
<tr>
    <td align="center" style="padding:8px 22px 18px;">
        <a href="{{ $resetUrl }}"
           style="display:inline-block;padding:14px 26px;background:#ffda68;color:#281933 !important;text-decoration:none;border:3px solid #fff1a2;border-radius:8px;font-size:18px;font-weight:800;letter-spacing:0.3px;box-shadow:0 5px #ba572e, 0 8px #321d35;">
            Activar acceso
        </a>
    </td>
</tr>

@include('emails.partials.growhit-game-shell-end')
