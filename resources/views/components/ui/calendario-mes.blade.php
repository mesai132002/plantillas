{{--
    Componente: CALENDARIO DEL MES de una persona (2026-12-15, A3b). Reutilizable (expediente, vacaciones, incidencias).
    Props:
      semanas  lista de semanas (lunes a domingo); cada día: ['fecha', 'numero', 'en_mes', 'hoy', 'elegido', 'fin_de_semana',
               'festivo', 'texto', 'celda' => null | ['clave', 'color', 'estatus', 'nombre', 'alerta']]  (CalendarioPersona::mes)
               alerta (2026-12-16): jornada por revisar (llegó tarde o salió antes sin permiso) → punto de aviso
      urlDia   fn(string $fecha): string   al tocar un día lo elige (abre su panel)
    Hoy lleva contorno; el elegido, fondo vino claro. Los días de otro mes salen tenues y sin enlace.
    Estilos: .ui-calendario (public/css/tablero-ui.css §20)
--}}
@props(['semanas', 'urlDia'])
<div class="ui-calendario" role="grid" aria-label="Calendario del mes">
    <div class="ui-calendario-fila ui-calendario-cabeza" role="row">
        @foreach(['lu', 'ma', 'mi', 'ju', 'vi', 'sá', 'do'] as $d)<span role="columnheader">{{ $d }}</span>@endforeach
    </div>
    @foreach($semanas as $semana)
        <div class="ui-calendario-fila" role="row">
            @foreach($semana as $d)
                @if(! $d['en_mes'])
                    <span class="ui-calendario-dia ui-calendario-fuera" role="gridcell" aria-hidden="true">{{ $d['numero'] }}</span>
                @else
                    <a role="gridcell" href="{{ $urlDia($d['fecha']) }}"
                        @class(['ui-calendario-dia', 'ui-calendario-fin' => $d['fin_de_semana'], 'ui-calendario-festivo' => $d['festivo'],
                            'ui-calendario-hoy' => $d['hoy'], 'ui-calendario-elegido' => $d['elegido'], 'ui-celda-alerta' => $d['celda']['alerta'] ?? false])
                        @if($d['elegido']) aria-current="date" @endif
                        aria-label="{{ $d['texto'] }}{{ $d['hoy'] ? ' (hoy)' : '' }}: {{ $d['celda'] ? $d['celda']['clave'].' · '.$d['celda']['nombre'].' · '.['capturado' => 'por validar', 'validado' => 'validado', 'cerrado' => 'día cerrado'][$d['celda']['estatus']] : 'sin registro' }}{{ ($d['celda']['alerta'] ?? false) ? ' · revisar jornada' : '' }}{{ $d['festivo'] ? ' · '.$d['festivo'] : '' }}">
                        <small>{{ $d['numero'] }}</small>
                        @if($d['celda'])
                            <x-ui.codigo :clave="$d['celda']['clave']" :color="$d['celda']['color']" :estatus="$d['celda']['estatus']" decorativo />
                        @else
                            <span class="ui-codigo-vacio" aria-hidden="true">·</span>
                        @endif
                    </a>
                @endif
            @endforeach
        </div>
    @endforeach
</div>
