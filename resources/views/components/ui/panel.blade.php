{{--
    Componente: PANEL (caja blanca con título). 2026-12-07. Reutilizable.
    Props:  titulo · pista (línea gris bajo el título, opcional) · id (ancla, opcional)
    Ranura «accion»: lo que va a la derecha del título (un botón, un selector).
    Ejemplo:
      <x-ui.panel titulo="Movimientos recientes" pista="Bandeja de seguimiento" id="asistencia">
          <x-slot:accion><x-ui.boton tipo="borde" aviso="Vista completa">Ver todos →</x-ui.boton></x-slot:accion>
          …contenido…
      </x-ui.panel>
    Estilos: .ui-panel, .ui-panel-cabeza
--}}
@props(['titulo', 'pista' => null, 'id' => null])
<section {{ $attributes->merge(['class' => 'ui-panel']) }} @if($id) id="{{ $id }}" @endif>
    <div class="ui-panel-cabeza">
        <div>
            <h2>{{ $titulo }}</h2>
            @if($pista)<p class="ui-pista">{{ $pista }}</p>@endif
        </div>
        @isset($accion){{ $accion }}@endisset
    </div>
    {{ $slot }}
</section>
