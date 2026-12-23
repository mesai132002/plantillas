{{--
    Componente: PAGINACIÓN «anterior / siguiente» (2026-12-14, A3a). Reutilizable con cualquier paginate() o simplePaginate().
    Props:  paginas  el paginador (conserva los filtros si se armó con ->withQueryString()) · que  lo que se cuenta («personas»)
            corta  (2026-12-22) solo flechas y «2 de 210», para ponerla en un encabezado
    Ejemplo: <x-ui.paginacion :paginas="$pagina" que="personas" />
    Estilos: .ui-paginacion
--}}
@props(['paginas', 'que' => 'registros', 'corta' => false])
@if($paginas->hasPages())
    <nav class="ui-paginacion" aria-label="Páginas">
        @if($paginas->previousPageUrl())<a class="ui-btn ui-btn-borde" href="{{ $paginas->previousPageUrl() }}" rel="prev" @if($corta) aria-label="Página anterior" @endif>{{ $corta ? '←' : '← Anterior' }}</a>@endif
        <span>
            Página {{ $paginas->currentPage() }}
            @if(method_exists($paginas, 'lastPage')) de {{ number_format($paginas->lastPage()) }}@unless($corta) · {{ number_format($paginas->total()) }} {{ $que }}@endunless @endif
        </span>
        @if($paginas->nextPageUrl())<a class="ui-btn ui-btn-borde" href="{{ $paginas->nextPageUrl() }}" rel="next" @if($corta) aria-label="Página siguiente" @endif>{{ $corta ? '→' : 'Siguiente →' }}</a>@endif
    </nav>
@endif
