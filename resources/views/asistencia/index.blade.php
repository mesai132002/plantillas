{{--
    Asistencia (2026-12-14 A3a; 2026-12-15 día en foco y captura, A3b). GET /asistencia → Web\AsistenciaController@index (asistencia.ver).
    Datos: App\Domains\Asistencia\Services\CuadriculaAsistencia::consultar → periodo, dias, filas, pagina, resumen, foco, sin_areas.
    Filtros por GET (periodo, area, tipo, buscar, dia): se pueden guardar o compartir como enlace.

    2026-12-22, REDISEÑO (Alejandro: que casi todo se vea sin bajar y que solo se desplace la lista «Por persona y día»). En escritorio y
    tableta la página mide lo que la pantalla (@section('clase', 'ui-fija'), CSS §26) y solo se desplaza la cuadrícula. De arriba abajo:
      1. Título, «Lo que falta» (x-ui.desplegable + x-ui.pendientes, $pendientes) y los botones: Personas → personal, Permisos y
         periodos → asistencia/permisos, Horarios → asistencia/horarios (RH), Importar archivo → asistencia/importar.
      2. Filtros en una línea (en el teléfono, plegados). El de área va agrupado por Dirección ($areasAgrupadas).
      3. DÍA EN FOCO: ← el día →, sus cifras, «Validar los N del día» (POST /asistencia/validar-dia, con confirmación) y «Cierre del
         día» (desplegable: una fila por área con «Cerrar el día», POST /asistencia/cerrar-dia, o «Reabrir» con motivo, POST
         /asistencia/reabrir-dia; primero las que ya se pueden cerrar; con más de 8, un buscador). Datos: CierreDiario::estado → $cierres.
      4. «Por persona y día»: las cifras del periodo, «Resumen» (desplegable: días por código, que también es la leyenda, y qué cuenta
         para la nómina), las páginas y la cuadrícula (x-ui.cuadricula): tocar un día → la persona en ese día (asistencia/persona) para
         capturar, corregir o validar. Un punto en la celda = jornada por revisar (llegó tarde o salió antes sin permiso autorizado).
    Teléfono: lo mismo, en una columna que sí se desplaza; las personas salen en tarjetas.
--}}
@extends('layouts.app')

@section('titulo', 'Asistencia')
@section('clase', 'ui-fija')

@php
    $base = array_filter(['periodo' => $filtro['periodo'], 'area' => $filtro['area'], 'tipo' => $filtro['tipo'], 'buscar' => $filtro['buscar'] ?: null]);
    $urlDia = fn (string $fecha) => route('asistencia', $base + ['dia' => $fecha]);
    $urlCelda = fn (int $id, string $fecha) => route('asistencia.persona', ['empleado' => $id, 'mes' => substr($fecha, 0, 7), 'dia' => $fecha]).'#dia';
    $conFiltros = $filtro['area'] || $filtro['tipo'] || $filtro['buscar'] !== '';
    $cerradas = collect($cierres)->where('cerrado', true)->count();
    $porCerrar = collect($cierres)->where('puede_cerrar', true)->count();
    $alertas = $resumen['alertas_b'] + $resumen['colisiones'];
@endphp

