{{--
    Componente: DESPLEGABLE (botón que abre un panel encima de la página). 2026-12-22, rediseño de Asistencia: lo que se consulta de vez
    en cuando no ocupa lugar ni obliga a bajar. Reutilizable. Es un <details>: funciona con teclado y sin JavaScript.
    Props:
      titulo   lo que dice el botón (y el encabezado del panel si no se da «encabezado»)
      cuenta   cifra o texto corto junto al título («3», «2 de 84»), opcional
      tipo     color de la cuenta: pendiente · revision · ok (los de x-ui.estatus) · encabezado, pista: título y línea gris del panel
      lado     'izquierda' (se abre desde el borde izquierdo del botón) · 'derecha'
      id       obligatorio: con él, public/js/tablero-ui.js (parte 13) cierra los demás al abrir uno, cierra con Esc o al tocar fuera, y
               lo deja abierto después de enviar un formulario de adentro (p. ej. cerrar varias áreas seguidas)
    En el teléfono el panel se abre en su lugar, a todo el ancho.
    Ejemplo: <x-ui.desplegable id="cierres" titulo="Cierre del día" cuenta="2 de 84" encabezado="Cierre del día por área">…</x-ui.desplegable>
    Estilos: .ui-desplegable (CSS §26)
--}}
@props(['id', 'titulo', 'cuenta' => null, 'tipo' => 'pendiente', 'encabezado' => null, 'pista' => null, 'lado' => 'izquierda'])
<details id="{{ $id }}" data-desplegable {{ $attributes->merge(['class' => 'ui-desplegable ui-desplegable-'.$lado]) }}>
    <summary class="ui-btn ui-btn-borde">
        {{ $titulo }}@if($cuenta !== null) <x-ui.estatus :tipo="$tipo">{{ $cuenta }}</x-ui.estatus>@endif
        <span class="ui-desplegable-flecha" aria-hidden="true">⌄</span>
    </summary>
    <div class="ui-desplegable-panel" role="group" aria-label="{{ $encabezado ?? $titulo }}">
        @if($encabezado)<h2>{{ $encabezado }}</h2>@endif
        @if($pista)<p class="ui-pista">{{ $pista }}</p>@endif
        {{ $slot }}
    </div>
</details>
