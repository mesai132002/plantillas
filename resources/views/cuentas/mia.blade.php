{{--
    Mi cuenta (2026-12-09, A2). GET /mi-cuenta → MiCuentaController@mostrar. Cualquiera con sesión.
    Sus datos, roles y áreas (solo lectura: los cambia el administrador) y el cambio de SU contraseña (pide la actual).
    2026-12-18 (A7b): enseña la matrícula si la cuenta entra con ella; con contraseña temporal, el aviso de que hay que cambiarla
    (middleware DebeCambiarContrasena: no deja ir a otra página antes).
--}}
@extends('layouts.app')

@section('titulo', 'Mi cuenta')

@section('contenido')
    <div class="ui-bienvenida">
        <div>
            <h1>Mi cuenta</h1>
            <p class="ui-sub">{{ $cuenta->nombre }} · {{ collect([$cuenta->email, $cuenta->matricula ? 'matrícula '.$cuenta->matricula : null])->filter()->implode(' · ') }}</p>
        </div>
    </div>

    @if($cuenta->debe_cambiar_contrasena)
        <x-ui.aviso titulo="Contraseña temporal:">cámbiala aquí por una tuya. En «Contraseña actual» escribe la temporal que te dieron
            (vence a los {{ \App\Domains\Seguridad\Services\Cuentas::DIAS_TEMPORAL }} días).</x-ui.aviso>
    @endif

    <div class="ui-dos ui-dos-arriba">
        <x-ui.panel titulo="Mis permisos" pista="Si algo no corresponde, pide el cambio al administrador del sistema.">
            <dl class="ui-datos">
                <dt>Roles</dt>
                <dd>{{ $cuenta->roles->pluck('nombre')->implode(', ') ?: 'Sin rol asignado' }}</dd>
                <dt>Áreas</dt>
                <dd>
                    @forelse($cuenta->departamentos as $d)
                        {{ $d->nombre }}{!! $d->pivot->puede_capturar ? '' : ' <small>(solo consulta)</small>' !!}{{ $loop->last ? '' : ',' }}
                    @empty
                        {{ $cuenta->tienePermiso('asistencia.todas_las_areas') ? 'Todas (por tu rol)' : 'Ninguna asignada' }}
                    @endforelse
                </dd>
                <dt>Último acceso</dt>
                <dd>{{ $cuenta->ultimo_acceso_en?->timezone(config('app.timezone'))->format('d/m/Y H:i') ?? '—' }}</dd>
            </dl>
        </x-ui.panel>

        <x-ui.panel titulo="Cambiar mi contraseña" pista="Mínimo 12 caracteres. Al cambiarla, tus otras sesiones «recordadas» terminan.">
            <form method="post" action="{{ route('mi-cuenta.contrasena') }}" class="ui-form">
                @csrf
                @method('put')
                <x-ui.campo etiqueta="Contraseña actual" nombre="actual" tipo="password" requerido autocomplete="current-password" />
                <x-ui.campo etiqueta="Contraseña nueva" nombre="password" tipo="password" requerido autocomplete="new-password" />
                <x-ui.campo etiqueta="Repite la nueva" nombre="password_confirmation" tipo="password" requerido autocomplete="new-password" />
                <button type="submit" class="ui-btn ui-btn-vino">Cambiar contraseña</button>
            </form>
        </x-ui.panel>
    </div>
@endsection
