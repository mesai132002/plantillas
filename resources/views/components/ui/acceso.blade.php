{{--
    Componente: ACCESO RÁPIDO (tarjeta enlace). 2026-12-07. Reutilizable.
    Props:  icono · texto · href (si la pantalla existe) · ancla (mientras no existe: avisa «en preparación»)
    Ejemplo: <x-ui.acceso icono="▤" texto="Cálculo de nómina" ancla="nomina" />
    Lista de la portada: config/plantillas.php → demo.accesos. Estilos: .ui-accesos a
--}}
@props(['icono' => '›', 'texto', 'href' => null, 'ancla' => null])
@if($href)
    <a href="{{ $href }}"><span aria-hidden="true">{{ $icono }}</span>{{ $texto }}</a>
@else
    <a href="#{{ $ancla }}" data-aviso="{{ $texto }} · módulo en preparación"><span aria-hidden="true">{{ $icono }}</span>{{ $texto }}</a>
@endif
