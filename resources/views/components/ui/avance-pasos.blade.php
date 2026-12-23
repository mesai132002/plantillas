{{--
    Componente: AVANCE de un formulario que trabaja por partes (2026-12-23). Va dentro de form[data-por-pasos] (public/js/tablero-ui.js,
    parte 11), que lo enseña al empezar y lo va llenando.
    Props: total · hechas (si se quedó a medias, sale a la vista desde el principio) · que («personas»)
    Estilos: .ui-avance
--}}
@props(['total', 'hechas' => 0, 'que' => 'personas'])
<div class="ui-avance" data-por-pasos-avance @unless($hechas) hidden @endunless>
    <progress max="{{ $total }}" value="{{ $hechas }}" aria-label="Avance"></progress>
    <p data-por-pasos-estado role="status" aria-live="polite">Van {{ number_format($hechas) }} de {{ number_format($total) }} {{ $que }}.</p>
</div>
