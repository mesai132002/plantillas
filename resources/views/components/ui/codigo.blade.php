{{--
    Componente: CÓDIGO DE ASISTENCIA (letra con su color). 2026-12-14 (A3a). Reutilizable: cuadrícula, resumen, leyenda, calendario, historial.
    Props:
      clave       A, F, I, C, P, DF, B, D, V, R, DE (codigos_asistencia.clave)
      color       codigos_asistencia.color: ok | alerta | dorado | arena | neutro | vino
      estatus     capturado (borde punteado: por validar) · validado (lleno) · cerrado (lleno con raya abajo) · null (solo la letra)
      detalle     lo que se lee al pasar el cursor y con lector de pantalla (si no, la clave)
      decorativo  (2026-12-15) cuando ya lo describe el enlace que lo rodea: el lector de pantalla no lo repite
      grande      versión grande (el día elegido en la página de una persona)
    Ejemplo: <x-ui.codigo clave="R" color="dorado" estatus="capturado" detalle="mi 16 dic: R · Retardo (18 min) · por validar" />
    Estilos: .ui-codigo, .ui-codigo-<color>, .ui-codigo-<estatus>, .ui-codigo-grande
--}}
@props(['clave', 'color' => 'neutro', 'estatus' => 'validado', 'detalle' => null, 'decorativo' => false, 'grande' => false])
<span {{ $attributes->merge(['class' => 'ui-codigo ui-codigo-'.$color.($estatus ? ' ui-codigo-'.$estatus : '').($grande ? ' ui-codigo-grande' : '')]) }}
    @if($decorativo) aria-hidden="true" @else role="img" aria-label="{{ $detalle ?? $clave }}" title="{{ $detalle ?? $clave }}" @endif>{{ $clave }}</span>
