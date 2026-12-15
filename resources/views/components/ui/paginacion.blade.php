{{--
    Componente: PAGINACIÓN «anterior / siguiente» (2026-12-14, A3a). Reutilizable con cualquier paginate() o simplePaginate().
    Props:  paginas  el paginador (conserva los filtros si se armó con ->withQueryString()) · que  lo que se cuenta («personas»)
    Ejemplo: <x-ui.paginacion :paginas="$pagina" que="personas" />
    Estilos: .ui-paginacion
--}}
@props(['paginas', 'que' => 'registros'])
@if($paginas->hasPages())
    <nav class="ui-paginacion" aria-label="Páginas">
        @if($paginas->previousPageUrl())<a class="ui-btn ui-btn-borde" href="{{ $paginas->previousPageUrl() }}" rel="prev">← Anterior</a>@endif
        <span>
            Página {{ $paginas->currentPage() }}
            @if(method_exists($paginas, 'lastPage')) de {{ $paginas->lastPage() }} · {{ number_format($paginas->total()) }} {{ $que }}@endif
        </span>
        @if($paginas->nextPageUrl())<a class="ui-btn ui-btn-borde" href="{{ $paginas->nextPageUrl() }}" rel="next">Siguiente →</a>@endif
    </nav>
@endif
