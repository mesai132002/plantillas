{{--
    Cuentas (2026-12-09, A2). GET /administracion/cuentas → CuentasController@index (permiso usuarios.gestionar).
    Busca por nombre o correo (?buscar=). De 25 en 25 (anterior / siguiente).
--}}
@extends('layouts.app')

@section('titulo', 'Cuentas y roles')

@section('contenido')
    <div class="ui-bienvenida">
        <div>
            <h1>Cuentas y roles</h1>
            <p class="ui-sub">Quién entra, con qué rol y, para los jefes de área, qué áreas atiende.</p>
        </div>
        <x-ui.boton tipo="vino" icono="＋" :href="route('cuentas.create')">Nueva cuenta</x-ui.boton>
    </div>

    <x-ui.panel titulo="Cuentas" :pista="$buscar !== '' ? 'Resultado de «'.$buscar.'»' : 'Activas primero, por nombre'">
        <form method="get" action="{{ route('cuentas.index') }}" class="ui-form ui-form-linea" role="search">
            <x-ui.campo etiqueta="Buscar por nombre o correo" nombre="buscar" tipo="search" :valor="$buscar" maxlength="100" />
            <button type="submit" class="ui-btn ui-btn-borde">Buscar</button>
            @if($buscar !== '')<x-ui.boton tipo="borde" :href="route('cuentas.index')">Quitar filtro</x-ui.boton>@endif
        </form>

        <div class="ui-tabla-caja">
            <table class="ui-tabla">
                <thead>
                    <tr>
                        <th scope="col">Nombre</th><th scope="col">Correo</th><th scope="col">Roles</th>
                        <th scope="col">Áreas</th><th scope="col">Estado</th><th scope="col">Último acceso</th><th scope="col"><span class="ui-oculto">Acciones</span></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($cuentas as $c)
                        <tr>
                            <td data-et="Nombre" class="ui-t1"><b>{{ $c->nombre }}</b></td>
                            <td data-et="Correo">{{ $c->email ?? '—' }}@if($c->matricula)<small class="ui-mono">matrícula {{ $c->matricula }}</small>@endif</td>
                            <td data-et="Roles">{{ $c->roles->pluck('nombre')->implode(', ') ?: '—' }}</td>
                            <td data-et="Áreas">{{ $c->departamentos->count() ?: '—' }}</td>
                            <td data-et="Estado">
                                @if($c->activo)<x-ui.estatus tipo="ok">Activa</x-ui.estatus>@else<x-ui.estatus tipo="revision">Inactiva</x-ui.estatus>@endif
                            </td>
                            <td data-et="Último acceso">{{ $c->ultimo_acceso_en?->timezone(config('app.timezone'))->format('d/m/Y H:i') ?? 'Nunca' }}</td>
                            <td data-et="Acciones"><a class="ui-enlace" href="{{ route('cuentas.edit', $c) }}">Editar<span class="ui-oculto"> {{ $c->nombre }}</span></a></td>
                        </tr>
                    @empty
                        <tr><td colspan="7">No hay cuentas{{ $buscar !== '' ? ' con «'.$buscar.'»' : '' }}.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if($cuentas->hasPages())
            <nav class="ui-paginacion" aria-label="Páginas">
                @if($cuentas->previousPageUrl())<a class="ui-btn ui-btn-borde" href="{{ $cuentas->previousPageUrl() }}" rel="prev">← Anterior</a>@endif
                <span>Página {{ $cuentas->currentPage() }}</span>
                @if($cuentas->nextPageUrl())<a class="ui-btn ui-btn-borde" href="{{ $cuentas->nextPageUrl() }}" rel="next">Siguiente →</a>@endif
            </nav>
        @endif
    </x-ui.panel>
@endsection
