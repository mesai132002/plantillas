{{--
    Página «sin permiso» (2026-12-15; comentario de Ivan: que no sea una pantalla 403 vacía sino el mismo diseño).
    Laravel la usa para cualquier abort(403) o el middleware «permiso:…» en páginas web (la API sigue respondiendo JSON).
    Enseña el mensaje del abort si es nuestro (en español) y botones para volver. Sin datos de la cuenta ni del sistema.
    Lo que se puede evitar con un aviso dentro de la pantalla (otra área, día de RH…) ya no llega aquí: ver session('aviso').
--}}
@extends('layouts.app')

@section('titulo', 'Sin permiso')

@section('contenido')
    @php
        $mensaje = $exception?->getMessage();
        if (! $mensaje || $mensaje === 'Forbidden' || $mensaje === 'This action is unauthorized.') {
            $mensaje = 'Tu cuenta no tiene permiso para abrir esta página.';
        } elseif ($mensaje === 'Permiso insuficiente.') {
            $mensaje = 'Tu cuenta no tiene permiso para esto.';
        }
    @endphp
    <div class="ui-bienvenida">
        <div>
            <h1>No se puede abrir</h1>
            <p class="ui-sub">{{ $mensaje }}</p>
        </div>
    </div>
    <x-ui.panel titulo="¿Qué puedes hacer?">
        <ul class="ui-lista-simple">
            <li>Regresa a la página anterior o usa el menú: solo enseña lo que tu rol permite.</li>
            <li>Si necesitas este acceso, pídelo al administrador del sistema (tu rol o tus áreas se cambian en «Cuentas y roles»).</li>
        </ul>
        <div class="ui-acciones ui-acciones-abajo">
            <x-ui.boton tipo="vino" :href="route('tablero')">Ir al inicio</x-ui.boton>
            @if(auth()->user()?->tienePermiso('asistencia.ver'))
                <x-ui.boton tipo="borde" :href="route('asistencia')">Ir a Asistencia</x-ui.boton>
            @endif
        </div>
    </x-ui.panel>
@endsection
