{{--
    Componente: SELECCIÓN (etiqueta + lista desplegable). 2026-12-14 (A3a). Reutilizable en filtros y formularios; se ve igual que x-ui.campo.
    Props:
      etiqueta · nombre (name e id) · opciones  [valor => texto] · valor  el elegido (old() gana)
               (2026-12-18) o agrupadas: ['Grupo' => [valor => texto, …], …] → <optgroup> (p. ej. áreas por Dirección)
      vacio    texto de la opción sin valor (p. ej. «Todas mis áreas»); null = sin esa opción · ayuda  línea gris debajo
    Cualquier otro atributo pasa al <select> (onchange, required…).
    Ejemplo: <x-ui.seleccion etiqueta="Área" nombre="area" :opciones="$areas->pluck('nombre', 'id')" :valor="$filtro['area']" vacio="Todas" />
    Estilos: .ui-campo (los mismos de x-ui.campo)
--}}
@props(['etiqueta', 'nombre', 'opciones' => [], 'valor' => null, 'vacio' => null, 'ayuda' => null])
@php
    $id = 'campo-'.str_replace(['[', ']', '.'], '-', $nombre);
    $actual = (string) old($nombre, $valor);
    $error = $errors->first($nombre);
@endphp
<div class="ui-campo">
    <label for="{{ $id }}">{{ $etiqueta }}</label>
    <select id="{{ $id }}" name="{{ $nombre }}"
        @if($error) aria-invalid="true" aria-describedby="{{ $id }}-error" @elseif($ayuda) aria-describedby="{{ $id }}-ayuda" @endif
        {{ $attributes }}>
        @if($vacio !== null)<option value="">{{ $vacio }}</option>@endif
        @foreach($opciones as $v => $texto)
            @if(is_iterable($texto))
                <optgroup label="{{ $v }}">
                    @foreach($texto as $v2 => $texto2)
                        <option value="{{ $v2 }}" @selected($actual !== '' && (string) $v2 === $actual)>{{ $texto2 }}</option>
                    @endforeach
                </optgroup>
            @else
                <option value="{{ $v }}" @selected($actual !== '' && (string) $v === $actual)>{{ $texto }}</option>
            @endif
        @endforeach
    </select>
    @if($error)
        <small id="{{ $id }}-error" class="ui-campo-error">{{ $error }}</small>
    @elseif($ayuda)
        <small id="{{ $id }}-ayuda" class="ui-campo-ayuda">{{ $ayuda }}</small>
    @endif
</div>
