{{--
    Excel de RH: actualizar las asistencias (2026-12-21, A8b). GET /asistencia/importar/rh/asistencias/{subida}
    → Web\ImportacionRhController@asistencias (asistencia.importar + ver todas las áreas).
    2026-12-22: la revisión compara el Excel con lo que hay y enseña solo las DIFERENCIAS; la carga va por partes, con su avance.
    Datos: $subida (id) · $revision: nombre, fechas [primera, última], partes, resumen (CargaCapturasRh::preparar; en «grupos», por mes
    y por quién capturó: nuevas, cambian, choques, filas) · $progreso (a medias: hechas, capturas, mes; o null) · $resultado (lotes por
    mes, faltaron; o null) · $nuevas, $cambian, $choques, $porCargar · $puedeAplicar · $urlAsistencia.
    Antes: qué es nuevo, qué cambia (antes → ahora) y qué se aparta con su porqué + Cargar (POST .rh.asistencias.aplicar; con
    JavaScript, form[data-por-pasos]: public/js/tablero-ui.js, parte 11, una petición por parte) / Descartar (POST .descartar).
    A medias: hasta dónde llegó y «Seguir cargando». Después: cada mes con lo que pasó y «Ver en la asistencia».
--}}
@extends('layouts.app')

@section('titulo', 'Excel de RH · asistencias')

@php
    $r = $revision['resumen'];
    $fecha = fn (?string $f) => $f ? \Carbon\Carbon::parse($f)->format('d/m/Y') : '—';
    $quien = fn (string $fuente) => $fuente === 'rh' ? 'RH' : 'Un área';
    $cuantas = fn (int $n, string $una, string $varias) => $n > 0 ? number_format($n).' '.($n === 1 ? $una : $varias) : null;
    $que = collect([$cuantas($nuevas, 'captura nueva', 'capturas nuevas'), $cuantas($cambian, 'cambio', 'cambios'),
        $cuantas($choques, 'choque con RH', 'choques con RH')])->filter()->join(', ', ' y ');
    $hechas = $progreso['capturas'] ?? 0;
    $porciento = $porCargar > 0 ? (int) floor($hechas * 100 / $porCargar) : 0;
@endphp

