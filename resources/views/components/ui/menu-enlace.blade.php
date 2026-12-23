{{--
    Componente: ENLACE del menú lateral (layouts/app). 2026-12-07.
    Prop:  enlace  una entrada de config/plantillas.php → menu: texto, icono, ruta, ancla, modulo, api.
      - Con «ruta» (nombre de ruta web que ya existe): enlace normal; queda marcado si es la página actual.
      - Sin «ruta»: módulo en preparación → va a #ancla, lleva un punto arena («en preparación» para el lector de pantalla) y al tocarlo avisa (data-aviso).
        Para activarlo: crear su ruta web y poner su nombre en config/plantillas.php → menu → ruta.
    Con submenú (2026-12-23): en-seccion = se está en alguna página de la sección. La entrada de arriba solo queda marcada en la suya
    (y en la de una persona); en las demás lleva una marca tenue y la marcada es la del submenú.
    Ejemplo: <x-ui.menu-enlace :enlace="['texto' => 'Nómina', 'icono' => '▤', 'ruta' => null, 'ancla' => 'nomina']" />
    Estilos: public/css/tablero-ui.css (.ui-nav a).
--}}
@props(['enlace', 'enSeccion' => null])
@php
    $ruta = $enlace['ruta'] ?? null;
    $existe = $ruta && \Illuminate\Support\Facades\Route::has($ruta);
    $activo = $existe && ($enSeccion === null
        ? request()->routeIs($ruta, $ruta.'.*')   // 2026-12-15: también sus páginas hijas
        : request()->routeIs($ruta, $ruta.'.persona'));
@endphp
@if($existe)
    <a href="{{ route($ruta) }}" @if($activo) aria-current="page" @elseif($enSeccion) class="ui-nav-dentro" @endif>
        <span class="ui-nav-icono" aria-hidden="true">{{ $enlace['icono'] }}</span>{{ $enlace['texto'] }}
    </a>
@else
    <a href="#{{ $enlace['ancla'] }}" data-aviso="{{ $enlace['texto'] }} · módulo en preparación">
        <span class="ui-nav-icono" aria-hidden="true">{{ $enlace['icono'] }}</span>{{ $enlace['texto'] }}
        <span class="ui-pronto" title="En preparación"><span class="ui-oculto">(en preparación)</span></span>
    </a>
@endif
