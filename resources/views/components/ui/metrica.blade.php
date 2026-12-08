{{--
    Componente: MÉTRICA (tarjeta con una cifra). 2026-12-07. Reutilizable en cualquier tablero o micrositio.
    Props:  etiqueta  qué se cuenta · valor  la cifra ya formateada · nota  de dónde sale o qué incluye
    Ejemplo: <x-ui.metrica etiqueta="Plantilla registrada" valor="5,250" nota="Personas activas" />
    Datos de la portada: App\Services\Tablero\Resumen (metricas). Estilos: .ui-metrica
--}}
@props(['etiqueta', 'valor', 'nota' => null])
<article {{ $attributes->merge(['class' => 'ui-metrica']) }}>
    <p class="ui-metrica-etiqueta">{{ $etiqueta }}</p>
    <strong>{{ $valor }}</strong>
    @if($nota)<small>{{ $nota }}</small>@endif
</article>
