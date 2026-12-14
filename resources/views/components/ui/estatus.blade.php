{{--
    Componente: ESTATUS (pastilla de color). 2026-12-07. Reutilizable en listas y expedientes.
    Props:  tipo 'ok' (verde) · 'pendiente' (ámbar) · 'revision' (vino claro)  ·  slot: el texto
    Ejemplo: <x-ui.estatus tipo="pendiente">Por validar</x-ui.estatus>
    Estados de nómina (documento de arquitectura, §6.3) → tipo: draft/calculated = pendiente · review_* = revision · authorized..closed = ok.
    Estilos: .ui-estatus
--}}
@props(['tipo' => 'pendiente'])
<span {{ $attributes->merge(['class' => 'ui-estatus ui-estatus-' . $tipo]) }}>{{ $slot }}</span>
