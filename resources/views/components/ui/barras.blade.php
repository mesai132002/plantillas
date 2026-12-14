{{--
    Componente: GRÁFICA DE BARRAS PAREADAS (sin biblioteca). 2026-12-07. Reutilizable.
    Props:
      grupos   lista de ['etiqueta' => 'Sem. 18', 'asistencia' => 78, 'incidencias' => 15] (porcentajes 0–100)
      serieA   nombre de la serie vino (por omisión «Asistencia registrada») · serieB  la serie arena («Incidencias»)
    Cada barra trae su valor en title y en el texto para lector de pantalla.
    Datos de la portada: config/plantillas.php → demo.semanas (muestra) → App\Services\Tablero\Resumen.
    Estilos: .ui-barras, .ui-barra, .ui-leyenda
--}}
@props(['grupos', 'serieA' => 'Asistencia registrada', 'serieB' => 'Incidencias'])
<div class="ui-barras" role="img" aria-label="{{ $serieA }} e {{ mb_strtolower($serieB) }} por semana">
    @foreach($grupos as $g)
        @php $a = max(0, min(100, (int) $g['asistencia'])); $b = max(0, min(100, (int) $g['incidencias'])); @endphp
        <div class="ui-barras-grupo">
            <i class="ui-barra" style="height: {{ $a }}%" title="{{ $g['etiqueta'] }} · {{ $serieA }}: {{ $a }} %"></i>
            <i class="ui-barra ui-barra-b" style="height: {{ $b }}%" title="{{ $g['etiqueta'] }} · {{ $serieB }}: {{ $b }} %"></i>
        </div>
    @endforeach
</div>
<div class="ui-barras-etiquetas" aria-hidden="true">
    @foreach($grupos as $g)<span>{{ $g['etiqueta'] }}</span>@endforeach
</div>
<p class="ui-leyenda"><i></i> {{ $serieA }} <i class="ui-leyenda-b"></i> {{ $serieB }}</p>
