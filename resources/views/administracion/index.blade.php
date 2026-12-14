{{--
    Panel de administración (2026-12-09, A2). GET /administracion → AdministracionController@index.
    Bloques según permiso: «Portada» (parametros.gestionar) y «Cuentas» (usuarios.gestionar).
--}}
@extends('layouts.app')

@section('titulo', 'Panel de administración')

@section('contenido')
    <div class="ui-bienvenida">
        <div>
            <h1>Panel de administración</h1>
            <p class="ui-sub">Lo que ve la portada, las cuentas y sus permisos. Cada cambio queda en la bitácora.</p>
        </div>
    </div>

    <div class="ui-dos ui-dos-arriba">
        @if($puedeParametros)
            <x-ui.panel titulo="Portada: datos reales o de muestra" pista="Lo ve cualquiera que abra la portada, con o sin sesión">
                <p class="ui-interruptor-estado">
                    Ahora la portada enseña:
                    @if($datosReales)
                        <x-ui.estatus tipo="ok">Datos reales</x-ui.estatus>
                    @else
                        <x-ui.estatus tipo="pendiente">Datos de muestra</x-ui.estatus>
                    @endif
                    <small>(lo decide {{ $origen === 'panel' ? 'este interruptor' : 'el .env, hasta el primer cambio aquí' }})</small>
                </p>
                <p class="ui-pista">Con datos reales solo se cuentan 4 cifras (personas activas, registros de asistencia, por validar y periodo abierto): ningún dato personal.</p>

                <form method="post" action="{{ route('administracion.datos-reales') }}" class="ui-form">
                    @csrf
                    @method('put')
                    <input type="hidden" name="datos_reales" value="{{ $datosReales ? 0 : 1 }}">
                    <x-ui.campo etiqueta="Motivo (opcional, queda en la bitácora)" nombre="motivo" maxlength="500" />
                    <button type="submit" class="ui-btn {{ $datosReales ? 'ui-btn-borde' : 'ui-btn-vino' }}">
                        {{ $datosReales ? 'Mostrar datos de muestra' : 'Mostrar datos reales' }}
                    </button>
                </form>

                @if($cambios->isNotEmpty())
                    <h3 class="ui-subtitulo">Últimos cambios</h3>
                    <div class="ui-eventos">
                        @foreach($cambios as $c)
                            <x-ui.evento :icono="($c->datos['despues'] ?? false) ? '●' : '○'"
                                :titulo="($c->datos['despues'] ?? false) ? 'Datos reales' : 'Datos de muestra'"
                                :detalle="($nombres[$c->usuario_id] ?? 'Sin cuenta').' · '.\Illuminate\Support\Carbon::parse($c->created_at)->timezone(config('app.timezone'))->format('d/m/Y H:i').($c->motivo ? ' · '.$c->motivo : '')" />
                        @endforeach
                    </div>
                @endif
            </x-ui.panel>
        @endif

        @if($puedeUsuarios)
            <x-ui.panel titulo="Cuentas" pista="Quién entra y con qué rol">
                <x-slot:accion><x-ui.boton tipo="borde" :href="route('cuentas.index')">Ver todas →</x-ui.boton></x-slot:accion>
                <div class="ui-metricas ui-metricas-dos">
                    <x-ui.metrica etiqueta="Activas" :valor="number_format($totalActivas)" />
                    <x-ui.metrica etiqueta="Inactivas" :valor="number_format($totalInactivas)" />
                </div>
                <div class="ui-tabla-caja">
                    <table class="ui-tabla ui-tabla-corta">
                        <thead><tr><th scope="col">Rol</th><th scope="col">Cuentas activas</th></tr></thead>
                        <tbody>
                            @foreach($porRol as $rol)
                                <tr>
                                    <td data-et="Rol" class="ui-t1"><b>{{ $rol->nombre }}</b></td>
                                    <td data-et="Cuentas activas">{{ $rol->usuarios_count }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <div class="ui-acciones ui-acciones-abajo">
                    <x-ui.boton tipo="vino" icono="＋" :href="route('cuentas.create')">Nueva cuenta</x-ui.boton>
                </div>
            </x-ui.panel>
        @endif
    </div>
@endsection
