@extends('emails.layouts.revision-alpha')

@section('content')
<tr>
	<td>
		<h2 style="color: #2a333d; margin: 0 0 12px 0; font-size: 22px; font-weight: 650">
			Invitación a la reunión
		</h2>
		<p style="color: #555; font-size: 16px; line-height: 1.6; margin: 0 0 16px 0">
			Hola{{ $guestName !== '' ? ' '.$guestName : '' }},
		</p>
		<p style="color: #555; font-size: 16px; line-height: 1.6; margin: 0 0 16px 0">
			Te invitaron a <strong style="color: #2a333d">{{ $title }}</strong>.
		</p>
		<p style="color: #2a333d; font-size: 16px; line-height: 1.6; margin: 0 0 20px 0">
			{{ $prompt }}
		</p>
		<p>Este enlace es personal. No lo reenvíes. Podés entrar sin cuenta, con cámara y micrófono apagados.</p>
		<p style="margin: 0 0 8px 0">
			<a href="{{ $url }}" style="display: inline-block; background: #e31013; color: #ffffff; font-size: 16px; font-weight: 700; text-decoration: none; padding: 12px 18px; border-radius: 6px">Entrar a la sala</a>
		</p>
		<p style="color: #777; font-size: 13px; line-height: 1.5; margin: 0">{{ $url }}</p>
	</td>
</tr>
@endsection
