{{--
    Excel de RH: actualizar el personal (2026-12-21, A8b). GET /asistencia/importar/rh/personal/{lote} → Web\ImportacionRhController@personal
    (asistencia.importar + ver todas las áreas + personal.editar).
    Datos: $lote (lotes_plantilla), $conteos (personas, organizacion, horarios, periodos, desde, avisos; y «resultado» después de aplicar),
    $errores, $altas, $cambios, $yaNoVienen (lote_plantilla_filas), $puedeAplicar.
    Según el estado: revisado → qué va a pasar + Aplicar (POST .rh.personal.aplicar) / Descartar (POST .rh.personal.descartar), con
    confirmación (data-confirmar); con errores → cuáles y «Subir el archivo corregido»; aplicado → lo que pasó (cuentas, horarios,
    periodos, comprobación de horarios).
--}}
@extends('layouts.app')

@section('titulo', 'Excel de RH · personal')

@php
    $p = $conteos['personas'] ?? [];
    $o = $conteos['organizacion'] ?? [];
    $h = $conteos['horarios'] ?? [];
    $pe = $conteos['periodos'] ?? [];
    $res = $conteos['resultado'] ?? null;
    $conErrores = $errores->isNotEmpty();
    $estados = ['revisado' => ['Revisado, sin aplicar', 'pendiente'], 'aplicado' => ['Aplicado', 'ok'], 'descartado' => ['Descartado', 'revision']];
    [$textoEstado, $tipoEstado] = $estados[$lote->estatus] ?? [$lote->estatus, 'pendiente'];
@endphp

