{{--
    Componente: CALENDARIO DEL MES con cuentas por día (2026-12-23, Alejandro). Chico; reutilizable (inhábiles y permisos; después,
    lista de asistencia y reportes). El de UNA persona, con su letra por día, es x-ui.calendario-mes.
    Props:
      semanas  lista de semanas (lunes a domingo): CalendarioPermisos::semanas. Cada día trae cuentas = [['clave','nombre','color','total']]
      urlDia   fn(string $fecha): string   al tocar un día lo elige
      que      lo que se cuenta, para el lector de pantalla («personas»)
    Cada día enseña hasta dos letras con su cuenta y «+N» si hay más. Hoy lleva contorno dorado; el elegido, fondo vino claro.
    Estilos: .ui-calendario, .ui-calendario-conteo (CSS §20 y §27)
--}}
@props(['semanas', 'urlDia', 'que' => 'personas'])
@php $corto = fn (int $n) => $n < 1000 ? (string) $n : rtrim(rtrim(number_format($n / 1000, 1), '0'), '.').'k'; @endphp
<div class="ui-calendario ui-calendario-conteo" role="grid" aria-label="Calendario del mes">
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
                            'ui-calendario-hoy' => $d['hoy'], 'ui-calendario-elegido' => $d['elegido']])
                        @if($d['elegido']) aria-current="date" @endif @if($d['festivo']) title="{{ $d['festivo'] }}" @endif
                        aria-label="{{ $d['texto'] }}{{ $d['hoy'] ? ' (hoy)' : '' }}: {{ $d['cuentas'] ? collect($d['cuentas'])->map(fn ($c) => $c['total'].' '.$que.' con '.$c['nombre'])->implode(', ') : 'nada' }}{{ $d['festivo'] ? ' · '.$d['festivo'] : '' }}">
                        <small>{{ $d['numero'] }}</small>
                        @foreach(array_slice($d['cuentas'], 0, 2) as $c)
                            <span class="ui-cuenta ui-codigo-{{ $c['color'] }}" aria-hidden="true">{{ $c['clave'] }} <b>{{ $corto($c['total']) }}</b></span>
                        @endforeach
                        @if(count($d['cuentas']) > 2)<span class="ui-cuenta-mas" aria-hidden="true">+{{ count($d['cuentas']) - 2 }}</span>@endif
                    </a>
                @endif
            @endforeach
        </div>
    @endforeach
</div>
