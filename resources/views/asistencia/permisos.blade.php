{{--
    Permisos y periodos (2026-12-17, A6; antes «Permisos por horas», A3f). GET /asistencia/permisos → Web\PermisosController@index
    (asistencia.capturar para registrar, asistencia.permisos_autorizar para autorizar, rechazar o cambiar).
    Datos: $permisos (paginados), $conteo por estado, $ver, $usuarios (id => nombre), $tipos (PermisosAsistencia::TIPOS),
           $puedeRegistrar, $puedeAutorizar, $esRh, $previo (número y fecha que llegan del panel del día), $pendientes.
    Partes:
      0. «Lo que falta» (x-ui.pendientes).
      1. Registrar: ¿qué es? (radios [data-elige]; «Permiso por horas» enseña día y horas, los demás desde–hasta: [data-solo-si],
         public/js/tablero-ui.js parte 8), persona, folio y motivo. Se pueden apartar días futuros.
      2. Pestañas Por autorizar / Autorizados / Rechazados. RH: «Autorizar», «Cambiar a…» (otro tipo de día completo, con
         motivo) y «Rechazar» o «Anular» (con motivo; opción de dejar los días como Falta). Quien lo registró: «Cancelar»
         mientras sigue por autorizar. Rutas: asistencia.permisos.{guardar,autorizar,cambiar,rechazar,cancelar}.
    2026-12-18: el de día completo dice «PED» y el de horas «PEH» (antes los dos «PE»; Ivan).
--}}
@extends('layouts.app')

@section('titulo', 'Permisos y periodos')

@php
    $pestanas = ['por_autorizar' => 'Por autorizar', 'autorizados' => 'Autorizados', 'rechazados' => 'Rechazados'];
    $desdeDia = filled($previo['numero_empleado']);
    $tipoElegido = old('tipo', $desdeDia ? 'PERMISO_HORAS' : 'PERMISO');
    $explica = [
        'PERMISO' => 'No viene todo el día por un asunto personal, con aviso',
        'PERMISO_HORAS' => 'Llega tarde o sale antes, unas horas de un día',
        'VACACIONES' => 'Aparta los días de vacaciones',
        'DIA_ECONOMICO' => 'Aparta el día económico',
        'INCAPACIDAD' => 'Con su incapacidad (folio del IMSS o IPE)',
        'COMISION' => 'Trabaja fuera de su área esos días',
    ];
    $letras = ['PERMISO' => 'PED', 'PERMISO_HORAS' => 'PEH',   // 2026-12-18: PED y PEH (antes los dos «PE»)
                'VACACIONES' => 'V', 'DIA_ECONOMICO' => 'DE', 'INCAPACIDAD' => 'I', 'COMISION' => 'C'];
    $diaCompleto = array_diff_key($tipos, ['PERMISO_HORAS' => true]);
@endphp

