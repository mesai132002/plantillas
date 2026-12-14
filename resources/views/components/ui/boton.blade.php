{{--
    Componente: BOTÓN. 2026-12-07. Reutilizable.
    Props:
      tipo   'vino' (principal) · 'dorado' (acción de captura) · 'borde' (secundario)
      href   destino si ya existe la pantalla (pinta un <a>); sin href pinta un <button>
      aviso  texto del aviso flotante mientras la acción no existe (data-aviso → public/js/tablero-ui.js)
      icono  glifo opcional antes del texto
    Ejemplos:
      <x-ui.boton tipo="vino" icono="＋" aviso="Iniciar proceso de nómina · en preparación">Iniciar proceso de nómina</x-ui.boton>
      <x-ui.boton tipo="borde" :href="route('tablero')">Volver</x-ui.boton>
    Estilos: .ui-btn, .ui-btn-vino, .ui-btn-dorado, .ui-btn-borde
--}}
@props(['tipo' => 'vino', 'href' => null, 'aviso' => null, 'icono' => null])
@php $clase = 'ui-btn ui-btn-' . $tipo; @endphp
@if($href)
    <a href="{{ $href }}" {{ $attributes->merge(['class' => $clase]) }}>@if($icono)<span aria-hidden="true">{{ $icono }}</span> @endif{{ $slot }}</a>
@else
    <button type="button" @if($aviso) data-aviso="{{ $aviso }}" @endif {{ $attributes->merge(['class' => $clase]) }}>@if($icono)<span aria-hidden="true">{{ $icono }}</span> @endif{{ $slot }}</button>
@endif
