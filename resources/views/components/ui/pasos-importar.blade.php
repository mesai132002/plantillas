{{--
    Componente: PASOS de la importación (2026-12-16, A3d). Dice en qué paso va el usuario: 1 Subir · 2 Revisar · 3 Aplicar.
    Props:
      paso   1, 2 o 3: el paso actual (los anteriores salen hechos)
      error  true si el paso actual se detuvo por errores (se pinta en vino claro con «!»)
      hecho  true cuando ya se aplicó (los tres hechos)
      aplicar  lo que dice debajo de «Aplicar» (2026-12-22: el Excel de RH de asistencias va «Por partes»)
    Ejemplo: <x-ui.pasos-importar :paso="2" :error="true" />
    Estilos: .ui-pasos
--}}
@props(['paso' => 1, 'error' => false, 'hecho' => false, 'aplicar' => 'Todo o nada'])
@php $pasos = [1 => ['Subir', 'CSV o XLSX'], 2 => ['Revisar', 'Qué hará cada fila'], 3 => ['Aplicar', $aplicar]]; @endphp
<ol class="ui-pasos" aria-label="Pasos de la importación">
    @foreach($pasos as $n => [$titulo, $detalle])
        @php
            $estado = $hecho || $n < $paso ? 'hecho' : ($n === $paso ? ($error ? 'error' : 'actual') : 'pendiente');
        @endphp
        <li class="ui-paso ui-paso-{{ $estado }}" @if($n === $paso && ! $hecho) aria-current="step" @endif>
            <span class="ui-paso-numero" aria-hidden="true">{{ $estado === 'hecho' ? '✓' : ($estado === 'error' ? '!' : $n) }}</span>
            <span><b>{{ $titulo }}</b><small>{{ $detalle }}</small></span>
        </li>
    @endforeach
</ol>
