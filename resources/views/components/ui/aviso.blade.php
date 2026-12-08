{{--
    Componente: AVISO institucional (recuadro ámbar). 2026-12-07. Reutilizable.
    Props:  titulo (en negritas, opcional)  ·  slot: el texto
    Ejemplo: <x-ui.aviso titulo="Control institucional:">Las alertas son informativas…</x-ui.aviso>
    Estilos: .ui-nota-aviso
--}}
@props(['titulo' => null])
<div {{ $attributes->merge(['class' => 'ui-nota-aviso']) }}>@if($titulo)<b>{{ $titulo }}</b> @endif{{ $slot }}</div>
