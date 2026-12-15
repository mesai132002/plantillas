{{--
    Componente: ENLACE del menú lateral (layouts/app). 2026-12-07.
    Prop:  enlace  una entrada de config/plantillas.php → menu: texto, icono, ruta, ancla, modulo, api.
      - Con «ruta» (nombre de ruta web que ya existe): enlace normal; queda marcado si es la página actual.
      - Sin «ruta»: módulo en preparación → va a #ancla, lleva un punto arena («en preparación» para el lector de pantalla) y al tocarlo avisa (data-aviso).
        Para activarlo: crear su ruta web y poner su nombre en config/plantillas.php → menu → ruta.
    Ejemplo: <x-ui.menu-enlace :enlace="['texto' => 'Nómina', 'icono' => '▤', 'ruta' => null, 'ancla' => 'nomina']" />
    Estilos: public/css/tablero-ui.css (.ui-nav a).
--}}
@props(['enlace'])
@php
    $ruta = $enlace['ruta'] ?? null;
    $existe = $ruta && \Illuminate\Support\Facades\Route::has($ruta);
    $activo = $existe && request()->routeIs($ruta, $ruta.'.*');   // 2026-12-15: también sus páginas hijas (asistencia.persona)
@endphp
@if($existe)
    <a href="{{ route($ruta) }}" @if($activo) aria-current="page" @endif>
        <span class="ui-nav-icono" aria-hidden="true">{{ $enlace['icono'] }}</span>{{ $enlace['texto'] }}
    </a>
@else
    <a href="#{{ $enlace['ancla'] }}" data-aviso="{{ $enlace['texto'] }} · módulo en preparación">
        <span class="ui-nav-icono" aria-hidden="true">{{ $enlace['icono'] }}</span>{{ $enlace['texto'] }}
        <span class="ui-pronto" title="En preparación"><span class="ui-oculto">(en preparación)</span></span>
    </a>
@endif
