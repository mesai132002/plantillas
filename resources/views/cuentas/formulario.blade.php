{{--
    Alta y cambios de una cuenta (2026-12-09, A2). CuentasController@create / @edit (permiso usuarios.gestionar).
      - Datos y estado: nombre, correo, activa. En el alta también la contraseña inicial (mínimo 12).
      - Roles: casillas (los permisos de cada rol: database/seeders/CatalogosSeeder.php).
      - Áreas (usuario_departamento): las que atiende un jefe de área; «captura» = además puede poner o cambiar registros.
        RH y superadmin no las necesitan: su permiso «asistencia.todas_las_areas» ya les da todas.
      - Contraseña nueva para OTRA cuenta (solo al editar): formulario aparte, borra sus tokens de la API.
      - 2026-12-18 (A7b): «Matrícula» (para entrar con ella; el correo ya no es obligatorio si hay matrícula) y «Generar contraseña
        temporal» (se enseña una vez, se cambia al primer ingreso; Web\CuentasController@temporal).
    Candados (no desactivarse, no quitarse superadmin, siempre una superadmin activa): App\Domains\Seguridad\Services\Cuentas.
--}}
@extends('layouts.app')

@php
    $nueva = ! $cuenta->exists;
    $rolesMarcados = array_map('intval', old('roles', $rolesCuenta));
    $areasMarcadas = array_map('intval', old('areas', array_keys($areasCuenta)));
    $capturaMarcada = array_map('intval', old('captura', array_keys(array_filter($areasCuenta))));
    $activa = (bool) old('activo', $cuenta->activo);
@endphp

@section('titulo', $nueva ? 'Nueva cuenta' : 'Editar cuenta')

