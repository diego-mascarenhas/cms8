<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Pedido {{ $orderNumber }}</title>
    <style>
        body { margin: 0; padding: 24px 12px; background: #f4f1ea; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; color: #142018; line-height: 1.5; }
        .wrap { max-width: 560px; margin: 0 auto; background: #fff; border-radius: 16px; overflow: hidden; }
        .pad { padding: 28px 24px; }
        .logo { display: block; max-width: 180px; max-height: 72px; margin: 0 0 20px; }
        h1 { margin: 0 0 8px; font-size: 20px; font-weight: 600; }
        p { margin: 0 0 14px; font-size: 15px; color: #3d4a42; }
        table { width: 100%; border-collapse: collapse; margin: 8px 0 16px; }
        th, td { text-align: left; padding: 8px 0; border-bottom: 1px solid #e8e2d4; font-size: 14px; }
        th { color: #5d6b60; font-weight: 600; }
        td.num, th.num { text-align: right; }
        .total { text-align: right; font-size: 16px; font-weight: 700; margin: 0 0 8px; }
        .btn-wrap { text-align: center; margin: 24px 0 4px; }
        a.btn { display: inline-block; padding: 12px 24px; background: #1f5c45; color: #ffffff !important; text-decoration: none; border-radius: 16px; font-weight: 700; font-size: 15px; }
    </style>
</head>
<body>
    <div class="wrap">
        <div class="pad">
            @if ($logoUrl !== '')
                <img class="logo" src="{{ $logoUrl }}" alt="{{ $businessName }}">
            @endif
            <h1>Hola {{ $recipientName }},</h1>
            <p>{{ $businessName }} te comparte el pedido {{ $orderNumber }}.</p>
            @if ($lines !== [])
                <table>
                    <thead>
                        <tr>
                            <th>Producto</th>
                            <th class="num">Cant.</th>
                            <th class="num">Importe</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($lines as $line)
                            <tr>
                                <td>{{ $line['name'] }}</td>
                                <td class="num">{{ $line['quantity'] }}</td>
                                <td class="num">{{ $line['amount'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
                <p class="total">Total {{ $total }}</p>
            @endif
            <div class="btn-wrap">
                <a class="btn" href="{{ $publicUrl }}">Ver pedido</a>
            </div>
        </div>
    </div>
</body>
</html>
