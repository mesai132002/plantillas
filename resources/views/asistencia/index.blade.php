{{--
    Asistencia (2026-12-14 A3a; 2026-12-15 día en foco y captura, A3b). GET /asistencia → Web\AsistenciaController@index (asistencia.ver).
    Datos: App\Domains\Asistencia\Services\CuadriculaAsistencia::consultar → periodo, dias, filas, pagina, resumen, foco, sin_areas.
    Filtros por GET (periodo, area, buscar, dia): se pueden guardar o compartir como enlace.
    Partes, de arriba abajo:
      1. Filtros.
      2. Barra del DÍA EN FOCO (comentario de Ivan): ← día anterior · el día · día siguiente →, sus cifras y «Validar los N del día»
         (POST /asistencia/validar-dia, pide confirmación con data-confirmar → public/js/tablero-ui.js).
         Debajo (A3c, 2026-12-15): «Cierre del día por área»: una fila por área con su estado y «Cerrar el día» (POST
         /asistencia/cerrar-dia) o «Reabrir» con motivo (POST /asistencia/reabrir-dia). Datos: CierreDiario::estado → $cierres.
      3. Cuatro cifras del periodo.
      4. Resumen por código (también es la leyenda): plegable; cerrado en el teléfono, abierto en escritorio (data-abierto-escritorio).
      5. Cuadrícula (x-ui.cuadricula): tocar un día → la persona en ese día (asistencia/persona) para capturar, corregir o validar.
    Arriba a la derecha (A3d, 2026-12-16): «Importar archivo» → asistencia/importar (con el permiso asistencia.importar).
    (A3f, 2026-12-16): «Permisos por horas» → asistencia/permisos y «Horarios» → asistencia/horarios (RH). En la cuadrícula, un
    punto en la celda = jornada por revisar (llegó tarde o salió antes sin permiso autorizado).
    (A6, 2026-12-17): el botón es «Permisos y periodos», y arriba del día en foco va «Lo que falta» (x-ui.pendientes, $pendientes).
    (A7b, 2026-12-18): el filtro de área viene agrupado por Dirección ($areasAgrupadas) y hay uno de tipo de nómina (?tipo=); botón
    «Personas» → personal (buscar y abrir la ficha de alguien).
--}}
@extends('layouts.app')

@section('titulo', 'Asistencia')

@php
    $base = array_filter(['periodo' => $filtro['periodo'], 'area' => $filtro['area'], 'tipo' => $filtro['tipo'], 'buscar' => $filtro['buscar'] ?: null]);
    $urlDia = fn (string $fecha) => route('asistencia', $base + ['dia' => $fecha]);
    $urlCelda = fn (int $id, string $fecha) => route('asistencia.persona', ['empleado' => $id, 'mes' => substr($fecha, 0, 7), 'dia' => $fecha]).'#dia';
@endphp

