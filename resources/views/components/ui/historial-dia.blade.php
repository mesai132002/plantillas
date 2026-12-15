{{--
    Componente: HISTORIAL de un día de asistencia (2026-12-15, A3b). Lo más nuevo arriba. Reutilizable.
    Prop: entradas  lista de ['accion', 'tipo', 'cambio', 'motivo', 'usuario', 'cuando'] (CalendarioPersona::historial)
    Viene de asistencia_historial (de solo agregar): nadie lo puede borrar ni cambiar.
    Estilos: .ui-historial (§20)
--}}
@props(['entradas'])
@if(empty($entradas))
    <p class="ui-vacio">Sin movimientos para este día.</p>
@else
    <ol class="ui-historial">
        @foreach($entradas as $h)
            <li @class(['ui-historial-choque' => $h['tipo'] === 'rechazado_rh', 'ui-historial-valido' => $h['tipo'] === 'validado'])>
                <b>{{ $h['accion'] }}</b>@if($h['cambio']) <span class="ui-mono">{{ $h['cambio'] }}</span>@endif
                <small>{{ $h['usuario'] }} · {{ $h['cuando'] }}</small>
                @if($h['motivo'])<q>{{ $h['motivo'] }}</q>@endif
            </li>
        @endforeach
    </ol>
@endif
