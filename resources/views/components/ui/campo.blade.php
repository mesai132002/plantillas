{{--
    Componente: CAMPO de formulario (etiqueta + entrada + ayuda + error). 2026-12-09 (A2). Reutilizable (A3 lo usa en /asistencia).
    Props:
      etiqueta   lo que se lee · nombre  name del campo (y su id) · tipo  text | email | password | number | date | search
      valor      valor inicial (old() gana; los password nunca se vuelven a pintar) · ayuda  línea gris debajo (opcional)
      requerido  pinta * y required
    Cualquier otro atributo pasa a la <input> (autocomplete, maxlength, autofocus…).
    Ejemplo: <x-ui.campo etiqueta="Correo" nombre="email" tipo="email" :valor="$cuenta->email" requerido autocomplete="username" />
    Estilos: .ui-campo
--}}
@props(['etiqueta', 'nombre', 'tipo' => 'text', 'valor' => null, 'ayuda' => null, 'requerido' => false])
@php
    $id = 'campo-'.str_replace(['[', ']', '.'], '-', $nombre);
    $valorActual = $tipo === 'password' ? null : old($nombre, $valor);
    $error = $errors->first($nombre);
@endphp
<div class="ui-campo">
    <label for="{{ $id }}">{{ $etiqueta }}@if($requerido) <span aria-hidden="true">*</span>@endif</label>
    <input id="{{ $id }}" name="{{ $nombre }}" type="{{ $tipo }}" @if($valorActual !== null) value="{{ $valorActual }}" @endif
        @if($requerido) required @endif
        @if($error) aria-invalid="true" aria-describedby="{{ $id }}-error" @elseif($ayuda) aria-describedby="{{ $id }}-ayuda" @endif
        {{ $attributes }}>
    @if($error)
        <small id="{{ $id }}-error" class="ui-campo-error">{{ $error }}</small>
    @elseif($ayuda)
        <small id="{{ $id }}-ayuda" class="ui-campo-ayuda">{{ $ayuda }}</small>
    @endif
</div>
