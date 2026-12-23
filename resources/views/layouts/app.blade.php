{{--
    Layout general (2026-12-07). Diseño: la maqueta original del tablero (vino, crema, dorado, arena; Playfair Display + Nunito).
    Estructura como SIMIT: layout + componentes reutilizables (resources/views/components/ui/*) + una hoja de estilos con variables
    (public/css/tablero-ui.css, --ui-*) + JS sin dependencias (public/js/tablero-ui.js). Sin Vite, sin npm, sin CDN de scripts.

    NOMBRE VISIBLE: todo lo que se lee sale de config/plantillas.php (marca, nombre, institución): en el servidor es «Plantillas».
    No escribir aquí el nombre interno del proyecto, ni en clases, ids o nombres de archivo que salen en el HTML.

    Secciones:  @section('titulo')  título de la pestaña y de la miga · @section('contenido')  la página
                @section('clase')  clase del <body> (2026-12-22): «ui-fija» = la página mide lo que la pantalla y solo se desplaza su lista
    Partes:     menú lateral (#ui-menu) · velo del teléfono (#ui-velo) · barra superior · contenido · pie · aviso flotante (#ui-aviso)
--}}
@php
    $marca = config('plantillas.marca');
    // 2026-12-09 (A2): la cuenta con sesión (o nadie). Sus permisos se leen UNA vez aquí y sirven al menú (x-ui.menu-enlace).
    $usuario = auth()->user();
    $permisos = $usuario?->clavesPermiso() ?? [];
    $rolesTexto = $usuario ? $usuario->roles()->orderBy('nombre')->pluck('nombre')->implode(' · ') : '';
    $visible = function (array $enlace) use ($usuario, $permisos) {
        $p = $enlace['permiso'] ?? null;
        return $p === null || ($usuario && ($p === '*' || array_intersect((array) $p, $permisos)));
    };
@endphp
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#5C113C">
    <meta name="robots" content="noindex, nofollow">
    <title>@yield('titulo', 'Inicio') | {{ $marca }} · {{ config('plantillas.institucion') }}</title>
    {{-- Letras del diseño (Google Fonts). Sin internet, el sitio usa las de respaldo del sistema (ver --ui-letra*) --}}
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Nunito:wght@400;600;700;800&family=Playfair+Display:wght@600;700;800&display=swap">
    <link rel="stylesheet" href="{{ asset('css/tablero-ui.css') }}?v={{ @filemtime(public_path('css/tablero-ui.css')) }}">
    @stack('estilos')
</head>
<body class="@yield('clase')">
<a class="ui-saltar" href="#ui-contenido">Saltar al contenido</a>
<div class="ui-app">

    {{-- MENÚ LATERAL. Entradas: config/plantillas.php → menu (grupo → enlaces). Cada enlace: x-ui.menu-enlace --}}
    <aside id="ui-menu" class="ui-menu" aria-label="Menú principal">
        {{-- Marca → GET / (route tablero) --}}
        <a class="ui-marca" href="{{ route('tablero') }}">
            <span class="ui-marca-letra" aria-hidden="true">{{ mb_substr($marca, 0, 1) }}</span>
            <span><b>{{ $marca }}</b><small>{{ config('plantillas.nombre') }}</small></span>
        </a>

        {{-- Menú según permisos (config/plantillas.php → menu → permiso). Sin sesión: solo lo público. --}}
        @foreach(config('plantillas.menu') as $grupo => $enlaces)
            @php $enlaces = array_filter($enlaces, $visible); @endphp
            @continue(! $enlaces)
            <p class="ui-menu-titulo">{{ $grupo }}</p>
            <nav class="ui-nav" aria-label="{{ $grupo }}">
                @foreach($enlaces as $enlace)
                    @php $sub = array_filter($enlace['sub'] ?? [], $visible); @endphp
                    @if($sub)
                        {{-- Sección con submenú (2026-12-23): abierta si se está en ella; la flecha la abre desde otra página --}}
                        @php $abierta = request()->routeIs(...($enlace['seccion'] ?? [$enlace['ruta']])); @endphp
                        <div @class(['ui-nav-seccion', 'abierta' => $abierta])>
                            <x-ui.menu-enlace :enlace="$enlace" :en-seccion="$abierta" />
                            <button type="button" class="ui-nav-flecha" data-submenu="sub-{{ $enlace['ancla'] }}" aria-controls="sub-{{ $enlace['ancla'] }}"
                                aria-expanded="{{ $abierta ? 'true' : 'false' }}" aria-label="Servicios de {{ $enlace['texto'] }}"><span aria-hidden="true">⌄</span></button>
                            <div id="sub-{{ $enlace['ancla'] }}" class="ui-nav-sub">
                                @foreach($sub as $hijo)
                                    <x-ui.menu-enlace :enlace="$hijo" />
                                @endforeach
                            </div>
                        </div>
                    @else
                        <x-ui.menu-enlace :enlace="$enlace" />
                    @endif
                @endforeach
            </nav>
        @endforeach

        <div class="ui-menu-pie">
            <b>{{ config('plantillas.institucion') }}</b>
            Administración municipal · {{ config('plantillas.entorno') }}<br>
            © {{ now()->year }} {{ $marca }}
        </div>
    </aside>
    <div id="ui-velo" class="ui-velo" hidden></div>

    <main class="ui-principal">
        <header class="ui-encabezado">
            <div class="ui-miga">
                {{-- Abre/cierra el menú en el teléfono (public/js/tablero-ui.js) --}}
                <button type="button" id="ui-menu-boton" class="ui-btn ui-btn-borde ui-solo-telefono" aria-controls="ui-menu" aria-expanded="false" aria-label="Abrir menú">☰</button>
                <span>{{ $marca }} / <b>@yield('titulo', 'Inicio')</b></span>
            </div>
            {{-- La cuenta y su rol (enlace a /mi-cuenta) y «Salir» (POST /salir). Sin sesión: «Entrar». --}}
            @if($usuario)
                <div class="ui-usuario">
                    <a class="ui-usuario-enlace" href="{{ route('mi-cuenta') }}" title="Mi cuenta">
                        <span class="ui-avatar" aria-hidden="true">{{ $usuario->iniciales() }}</span>
                        <span class="ui-usuario-datos">{{ $usuario->nombre }}<small>{{ $rolesTexto ?: 'Sin rol asignado' }}</small></span>
                    </a>
                    <form method="post" action="{{ route('salir') }}">
                        @csrf
                        <button type="submit" class="ui-btn ui-btn-borde">Salir</button>
                    </form>
                </div>
            @else
                <x-ui.boton tipo="vino" :href="route('entrar')">Entrar</x-ui.boton>
            @endif
        </header>

        <section id="ui-contenido" class="ui-contenido" tabindex="-1">
            <x-ui.mensajes />
            @yield('contenido')
        </section>

        <footer class="ui-pie">
            <span>{{ $marca }} · {{ config('plantillas.nombre') }}</span>
            <span>{{ config('plantillas.pie') }}</span>
        </footer>
    </main>
</div>

{{-- Aviso flotante: lo usan los botones y enlaces con data-aviso="texto" (public/js/tablero-ui.js → uiAviso) --}}
<div id="ui-aviso" class="ui-aviso" role="status" aria-live="polite"></div>
<script src="{{ asset('js/tablero-ui.js') }}?v={{ @filemtime(public_path('js/tablero-ui.js')) }}" defer></script>
@stack('scripts')
</body>
</html>
