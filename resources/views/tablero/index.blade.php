{{--
    Portada / Tablero: GET / (TableroController@index, route 'tablero'). 2026-12-07.
    Réplica del diseño SING-maquetacion-dashboard.html con componentes x-ui.* (resources/views/components/ui).
    Datos: $datos de App\Services\Tablero\Resumen (muestra de config/sing.php → demo; las 4 cifras pueden ser reales).
    Botones sin pantalla todavía: avisan «en preparación» (data-aviso). Para conectarlos: darles :href="route(...)".
--}}
@extends('layouts.app')

@section('titulo', 'Resumen general')

@section('contenido')
    <div class="ui-bienvenida" id="inicio">
        <div>
            <h1>Centro de control institucional</h1>
            <p class="ui-sub">Visión ejecutiva de personal, asistencia y procesos de nómina municipal.</p>
        </div>
        <p class="ui-fecha"><span aria-hidden="true">◷</span>&nbsp; {{ $fecha }}</p>
    </div>

    {{-- Acciones principales (pendientes: POST /api/payroll/runs · exportar · POST /api/attendance/import) --}}
    <div class="ui-acciones">
        <x-ui.boton tipo="vino" icono="＋" aviso="Iniciar proceso de nómina · en preparación">Iniciar proceso de nómina</x-ui.boton>
        <x-ui.boton tipo="borde" icono="⇩" aviso="Exportar reporte · en preparación">Exportar reporte</x-ui.boton>
        <x-ui.boton tipo="dorado" icono="＋" aviso="Capturar asistencia · en preparación">Capturar asistencia</x-ui.boton>
    </div>

    @if($datos['es_muestra'])
        <p class="ui-muestra">Datos de muestra · se sustituyen al conectar cada módulo</p>
    @endif

    <div class="ui-metricas">
        @foreach($datos['metricas'] as $m)
            <x-ui.metrica :etiqueta="$m['etiqueta']" :valor="$m['valor']" :nota="$m['nota']" />
        @endforeach
    </div>

    <div class="ui-columnas">
        <x-ui.panel titulo="Comportamiento de asistencia" pista="Vista ilustrativa por semana · datos sintéticos">
            <x-slot:accion>
                {{-- (Pendiente) filtro de periodo: GET /api/attendance?from=&to= --}}
                <label class="ui-oculto" for="ui-periodo">Periodo de la gráfica</label>
                <select id="ui-periodo" class="ui-selector" data-aviso-cambio="Filtro de periodo · en preparación">
                    <option>Últimas 6 semanas</option>
                    <option>Últimos 30 días</option>
                </select>
            </x-slot:accion>
            <x-ui.barras :grupos="$datos['semanas']" />
        </x-ui.panel>

        <x-ui.panel titulo="Avance de procesos" pista="Seguimiento operativo del periodo">
            <div class="ui-avances">
                @foreach($datos['avance'] as $a)
                    <x-ui.avance :etiqueta="$a['etiqueta']" :porcentaje="$a['porcentaje']" :color="$a['color']" />
                @endforeach
            </div>
            <x-ui.aviso titulo="Control institucional:">
                las alertas de incidencias son informativas. Cualquier aclaración o efecto en nómina requiere validación y autorización
                conforme a las atribuciones correspondientes.
            </x-ui.aviso>
        </x-ui.panel>
    </div>

    {{-- Bandeja de seguimiento. En el teléfono cada renglón es tarjeta: cada <td> lleva data-et con su etiqueta --}}
    <x-ui.panel titulo="Movimientos recientes" pista="Actividad de muestra para la bandeja de seguimiento" id="asistencia">
        <x-slot:accion>
            <x-ui.boton tipo="borde" aviso="Vista completa · en preparación">Ver todos →</x-ui.boton>
        </x-slot:accion>
        <div class="ui-tabla-caja">
            <table class="ui-tabla">
                <thead>
                    <tr><th scope="col">Referencia</th><th scope="col">Área</th><th scope="col">Movimiento</th><th scope="col">Fecha</th><th scope="col">Estado</th></tr>
                </thead>
                <tbody>
                    @foreach($datos['movimientos'] as $mov)
                        <tr>
                            <td data-et="Referencia" class="ui-t1"><b class="ui-mono">{{ $mov['folio'] }}</b></td>
                            <td data-et="Área">{{ $mov['area'] }}</td>
                            <td data-et="Movimiento">{{ $mov['movimiento'] }}</td>
                            <td data-et="Fecha">{{ $mov['fecha'] }}</td>
                            <td data-et="Estado"><x-ui.estatus :tipo="$mov['estado']">{{ $mov['texto'] }}</x-ui.estatus></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </x-ui.panel>

    <div class="ui-dos">
        <x-ui.panel titulo="Actividad del sistema" pista="Eventos recientes de ejemplo" id="auditoria">
            <div class="ui-eventos">
                @foreach($datos['actividad'] as $ev)
                    <x-ui.evento :icono="$ev['icono']" :titulo="$ev['titulo']" :detalle="$ev['detalle']" />
                @endforeach
            </div>
        </x-ui.panel>

        <x-ui.panel titulo="Accesos rápidos" pista="Módulos frecuentes">
            <div class="ui-accesos">
                @foreach($datos['accesos'] as $ac)
                    <x-ui.acceso :icono="$ac['icono']" :texto="$ac['texto']" :ancla="$ac['ancla']" />
                @endforeach
            </div>
        </x-ui.panel>
    </div>
@endsection
