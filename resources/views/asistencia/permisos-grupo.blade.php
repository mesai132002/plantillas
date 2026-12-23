{{--
    Registro en grupo (2026-12-23). GET /asistencia/permisos/grupo/{grupo} → Web\PermisosController@grupo (asistencia.capturar; solo quien
    lo preparó). Antes de aceptar: qué, a quiénes, cuándo y qué días ya tienen registro. Luego «Registrar» va por partes (POST
    .grupo.registrar; form[data-por-pasos], JS parte 11) y la misma página enseña el resultado.
    Datos: $grupo (id) · $g (PermisosEnGrupo::leer: tipo, desde, hasta, horas, folio, motivo, quien, ids, no_estan, ajenas, en_calendario) ·
           $avance (hechas, registradas, dias, sin_tocar, omitidas, ejemplos; null = sin empezar) · $total · $listo ·
           $revision (registros por letra, encimadas) · $muestra (primeras personas) · $tipo (texto) · $autoriza.
--}}
@extends('layouts.app')

@section('titulo', 'Registrar en grupo')

@php
    $fecha = fn (string $f) => \Carbon\Carbon::parse($f)->format('d/m/Y');
    $cuando = $g['desde'] === $g['hasta'] ? $fecha($g['desde']) : $fecha($g['desde']).' al '.$fecha($g['hasta']);
    if ($g['hora_inicio']) {
        $cuando .= ', '.$g['hora_inicio'].'–'.$g['hora_fin'];
    }
    $gente = number_format($total).' '.($total === 1 ? 'persona' : 'personas');
@endphp