@section('contenido')
    <div class="ui-as-cabeza">
        <div>
            <h1>Asistencia</h1>
            <p class="ui-sub">{{ $periodo['etiqueta'] }} · {{ $todasLasAreas ? 'todas las áreas' : 'tus áreas' }}</p>
        </div>
        @unless($sin_areas)
            {{-- Lo que falta (A6): qué falta en el periodo, por qué y a dónde ir (PendientesAsistencia) --}}
            <x-ui.desplegable id="falta" titulo="Lo que falta" :cuenta="$pendientes ? count($pendientes) : '✓ Al día'" :tipo="$pendientes ? 'pendiente' : 'ok'">
                <x-ui.pendientes :avisos="$pendientes" />
            </x-ui.desplegable>
        @endunless
        <div class="ui-acciones-cabeza">
            <x-ui.boton tipo="borde" :href="route('personal')" icono="☺">Personas</x-ui.boton>
            @if($puedePermisos)
                <x-ui.boton tipo="borde" :href="route('asistencia.permisos')" icono="◔">Permisos y periodos</x-ui.boton>
            @endif
            @if($puedeHorarios)
                <x-ui.boton tipo="borde" :href="route('asistencia.horarios')" icono="◷">Horarios</x-ui.boton>
            @endif
            @if($puedeImportar)
                <x-ui.boton tipo="borde" :href="route('asistencia.importar')" icono="⇪">Importar archivo</x-ui.boton>
            @endif
        </div>
    </div>

    <details class="ui-as-filtros" data-abierto-escritorio open>
        <summary>Filtros <small>{{ $conFiltros ? 'hay filtros puestos' : 'periodo, área, tipo de nómina o persona' }}</small></summary>
        <form method="get" action="{{ route('asistencia') }}" class="ui-form ui-form-linea ui-filtros" role="search" aria-label="Filtros de asistencia">
            <x-ui.seleccion etiqueta="Periodo" nombre="periodo" :opciones="$periodos->pluck('etiqueta', 'id')" :valor="$filtro['periodo']"
                :vacio="$periodos->isEmpty() ? $periodo['etiqueta'] : null" />
            <x-ui.seleccion etiqueta="Área" nombre="area" :opciones="$areasAgrupadas" :valor="$filtro['area']"
                :vacio="$todasLasAreas ? 'Todas las áreas' : 'Todas mis áreas'" />
            <x-ui.seleccion etiqueta="Tipo de nómina" nombre="tipo" :opciones="$tiposNomina" :valor="$filtro['tipo']" vacio="Todos" />
            <x-ui.campo etiqueta="Persona" nombre="buscar" tipo="search" :valor="$filtro['buscar']" maxlength="100" placeholder="Matrícula o nombre" />
            <button type="submit" class="ui-btn ui-btn-vino">Ver</button>
            @if($conFiltros)
                <x-ui.boton tipo="borde" :href="route('asistencia', array_filter(['periodo' => $filtro['periodo']]))">Quitar filtros</x-ui.boton>
            @endif
        </form>
    </details>

    @if($sin_areas)
        <x-ui.aviso titulo="Sin áreas asignadas:">
            tu cuenta todavía no atiende ningún área. Pide al administrador que te las asigne en «Cuentas y roles».
        </x-ui.aviso>
    @else
        {{-- Día en foco --}}
        <section class="ui-foco" aria-label="Día en foco">
            <div class="ui-foco-dia">
                @if($foco['anterior'])
                    <a class="ui-btn ui-btn-borde ui-foco-flecha" href="{{ $urlDia($foco['anterior']) }}" aria-label="Día anterior">←</a>
                @else
                    <span class="ui-btn ui-btn-borde ui-foco-flecha" aria-hidden="true">←</span>
                @endif
                <div>
                    <small>Día en foco @if($foco['es_hoy'])<b class="ui-foco-es-hoy">· Hoy</b>@elseif($foco['hoy'])<a class="ui-enlace ui-foco-hoy" href="{{ $urlDia($foco['hoy']) }}">Ir a hoy</a>@endif</small>
                    <strong>{{ ucfirst($foco['texto']) }}</strong>
                </div>
                @if($foco['siguiente'])
                    <a class="ui-btn ui-btn-borde ui-foco-flecha" href="{{ $urlDia($foco['siguiente']) }}" aria-label="Día siguiente">→</a>
                @else
                    <span class="ui-btn ui-btn-borde ui-foco-flecha" aria-hidden="true">→</span>
                @endif
            </div>
            <ul class="ui-foco-cifras">
                <li><b>{{ number_format($foco['registros']) }}</b> con registro</li>
                <li><b>{{ number_format($foco['por_validar']) }}</b> por validar</li>
                <li><b>{{ number_format($foco['sin_registro']) }}</b> sin registro</li>
            </ul>
            <div class="ui-foco-acciones">
                @if($puedeValidar && $foco['validables'] > 0)
                    <form method="post" action="{{ route('asistencia.validar-dia') }}"
                        data-confirmar="¿Validar {{ $foco['validables'] === 1 ? 'el registro' : 'los '.number_format($foco['validables']).' registros' }} por validar del {{ $foco['corto'] }}? Desde ahí cuentan para la nómina.">
                        @csrf
                        <input type="hidden" name="fecha" value="{{ $foco['fecha'] }}">
                        @foreach($base as $nombre => $valor)<input type="hidden" name="{{ $nombre }}" value="{{ $valor }}">@endforeach
                        <button type="submit" class="ui-btn ui-btn-dorado">✓ Validar {{ $foco['validables'] === 1 ? 'el del día' : 'los '.number_format($foco['validables']).' del día' }}</button>
                    </form>
                @elseif($puedeValidar && $foco['registros'] > 0 && $foco['por_validar'] === 0)
                    <x-ui.estatus tipo="ok">Todo el día validado</x-ui.estatus>
                @endif
                @if($cierres)
                    <x-ui.desplegable id="cierres" titulo="Cierre del día" lado="derecha" :tipo="$cerradas === count($cierres) ? 'ok' : 'pendiente'"
                        :cuenta="$porCerrar ? $porCerrar.' por cerrar' : $cerradas.' de '.count($cierres)" encabezado="Cierre del día por área"
                        :pista="$foco['corto'].' · '.$cerradas.' de '.count($cierres).(count($cierres) === 1 ? ' área cerrada' : ' áreas cerradas').' · un día cerrado ya no se cambia sin reabrirlo'">
                        @if(count($cierres) > 8)
                            <div class="ui-campo ui-buscador">
                                <label for="buscar-cierre">Buscar un área</label>
                                <input id="buscar-cierre" type="search" autocomplete="off" data-filtra="#lista-cierres" placeholder="Escribe parte del nombre">
                            </div>
                        @endif
                        <ul class="ui-cierres" id="lista-cierres">
                            @foreach(collect($cierres)->sortBy(fn ($c) => $c['puede_cerrar'] ? 0 : ($c['cerrado'] ? 2 : 1)) as $c)
                                <li @class(['ui-cierre-cerrado' => $c['cerrado']])>
                                    <span class="ui-cierre-area">
                                        <b>{{ $c['area'] }}</b>
                                        <small>{{ number_format($c['registros']) }} {{ $c['registros'] === 1 ? 'registro' : 'registros' }}@if($c['cerrado']) · cerró {{ $c['cerro'] ?? '—' }}, {{ $c['cerrado_en'] }}@endif</small>
                                    </span>
                                    @if($c['cerrado'])
                                        <x-ui.estatus tipo="ok">🔒 Cerrado</x-ui.estatus>
                                        @if($c['puede_reabrir'])
                                            <details class="ui-quitar ui-cierre-reabrir">
                                                <summary>Reabrir</summary>
                                                <form method="post" action="{{ route('asistencia.reabrir-dia') }}" class="ui-form"
                                                    data-confirmar="¿Reabrir el {{ $foco['corto'] }} para {{ $c['area'] }}? Queda en la bitácora con tu motivo.">
                                                    @csrf
                                                    <input type="hidden" name="fecha" value="{{ $foco['fecha'] }}">
                                                    <input type="hidden" name="departamento_id" value="{{ $c['departamento_id'] }}">
                                                    @foreach($base as $nombre => $valor)<input type="hidden" name="{{ $nombre }}" value="{{ $valor }}">@endforeach
                                                    <div class="ui-campo">
                                                        <label for="motivo-reabrir-{{ $c['departamento_id'] }}">Motivo <span aria-hidden="true">*</span></label>
                                                        <input id="motivo-reabrir-{{ $c['departamento_id'] }}" name="motivo_reabrir" required minlength="5" maxlength="500"
                                                            placeholder="P. ej. llegó la incapacidad de una persona">
                                                    </div>
                                                    <button type="submit" class="ui-btn ui-btn-borde ui-btn-peligro">Reabrir el día</button>
                                                </form>
                                            </details>
                                        @endif
                                    @else
                                        @if($c['reabierto'])<x-ui.estatus tipo="revision" title="{{ $c['motivo_reapertura'] }}">Reabierto</x-ui.estatus>@endif
                                        @if($c['puede_cerrar'])
                                            <form method="post" action="{{ route('asistencia.cerrar-dia') }}"
                                                data-confirmar="¿Cerrar el {{ $foco['corto'] }} para {{ $c['area'] }}? Sus {{ $c['registros'] }} registros ya no se podrán cambiar sin reabrirlo.">
                                                @csrf
                                                <input type="hidden" name="fecha" value="{{ $foco['fecha'] }}">
                                                <input type="hidden" name="departamento_id" value="{{ $c['departamento_id'] }}">
                                                @foreach($base as $nombre => $valor)<input type="hidden" name="{{ $nombre }}" value="{{ $valor }}">@endforeach
                                                <button type="submit" class="ui-btn ui-btn-vino">🔒 Cerrar el día</button>
                                            </form>
                                        @elseif($c['falta'])
                                            <small class="ui-cierre-falta">{{ $c['falta'] }}</small>
                                        @else
                                            <small class="ui-cierre-falta">Listo para cerrar (tu cuenta no cierra días).</small>
                                        @endif
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                    </x-ui.desplegable>
                @endif
            </div>
        </section>

        {{-- Por persona y día --}}
        <section class="ui-panel ui-as-lista">
            <div class="ui-as-lista-cabeza">
                <h2>Por persona y día</h2>
                <ul class="ui-as-cifras" aria-label="Cifras del periodo">
                    <li title="Con registros o adscritas en el periodo"><b>{{ number_format($resumen['personas']) }}</b> {{ $resumen['personas'] === 1 ? 'persona' : 'personas' }}</li>
                    <li title="{{ number_format($resumen['validados']) }} validados"><b>{{ number_format($resumen['registros']) }}</b> registros</li>
                    <li title="Aún no cuentan para la nómina"><b>{{ number_format($resumen['por_validar']) }}</b> por validar</li>
                    @if($alertas)<li class="ui-as-alerta" title="{{ $resumen['alertas_b'] }} «ya no está en el área» · {{ $resumen['colisiones'] }} choques RH/área"><b>{{ number_format($alertas) }}</b> {{ $alertas === 1 ? 'alerta' : 'alertas' }}</li>@endif
                </ul>
                <x-ui.desplegable id="resumen" titulo="Resumen y códigos" lado="derecha" encabezado="Resumen por código"
                    pista="Días de cada código en el periodo y cuántos faltan por validar">
                    <ul class="ui-resumen-codigos">
                        @foreach($resumen['codigos'] as $c)
                            <li @class(['ui-resumen-cero' => $c['total'] === 0]) title="{{ $c['tratamiento'] }}">
                                <x-ui.codigo :clave="$c['clave']" :color="$c['color']" :estatus="null" :detalle="$c['clave'].' · '.$c['nombre']" />
                                <span>{{ $c['nombre'] }}</span>
                                <b>{{ number_format($c['total']) }}</b>
                                @if($c['por_validar'] > 0)<small>{{ number_format($c['por_validar']) }} por validar</small>@endif
                            </li>
                        @endforeach
                    </ul>
                    <p class="ui-leyenda-estados">
                        <x-ui.codigo clave="A" color="ok" estatus="validado" detalle="Ejemplo: validado" /> validado
                        <x-ui.codigo clave="A" color="ok" estatus="capturado" detalle="Ejemplo: por validar" /> por validar
                        <x-ui.codigo clave="A" color="ok" estatus="cerrado" detalle="Ejemplo: día cerrado" /> día cerrado
                        <span class="ui-codigo-vacio" aria-hidden="true">·</span> sin registro
                        <span class="ui-celda ui-celda-alerta ui-leyenda-alerta" aria-hidden="true"><x-ui.codigo clave="A" color="ok" estatus="capturado" decorativo /></span> revisar jornada (llegó tarde o salió antes sin permiso)
                    </p>
                    @if($alertas)<p class="ui-pista">Alertas del periodo: {{ $resumen['alertas_b'] }} «ya no está en el área» · {{ $resumen['colisiones'] }} choques RH/área.</p>@endif
                    <p class="ui-pista"><b>Recuerda:</b> un día solo cuenta para la nómina cuando está validado. Lo que el sistema marcó solo (reloj,
                        descanso, festivo) queda por validar hasta que RH o el jefe del área lo revisen. Si RH ya registró un día, el área no lo cambia.</p>
                </x-ui.desplegable>
                <x-ui.paginacion :paginas="$pagina" que="personas" corta />
            </div>
            @if($filas->isEmpty())
                <p class="ui-vacio">No hay personas ni registros de asistencia con estos filtros en {{ $periodo['etiqueta'] }}.</p>
            @else
                <x-ui.cuadricula :dias="$dias" :filas="$filas" :url-dia="$urlDia" :url-celda="$urlCelda" />
                <p class="ui-as-pie">Toca un día de una persona para verlo, capturarlo o corregirlo; toca el número de un día para ponerlo en foco.
                    <span class="ui-solo-telefono-texto">Cada tarjeta enseña la {{ $foco['semana'] }}.</span></p>
            @endif
        </section>
    @endif
@endsection
