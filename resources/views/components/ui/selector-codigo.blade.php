{{--
    Componente: SELECTOR DE CÓDIGO de asistencia (2026-12-15, A3b). Botones de opción con la letra y su nombre, en rejilla.
    Props:
      codigos  colección de CodigoAsistencia activos (clave, nombre, color, tratamiento, requiere_documento)
      valor    clave elegida (old() gana) · nombre  name del campo (por omisión «codigo»)
    Lo que solo aplica a un código (p. ej. hora y minutos de retardo para «R») va en otro bloque con data-solo-codigo="R":
    public/js/tablero-ui.js lo enseña solo cuando ese código está elegido (sin JavaScript se ve siempre).
    Estilos: .ui-selector-codigo (§20)
--}}
@props(['codigos', 'valor' => null, 'nombre' => 'codigo'])
@php $actual = old($nombre, $valor); @endphp
<fieldset class="ui-selector-codigo" data-selector-codigo>
    <legend>Código del día</legend>
    @foreach($codigos as $c)
        <label title="{{ $c->tratamiento }}">
            <input type="radio" name="{{ $nombre }}" value="{{ $c->clave }}" @checked($actual === $c->clave) required>
            <x-ui.codigo :clave="$c->clave" :color="$c->color" :estatus="null" decorativo />
            <span>{{ $c->nombre }}@if($c->requiere_documento)<small>pide documento</small>@endif</span>
        </label>
    @endforeach
    @error($nombre)<small class="ui-campo-error">{{ $message }}</small>@enderror
</fieldset>
