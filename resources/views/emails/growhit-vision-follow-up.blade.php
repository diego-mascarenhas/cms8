<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Resumen de tu charla en Growhit</title>
</head>
<body style="font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; line-height: 1.6; color: #333; background-color: #f4f4f4; margin: 0; padding: 20px;">
    <div style="max-width: 640px; margin: 0 auto; background-color: #ffffff; border-radius: 8px; overflow: hidden;">
        <div style="background-color: #42bdac; color: #1c2635; padding: 24px 28px;">
            <h1 style="margin: 0; font-size: 22px; font-weight: 500;">Tu charla en Growhit</h1>
        </div>
        <div style="padding: 28px;">
            <p style="margin-top: 0;">Hola {{ $recipientName }},</p>
            <p>Te dejo el resumen de lo que hablamos en la sala de visión:</p>
            <div style="background-color: #f8f9fa; border-left: 4px solid #42bdac; padding: 16px 18px; margin: 20px 0; white-space: pre-wrap;">{{ $summary !== '' ? $summary : 'La conversación quedó registrada en tu ficha.' }}</div>
        </div>
    </div>
</body>
</html>