@section('contenido')
    <div class="ui-bienvenida">
        <div>
            <p class="ui-volver"><a class="ui-enlace" href="{{ route('asistencia.permisos', ['dia' => $g['desde']]) }}">← Inhábiles y permisos</a></p>
            <h1>{{ $tipo }}: {{ $g['quien'] }}
                @if($listo)<x-ui.estatus tipo="ok">Registrado</x-ui.estatus>
                @elseif($avance)<x-ui.estatus tipo="revision">A medias</x-ui.estatus>
                @else<x-ui.estatus tipo="pendiente">Sin guardar</x-ui.estatus>@endif</h1>
            <p class="ui-sub">{{ $cuando }} · {{ $gente }} · {{ $g['motivo'] }}@if($g['folio']) · folio {{ $g['folio'] }}@endif</p>
        </div>
    </div>

    @if($listo)
        <x-ui.panel titulo="Qué se registró" :pista="$autoriza ? 'Quedó autorizado. Los días están por validar.' : 'Queda por autorizar por RH. Los días están por validar.'">
            <ul class="ui-efectos">
                <li class="ui-efecto-nuevo"><b>{{ number_format($avance['registradas']) }}</b> {{ $avance['registradas'] === 1 ? 'persona' : 'personas' }}</li>
                <li class="ui-efecto-nuevo"><b>{{ number_format($avance['dias']) }}</b> {{ $avance['dias'] === 1 ? 'día' : 'días' }} con su letra</li>
                @if($avance['sin_tocar'])<li class="ui-efecto-igual"><b>{{ number_format($avance['sin_tocar']) }}</b> días que ya tenían registro, sin tocar</li>@endif
                @if($avance['omitidas'])<li class="ui-efecto-rh_gana"><b>{{ number_format($avance['omitidas']) }}</b> personas sin registrar</li>@endif
            </ul>
            <p class="ui-importar-otra"><x-ui.boton tipo="vino" :href="route('asistencia.permisos', ['dia' => $g['desde']])">Ver en el calendario →</x-ui.boton></p>
        </x-ui.panel>
        @if($avance['ejemplos'])
            <x-ui.panel class="ui-panel-espacio" titulo="A quién no se registró, y por qué"
                :pista="$avance['omitidas'] > count($avance['ejemplos']) ? 'Las primeras '.count($avance['ejemplos']).' de '.number_format($avance['omitidas']) : null">
                <div class="ui-tabla-caja ui-caja-alta">
                    <table class="ui-tabla ui-tabla-corta">
                        <thead><tr><th scope="col">Matrícula</th><th scope="col">Por qué</th></tr></thead>
                        <tbody>@foreach($avance['ejemplos'] as [$matricula, $porQue])<tr><td data-et="Matrícula" class="ui-mono">{{ $matricula }}</td><td data-et="Por qué">{{ $porQue }}</td></tr>@endforeach</tbody>
                    </table>
                </div>
            </x-ui.panel>
        @endif
    @else
        <x-ui.panel titulo="Revisa antes de guardar" :pista="$avance ? 'Se quedó a medias: al seguir, nadie se repite.' : 'Todavía no se guarda nada.'">
            <ul class="ui-lista-simple">
                <li><b>{{ $gente }}</b>: {{ $muestra->map(fn ($e) => $e->matricula.' '.$e->nombre_completo)->implode(', ') }}{{ $total > $muestra->count() ? '…' : '' }}</li>
                <li>Cada quien recibe la letra en sus días laborables, según su horario.</li>
                @if($revision && $revision['registros'])
                    <li>Ya hay {{ number_format(array_sum($revision['registros'])) }} registros en esas fechas ({{ collect($revision['registros'])->map(fn ($n, $c) => number_format($n).' «'.$c.'»')->implode(', ') }}).
                        {{ $g['hora_inicio'] ? 'Los que sigan por validar cambian a «PEH» y conservan sus horas.' : 'Esos días se quedan como están.' }}</li>
                @endif
                @if($revision && $revision['encimadas'])
                    <li>{{ number_format($revision['encimadas']) }} {{ $revision['encimadas'] === 1 ? 'persona ya tiene' : 'personas ya tienen' }} otro permiso en esas fechas: no se {{ $revision['encimadas'] === 1 ? 'le' : 'les' }} registra este.</li>
                @endif
                @if($g['en_calendario'])<li>El día queda marcado como inhábil en los calendarios.</li>@endif
                <li>{{ $autoriza ? 'Queda autorizado.' : 'Queda por autorizar por RH.' }} Después puedes cambiar el día de cualquier persona, o anular todo el grupo.</li>
            </ul>
            @if($g['no_estan'])<x-ui.aviso titulo="No existen:">{{ implode(', ', array_slice($g['no_estan'], 0, 60)) }}{{ count($g['no_estan']) > 60 ? '…' : '' }}</x-ui.aviso>@endif
            @if($g['ajenas'])<x-ui.aviso titulo="No están en tus áreas ese día:">{{ implode(', ', array_slice($g['ajenas'], 0, 60)) }}{{ count($g['ajenas']) > 60 ? '…' : '' }}</x-ui.aviso>@endif

            <form method="post" action="{{ route('asistencia.permisos.grupo.registrar', $grupo) }}" class="ui-form ui-importar-aplicar" data-por-pasos data-por-pasos-que="personas"
                @unless($avance) data-confirmar="¿Registrar {{ mb_strtolower($tipo) }} a {{ $gente }}, {{ $cuando }}?" @endunless>
                @csrf
                <x-ui.avance-pasos :total="$total" :hechas="$avance['hechas'] ?? 0" />
                <div class="ui-importar-botones">
                    <button type="submit" class="ui-btn ui-btn-vino">{{ $avance ? 'Seguir' : 'Registrar a '.$gente }}</button>
                </div>
            </form>
            <form method="post" action="{{ route('asistencia.permisos.grupo.descartar', $grupo) }}" class="ui-importar-descartar"
                data-confirmar="{{ $avance ? '¿Dejarlo así? Lo que ya se registró se queda.' : '¿Descartar? No se guarda nada.' }}">
                @csrf
                <button type="submit" class="ui-btn ui-btn-borde">{{ $avance ? 'Dejarlo así' : 'Descartar' }}</button>
            </form>
        </x-ui.panel>
    @endif
@endsection
