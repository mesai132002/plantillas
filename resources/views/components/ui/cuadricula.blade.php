{{--
    Componente: CUADRÍCULA persona × día de asistencia (2026-12-14 A3a; 2026-12-15 día en foco y enlaces, A3b).
    Reutilizable (asistencia por área, expediente de una persona).
    Props:
      dias        lista de ['fecha', 'numero', 'inicial', 'texto', 'fin_de_semana', 'festivo', 'foco', 'hoy', 'semana_foco']
      filas       lista de ['id', 'numero', 'nombre', 'area', 'celdas' => [fecha => null | ['clave', 'color', 'estatus', 'detalle', 'alerta']], 'por_validar']
                  alerta (2026-12-16, A3f): llegó tarde o salió antes sin permiso autorizado → punto de aviso en la celda
      urlDia      fn(string $fecha): string            al tocar el encabezado de un día, lo pone en foco
      urlCelda    fn(int $empleadoId, string $fecha): string   al tocar un día de una persona: su mes con ese día abierto
    Escritorio y tableta: tabla con la persona fija a la izquierda; la columna del día en foco se resalta y public/js/tablero-ui.js
    la centra al abrir (data-foco). Teléfono (≤720 px): una tarjeta por persona con SOLO la semana del día en foco (.ui-fuera-semana
    se esconde) y «Ver mes →».
    Cada celda usa x-ui.codigo. Día vacío: «·». Estilos: .ui-cuadricula (public/css/tablero-ui.css §19-§20)
--}}
@props(['dias', 'filas', 'urlDia', 'urlCelda'])
@php $fechaFoco = collect($dias)->firstWhere('foco', true)['fecha'] ?? ($dias[0]['fecha'] ?? null); @endphp
<div class="ui-cuadricula-caja" data-centrar-foco>
    <table class="ui-cuadricula">
        <caption class="ui-oculto">Asistencia por persona y día. Toca un día para verlo o capturarlo.</caption>
        <thead>
            <tr>
                <th scope="col" class="ui-cuadricula-persona">Persona</th>
                @foreach($dias as $d)
                    <th scope="col" @class(['ui-dia-fin' => $d['fin_de_semana'], 'ui-dia-festivo' => $d['festivo'], 'ui-dia-foco' => $d['foco'], 'ui-dia-hoy' => $d['hoy']])
                        @if($d['foco']) data-foco aria-current="date" @endif>
                        <a href="{{ $urlDia($d['fecha']) }}" title="Poner en foco: {{ $d['texto'] }}{{ $d['festivo'] ? ' · '.$d['festivo'] : '' }}">
                            <small>{{ $d['hoy'] ? 'hoy' : $d['inicial'] }}</small>{{ $d['numero'] }}
                        </a>
                    </th>
                @endforeach
                <th scope="col" class="ui-cuadricula-total">Por validar</th>
            </tr>
        </thead>
        <tbody>
            @foreach($filas as $f)
                <tr>
                    <th scope="row" class="ui-cuadricula-persona">
                        <a href="{{ $urlCelda($f['id'], $fechaFoco) }}" title="Ver el mes de {{ $f['nombre'] }}">
                            <b>{{ $f['nombre'] }}</b>
                        </a>
                        <small><span class="ui-mono">{{ $f['numero'] }}</span>@if($f['area']) · {{ $f['area'] }}@endif</small>
                        <a class="ui-ver-mes" href="{{ $urlCelda($f['id'], $fechaFoco) }}">Ver mes →</a>
                    </th>
                    @foreach($dias as $d)
                        @php $c = $f['celdas'][$d['fecha']] ?? null; @endphp
                        <td data-et="{{ $d['inicial'] }} {{ $d['numero'] }}"
                            @class(['ui-dia-fin' => $d['fin_de_semana'], 'ui-dia-festivo' => $d['festivo'], 'ui-dia-foco' => $d['foco'], 'ui-dia-hoy' => $d['hoy'], 'ui-fuera-semana' => ! $d['semana_foco']])>
                            <a @class(['ui-celda', 'ui-celda-alerta' => $c['alerta'] ?? false]) href="{{ $urlCelda($f['id'], $d['fecha']) }}"
                                aria-label="{{ $f['nombre'] }}, {{ $c ? $c['detalle'] : $d['texto'].': sin registro' }}"
                                title="{{ $c ? $c['detalle'] : $d['texto'].': sin registro' }}">
                                @if($c)
                                    <x-ui.codigo :clave="$c['clave']" :color="$c['color']" :estatus="$c['estatus']" decorativo />
                                @else
                                    <span class="ui-codigo-vacio" aria-hidden="true">·</span>
                                @endif
                            </a>
                        </td>
                    @endforeach
                    <td class="ui-cuadricula-total" data-et="Por validar en el periodo">
                        @if($f['por_validar'] > 0)<x-ui.estatus tipo="pendiente">{{ $f['por_validar'] }}</x-ui.estatus>@else<span class="ui-gris">0</span>@endif
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
