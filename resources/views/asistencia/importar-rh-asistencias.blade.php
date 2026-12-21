{{--
    Excel de RH: actualizar las asistencias (2026-12-21, A8b). GET /asistencia/importar/rh/asistencias/{subida}
    → Web\ImportacionRhController@asistencias (asistencia.importar + ver todas las áreas).
    Datos: $subida (id), $revision (nombre, hash, fechas [primera, última], resumen = CargaCapturasRh::cargar(soloRevisar)),
    $resultado (lo mismo ya cargado, o null), $nuevas (capturas por cargar), $puedeAplicar, $urlAsistencia.
    Antes: cuántas son nuevas por mes, cuántas ya estaban y cuáles se apartan con su porqué + Cargar (POST .rh.asistencias.aplicar)
    / Descartar (POST .rh.asistencias.descartar). Después: cada mes con lo que pasó y «Ver en la asistencia».
--}}
@extends('layouts.app')

@section('titulo', 'Excel de RH · asistencias')

@php
    $r = $revision['resumen'];
    $fecha = fn (?string $f) => $f ? \Carbon\Carbon::parse($f)->format('d/m/Y') : '—';
    $quien = fn (string $fuente) => $fuente === 'rh' ? 'RH' : 'Un área';
@endphp

@section('contenido')
    <div class="ui-bienvenida">
        <div>
            <p class="ui-volver"><a class="ui-enlace" href="{{ route('asistencia.importar') }}">← Importar</a></p>
            <h1>Actualizar las asistencias
                @if($resultado)<x-ui.estatus tipo="ok">Cargado</x-ui.estatus>@else<x-ui.estatus tipo="pendiente">Revisado, sin cargar</x-ui.estatus>@endif</h1>
            <p class="ui-sub">{{ $revision['nombre'] }} · hoja Capturas · del {{ $fecha($revision['fechas'][0] ?? null) }} al {{ $fecha($revision['fechas'][1] ?? null) }}
                · {{ number_format($r['total']) }} capturas</p>
        </div>
    </div>

    <x-ui.pasos-importar :paso="$resultado ? 3 : ($nuevas > 0 ? 3 : 2)" :hecho="(bool) $resultado" />

    @if($resultado)
        @php $cargadas = array_sum(array_column($resultado['lotes'], 'aplicadas')); @endphp
        <x-ui.panel titulo="Cargado" pista="Lo cargado queda «por validar»: «Lo que falta», en la asistencia, dice qué validar y cerrar.">
            <ul class="ui-efectos">
                <li class="ui-efecto-nuevo"><b>{{ number_format($cargadas) }}</b> capturas nuevas</li>
                @if(array_sum(array_column($resultado['lotes'], 'duplicadas')))<li class="ui-efecto-igual"><b>{{ number_format(array_sum(array_column($resultado['lotes'], 'duplicadas'))) }}</b> ya estaban así</li>@endif
                @if(array_sum(array_column($resultado['lotes'], 'conflictos')))<li class="ui-efecto-rh_gana"><b>{{ number_format(array_sum(array_column($resultado['lotes'], 'conflictos'))) }}</b> choques RH / área (gana RH)</li>@endif
            </ul>
            <div class="ui-tabla-caja">
                <table class="ui-tabla ui-tabla-corta">
                    <thead><tr><th scope="col">Mes</th><th scope="col">Capturó</th><th scope="col">Filas</th><th scope="col">Resultado</th><th scope="col">Cargadas</th></tr></thead>
                    <tbody>
                        @foreach($resultado['lotes'] as $l)
                            <tr><td data-et="Mes">{{ $l['mes'] }}</td><td data-et="Capturó">{{ $quien($l['fuente']) }}</td><td data-et="Filas">{{ number_format($l['filas']) }}</td>
                                <td data-et="Resultado"><x-ui.estatus :tipo="$l['estatus'] === 'aplicado' ? 'ok' : 'revision'">{{ $l['estatus'] === 'aplicado' ? 'Cargado' : ucfirst($l['estatus']) }}</x-ui.estatus>
                                    @if($l['id'])<a class="ui-enlace" href="{{ route('asistencia.importar.lote', $l['id']) }}">lote #{{ $l['id'] }}</a>@endif</td>
                                <td data-et="Cargadas">{{ number_format($l['aplicadas']) }}</td></tr>
                            @foreach($l['errores'] as $e)
                                <tr><td colspan="5" class="ui-cierre-falta">{{ $e }}</td></tr>
                            @endforeach
                        @endforeach
                    </tbody>
                </table>
            </div>
            @if($urlAsistencia)
                <p class="ui-importar-otra"><x-ui.boton tipo="vino" :href="$urlAsistencia">Ver en la asistencia →</x-ui.boton></p>
            @endif
        </x-ui.panel>
    @else
        <x-ui.panel :titulo="$nuevas > 0 ? 'Qué se va a cargar' : 'No hay nada nuevo'"
            :pista="number_format($r['ya_cargadas']).' ya estaban en el sistema y no se repiten.'">
            @if($r['lotes'])
                <div class="ui-tabla-caja">
                    <table class="ui-tabla ui-tabla-corta">
                        <thead><tr><th scope="col">Mes</th><th scope="col">Capturó</th><th scope="col">Capturas nuevas</th></tr></thead>
                        <tbody>
                            @foreach($r['lotes'] as $l)
                                <tr><td data-et="Mes">{{ $l['mes'] }}</td><td data-et="Capturó">{{ $quien($l['fuente']) }}</td><td data-et="Nuevas">{{ number_format($l['filas']) }}</td></tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @else
                <p class="ui-vacio">Todas las capturas de este archivo ya están en el sistema.</p>
            @endif
            @if($puedeAplicar)
                <form method="post" action="{{ route('asistencia.importar.rh.asistencias.aplicar', $subida) }}" class="ui-form ui-importar-aplicar"
                    data-confirmar="¿Cargar {{ number_format($nuevas) }} capturas nuevas? Quedan por validar.">
                    @csrf
                    <div class="ui-importar-botones">
                        <button type="submit" class="ui-btn ui-btn-vino">Cargar {{ number_format($nuevas) }} {{ $nuevas === 1 ? 'captura nueva' : 'capturas nuevas' }}</button>
                        <small class="ui-campo-ayuda">Un lote por mes, cada uno todo o nada. Si son muchas, puede tardar unos minutos.</small>
                    </div>
                </form>
            @endif
            <form method="post" action="{{ route('asistencia.importar.rh.asistencias.descartar', $subida) }}" class="ui-importar-descartar"
                data-confirmar="¿Descartar este archivo? No se carga nada.">
                @csrf
                <button type="submit" class="ui-btn ui-btn-borde ui-btn-peligro">Descartar</button>
            </form>
        </x-ui.panel>
    @endif

    @if($r['apartadas'])
        <x-ui.panel titulo="Capturas que no se cargan" class="ui-panel-espacio" pista="Siguen en el Excel: al corregirlas, se vuelve a subir y solo entran esas.">
            <ul class="ui-importar-notas">
                @foreach($r['apartadas'] as $porQue => $n)
                    <li><b>{{ number_format($n) }}</b> · {{ $porQue }}</li>
                @endforeach
            </ul>
            <details class="ui-plegable">
                <summary><span><b>Ejemplos</b><small>Hoja Capturas, renglón del Excel</small></span><span class="ui-plegable-flecha" aria-hidden="true">⌄</span></summary>
                <ul class="ui-importar-notas">@foreach($r['ejemplos'] as $e)<li>{{ $e }}</li>@endforeach</ul>
            </details>
        </x-ui.panel>
    @endif
@endsection
