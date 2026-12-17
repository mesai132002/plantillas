{{--
    Permisos por horas (2026-12-16, A3f). GET /asistencia/permisos → Web\PermisosHorasController@index
    (asistencia.capturar para registrar, asistencia.permisos_autorizar para autorizar o rechazar).
    Datos: $permisos (paginados), $conteo por estado, $ver, $usuarios (id => nombre), $puedeRegistrar, $puedeAutorizar, $esRh,
           $previo (número y fecha que llegan del panel del día).
    Partes: 1. Registrar (persona, día, desde–hasta, folio, motivo). 2. Pestañas Por autorizar / Autorizados / Rechazados, con
    «Autorizar» y «Rechazar» (con motivo) para RH, y «Cancelar» para quien lo registró mientras sigue por autorizar.
--}}
@extends('layouts.app')

@section('titulo', 'Permisos por horas')

@php
    $pestanas = ['por_autorizar' => 'Por autorizar', 'autorizados' => 'Autorizados', 'rechazados' => 'Rechazados'];
    $desdeDia = filled($previo['numero_empleado']);
@endphp

@section('contenido')
    <div class="ui-bienvenida">
        <div>
            <p class="ui-volver"><a class="ui-enlace" href="{{ route('asistencia') }}">← Asistencia</a></p>
            <h1>Permisos por horas</h1>
            <p class="ui-sub">Para llegar tarde o salir antes con permiso. Lo registra el área; cubre la jornada cuando RH lo autoriza.</p>
        </div>
    </div>

    @if($puedeRegistrar)
        <x-ui.panel titulo="Registrar un permiso" :pista="$previo['empleado'] ? $previo['empleado']->nombre_completo : 'Una persona, un día, de qué hora a qué hora'">
            <form method="post" action="{{ route('asistencia.permisos.guardar') }}" class="ui-form">
                @csrf
                @if($desdeDia)<input type="hidden" name="volver" value="dia">@endif
                <div class="ui-form-linea ui-sin-margen">
                    <x-ui.campo etiqueta="Número de empleado" nombre="numero_empleado" :valor="$previo['numero_empleado']" requerido maxlength="30" placeholder="SYN-0001" />
                    <x-ui.campo etiqueta="Día" nombre="fecha" tipo="date" :valor="$previo['fecha']" requerido />
                    <x-ui.campo etiqueta="Desde" nombre="hora_inicio" tipo="time" requerido ayuda="P. ej. 08:00 si llega tarde con permiso" />
                    <x-ui.campo etiqueta="Hasta" nombre="hora_fin" tipo="time" requerido ayuda="P. ej. 16:00 si sale antes con permiso" />
                    <x-ui.campo etiqueta="Folio (opcional)" nombre="folio" maxlength="40" placeholder="Oficio o folio" />
                </div>
                <x-ui.campo etiqueta="Motivo" nombre="motivo" requerido minlength="5" maxlength="500" placeholder="P. ej. cita médica en el IMSS" />
                <button type="submit" class="ui-btn ui-btn-vino">Registrar permiso</button>
                <small class="ui-campo-ayuda">Queda «por autorizar» hasta que RH lo autorice. Mientras, no cubre la llegada tarde o la salida antes.</small>
            </form>
        </x-ui.panel>
    @endif

    <x-ui.panel class="ui-panel-espacio" titulo="Permisos" :pista="$esRh ? 'De todas las áreas' : 'De tus áreas y los que registraste'">
        <x-slot:accion>
            <nav class="ui-pestanas" aria-label="Estado de los permisos">
                @foreach($pestanas as $clave => $texto)
                    <a href="{{ route('asistencia.permisos', ['ver' => $clave]) }}" @if($ver === $clave) aria-current="page" @endif>{{ $texto }} ({{ $conteo[$clave] }})</a>
                @endforeach
            </nav>
        </x-slot:accion>
        @if($permisos->isEmpty())
            <p class="ui-vacio">{{ $ver === 'por_autorizar' ? 'No hay permisos por autorizar.' : 'No hay permisos '.mb_strtolower($pestanas[$ver]).'.' }}</p>
        @else
            <div class="ui-tabla-caja">
                <table class="ui-tabla ui-tabla-permisos">
                    <thead>
                        <tr><th scope="col">Persona</th><th scope="col">Día</th><th scope="col">Horas</th><th scope="col">Motivo</th>
                            <th scope="col">Estado</th><th scope="col"><span class="ui-oculto">Acciones</span></th></tr>
                    </thead>
                    <tbody>
                        @foreach($permisos as $p)
                            @php
                                $estado = $p->estado();
                                $fecha = $p->fecha_inicio->toDateString();
                            @endphp
                            <tr>
                                <td data-et="Persona" class="ui-t1">
                                    <a class="ui-enlace" href="{{ route('asistencia.persona', ['empleado' => $p->empleado_id, 'mes' => substr($fecha, 0, 7), 'dia' => $fecha]) }}#dia">
                                        <b>{{ $p->empleado?->nombre_completo }}</b></a>
                                    <small class="ui-mono">{{ $p->empleado?->numero_empleado }}</small>
                                </td>
                                <td data-et="Día">{{ $p->fecha_inicio->format('d/m/Y') }}</td>
                                <td data-et="Horas"><b class="ui-mono">{{ $p->horas() }}</b></td>
                                <td data-et="Motivo">{{ $p->observaciones }}@if($p->folio)<small class="ui-gris">Folio {{ $p->folio }}</small>@endif
                                    <small class="ui-gris">Registró {{ $usuarios[$p->registrado_por] ?? '—' }}</small></td>
                                <td data-et="Estado">
                                    @if($estado === 'autorizado')
                                        <x-ui.estatus tipo="ok">Autorizado</x-ui.estatus>
                                        <small class="ui-gris">{{ $usuarios[$p->autorizado_por] ?? '—' }} · {{ $p->autorizado_en?->timezone(config('app.timezone'))->format('d/m/Y H:i') }}</small>
                                    @elseif($estado === 'rechazado')
                                        <x-ui.estatus tipo="revision">Rechazado</x-ui.estatus>
                                        <small class="ui-gris">{{ $usuarios[$p->rechazado_por] ?? '—' }}: {{ $p->motivo_rechazo }}</small>
                                    @else
                                        <x-ui.estatus tipo="pendiente">Por autorizar</x-ui.estatus>
                                    @endif
                                </td>
                                <td data-et="Acciones" class="ui-permiso-acciones">
                                    @if($estado === 'por_autorizar')
                                        @if($puedeAutorizar)
                                            <form method="post" action="{{ route('asistencia.permisos.autorizar', $p) }}"
                                                data-confirmar="¿Autorizar el permiso de {{ $p->horas() }} del {{ $p->fecha_inicio->format('d/m/Y') }}?">
                                                @csrf
                                                <button type="submit" class="ui-btn ui-btn-dorado">✓ Autorizar</button>
                                            </form>
                                            <details class="ui-quitar">
                                                <summary>Rechazar</summary>
                                                <form method="post" action="{{ route('asistencia.permisos.rechazar', $p) }}" class="ui-form">
                                                    @csrf
                                                    <div class="ui-campo">
                                                        <label for="rechazo-{{ $p->id }}">Motivo <span aria-hidden="true">*</span></label>
                                                        <input id="rechazo-{{ $p->id }}" name="motivo_rechazo" required minlength="5" maxlength="500" placeholder="P. ej. sin oficio del jefe">
                                                    </div>
                                                    <button type="submit" class="ui-btn ui-btn-borde ui-btn-peligro">Rechazar permiso</button>
                                                </form>
                                            </details>
                                        @endif
                                        @if($p->registrado_por === auth()->id() || $esRh)
                                            <form method="post" action="{{ route('asistencia.permisos.cancelar', $p) }}" data-confirmar="¿Cancelar este permiso?">
                                                @csrf
                                                @method('DELETE')
                                                <button type="submit" class="ui-btn ui-btn-borde">Cancelar</button>
                                            </form>
                                        @endif
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <x-ui.paginacion :paginas="$permisos" que="permisos" />
        @endif
    </x-ui.panel>
@endsection
