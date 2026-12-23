{{--
    Inhábiles y permisos (2026-12-17, A6, «Permisos y periodos»; antes «Permisos por horas», A3f). GET /asistencia/permisos → Web\PermisosController@index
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
    2026-12-23 (Alejandro): arriba, el CALENDARIO del mes (x-ui.calendario-conteo; $calendario = CalendarioPermisos::mes) y las personas del
         día elegido; tocar a una abre su día para cambiarle la letra («sí vino»). Al registrar se elige A QUIÉN: una persona, varias
         matrículas, o un área y/o tipo de nómina (RH, sin elegir = todas): esos van a permisos-grupo a revisarse. «Día inhábil» (DF)
         solo lo pone RH. Lo registrado en grupo sale en un renglón ($grupos) con acciones para todo el grupo; ?grupo= enseña a sus personas.
    2026-12-18: el de día completo dice «PED» y el de horas «PEH» (antes los dos «PE»; Ivan).
--}}
@extends('layouts.app')

@section('titulo', 'Inhábiles y permisos')

@php
    $pestanas = ['por_autorizar' => 'Por autorizar', 'autorizados' => 'Autorizados', 'rechazados' => 'Rechazados'];
    $desdeDia = filled($previo['matricula']);
    $tipoElegido = old('tipo', $desdeDia ? 'PERMISO_HORAS' : 'PERMISO');
    $explica = [
        'PERMISO' => 'No viene todo el día por un asunto personal, con aviso',
        'PERMISO_HORAS' => 'Llega tarde o sale antes, unas horas de un día',
        'VACACIONES' => 'Aparta los días de vacaciones',
        'DIA_ECONOMICO' => 'Aparta el día económico',
        'INCAPACIDAD' => 'Con su incapacidad (folio del IMSS o IPE)',
        'COMISION' => 'Trabaja fuera de su área esos días',
        'DIA_INHABIL' => 'No se trabaja: festivo o suspensión',
    ];
    $letras = ['PERMISO' => 'PED', 'PERMISO_HORAS' => 'PEH',   // 2026-12-18: PED y PEH (antes los dos «PE»)
                'VACACIONES' => 'V', 'DIA_ECONOMICO' => 'DE', 'INCAPACIDAD' => 'I', 'COMISION' => 'C', 'DIA_INHABIL' => 'DF'];
    $tiposForm = $esRh ? $tipos : array_diff_key($tipos, ['DIA_INHABIL' => true]);   // los inhábiles los pone RH
    $completos = implode(' ', array_keys(array_diff_key($tiposForm, ['PERMISO_HORAS' => true])));
    $quien = old('quien', 'persona');
    $cal = $calendario;
    $urlCal = fn (array $mas) => route('asistencia.permisos', array_filter($mas + ['ver' => $ver === 'por_autorizar' ? null : $ver, 'mes' => $cal['mes']['clave'], 'dia' => $cal['dia']['fecha']]));
    $diaCompleto = array_diff_key($tipos, ['PERMISO_HORAS' => true]);
@endphp