@section('contenido')
    <div class="ui-bienvenida">
        <div>
            <p class="ui-volver"><a class="ui-enlace" href="{{ route('asistencia.importar') }}">← Importar</a></p>
            <h1>Actualizar el personal <x-ui.estatus :tipo="$tipoEstado">{{ $textoEstado }}</x-ui.estatus></h1>
            <p class="ui-sub">{{ $lote->nombre_archivo }} · corte {{ $lote->fecha_corte?->format('d/m/Y') ?? '—' }} · revisado el {{ $lote->created_at?->format('d/m/Y H:i') }}
                @if(! empty($conteos['desde'])) · los cambios valen desde el {{ \Carbon\Carbon::parse($conteos['desde'])->format('d/m/Y') }}@endif</p>
        </div>
    </div>

    <x-ui.pasos-importar :paso="$lote->estatus === 'revisado' && ! $conErrores ? 3 : 2" :error="$conErrores" :hecho="$lote->estatus === 'aplicado'" />

    @if($lote->estatus === 'aplicado' && $res)
        <x-ui.panel titulo="Aplicado" :pista="'El '.$lote->aplicado_en?->format('d/m/Y H:i')">
            <ul class="ui-efectos">
                <li class="ui-efecto-nuevo"><b>{{ number_format($p['alta'] ?? 0) }}</b> personas nuevas</li>
                <li class="ui-efecto-cambia"><b>{{ number_format($p['cambio'] ?? 0) }}</b> con cambios</li>
                <li class="ui-efecto-nuevo"><b>{{ number_format($res['cuentas_nuevas'] ?? 0) }}</b> cuentas nuevas</li>
                <li class="ui-efecto-igual"><b>{{ ($res['horarios']['nuevos'] ?? 0) + ($res['horarios']['cambiados'] ?? 0) }}</b> horarios nuevos o cambiados</li>
                <li class="ui-efecto-nuevo"><b>{{ $res['periodos']['registrados'] ?? 0 }}</b> periodos registrados</li>
            </ul>
            <p class="ui-campo-ayuda">Las cuentas nuevas entran con su matrícula cuando RH les genere una contraseña temporal (en su ficha, «Personas»).</p>
            @if(($res['total_distintas'] ?? 0) > 0)
                <x-ui.aviso titulo="Comprobación de horarios:">
                    a {{ number_format($res['total_distintas']) }} de {{ number_format($res['comprobadas']) }} personas el sistema les da otro horario que el Excel.
                    <ul class="ui-importar-notas">@foreach($res['distintas'] as $d)<li>{{ $d }}</li>@endforeach</ul>
                </x-ui.aviso>
            @else
                <p class="ui-pista">Comprobación de horarios: a las {{ number_format($res['comprobadas'] ?? 0) }} personas el sistema les da el mismo horario y capa que el Excel. ✔</p>
            @endif
            @foreach($res['avisos'] ?? [] as $a)
                <p class="ui-campo-ayuda">· {{ $a }}</p>
            @endforeach
            <p class="ui-importar-otra"><x-ui.boton tipo="vino" :href="route('personal')">Ver a las personas →</x-ui.boton></p>
        </x-ui.panel>
    @elseif($conErrores)
        <x-ui.aviso titulo="No se puede aplicar.">
            El archivo tiene errores (abajo dice cuáles). Corrígelos en el Excel y vuelve a subirlo: no se cambió nada.
            <p class="ui-sin-margen ui-importar-otra"><x-ui.boton tipo="vino" :href="route('asistencia.importar')" icono="⇪">Subir el archivo corregido</x-ui.boton></p>
        </x-ui.aviso>
    @elseif($lote->estatus === 'descartado')
        <x-ui.aviso titulo="Revisión descartada:">no se cambió nada del personal.</x-ui.aviso>
    @endif

    <x-ui.panel titulo="{{ $lote->estatus === 'aplicado' ? 'Lo que traía el archivo' : 'Qué va a pasar' }}" class="ui-panel-espacio"
        pista="Plantilla_total, Horarios y Periodos del Excel de RH">
        <div class="ui-tabla-caja">
            <table class="ui-tabla ui-tabla-corta">
                <tbody>
                    <tr><th scope="row">Personas nuevas</th><td>{{ number_format($p['alta'] ?? 0) }}</td></tr>
                    <tr><th scope="row">Con cambios</th><td>{{ number_format($p['cambio'] ?? 0) }}</td></tr>
                    <tr><th scope="row">Sin cambio</th><td>{{ number_format($p['sin_cambio'] ?? 0) }}</td></tr>
                    <tr><th scope="row">Ya no vienen (solo aviso: nadie se da de baja solo)</th><td>{{ number_format($p['ya_no_viene'] ?? 0) }}</td></tr>
                    <tr><th scope="row">Con error</th><td>{{ number_format($p['error'] ?? 0) }}</td></tr>
                    <tr><th scope="row">Direcciones · subdirecciones · áreas nuevas</th><td>{{ $o['direcciones_nuevas'] ?? 0 }} · {{ $o['subdirecciones_nuevas'] ?? 0 }} · {{ $o['areas_nuevas'] ?? 0 }}</td></tr>
                    <tr><th scope="row">Áreas que cambian de dirección · puestos nuevos</th><td>{{ $o['areas_movidas'] ?? 0 }} · {{ $o['puestos_nuevos'] ?? 0 }}</td></tr>
                    <tr><th scope="row">Horarios: general · de área · de trabajador</th><td>{{ $h['general'] ?? 0 }} · {{ $h['area'] ?? 0 }} · {{ $h['persona'] ?? 0 }}</td></tr>
                    <tr><th scope="row">Periodos nuevos · ya estaban · se enciman con otro</th><td>{{ $pe['nuevos'] ?? 0 }} · {{ $pe['ya_estan'] ?? 0 }} · {{ $pe['se_enciman'] ?? 0 }}</td></tr>
                </tbody>
            </table>
        </div>
        @foreach($conteos['avisos'] ?? [] as $a)
            <p class="ui-campo-ayuda">· {{ $a }}</p>
        @endforeach

        @if($puedeAplicar)
            <form method="post" action="{{ route('asistencia.importar.rh.personal.aplicar', $lote) }}" class="ui-form ui-importar-aplicar"
                data-confirmar="¿Aplicar el Excel de RH al personal? Se crean las altas y sus cuentas, se cambian adscripciones y horarios.">
                @csrf
                <div class="ui-importar-botones">
                    <button type="submit" class="ui-btn ui-btn-vino">Aplicar al personal</button>
                    <small class="ui-campo-ayuda">Todo o nada. Puede tardar un minuto.</small>
                </div>
            </form>
        @endif
        @if($lote->estatus === 'revisado')
            <form method="post" action="{{ route('asistencia.importar.rh.personal.descartar', $lote) }}" class="ui-importar-descartar"
                data-confirmar="¿Descartar esta revisión? No se cambia nada.">
                @csrf
                <button type="submit" class="ui-btn ui-btn-borde ui-btn-peligro">Descartar</button>
            </form>
        @endif
    </x-ui.panel>

    @if($conErrores)
        <x-ui.panel titulo="Errores" class="ui-panel-espacio" :pista="'Hoja y renglón del Excel (el 1 son los encabezados)'.($errores->count() >= 200 ? '; se enseñan los primeros 200' : '')">
            <div class="ui-tabla-caja">
                <table class="ui-tabla ui-tabla-corta">
                    <thead><tr><th scope="col">Hoja</th><th scope="col">Fila</th><th scope="col">Matrícula</th><th scope="col">Qué falla</th></tr></thead>
                    <tbody>
                        @foreach($errores as $f)
                            <tr><td data-et="Hoja">{{ $f->hoja }}</td><td data-et="Fila">{{ $f->numero_fila }}</td>
                                <td data-et="Matrícula" class="ui-mono">{{ $f->matricula ?? '—' }}</td><td data-et="Qué falla">{{ implode(' ', (array) $f->errores) }}</td></tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </x-ui.panel>
    @endif

    @if($cambios->isNotEmpty())
        <x-ui.panel titulo="Con cambios" class="ui-panel-espacio" :pista="($cambios->count() >= 200 ? 'Los primeros 200. ' : '').'Lo nuevo vale desde la fecha de arriba; lo de antes queda en su historia.'">
            <div class="ui-tabla-caja">
                <table class="ui-tabla ui-tabla-corta">
                    <thead><tr><th scope="col">Persona</th><th scope="col">Qué cambia</th><th scope="col">Área según el Excel</th></tr></thead>
                    <tbody>
                        @foreach($cambios as $f)
                            <tr><td data-et="Persona" class="ui-t1"><b>{{ $f->datos['nombre'] ?? '' }}</b> <small class="ui-mono">{{ $f->matricula }}</small></td>
                                <td data-et="Qué cambia">{{ implode(', ', $f->datos['cambios'] ?? []) }}</td>
                                <td data-et="Área">{{ $f->datos['area'] ?? '' }}</td></tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </x-ui.panel>
    @endif

    @if($yaNoVienen->isNotEmpty())
        <x-ui.panel titulo="Ya no vienen en el Excel" class="ui-panel-espacio" pista="Solo aviso: siguen activas. RH revisa cada caso (baja, cambio, error del archivo).">
            <ul class="ui-importar-notas">
                @foreach($yaNoVienen as $f)
                    <li><span class="ui-mono">{{ $f->matricula }}</span> · {{ $f->datos['nombre'] ?? '' }}</li>
                @endforeach
            </ul>
        </x-ui.panel>
    @endif

    @if($altas->isNotEmpty())
        <details class="ui-plegable ui-panel-espacio">
            <summary><span><b>Personas nuevas</b><small>{{ $altas->count() >= 100 ? 'Las primeras 100 de '.number_format($p['alta'] ?? 0) : number_format($altas->count()) }}</small></span><span class="ui-plegable-flecha" aria-hidden="true">⌄</span></summary>
            <ul class="ui-importar-notas">
                @foreach($altas as $f)
                    <li><span class="ui-mono">{{ $f->matricula }}</span> · {{ $f->datos['nombre'] ?? '' }} · {{ $f->datos['area'] ?? '' }}</li>
                @endforeach
            </ul>
        </details>
    @endif
@endsection
