<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Aviso de Privacidad - Aura</title>
    <style>
        body { font-family: system-ui, -apple-system, sans-serif; max-width: 820px; margin: 40px auto; padding: 0 20px; line-height: 1.6; color: #1e293b; }
        h1, h2 { color: #0f172a; }
    </style>
</head>
<body>
    <h1>Aviso de Privacidad de Aura</h1>
    <p><strong>Última actualización:</strong> {{ config('aura.policy_version') }}</p>
    <p>Aura es una plataforma educativa y de productividad gamificada diseñada para estudiantes de secundaria y preparatoria.</p>
    <h2>1. Datos que recopilamos</h2>
    <ul>
        <li>Datos de cuenta: nombre, nombre de usuario (@usuario), correo electrónico y contraseña cifrada con bcrypt.</li>
        <li>Progreso académico y de juego: nivel escolar, grado, avance en cursos, puntuaciones, retos y estado de Aura Fox.</li>
        <li>Imagen de perfil opcional: procesada y recortada en el servidor eliminando automáticamente metadatos EXIF y ubicación GPS.</li>
    </ul>
    <h2>2. Protección de menores y privacidad pública</h2>
    <p>En listados y rankings públicos únicamente se muestra tu @usuario y avatar, nunca tu nombre real ni correo electrónico.</p>
    <h2>3. Eliminación de cuenta y derechos</h2>
    <p>Puedes eliminar tu cuenta de forma permanente desde la app o en <a href="/eliminar-cuenta">nuestro portal web de eliminación</a>.</p>
    <h2>4. Contacto</h2>
    <p>Para dudas de privacidad escríbenos a soporte@aurasupport.net.</p>
</body>
</html>