@section('contenido')
    <div class="ui-bienvenida">
        <div>
            <p class="ui-volver"><a class="ui-enlace" href="{{ route('asistencia.importar') }}">← Importar</a></p>
            <h1>Actualizar las asistencias
                @if($resultado)<x-ui.estatus tipo="ok">Cargado</x-ui.estatus>
                @elseif($progreso)<x-ui.estatus tipo="revision">A medias</x-ui.estatus>
                @else<x-ui.estatus tipo="pendiente">Revisado, sin cargar</x-ui.estatus>@endif</h1>
            <p class="ui-sub">{{ $revision['nombre'] }} · hoja Capturas · del {{ $fecha($revision['fechas'][0] ?? null) }} al {{ $fecha($revision['fechas'][1] ?? null) }}
                · {{ number_format($r['total']) }} capturas</p>
        </div>
    </div>

    <x-ui.pasos-importar :paso="$resultado || $porCargar > 0 ? 3 : 2" :hecho="(bool) $resultado" aplicar="Por partes, con avance" />

    @if($resultado)
        @php $total = fn (string $campo) => array_sum(array_column($resultado['lotes'], $campo)); @endphp
        <x-ui.panel titulo="Cargado" pista="Lo cargado queda «por validar»: «Lo que falta», en la asistencia, dice qué validar y cerrar.">
            <ul class="ui-efectos">
                <li class="ui-efecto-nuevo"><b>{{ number_format($total('aplicadas')) }}</b> capturas cargadas</li>
                @if($total('duplicadas'))<li class="ui-efecto-igual"><b>{{ number_format($total('duplicadas')) }}</b> ya estaban así</li>@endif
                @if($total('conflictos'))<li class="ui-efecto-rh_gana"><b>{{ number_format($total('conflictos')) }}</b> choques RH / área (gana RH)</li>@endif
            </ul>
            <div class="ui-tabla-caja">
                <table class="ui-tabla ui-tabla-corta">
                    <thead><tr><th scope="col">Mes</th><th scope="col">Capturó</th><th scope="col">Capturas</th><th scope="col">Resultado</th><th scope="col">Cargadas</th></tr></thead>
                    <tbody>
                        @foreach($resultado['lotes'] as $l)
                            <tr><td data-et="Mes">{{ $l['mes'] }}</td><td data-et="Capturó">{{ $quien($l['fuente']) }}</td><td data-et="Capturas">{{ number_format($l['filas']) }}</td>
                                <td data-et="Resultado"><x-ui.estatus :tipo="$l['errores'] ? 'revision' : 'ok'">{{ $l['errores'] ? 'Faltó una parte' : 'Cargado' }}</x-ui.estatus>
                                    @foreach($l['rechazados'] as $lote)<a class="ui-enlace" href="{{ route('asistencia.importar.lote', $lote) }}">lote #{{ $lote }}</a> @endforeach</td>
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
        <x-ui.panel :titulo="$porCargar > 0 ? 'Qué se va a cargar' : 'No hay nada nuevo'"
            :pista="number_format($r['ya_cargadas']).' ya estaban en el sistema y no se repiten.'">
            @if($r['corregidas_aqui'])
                <p class="ui-pista ui-nota-tabla">{{ number_format($r['corregidas_aqui']) }} {{ $r['corregidas_aqui'] === 1 ? 'se corrigió' : 'se corrigieron' }} en el sistema
                    después de cargarse: se {{ $r['corregidas_aqui'] === 1 ? 'queda' : 'quedan' }} como {{ $r['corregidas_aqui'] === 1 ? 'está' : 'están' }}.</p>
            @endif
            @if($r['grupos'])
                <div class="ui-tabla-caja">
                    <table class="ui-tabla ui-tabla-corta">
                        <thead><tr><th scope="col">Mes</th><th scope="col">Capturó</th><th scope="col">Nuevas</th><th scope="col">Cambian</th><th scope="col">Choques (gana RH)</th></tr></thead>
                        <tbody>
                            @foreach($r['grupos'] as $g)
                                <tr><td data-et="Mes">{{ $g['mes'] }}</td><td data-et="Capturó">{{ $quien($g['fuente']) }}</td><td data-et="Nuevas">{{ number_format($g['nuevas']) }}</td>
                                    <td data-et="Cambian">{{ number_format($g['cambian']) }}</td><td data-et="Choques (gana RH)">{{ number_format($g['choques']) }}</td></tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @else
                <p class="ui-vacio">Todo lo que se puede cargar de este archivo ya está en el sistema.</p>
            @endif

            @if($puedeAplicar)
                <form method="post" action="{{ route('asistencia.importar.rh.asistencias.aplicar', $subida) }}" class="ui-form ui-importar-aplicar" data-por-pasos
                    @unless($progreso) data-confirmar="¿Cargar {{ $que }}? Todo queda por validar." @endunless>
                    @csrf
                    <div class="ui-avance" data-por-pasos-avance @unless($progreso) hidden @endunless>
                        <progress max="{{ $porCargar }}" value="{{ $hechas }}" aria-label="Avance de la carga">{{ $porciento }} %</progress>
                        <p data-por-pasos-estado role="status" aria-live="polite">Van {{ number_format($hechas) }} de {{ number_format($porCargar) }} capturas ({{ $porciento }} %).</p>
                    </div>
                    <div class="ui-importar-botones">
                        <button type="submit" class="ui-btn ui-btn-vino">{{ $progreso ? 'Seguir cargando' : 'Cargar '.$que }}</button>
                        <small class="ui-campo-ayuda">Se carga por partes y se ve el avance. Deja la página abierta; si se corta, se sigue donde iba y nada se repite.</small>
                    </div>
                </form>
            @endif
            <form method="post" action="{{ route('asistencia.importar.rh.asistencias.descartar', $subida) }}" class="ui-importar-descartar"
                data-confirmar="{{ $progreso ? '¿Dejar de cargar este archivo? Lo que ya se cargó se queda.' : '¿Descartar este archivo? No se carga nada.' }}">
                @csrf
                <button type="submit" class="ui-btn ui-btn-borde ui-btn-peligro">{{ $progreso ? 'Dejar de cargar' : 'Descartar' }}</button>
            </form>
        </x-ui.panel>

        @if($r['cambios'])
            <x-ui.panel titulo="Días que cambian" class="ui-panel-espacio"
                :pista="($cambian > count($r['cambios']) ? 'Los primeros '.count($r['cambios']).' de '.number_format($cambian).'. ' : '').'Lo de antes queda en el historial de cada día; lo que estaba validado se vuelve a validar.'">
                <div class="ui-tabla-caja ui-caja-alta">
                    <table class="ui-tabla ui-tabla-corta">
                        <thead><tr><th scope="col">Fila</th><th scope="col">Matrícula</th><th scope="col">Día</th><th scope="col">Hoy dice</th><th scope="col">El Excel dice</th></tr></thead>
                        <tbody>
                            @foreach($r['cambios'] as $c)
                                <tr><td data-et="Fila">{{ $c['fila'] }}</td><td data-et="Matrícula" class="ui-mono">{{ $c['matricula'] }}</td><td data-et="Día">{{ $fecha($c['fecha']) }}</td>
                                    <td data-et="Hoy dice"><span>{{ $c['antes'] }} <small class="ui-gris">({{ ['rh' => 'RH', 'area' => 'área', 'reloj' => 'reloj', 'sistema' => 'sistema'][$c['fuente']] ?? $c['fuente'] }}{{ $c['validado'] ? ', validado' : '' }})</small></span></td>
                                    <td data-et="El Excel dice"><b>{{ $c['ahora'] }}</b></td></tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </x-ui.panel>
        @endif
    @endif

    @if($r['apartadas'])
        <x-ui.panel titulo="Capturas que no se cargan" class="ui-panel-espacio" pista="Siguen en el Excel: al corregirlas, se vuelve a subir y solo entran esas.">
            <ul class="ui-importar-notas">
                @foreach($r['apartadas'] as $porQue => $n)
                    <li><b>{{ number_format($n) }}</b> · {{ $porQue }}</li>
                @endforeach
            </ul>
            <details class="ui-plegable ui-panel-espacio">
                <summary><span><b>Ejemplos</b><small>Hoja Capturas, renglón del Excel</small></span><span class="ui-plegable-flecha" aria-hidden="true">⌄</span></summary>
                <ul class="ui-importar-notas">@foreach($r['ejemplos'] as $e)<li>{{ $e }}</li>@endforeach</ul>
            </details>
        </x-ui.panel>
    @endif
@endsection
