<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Asistente de WhatsApp desactivado</title>
</head>
<body>
    <h2>Asistente de WhatsApp desactivado</h2>
    <p>Para evitar un bucle, desactivamos las respuestas automáticas de <strong>{{ $teamName }}</strong> para el número <strong>+{{ $phone }}</strong>.</p>
    <p><strong>Motivo:</strong> {{ $reason->description() }}</p>
    <p>Los mensajes y adjuntos siguen llegando y podés responder manualmente.</p>
    <p>El asistente seguirá desactivado hasta que lo reactives manualmente desde el chat o la ficha del contacto.</p>
    <p><a href="{{ route('chat.index', ['phone' => $phone]) }}">Revisar la conversación</a></p>
</body>
</html>
