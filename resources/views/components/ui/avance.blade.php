{{--
    Componente: BARRA DE AVANCE. 2026-12-07. Reutilizable.
    Props:  etiqueta · porcentaje (0–100) · color 'vino' | 'dorado' | 'arena'
    Ejemplo: <x-ui.avance etiqueta="Pre-nómina" :porcentaje="48" color="arena" />
    Estilos: .ui-avance
--}}
@props(['etiqueta', 'porcentaje' => 0, 'color' => 'vino'])
@php $p = max(0, min(100, (int) $porcentaje)); @endphp
<div class="ui-avance">
    <div class="ui-avance-cabeza"><span>{{ $etiqueta }}</span><b>{{ $p }}%</b></div>
    <div class="ui-avance-carril" role="progressbar" aria-label="{{ $etiqueta }}" aria-valuenow="{{ $p }}" aria-valuemin="0" aria-valuemax="100">
        <div class="ui-avance-relleno ui-{{ $color }}" style="width: {{ $p }}%"></div>
    </div>
</div>
