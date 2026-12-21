{{--
    Entrar (2026-12-09, A2). GET /entrar → SesionController@formulario; el formulario va a POST /entrar.
    Página sin menú (no hay sesión todavía), con la misma hoja de estilos. Todo lo que se lee sale de config/plantillas.php.
    2026-12-18 (A7b): se entra con el correo o con la matrícula (el campo se sigue llamando «email»).
--}}
@php $marca = config('plantillas.marca'); @endphp
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#5C113C">
    <meta name="robots" content="noindex, nofollow">
    <title>Entrar | {{ $marca }} · {{ config('plantillas.institucion') }}</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Nunito:wght@400;600;700;800&family=Playfair+Display:wght@600;700;800&display=swap">
    <link rel="stylesheet" href="{{ asset('css/tablero-ui.css') }}?v={{ @filemtime(public_path('css/tablero-ui.css')) }}">
</head>
<body class="ui-acceso">
<main class="ui-acceso-caja">
    <a class="ui-marca ui-acceso-marca" href="{{ route('tablero') }}">
        <span class="ui-marca-letra" aria-hidden="true">{{ mb_substr($marca, 0, 1) }}</span>
        <span><b>{{ $marca }}</b><small>{{ config('plantillas.nombre') }}</small></span>
    </a>

    <section class="ui-panel">
        <h1>Entrar</h1>
        <p class="ui-sub">{{ config('plantillas.institucion') }} · {{ config('plantillas.entorno') }}</p>

        <x-ui.mensajes :errores="false" />

        <form method="post" action="{{ route('entrar.enviar') }}" class="ui-form">
            @csrf
            <x-ui.campo etiqueta="Correo o matrícula" nombre="email" requerido autocomplete="username" autofocus maxlength="255" />
            <x-ui.campo etiqueta="Contraseña" nombre="password" tipo="password" requerido autocomplete="current-password" maxlength="255" />
            <label class="ui-casilla">
                <input type="checkbox" name="recordar" value="1" @checked(old('recordar'))>
                Mantener la sesión en este equipo
            </label>
            <button type="submit" class="ui-btn ui-btn-vino ui-btn-ancho">Entrar</button>
        </form>
        <p class="ui-pista ui-acceso-pista">¿Olvidaste tu contraseña o es tu primera vez? Pide a Recursos Humanos una contraseña temporal; al entrar la cambias por una tuya.</p>
    </section>

    <p class="ui-acceso-pie"><a href="{{ route('tablero') }}">← Volver a la portada</a></p>
</main>
</body>
</html>