@section('contenido')
    <div class="ui-bienvenida">
        <div>
            <h1>{{ $nueva ? 'Nueva cuenta' : $cuenta->nombre }}</h1>
            <p class="ui-sub">
                @if($nueva)
                    La persona entra con su correo y la contraseña que pongas aquí; después la cambia en «Mi cuenta».
                @else
                    {{ collect([$cuenta->email, $cuenta->matricula ? 'matrícula '.$cuenta->matricula : null])->filter()->implode(' · ') }} · último acceso: {{ $cuenta->ultimo_acceso_en?->timezone(config('app.timezone'))->format('d/m/Y H:i') ?? 'nunca' }}
                @endif
            </p>
        </div>
        <x-ui.boton tipo="borde" :href="route('cuentas.index')">← Cuentas</x-ui.boton>
    </div>

    <form method="post" action="{{ $nueva ? route('cuentas.store') : route('cuentas.update', $cuenta) }}" class="ui-form">
        @csrf
        @unless($nueva)
            @method('put')
        @endunless

        <div class="ui-dos ui-dos-arriba">
            <x-ui.panel titulo="Datos de la cuenta">
                <x-ui.campo etiqueta="Nombre" nombre="nombre" :valor="$cuenta->nombre" requerido maxlength="255" autocomplete="off" />
                <x-ui.campo etiqueta="Correo (para entrar)" nombre="email" tipo="email" :valor="$cuenta->email" maxlength="255" autocomplete="off" ayuda="Obligatorio si no tiene matrícula." />
                <x-ui.campo etiqueta="Matrícula (también sirve para entrar)" nombre="matricula" :valor="$cuenta->matricula" maxlength="30" autocomplete="off" placeholder="SYN-0001" />
                @if($nueva)
                    <x-ui.campo etiqueta="Contraseña inicial" nombre="password" tipo="password" requerido autocomplete="new-password" ayuda="Mínimo 12 caracteres." />
                    <x-ui.campo etiqueta="Repite la contraseña" nombre="password_confirmation" tipo="password" requerido autocomplete="new-password" />
                @endif
                <input type="hidden" name="activo" value="0">
                <label class="ui-casilla">
                    <input type="checkbox" name="activo" value="1" @checked($activa)>
                    Cuenta activa <small>(una inactiva no puede entrar ni usar la API)</small>
                </label>
            </x-ui.panel>

            <x-ui.panel titulo="Roles" pista="Lo que puede hacer. Puede tener más de uno.">
                <fieldset class="ui-casillas">
                    <legend class="ui-oculto">Roles</legend>
                    @foreach($roles as $rol)
                        <label class="ui-casilla">
                            <input type="checkbox" name="roles[]" value="{{ $rol->id }}" @checked(in_array($rol->id, $rolesMarcados, true))>
                            <span><b>{{ $rol->nombre }}</b> <span class="ui-mono">({{ $rol->clave }})</span><small>{{ $rol->descripcion }}</small></span>
                        </label>
                    @endforeach
                </fieldset>
            </x-ui.panel>
        </div>

        <x-ui.panel titulo="Áreas que atiende" pista="Para jefes de área. RH y superadmin ven todas por su rol." class="ui-panel-espacio">
            @if($departamentos->isEmpty())
                <p class="ui-pista">Todavía no hay áreas registradas.</p>
            @else
                <div class="ui-tabla-caja ui-caja-alta">
                    <table class="ui-tabla">
                        <thead><tr><th scope="col">Atiende</th><th scope="col">Puede capturar</th><th scope="col">Área</th><th scope="col">Dirección</th></tr></thead>
                        <tbody>
                            @foreach($departamentos as $d)
                                <tr>
                                    <td data-et="Atiende"><input type="checkbox" name="areas[]" value="{{ $d->id }}" aria-label="Atiende {{ $d->nombre }}" @checked(in_array($d->id, $areasMarcadas, true))></td>
                                    <td data-et="Puede capturar"><input type="checkbox" name="captura[]" value="{{ $d->id }}" aria-label="Puede capturar en {{ $d->nombre }}" @checked(in_array($d->id, $capturaMarcada, true))></td>
                                    <td data-et="Área" class="ui-t1"><b>{{ $d->nombre }}</b> <span class="ui-mono">{{ $d->clave }}</span></td>
                                    <td data-et="Dirección">{{ $d->direccion?->nombre }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <p class="ui-pista">«Puede capturar» solo cuenta si también marcas «Atiende».</p>
            @endif
        </x-ui.panel>

        <div class="ui-acciones ui-acciones-abajo">
            <button type="submit" class="ui-btn ui-btn-vino">{{ $nueva ? 'Crear cuenta' : 'Guardar cambios' }}</button>
            <x-ui.boton tipo="borde" :href="route('cuentas.index')">Cancelar</x-ui.boton>
        </div>
    </form>

    @unless($nueva)
        <x-ui.panel titulo="Contraseña nueva para esta cuenta" pista="Para quien la olvidó. Sus tokens de la API se borran; dale la contraseña por un medio seguro." class="ui-panel-espacio">
            <form method="post" action="{{ route('cuentas.contrasena', $cuenta) }}" class="ui-form ui-form-linea">
                @csrf
                @method('put')
                <x-ui.campo etiqueta="Contraseña nueva" nombre="password" tipo="password" requerido autocomplete="new-password" ayuda="Mínimo 12 caracteres." />
                <x-ui.campo etiqueta="Repítela" nombre="password_confirmation" tipo="password" requerido autocomplete="new-password" />
                <button type="submit" class="ui-btn ui-btn-dorado">Poner contraseña nueva</button>
            </form>
        </x-ui.panel>
        <x-ui.panel titulo="Contraseña temporal" class="ui-panel-espacio"
            :pista="'Se genera una contraseña única que se enseña una sola vez; la persona la cambia al entrar. Vence a los '.\App\Domains\Seguridad\Services\Cuentas::DIAS_TEMPORAL.' días.'">
            <form method="post" action="{{ route('cuentas.temporal', $cuenta) }}" class="ui-form ui-form-linea"
                data-confirmar="¿Generar una contraseña temporal para {{ $cuenta->nombre }}? La que tenga deja de servir.">
                @csrf
                <button type="submit" class="ui-btn ui-btn-borde">Generar contraseña temporal</button>
                @if($cuenta->debe_cambiar_contrasena)<x-ui.estatus tipo="pendiente">Tiene una temporal sin cambiar</x-ui.estatus>@endif
            </form>
        </x-ui.panel>
    @endunless
@endsection
