{{--
    Asistencia de UNA persona (2026-12-15, A3b; comentario de Ivan: «si se selecciona a una persona sale la info de asistencia por mes»).
    GET /asistencia/persona/{empleado}?mes=AAAA-MM&dia=AAAA-MM-DD → Web\AsistenciaController@persona (asistencia.ver).
    Datos: App\Domains\Asistencia\Services\CalendarioPersona::mes → mes, semanas, resumen, dia, codigos, area; y $volver.
    Izquierda: el mes (x-ui.calendario-mes) y sus conteos. Derecha (#dia): el día elegido —lo que tiene, validar, registrar o
    corregir, quitar— y su historial. En el teléfono va uno debajo del otro y los enlaces del calendario bajan a #dia.
    Formularios:
      PUT    asistencia.dia.guardar  código (+ horas de llegada y salida si cuenta como asistencia —A, C, R—; minutos si es «R»: vacíos
                                     se calculan con su horario), observaciones, motivo (obligatorio si ya estaba validado)
      POST   asistencia.dia.validar
      DELETE asistencia.dia.quitar   motivo_quitar (obligatorio)
    Si la cuenta no puede (otra área, día de RH, día cerrado, solo consulta), el panel lo dice y no enseña los formularios.
    Jornada (2026-12-16, A3f): el horario que le toca y por qué (ResolutorHorario), si cumplió con la llegada y la salida, lo que
    cubre un permiso autorizado y los permisos por horas del día, con «Registrar permiso por horas» → asistencia/permisos.
    2026-12-17 (A6): «Permisos y periodos» del día (por horas y de día completo: vacaciones, permiso, incapacidad…), el enlace
    «+ Registrar permiso o periodo» y, si el día es «PED» o «PEH», el aviso de que no descuenta solo. Horas también con «PEH» (2026-12-18: antes un solo «PE»).
--}}
@extends('layouts.app')

@section('titulo', 'Asistencia de '.$empleado->nombre_completo)

@php
    $urlDia = fn (string $fecha) => route('asistencia.persona', ['empleado' => $empleado->id, 'mes' => substr($fecha, 0, 7), 'dia' => $fecha]).'#dia';
    $urlMes = fn (string $mesClave) => route('asistencia.persona', ['empleado' => $empleado->id, 'mes' => $mesClave]);
    $r = $dia['registro'];
    $estados = ['capturado' => ['pendiente', 'Por validar'], 'validado' => ['ok', 'Validado'], 'cerrado' => ['revision', 'Día cerrado']];
    $fuentes = ['area' => 'el área', 'rh' => 'RH', 'reloj' => 'el reloj', 'sistema' => 'el sistema'];
    $j = $dia['jornada'];
    $conHoras = $codigos->filter->admiteHoras()->pluck('clave')->implode(' ');   // A, C, R y PEH (A6)
@endphp

@section('contenido')
    <div class="ui-bienvenida">
        <div>
            <p class="ui-volver"><a class="ui-enlace" href="{{ $volver }}">← Volver a la cuadrícula</a></p>
            <h1>{{ $empleado->nombre_completo }}</h1>
            <p class="ui-sub"><span class="ui-mono">{{ $empleado->matricula }}</span>@if($area) · {{ $area }}@endif</p>
        </div>
        <div class="ui-acciones-cabeza">
            <x-ui.boton tipo="borde" :href="route('personal.ficha', $empleado)" icono="☺">Su ficha</x-ui.boton>
        </div>
    </div>

    <div class="ui-persona">
        {{-- El mes --}}
        <x-ui.panel :titulo="$mes['texto']" pista="Toca un día para verlo, capturarlo o validarlo">
            <x-slot:accion>
                <nav class="ui-mes-nav" aria-label="Cambiar de mes">
                    <a class="ui-btn ui-btn-borde" href="{{ $urlMes($mes['anterior']) }}" aria-label="Mes anterior">←</a>
                    <a class="ui-btn ui-btn-borde" href="{{ $urlMes(now()->format('Y-m')) }}">Hoy</a>
                    <a class="ui-btn ui-btn-borde" href="{{ $urlMes($mes['siguiente']) }}" aria-label="Mes siguiente">→</a>
                </nav>
            </x-slot:accion>
            <x-ui.calendario-mes :semanas="$semanas" :url-dia="$urlDia" />
            @if($resumen)
                <ul class="ui-mes-resumen" aria-label="Días del mes por código">
                    @foreach($resumen as $c)
                        <li><x-ui.codigo :clave="$c['clave']" :color="$c['color']" :estatus="null" :detalle="$c['nombre']" /> {{ $c['total'] }}</li>
                    @endforeach
                </ul>
            @else
                <p class="ui-vacio">Sin registros este mes.</p>
            @endif
        </x-ui.panel>

        {{-- El día elegido --}}
        <x-ui.panel :titulo="$dia['texto']" id="dia" class="ui-dia-panel">
            @if($r)
                <div class="ui-dia-actual">
                    <x-ui.codigo :clave="$r['clave']" :color="$r['color']" :estatus="$r['estatus']" grande :detalle="$r['clave'].' · '.$r['nombre']" />
                    <div>
                        <b>{{ $r['nombre'] }}</b>
                        <x-ui.estatus :tipo="$estados[$r['estatus']][0]">{{ $estados[$r['estatus']][1] }}</x-ui.estatus>
                        <small>
                            Lo registró {{ $fuentes[$r['fuente']] ?? $r['fuente'] }}@if($r['capturo']) ({{ $r['capturo'] }})@endif
                            @if($r['automatico']) · automático @endif
                            @if($r['minutos_retardo'] > 0) · {{ $r['minutos_retardo'] }} min de retardo @endif
                            @if($r['hora_llegada']) · llegó {{ $r['hora_llegada'] }} @endif
                            @if($r['hora_salida']) · salió {{ $r['hora_salida'] }} @endif
                        </small>
                        @if($r['valido'])<small>Validó {{ $r['valido'] }} · {{ $r['validado_en'] }}</small>@endif
                        @if($r['observaciones'])<small>Observaciones: {{ $r['observaciones'] }}</small>@endif
                    </div>
                </div>
                @if(in_array($r['clave'], \App\Domains\Asistencia\Models\CodigoAsistencia::PERMISOS, true))
                    {{-- A6 (Ivan, P3): el Permiso nunca descuenta solo; solo avisa. --}}
                    <x-ui.aviso titulo="Permiso:">no descuenta por sí solo. RH lo confirma autorizando su permiso; si no procede, lo cambia a
                        Incapacidad, Vacaciones, Día económico, Comisión o Falta (con motivo).</x-ui.aviso>
                @endif
            @else
                <p class="ui-vacio ui-sin-margen">Este día no tiene registro.</p>
            @endif

            {{-- Jornada: horario, si cumplió y permisos por horas --}}
            <section class="ui-jornada" aria-label="Jornada del día">
                <h3 class="ui-subtitulo">Jornada</h3>
                @if($j['horario'])
                    <p class="ui-jornada-horario"><b>{{ $j['horario']['horas'] }}</b> <span>{{ $j['horario']['por_que'] }}</span>
                        <small>Tolerancia {{ $j['horario']['tolerancia_min'] }} min al entrar · {{ $j['horario']['tolerancia_salida_min'] }} min al salir · descansa {{ $j['horario']['descanso'] }}</small></p>
                    @if($j['horario']['es_descanso'])<small class="ui-campo-ayuda">Según su horario, este día es de descanso.</small>@endif
                    @if($j['evaluacion'])
                        <p class="ui-jornada-resumen">{{ $j['evaluacion']['resumen'] }}</p>
                        <ul class="ui-jornada-marcas">
                            @foreach($j['evaluacion']['alertas'] as $alerta)<li><x-ui.estatus tipo="revision">⚠ {{ $alerta }}</x-ui.estatus></li>@endforeach
                            @foreach($j['evaluacion']['cubierto'] as $cubre)<li><x-ui.estatus tipo="ok">✓ {{ $cubre }}</x-ui.estatus></li>@endforeach
                            @if($j['evaluacion']['estado'] === 'completa')<li><x-ui.estatus tipo="ok">✓ Cumplió su jornada</x-ui.estatus></li>@endif
                        </ul>
                        @if($j['evaluacion']['estado'] === 'incompleta')
                            <small class="ui-campo-ayuda">Revísalo antes de validar: si tenía permiso, regístralo abajo; si no, puedes cambiar el código con el motivo.</small>
                        @elseif($j['evaluacion']['estado'] === 'sin_salida')
                            <small class="ui-campo-ayuda">Falta la hora de salida para revisar la jornada completa.</small>
                        @elseif($j['evaluacion']['estado'] === 'sin_llegada')
                            <small class="ui-campo-ayuda">Falta la hora de llegada para revisar la jornada completa.</small>
                        @endif
                    @elseif($r)
                        <small class="ui-campo-ayuda">Sin horas registradas: con la hora de llegada y la de salida se revisa si cumplió.</small>
                    @endif
                @else
                    <p class="ui-vacio ui-sin-margen">Todavía no hay un horario que le aplique. RH lo pone en «Horarios».</p>
                @endif

                <h4 class="ui-jornada-titulo">Permisos y periodos</h4>
                @if($j['permisos'])
                    <ul class="ui-jornada-permisos">
                        @foreach($j['permisos'] as $p)
                            <li>
                                <b>{{ $p['tipo'] }}</b> <span class="ui-mono">{{ $p['horas'] ?? $p['cuando'] }}</span>
                                <x-ui.estatus :tipo="$p['estado_tipo']">{{ $p['estado_texto'] }}</x-ui.estatus>
                                <small>{{ $p['motivo'] }}@if($p['folio']) · folio {{ $p['folio'] }}@endif @if($p['motivo_rechazo']) · rechazo: {{ $p['motivo_rechazo'] }}@endif</small>
                            </li>
                        @endforeach
                    </ul>
                @else
                    <small class="ui-campo-ayuda">Sin permisos este día.</small>
                @endif
                @if($dia['puede_pedir_permiso'])
                    <a class="ui-enlace ui-jornada-pedir" href="{{ route('asistencia.permisos', ['empleado' => $empleado->id, 'fecha' => $dia['fecha']]) }}">+ Registrar permiso o periodo</a>
                @endif
            </section>

            @if($dia['motivo_no'])
                <x-ui.aviso titulo="Solo consulta:">{{ $dia['motivo_no'] }}</x-ui.aviso>
            @else
                @if($dia['puede_validar'])
                    <form method="post" action="{{ route('asistencia.dia.validar', $empleado) }}" class="ui-dia-validar">
                        @csrf
                        <input type="hidden" name="fecha" value="{{ $dia['fecha'] }}">
                        <button type="submit" class="ui-btn ui-btn-dorado ui-btn-ancho">✓ Validar este día</button>
                        <small class="ui-campo-ayuda">Si «{{ $r['clave'] }}» es correcto, valídalo: desde ahí cuenta para la nómina.</small>
                    </form>
                @endif

                <form method="post" action="{{ route('asistencia.dia.guardar', $empleado) }}" class="ui-form ui-dia-form">
                    @csrf
                    @method('PUT')
                    <input type="hidden" name="fecha" value="{{ $dia['fecha'] }}">
                    <h3 class="ui-subtitulo">{{ $r ? 'Corregir el día' : 'Registrar el día' }}</h3>
                    <x-ui.selector-codigo :codigos="$codigos" :valor="$r['clave'] ?? null" />
                    <div class="ui-form-linea ui-sin-margen" data-solo-codigo="{{ $conHoras }}">
                        <x-ui.campo etiqueta="Hora de llegada" nombre="hora_llegada" tipo="time" :valor="$r['hora_llegada'] ?? null" />
                        <x-ui.campo etiqueta="Hora de salida" nombre="hora_salida" tipo="time" :valor="$r['hora_salida'] ?? null" />
                    </div>
                    <div class="ui-form-linea ui-sin-margen" data-solo-codigo="R">
                        <x-ui.campo etiqueta="Minutos de retardo" nombre="minutos_retardo" tipo="number" :valor="($r['minutos_retardo'] ?? 0) ?: null" min="0" max="1440"
                            ayuda="Si lo dejas vacío, se calcula con la hora de llegada y su horario." />
                    </div>
                    <x-ui.campo etiqueta="Observaciones (opcional)" nombre="observaciones" :valor="$r['observaciones'] ?? null" maxlength="500"
                        placeholder="Folio del justificante, incapacidad, oficio…" />
                    <x-ui.campo :etiqueta="$dia['pide_motivo'] ? 'Motivo del cambio' : 'Motivo (opcional)'" nombre="motivo" maxlength="500"
                        :requerido="$dia['pide_motivo']"
                        :ayuda="$dia['pide_motivo'] ? 'Ya estaba validado: el motivo queda en el historial.' : 'Queda en el historial.'"
                        placeholder="P. ej. presentó incapacidad del IPE" />
                    <button type="submit" class="ui-btn ui-btn-vino ui-btn-ancho">Guardar</button>
                    <small class="ui-campo-ayuda">Al guardar, el día queda por validar otra vez.</small>
                </form>

                @if($r)
                    <details class="ui-quitar">
                        <summary>Quitar el registro de este día</summary>
                        <form method="post" action="{{ route('asistencia.dia.quitar', $empleado) }}" class="ui-form"
                            data-confirmar="¿Quitar el registro del {{ $dia['texto'] }}? Lo que tenía queda en el historial.">
                            @csrf
                            @method('DELETE')
                            <input type="hidden" name="fecha" value="{{ $dia['fecha'] }}">
                            <x-ui.campo etiqueta="Motivo" nombre="motivo_quitar" requerido minlength="5" maxlength="500" placeholder="P. ej. se capturó a la persona equivocada" />
                            <button type="submit" class="ui-btn ui-btn-borde ui-btn-peligro">Quitar registro</button>
                        </form>
                    </details>
                @endif
            @endif

            <h3 class="ui-subtitulo">Historial del día</h3>
            <x-ui.historial-dia :entradas="$dia['historial']" />
        </x-ui.panel>
    </div>
@endsection
