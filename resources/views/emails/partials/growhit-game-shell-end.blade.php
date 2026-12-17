@php
    $bulbs = ['#ffb339', '#36f1cd', '#ffda68', '#70dcff', '#ff846a', '#6ef5b1', '#ffb339', '#36f1cd', '#ffda68', '#70dcff', '#ff846a', '#6ef5b1', '#ffb339', '#36f1cd'];
@endphp
                    <tr>
                        <td style="padding:0 22px 18px;">
                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#0d1830;border:1px solid #2a3f66;border-radius:12px;">
                                <tr>
                                    <td style="padding:12px 14px;font-size:13px;line-height:1.45;color:#c0d2ec;text-align:center;">
                                        @if (filled($notice ?? null))
                                            {{ $notice }}
                                        @else
                                            Este pase vence en <strong style="color:#ffdb50;">30 minutos</strong>.
                                            Si no pediste entrar, podés ignorar este mensaje.
                                        @endif
                                    </td>
                                </tr>
                            </table>
                        </td>
                    </tr>
                    <tr>
                        <td align="center" style="padding:10px 16px 22px;background:#12203c;">
                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
                                <tr>
                                    @foreach (array_reverse($bulbs) as $color)
                                        <td align="center" style="padding:2px 0 14px;">
                                            <span style="display:inline-block;width:10px;height:10px;border-radius:50%;background:{{ $color }};box-shadow:0 0 6px {{ $color }};font-size:0;line-height:0;">&nbsp;</span>
                                        </td>
                                    @endforeach
                                </tr>
                            </table>
                            <p style="margin:0 0 12px;font-size:12px;line-height:1.4;color:#8c99b9;text-align:center;">
                                © {{ date('Y') }} Growhit Game
                            </p>
                            <img src="{{ $footerLogos['revisionalpha'] }}" alt="REVISION ALPHA" height="30" style="height:30px;width:auto;display:block;margin:0 auto;border:0;">
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
