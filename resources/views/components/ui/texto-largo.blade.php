{{--
    Componente: TEXTO LARGO (etiqueta + <textarea>). 2026-12-23. Reutilizable; se ve igual que x-ui.campo.
    Props: etiqueta · nombre (name e id) · valor (old() gana) · ayuda · filas (alto). Cualquier otro atributo pasa al <textarea>.
    Ejemplo: <x-ui.texto-largo etiqueta="Matrículas" nombre="matriculas" ayuda="Una por renglón" />
    Estilos: .ui-campo
--}}
@props(['etiqueta', 'nombre', 'valor' => null, 'ayuda' => null, 'filas' => 4])
@php
    $id = 'campo-'.$nombre;
    $error = $errors->first($nombre);
@endphp
<div class="ui-campo">
    <label for="{{ $id }}">{{ $etiqueta }}</label>
    <textarea id="{{ $id }}" name="{{ $nombre }}" rows="{{ $filas }}"
        @if($error) aria-invalid="true" aria-describedby="{{ $id }}-error" @elseif($ayuda) aria-describedby="{{ $id }}-ayuda" @endif
        {{ $attributes }}>{{ old($nombre, $valor) }}</textarea>
    @if($error)
        <small id="{{ $id }}-error" class="ui-campo-error">{{ $error }}</small>
    @elseif($ayuda)
        <small id="{{ $id }}-ayuda" class="ui-campo-ayuda">{{ $ayuda }}</small>
    @endif
</div>
