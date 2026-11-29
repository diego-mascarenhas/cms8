@extends('emails.layouts.revision-alpha')

@section('content')
<tr>
	<td>
		<div style="text-align: center; margin-bottom: 30px">
			<h1 style="font-size: 28px; color: #2a333d; margin: 0; font-weight: 700">Seguí la charla</h1>
			<div
				style="
					width: 50px;
					height: 3px;
					background: linear-gradient(90deg, #36f1cd 0%, #ff1a1d 100%);
					margin: 15px auto;
				"
			></div>
		</div>
	</td>
</tr>

<tr>
	<td>
		<div
			style="
				background: linear-gradient(135deg, #f8f9fa 0%, #e9ecef 100%);
				border-radius: 12px;
				padding: 30px;
				margin: 20px 0;
			"
		>
			<p style="color: #555; font-size: 16px; line-height: 1.6; margin: 0">
				Abrí este enlace para volver al chat con lo que ya hablamos. Caduca en 20 minutos y sirve una sola vez.
			</p>
			<p style="text-align: center; margin: 28px 0 0 0">
				<a
					href="{{ $url }}"
					style="
						display: inline-block;
						background: #2a333d;
						color: #36f1cd;
						text-decoration: none;
						font-weight: 700;
						padding: 14px 28px;
						border-radius: 8px;
					"
				>Abrir el chat</a>
			</p>
		</div>
	</td>
</tr>

<tr>
	<td>
		<p style="color: #999; font-size: 12px; line-height: 1.5; margin: 0">
			Si no pediste este acceso, ignorá el correo.
		</p>
	</td>
</tr>
@endsection