@section('contenido')
    <div class="ui-bienvenida">
        <div>
            <h1>Asistencia</h1>
            <p class="ui-sub">{{ $periodo['etiqueta'] }} · {{ $todasLasAreas ? 'todas las áreas' : 'tus áreas' }}</p>
        </div>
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

    <form method="get" action="{{ route('asistencia') }}" class="ui-form ui-form-linea ui-filtros" role="search" aria-label="Filtros de asistencia">
        <x-ui.seleccion etiqueta="Periodo" nombre="periodo" :opciones="$periodos->pluck('etiqueta', 'id')" :valor="$filtro['periodo']"
            :vacio="$periodos->isEmpty() ? $periodo['etiqueta'] : null" />
        <x-ui.seleccion etiqueta="Área" nombre="area" :opciones="$areasAgrupadas" :valor="$filtro['area']"
            :vacio="$todasLasAreas ? 'Todas las áreas' : 'Todas mis áreas'" />
        <x-ui.seleccion etiqueta="Tipo de nómina" nombre="tipo" :opciones="$tiposNomina" :valor="$filtro['tipo']" vacio="Todos" />
        <x-ui.campo etiqueta="Persona" nombre="buscar" tipo="search" :valor="$filtro['buscar']" maxlength="100" placeholder="Matrícula o nombre" />
        <button type="submit" class="ui-btn ui-btn-vino">Ver</button>
        @if($filtro['area'] || $filtro['tipo'] || $filtro['buscar'] !== '')
            <x-ui.boton tipo="borde" :href="route('asistencia', array_filter(['periodo' => $filtro['periodo']]))">Quitar filtros</x-ui.boton>
        @endif
    </form>

    @if($sin_areas)
        <x-ui.aviso titulo="Sin áreas asignadas:">
            tu cuenta todavía no atiende ningún área. Pide al administrador que te las asigne en «Cuentas y roles».
        </x-ui.aviso>
    @else
        {{-- 1b. Lo que falta (A6, 2026-12-17): qué falta en el periodo, por qué y a dónde ir (PendientesAsistencia) --}}
        <x-ui.pendientes :avisos="$pendientes" />

        {{-- 2. Día en foco --}}
        <section class="ui-foco" aria-label="Día en foco">
            <div class="ui-foco-dia">
                @if($foco['anterior'])
                    <a class="ui-btn ui-btn-borde ui-foco-flecha" href="{{ $urlDia($foco['anterior']) }}" aria-label="Día anterior">←</a>
                @else
                    <span class="ui-btn ui-btn-borde ui-foco-flecha" aria-hidden="true">←</span>
                @endif
                <div>
                    <small>Día en foco</small>
                    <strong>{{ ucfirst($foco['texto']) }}</strong>
                    @if($foco['es_hoy'])<x-ui.estatus tipo="ok">Hoy</x-ui.estatus>@endif
                    @if($foco['hoy'])<a class="ui-enlace ui-foco-hoy" href="{{ $urlDia($foco['hoy']) }}">Ir a hoy</a>@endif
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
            @if($puedeValidar && $foco['validables'] > 0)
                <form method="post" action="{{ route('asistencia.validar-dia') }}"
                    data-confirmar="¿Validar {{ $foco['validables'] === 1 ? 'el registro' : 'los '.$foco['validables'].' registros' }} por validar del {{ $foco['corto'] }}? Desde ahí cuentan para la nómina.">
                    @csrf
                    <input type="hidden" name="fecha" value="{{ $foco['fecha'] }}">
                    @foreach($base as $nombre => $valor)<input type="hidden" name="{{ $nombre }}" value="{{ $valor }}">@endforeach
                    <button type="submit" class="ui-btn ui-btn-dorado">✓ Validar {{ $foco['validables'] === 1 ? 'el del día' : 'los '.$foco['validables'].' del día' }}</button>
                </form>
            @elseif($puedeValidar && $foco['registros'] > 0 && $foco['por_validar'] === 0)
                <x-ui.estatus tipo="ok">Todo el día validado</x-ui.estatus>
            @endif
            @if($cierres)
                @php $cerradas = collect($cierres)->where('cerrado', true)->count(); @endphp
                <details class="ui-cierres" @if(count($cierres) <= 4) open @endif>
                    <summary>
                        <b>Cierre del día por área</b>
                        <small>{{ $cerradas }} de {{ count($cierres) }} {{ count($cierres) === 1 ? 'área cerrada' : 'áreas cerradas' }} · un día cerrado ya no se cambia sin reabrirlo</small>
                    </summary>
                    <ul>
                        @foreach($cierres as $c)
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
                </details>
            @endif
            <p class="ui-foco-pista">Toca el número de un día para ponerlo en foco, o un día de una persona para verlo y corregirlo.
                <span class="ui-solo-telefono-texto">En el teléfono cada tarjeta enseña la {{ $foco['semana'] }}.</span></p>
        </section>

        {{-- 3. Cifras del periodo --}}
        <div class="ui-metricas">
            <x-ui.metrica etiqueta="Personas" :valor="number_format($resumen['personas'])" nota="Con registros o adscritas en el periodo" />
            <x-ui.metrica etiqueta="Registros" :valor="number_format($resumen['registros'])" :nota="number_format($resumen['validados']).' validados'" />
            <x-ui.metrica etiqueta="Por validar" :valor="number_format($resumen['por_validar'])" nota="Aún no cuentan para la nómina" />
            <x-ui.metrica etiqueta="Alertas" :valor="number_format($resumen['alertas_b'] + $resumen['colisiones'])"
                :nota="$resumen['alertas_b'].' «ya no está en el área» · '.$resumen['colisiones'].' choques RH/área'" />
        </div>

        {{-- 4. Resumen por código (plegable) --}}
        <details class="ui-panel ui-plegable" data-abierto-escritorio open>
            <summary>
                <span><b>Resumen por código</b><small>Días de cada código en el periodo y cuántos faltan por validar · también es la leyenda</small></span>
                <span class="ui-plegable-flecha" aria-hidden="true">⌄</span>
            </summary>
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
        </details>

        {{-- 5. Cuadrícula --}}
        <x-ui.panel class="ui-panel-espacio" titulo="Por persona y día"
            :pista="number_format($resumen['personas']).' personas · toca un día para verlo, capturarlo o validarlo'">
            @if($filas->isEmpty())
                <p class="ui-vacio">No hay personas ni registros de asistencia con estos filtros en {{ $periodo['etiqueta'] }}.</p>
            @else
                <x-ui.cuadricula :dias="$dias" :filas="$filas" :url-dia="$urlDia" :url-celda="$urlCelda" />
                <x-ui.paginacion :paginas="$pagina" que="personas" />
            @endif
        </x-ui.panel>

        <x-ui.aviso titulo="Recuerda:">
            un día solo cuenta para la nómina cuando está validado. Lo que el sistema marcó solo (reloj, descanso, festivo) queda por
            validar hasta que RH o el jefe del área lo revisen. Si RH ya registró un día, el área no lo cambia.
        </x-ui.aviso>
    @endif
@endsection
