<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Eliminar Cuenta - Aura</title>
    <style>
        body { font-family: system-ui, -apple-system, sans-serif; max-width: 480px; margin: 50px auto; padding: 0 20px; color: #1e293b; }
        .card { border: 1px solid #e2e8f0; border-radius: 12px; padding: 24px; }
        label { display: block; margin-top: 12px; font-weight: 600; }
        input { width: 100%; padding: 10px; margin-top: 6px; border: 1px solid #cbd5e1; border-radius: 8px; box-sizing: border-box; }
        button { width: 100%; margin-top: 20px; padding: 12px; background: #dc2626; color: #fff; border: 0; border-radius: 8px; font-weight: 700; cursor: pointer; }
        .alert { padding: 12px; border-radius: 8px; margin-bottom: 16px; }
        .ok { background: #dcfce7; color: #166534; }
        .err { background: #fee2e2; color: #991b1b; }
    </style>
</head>
<body>
    <div class="card">
        <h1>Eliminar cuenta de Aura</h1>
        <p>Esta acción eliminará permanentemente tu perfil, progreso de cursos, puntuaciones, Aura Fox y sesiones activas.</p>

        @if(session('success'))
            <div class="alert ok">{{ session('success') }}</div>
        @endif
        @if($errors->any())
            <div class="alert err">{{ $errors->first() }}</div>
        @endif

        <form method="POST" action="/eliminar-cuenta">
            @csrf
            <label for="correo">Correo electrónico de tu cuenta</label>
            <input type="email" id="correo" name="correo" required>

            <label for="password">Contraseña actual</label>
            <input type="password" id="password" name="password" required>

            <button type="submit">Eliminar mi cuenta permanentemente</button>
        </form>
    </div>
</body>
</html>