@section('contenido')
    <div class="ui-bienvenida">
        <div>
            <p class="ui-volver"><a class="ui-enlace" href="{{ route('asistencia') }}">← Asistencia</a></p>
            <h1>Inhábiles y permisos</h1>
            <p class="ui-sub">Permisos, vacaciones, incapacidades, comisiones y días inhábiles. Los registra el área; RH los autoriza. Sus días toman la letra en la asistencia.</p>
        </div>
    </div>

    <x-ui.pendientes :avisos="$pendientes" />

    {{-- Calendario del mes y las personas del día elegido --}}
    <div class="ui-cal-dos">
        <x-ui.panel :titulo="$cal['mes']['texto']" pista="Cuántas personas tienen cada letra. Toca un día para ver quiénes son.">
            <x-slot:accion>
                <nav class="ui-mes-nav" aria-label="Cambiar de mes">
                    <a class="ui-btn ui-btn-borde" href="{{ $urlCal(['mes' => $cal['mes']['anterior'], 'dia' => null]) }}" aria-label="Mes anterior">←</a>
                    @unless($cal['dia']['es_hoy'])<a class="ui-btn ui-btn-borde" href="{{ $urlCal(['mes' => null, 'dia' => null]) }}">Hoy</a>@endunless
                    <a class="ui-btn ui-btn-borde" href="{{ $urlCal(['mes' => $cal['mes']['siguiente'], 'dia' => null]) }}" aria-label="Mes siguiente">→</a>
                </nav>
            </x-slot:accion>
            <x-ui.calendario-conteo :semanas="$cal['semanas']" :url-dia="fn (string $f) => $urlCal(['dia' => $f])" />
        </x-ui.panel>

        <x-ui.panel :titulo="$cal['dia']['texto'].($cal['dia']['es_hoy'] ? ' · Hoy' : '')" :pista="$cal['dia']['festivo'] ? 'Inhábil: '.$cal['dia']['festivo'] : null">
            @if($cal['dia']['cuentas'])
                <nav class="ui-cal-letras" aria-label="Ver solo una letra">
                    <a href="{{ $urlCal([]) }}" @if(! $cal['letra']) aria-current="true" @endif>Todas <b>{{ number_format(array_sum(array_column($cal['dia']['cuentas'], 'total'))) }}</b></a>
                    @foreach($cal['dia']['cuentas'] as $c)
                        <a href="{{ $urlCal(['letra' => $c['clave']]) }}" title="{{ $c['nombre'] }}" @if($cal['letra'] === $c['clave']) aria-current="true" @endif>
                            <x-ui.codigo :clave="$c['clave']" :color="$c['color']" :estatus="null" :detalle="$c['nombre']" /> <b>{{ number_format($c['total']) }}</b></a>
                    @endforeach
                </nav>
                @if($cal['personas']->total() > 15 || filled($cal['buscar']))
                    <form method="get" action="{{ route('asistencia.permisos') }}" class="ui-cal-buscar" role="search">
                        <input type="hidden" name="dia" value="{{ $cal['dia']['fecha'] }}">
                        @if($cal['letra'])<input type="hidden" name="letra" value="{{ $cal['letra'] }}">@endif
                        <div class="ui-campo"><input type="search" name="quien_dia" value="{{ $cal['buscar'] }}" maxlength="100" placeholder="Matrícula o nombre" aria-label="Buscar en ese día"></div>
                        <button type="submit" class="ui-btn ui-btn-borde">Buscar</button>
                    </form>
                @endif
                <ul class="ui-cal-personas">
                    @forelse($cal['personas'] as $x)
                        <li>
                            <x-ui.codigo :clave="$x['codigo']->clave" :color="$x['codigo']->color" :estatus="$x['estatus']" :detalle="$x['codigo']->nombre" />
                            <a href="{{ route('asistencia.persona', ['empleado' => $x['id'], 'mes' => $cal['mes']['clave'], 'dia' => $cal['dia']['fecha']]) }}#dia" title="Abrir su día para verlo o cambiarle la letra">
                                <b>{{ $x['nombre'] }}</b><small><span class="ui-mono">{{ $x['matricula'] }}</span>@if($x['area']) · {{ $x['area'] }}@endif</small></a>
                            @if($x['permiso'])
                                <x-ui.estatus :tipo="$x['permiso'] === 'autorizado' ? 'ok' : 'pendiente'">{{ $x['permiso'] === 'autorizado' ? 'Autorizado' : 'Por autorizar' }}</x-ui.estatus>
                            @endif
                        </li>
                    @empty
                        <li class="ui-vacio">Nadie con «{{ $cal['buscar'] }}» ese día.</li>
                    @endforelse
                </ul>
                <x-ui.paginacion :paginas="$cal['personas']" que="personas" />
                <p class="ui-pista">Toca a una persona para cambiar su día, por ejemplo si sí vino a trabajar.</p>
            @else
                <p class="ui-vacio">Nadie tiene permiso, vacaciones ni día inhábil ese día.</p>
            @endif
        </x-ui.panel>
    </div>

    @if($puedeRegistrar)
        <x-ui.panel titulo="Registrar" id="registrar" :pista="$previo['empleado'] ? $previo['empleado']->nombre_completo : 'También puedes apartar días que todavía no llegan'">
            <form method="post" action="{{ route('asistencia.permisos.guardar') }}" class="ui-form">
                @csrf
                @if($desdeDia)<input type="hidden" name="volver" value="dia">@endif
                <fieldset class="ui-capa-opciones ui-tipos-permiso" data-elige>
                    <legend class="ui-oculto">¿Qué se registra?</legend>
                    @foreach($tiposForm as $clave => $texto)
                        <label>
                            <input type="radio" name="tipo" value="{{ $clave }}" @checked($tipoElegido === $clave) required>
                            <span><b><x-ui.codigo :clave="$letras[$clave]" color="vino" :estatus="null" decorativo /> {{ $texto }}</b><small>{{ $explica[$clave] }}</small></span>
                        </label>
                    @endforeach
                    @error('tipo')<small class="ui-campo-error">{{ $message }}</small>@enderror
                </fieldset>
                <fieldset class="ui-quien" data-elige>
                    <legend>¿A quién?</legend>
                    <label><input type="radio" name="quien" value="persona" @checked($quien === 'persona')> Una persona</label>
                    <label><input type="radio" name="quien" value="lista" @checked($quien === 'lista')> Varias matrículas</label>
                    <label><input type="radio" name="quien" value="filtro" @checked($quien === 'filtro')> {{ $esRh ? 'Un área, un tipo de nómina o todas' : 'Un área o un tipo de nómina' }}</label>
                </fieldset>
                <div data-solo-si="lista">
                    <x-ui.texto-largo etiqueta="Matrículas" nombre="matriculas" ayuda="Una por renglón o separadas con comas; puedes pegar una columna de Excel." placeholder="SYN-0001, SYN-0002" />
                </div>
                <div class="ui-form-linea ui-sin-margen" data-solo-si="filtro">
                    <x-ui.seleccion etiqueta="Área" nombre="area" :opciones="$areas" :vacio="$esRh ? 'Todas las áreas' : 'Todas mis áreas'" />
                    <x-ui.seleccion etiqueta="Tipo de nómina" nombre="tipo_nomina" :opciones="$tiposNomina" vacio="Todos" />
                </div>
                <div class="ui-form-linea ui-sin-margen">
                    <div data-solo-si="persona">
                        <x-ui.campo etiqueta="Matrícula" nombre="matricula" :valor="$previo['matricula']" maxlength="30" placeholder="SYN-0001" />
                    </div>
                    <x-ui.campo etiqueta="Desde" nombre="fecha_inicio" tipo="date" :valor="$previo['fecha']" requerido />
                    <div data-solo-si="{{ $completos }}">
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
                <small class="ui-campo-ayuda" data-solo-si="lista filtro">Antes de guardar verás a cuántas personas les toca. Los días que ya tengan registro no se cambian.</small>
                <small class="ui-campo-ayuda">
                    Los días laborables quedan con su letra, por validar (sin descansos ni festivos). No se cambian los días ya validados, cerrados ni
                    los de RH: el aviso dice cuáles. {{ $puedeAutorizar ? 'Como lo registras tú, queda autorizado.' : 'Queda por autorizar por RH.' }}
                    Un Permiso no descuenta por sí solo.
                </small>
            </form>
        </x-ui.panel>
    @endif

    <x-ui.panel class="ui-panel-espacio" titulo="Registrados" id="registrados" :pista="$grupo ? 'Las personas de un grupo' : ($esRh ? 'De todas las áreas' : 'De tus áreas y los que registraste')">
        <x-slot:accion>
            <nav class="ui-pestanas" aria-label="Estado de los permisos">
                @foreach($pestanas as $clave => $texto)
                    <a href="{{ $urlCal(['ver' => $clave]) }}#registrados" @if($ver === $clave) aria-current="page" @endif>{{ $texto }} ({{ $conteo[$clave] }})</a>
                @endforeach
            </nav>
        </x-slot:accion>
        @if($grupo)
            <p class="ui-volver"><a class="ui-enlace" href="{{ $urlCal([]) }}#registrados">← Ver todos</a></p>
        @endif
        @if($grupos->isNotEmpty())
            <ul class="ui-grupos">
                @foreach($grupos as $g)
                    @php
                        $gTipo = $tipos[$g->tipo?->clave] ?? $g->tipo?->nombre;
                        $gente = number_format($g->personas).' '.((int) $g->personas === 1 ? 'persona' : 'personas');
                    @endphp
                    <li>
                        <div>
                            <b>@if(isset($letras[$g->tipo?->clave]))<x-ui.codigo :clave="$letras[$g->tipo?->clave]" color="vino" :estatus="null" decorativo />@endif {{ $gTipo }} · {{ $gente }}</b>
                            <small><span class="ui-mono">{{ $g->cuando() }}</span> · {{ $g->observaciones }}@if($g->folio) · folio {{ $g->folio }}@endif · registró {{ $usuarios[$g->registrado_por] ?? '—' }}@if($ver === 'rechazados') · {{ $g->motivo_rechazo }}@endif</small>
                        </div>
                        <div class="ui-permiso-acciones">
                            <x-ui.boton tipo="borde" :href="$urlCal(['grupo' => $g->grupo]).'#registrados'">Ver personas</x-ui.boton>
                            @if($puedeAutorizar && $ver === 'por_autorizar')
                                <form method="post" action="{{ route('asistencia.permisos.grupo.autorizar', $g->grupo) }}" data-por-pasos data-por-pasos-que="personas"
                                    data-confirmar="¿Autorizar {{ mb_strtolower($gTipo) }} de {{ $gente }}?">
                                    @csrf
                                    <button type="submit" class="ui-btn ui-btn-dorado">✓ Autorizar a todas</button>
                                    <x-ui.avance-pasos :total="$g->personas" />
                                </form>
                            @endif
                            @if($puedeAutorizar && $ver !== 'rechazados')
                                <details class="ui-quitar">
                                    <summary>{{ $ver === 'autorizados' ? 'Anular el grupo' : 'Rechazar el grupo' }}</summary>
                                    <form method="post" action="{{ route('asistencia.permisos.grupo.rechazar', $g->grupo) }}" class="ui-form" data-por-pasos data-por-pasos-que="personas"
                                        data-confirmar="¿{{ $ver === 'autorizados' ? 'Anular' : 'Rechazar' }} {{ mb_strtolower($gTipo) }} de {{ $gente }}? Sus días regresan a lo que tenían.">
                                        @csrf
                                        <div class="ui-campo">
                                            <label for="rechazo-g-{{ $loop->index }}">Motivo <span aria-hidden="true">*</span></label>
                                            <input id="rechazo-g-{{ $loop->index }}" name="motivo_rechazo" required minlength="5" maxlength="500">
                                        </div>
                                        <button type="submit" class="ui-btn ui-btn-borde ui-btn-peligro">{{ $ver === 'autorizados' ? 'Anular' : 'Rechazar' }}</button>
                                        <x-ui.avance-pasos :total="$g->personas" />
                                    </form>
                                </details>
                            @endif
                            @if($ver === 'por_autorizar' && ((int) $g->registrado_por === auth()->id() || $esRh))
                                <form method="post" action="{{ route('asistencia.permisos.grupo.cancelar', $g->grupo) }}" data-por-pasos data-por-pasos-que="personas"
                                    data-confirmar="¿Cancelar el registro de {{ $gente }}? Sus días regresan a lo que tenían.">
                                    @csrf
                                    <button type="submit" class="ui-btn ui-btn-borde">Cancelar</button>
                                    <x-ui.avance-pasos :total="$g->personas" />
                                </form>
                            @endif
                        </div>
                    </li>
                @endforeach
            </ul>
        @endif
        @if($permisos->isEmpty() && $grupos->isNotEmpty())
            {{-- todo lo de este estado está en los grupos --}}
        @elseif($permisos->isEmpty())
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
                                    <small class="ui-mono">{{ $p->empleado?->matricula }}</small>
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
