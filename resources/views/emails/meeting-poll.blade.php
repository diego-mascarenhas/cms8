@extends('emails.layouts.revision-alpha')

@section('content')
<tr>
	<td>
		<h2 style="color: #2a333d; margin: 0 0 12px 0; font-size: 22px; font-weight: 650">
			Indicá tu disponibilidad
		</h2>
		<p style="color: #555; font-size: 16px; line-height: 1.6; margin: 0 0 16px 0">
			Hola{{ $guestName !== '' ? ' '.$guestName : '' }},
		</p>
		<p style="color: #555; font-size: 16px; line-height: 1.6; margin: 0 0 16px 0">
			Te invitaron a la reunión <strong style="color: #2a333d">{{ $title }}</strong>.
			Elegí las fechas en las que podés participar.
		</p>
		<ul style="color: #2a333d; font-size: 16px; line-height: 1.6; margin: 0 0 20px 0; padding-left: 18px">
			@foreach ($dates as $date)
				<li>{{ $date }}</li>
			@endforeach
		</ul>
		<p style="margin: 0 0 8px 0">
			<a href="{{ $url }}" style="display: inline-block; background: #e31013; color: #ffffff; font-size: 16px; font-weight: 700; text-decoration: none; padding: 12px 18px; border-radius: 6px">Marcar disponibilidad</a>
		</p>
		<p style="color: #777; font-size: 13px; line-height: 1.5; margin: 0">Este enlace es personal. No lo reenvíes.</p>
		<p style="color: #777; font-size: 13px; line-height: 1.5; margin: 8px 0 0 0">{{ $url }}</p>
	</td>
</tr>
@endsection
