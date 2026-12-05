<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>{{ $sourceLabel }}</title>
</head>
<body>
    <h2>{{ $sourceLabel }}</h2>
    <p><strong>Nombre:</strong> {{ $leadName }}</p>
    <p><strong>Apellido:</strong> {{ $leadSurname ?: '—' }}</p>
    <p><strong>Email:</strong> {{ $leadEmail ?: '—' }}</p>
    <p><strong>Teléfono:</strong> {{ $leadPhone ?: '—' }}</p>
    <p><strong>Negocio:</strong> {{ $leadBusiness ?: '—' }}</p>
    <p><strong>Fecha:</strong> {{ $submittedAt }}</p>
</body>
</html>