@section('contenido')
    <div class="ui-bienvenida">
        <div>
            <p class="ui-volver"><a class="ui-enlace" href="{{ route('asistencia') }}">← Asistencia</a></p>
            <h1>Permisos y periodos</h1>
            <p class="ui-sub">Permisos, vacaciones, días económicos, incapacidades y comisiones. Los registra el área; RH los autoriza. Sus días toman la letra en la asistencia.</p>
        </div>
    </div>

    <x-ui.pendientes :avisos="$pendientes" />

    @if($puedeRegistrar)
        <x-ui.panel titulo="Registrar" :pista="$previo['empleado'] ? $previo['empleado']->nombre_completo : 'También puedes apartar días que todavía no llegan'">
            <form method="post" action="{{ route('asistencia.permisos.guardar') }}" class="ui-form">
                @csrf
                @if($desdeDia)<input type="hidden" name="volver" value="dia">@endif
                <fieldset class="ui-capa-opciones ui-tipos-permiso" data-elige>
                    <legend class="ui-oculto">¿Qué se registra?</legend>
                    @foreach($tipos as $clave => $texto)
                        <label>
                            <input type="radio" name="tipo" value="{{ $clave }}" @checked($tipoElegido === $clave) required>
                            <span><b><x-ui.codigo :clave="$letras[$clave]" color="vino" :estatus="null" decorativo /> {{ $texto }}</b><small>{{ $explica[$clave] }}</small></span>
                        </label>
                    @endforeach
                    @error('tipo')<small class="ui-campo-error">{{ $message }}</small>@enderror
                </fieldset>
                <div class="ui-form-linea ui-sin-margen">
                    <x-ui.campo etiqueta="Número de empleado" nombre="numero_empleado" :valor="$previo['numero_empleado']" requerido maxlength="30" placeholder="SYN-0001" />
                    <x-ui.campo etiqueta="Desde" nombre="fecha_inicio" tipo="date" :valor="$previo['fecha']" requerido />
                    <div data-solo-si="PERMISO VACACIONES DIA_ECONOMICO INCAPACIDAD COMISION">
                        <x-ui.campo etiqueta="Hasta" nombre="fecha_fin" tipo="date" :valor="$previo['fecha']" ayuda="El mismo día si es uno solo" />
                    </div>
                    <div data-solo-si="PERMISO_HORAS">
                        <x-ui.campo etiqueta="Desde la hora" nombre="hora_inicio" tipo="time" ayuda="P. ej. 08:00 si llega tarde" />
                    </div>
                    <div data-solo-si="PERMISO_HORAS">
                        <x-ui.campo etiqueta="Hasta la hora" nombre="hora_fin" tipo="time" ayuda="P. ej. 16:00 si sale antes" />
                    </div>
                    <x-ui.campo etiqueta="Folio (opcional)" nombre="folio" maxlength="40" placeholder="Oficio, incapacidad…" />
                </div>
                <x-ui.campo etiqueta="Motivo" nombre="motivo" requerido minlength="5" maxlength="500" placeholder="P. ej. trámite personal; cita médica" />
                <button type="submit" class="ui-btn ui-btn-vino">Registrar</button>
                <small class="ui-campo-ayuda">
                    Los días laborables quedan con su letra, por validar (sin descansos ni festivos). No se cambian los días ya validados, cerrados ni
                    los de RH: el aviso dice cuáles. {{ $puedeAutorizar ? 'Como lo registras tú, queda autorizado.' : 'Queda por autorizar por RH.' }}
                    Un Permiso no descuenta por sí solo.
                </small>
            </form>
        </x-ui.panel>
    @endif

    <x-ui.panel class="ui-panel-espacio" titulo="Registrados" :pista="$esRh ? 'De todas las áreas' : 'De tus áreas y los que registraste'">
        <x-slot:accion>
            <nav class="ui-pestanas" aria-label="Estado de los permisos">
                @foreach($pestanas as $clave => $texto)
                    <a href="{{ route('asistencia.permisos', ['ver' => $clave]) }}" @if($ver === $clave) aria-current="page" @endif>{{ $texto }} ({{ $conteo[$clave] }})</a>
                @endforeach
            </nav>
        </x-slot:accion>
        @if($permisos->isEmpty())
            <p class="ui-vacio">{{ $ver === 'por_autorizar' ? 'No hay nada por autorizar.' : 'No hay '.mb_strtolower($pestanas[$ver]).'.' }}</p>
        @else
            <div class="ui-tabla-caja">
                <table class="ui-tabla ui-tabla-permisos">
                    <thead>
                        <tr><th scope="col">Persona</th><th scope="col">Qué</th><th scope="col">Cuándo</th><th scope="col">Motivo</th>
                            <th scope="col">Estado</th><th scope="col"><span class="ui-oculto">Acciones</span></th></tr>
                    </thead>
                    <tbody>
                        @foreach($permisos as $p)
                            @php
                                $estado = $p->estado();
                                $fecha = $p->fecha_inicio->toDateString();
                                $clave = $p->tipo?->clave;
                            @endphp
                            <tr>
                                <td data-et="Persona" class="ui-t1">
                                    <a class="ui-enlace" href="{{ route('asistencia.persona', ['empleado' => $p->empleado_id, 'mes' => substr($fecha, 0, 7), 'dia' => $fecha]) }}#dia">
                                        <b>{{ $p->empleado?->nombre_completo }}</b></a>
                                    <small class="ui-mono">{{ $p->empleado?->numero_empleado }}</small>
                                </td>
                                <td data-et="Qué">
                                    @if(isset($letras[$clave]))<x-ui.codigo :clave="$letras[$clave]" color="vino" :estatus="null" decorativo />@endif
                                    {{ $tipos[$clave] ?? $p->tipo?->nombre }}
                                </td>
                                <td data-et="Cuándo"><b class="ui-mono">{{ $p->cuando() }}</b>@if(! $p->esPorHoras() && (float) $p->dias > 0)<small class="ui-gris">{{ (int) $p->dias }} {{ (int) $p->dias === 1 ? 'día laborable' : 'días laborables' }}</small>@endif</td>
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
                                    @if($puedeAutorizar && $estado === 'por_autorizar')
                                        <form method="post" action="{{ route('asistencia.permisos.autorizar', $p) }}"
                                            data-confirmar="¿Autorizar {{ mb_strtolower($tipos[$clave] ?? 'el permiso') }} del {{ $p->cuando() }}?">
                                            @csrf
                                            <button type="submit" class="ui-btn ui-btn-dorado">✓ Autorizar</button>
                                        </form>
                                    @endif
                                    @if($puedeAutorizar && $estado !== 'rechazado' && ! $p->esPorHoras())
                                        <details class="ui-quitar">
                                            <summary>Cambiar a…</summary>
                                            <form method="post" action="{{ route('asistencia.permisos.cambiar', $p) }}" class="ui-form">
                                                @csrf
                                                <div class="ui-campo">
                                                    <label for="tipo-{{ $p->id }}">Ahora es</label>
                                                    <select id="tipo-{{ $p->id }}" name="tipo_nuevo" required>
                                                        @foreach($diaCompleto as $k => $t)
                                                            @if($k !== $clave)<option value="{{ $k }}">{{ $t }}</option>@endif
                                                        @endforeach
                                                    </select>
                                                </div>
                                                <div class="ui-campo">
                                                    <label for="cambio-{{ $p->id }}">Motivo <span aria-hidden="true">*</span></label>
                                                    <input id="cambio-{{ $p->id }}" name="motivo_cambio" required minlength="5" maxlength="500" placeholder="P. ej. presentó incapacidad">
                                                </div>
                                                <button type="submit" class="ui-btn ui-btn-borde">Cambiar y autorizar</button>
                                            </form>
                                        </details>
                                    @endif
                                    @if($puedeAutorizar && $estado !== 'rechazado')
                                        <details class="ui-quitar">
                                            <summary>{{ $estado === 'autorizado' ? 'Anular' : 'Rechazar' }}</summary>
                                            <form method="post" action="{{ route('asistencia.permisos.rechazar', $p) }}" class="ui-form">
                                                @csrf
                                                <div class="ui-campo">
                                                    <label for="rechazo-{{ $p->id }}">Motivo <span aria-hidden="true">*</span></label>
                                                    <input id="rechazo-{{ $p->id }}" name="motivo_rechazo" required minlength="5" maxlength="500" placeholder="P. ej. sin oficio del jefe">
                                                </div>
                                                @unless($p->esPorHoras())
                                                    <label class="ui-casilla"><input type="checkbox" name="como_falta" value="1"> Dejar sus días como Falta (F)</label>
                                                @endunless
                                                <small class="ui-campo-ayuda">Si no, sus días regresan a lo que tenían.</small>
                                                <button type="submit" class="ui-btn ui-btn-borde ui-btn-peligro">{{ $estado === 'autorizado' ? 'Anular' : 'Rechazar' }}</button>
                                            </form>
                                        </details>
                                    @endif
                                    @if($estado === 'por_autorizar' && ($p->registrado_por === auth()->id() || $esRh))
                                        <form method="post" action="{{ route('asistencia.permisos.cancelar', $p) }}" data-confirmar="¿Cancelar? Sus días regresan a lo que tenían.">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="ui-btn ui-btn-borde">Cancelar</button>
                                        </form>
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
