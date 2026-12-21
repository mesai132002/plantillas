{{--
    Ficha de la persona (2026-12-18, A7b; D5). GET /personal/{empleado} → Web\FichaController@ficha (asistencia.ver + poder verla).
    Partes: dónde trabaja hoy (Dirección › Subdirección › Área, puesto, categoría, tipo de nómina y las columnas de RH tal cual),
    su horario de hoy y de qué capa viene (persona › puesto › área + tipo de nómina › área › tipo de nómina › general), la historia
    de adscripciones, los datos personales (solo con personal.ver, enmascarados; opcionales, D14) y su cuenta (entrar con la
    matrícula; RH le genera una contraseña temporal → POST personal.cuenta).
    Datos: $empleado, $hoy, $actual (Adscripcion|null), $historia, $horarios (ResolutorHorario::cadena), $veDatosPersonales,
           $personales (etiqueta => valor|null) o null, $cuenta (User|null), $puedeCuenta.
--}}
@extends('layouts.app')

@section('titulo', $empleado->nombre_completo)

@php
    $fuentes = ['plantilla_rh' => 'Plantilla de RH', 'pantalla' => 'Pantalla', 'api' => 'API', 'nombramiento' => 'Nombramiento (al migrar)'];
    $sinSub = fn ($d) => $d && ! str_starts_with((string) $d->nombre, '(Sin ');
    $gana = collect($horarios)->firstWhere('gana', true);
@endphp

@section('contenido')
    <div class="ui-bienvenida">
        <div>
            <p class="ui-volver"><a class="ui-enlace" href="{{ route('personal') }}">← Personas</a></p>
            <h1>{{ $empleado->nombre_completo }}</h1>
            <p class="ui-sub"><span class="ui-mono">{{ $empleado->matricula }}</span> · {{ ucfirst($empleado->estatus) }}</p>
        </div>
        <div class="ui-acciones-cabeza">
            <x-ui.boton tipo="borde" :href="route('asistencia.persona', ['empleado' => $empleado->id])" icono="▦">Su asistencia</x-ui.boton>
        </div>
    </div>

    <div class="ui-dos ui-dos-arriba">
        <x-ui.panel titulo="Dónde trabaja hoy" :pista="$actual ? 'Desde el '.$actual->fecha_inicio->format('d/m/Y') : 'Sin adscripción vigente'">
            @if($actual)
                @php $area = $actual->departamento; @endphp
                <dl class="ui-datos">
                    <dt>Dirección</dt><dd>{{ $area?->direccion?->nombre ?? '—' }}</dd>
                    @if($sinSub($area?->padre))<dt>Subdirección</dt><dd>{{ $area->padre->nombre }}</dd>@endif
                    <dt>Área</dt><dd><b>{{ $area?->nombre ?? '—' }}</b></dd>
                    <dt>Puesto</dt><dd>{{ $actual->puesto?->nombre ?? '—' }}</dd>
                    @if($actual->puesto?->categoria && $actual->puesto->categoria !== $actual->puesto->nombre)<dt>Categoría</dt><dd>{{ $actual->puesto->categoria }}</dd>@endif
                    <dt>Tipo de nómina</dt><dd>{{ $actual->tipoNomina?->nombre ?? '—' }}</dd>
                    @if($actual->tipoTrabajador)<dt>Tipo de trabajador</dt><dd>{{ $actual->tipoTrabajador->nombre }}</dd>@endif
                    <dt>De dónde viene</dt><dd>{{ $fuentes[$actual->fuente] ?? $actual->fuente }}</dd>
                    @if($actual->asistencia_aplicada)<dt>Asistencia aplicada</dt><dd>{{ $actual->asistencia_aplicada }}</dd>@endif
                    @if($actual->caso_especial)<dt>Caso especial</dt><dd>{{ $actual->caso_especial }}</dd>@endif
                    @if($actual->observaciones_admin)<dt>Observaciones de RH</dt><dd>{{ $actual->observaciones_admin }}</dd>@endif
                </dl>
            @else
                <p class="ui-vacio ui-sin-margen">Hoy no está adscrita a ningún área. La plantilla de RH lo pone al cargarse.</p>
            @endif
        </x-ui.panel>

        <x-ui.panel titulo="Su horario hoy" :pista="$gana ? $gana['por_que'] : 'Nadie ha puesto un horario que le aplique'">
            @if($gana)
                <p class="ui-ficha-horario"><b class="ui-mono">{{ $gana['horario']->horas() }}</b> · descansa {{ $gana['horario']->descansoTexto() }}
                    <small class="ui-gris">tolerancia {{ $gana['horario']->tolerancia_min }} min</small></p>
            @endif
            <ol class="ui-capas-ficha" aria-label="De qué capa viene su horario (gana la primera que tenga uno)">
                @foreach($horarios as $paso)
                    <li @class(['ui-capa-gana' => $paso['gana'], 'ui-capa-vacia' => ! $paso['horario']])>
                        <span>{{ $paso['titulo'] }}</span>
                        <small>{{ $paso['horario'] ? $paso['horario']->nombre.' · '.$paso['horario']->horas() : '—' }}</small>
                        @if($paso['gana'])<x-ui.estatus tipo="ok">Este le toca</x-ui.estatus>@endif
                    </li>
                @endforeach
            </ol>
        </x-ui.panel>
    </div>

    <x-ui.panel class="ui-panel-espacio" titulo="Historia de adscripciones" pista="De la más reciente a la más vieja">
        @if($historia->isEmpty())
            <p class="ui-vacio">Sin adscripciones.</p>
        @else
            <div class="ui-tabla-caja">
                <table class="ui-tabla">
                    <thead><tr><th scope="col">Desde</th><th scope="col">Hasta</th><th scope="col">Área</th><th scope="col">Puesto</th>
                        <th scope="col">Tipo de nómina</th><th scope="col">De dónde viene</th></tr></thead>
                    <tbody>
                        @foreach($historia as $a)
                            <tr>
                                <td data-et="Desde" class="ui-mono">{{ $a->fecha_inicio->format('d/m/Y') }}</td>
                                <td data-et="Hasta" class="ui-mono">{{ $a->fecha_fin?->format('d/m/Y') ?? 'vigente' }}</td>
                                <td data-et="Área">{{ $a->departamento?->nombre }}</td>
                                <td data-et="Puesto">{{ $a->puesto?->nombre ?? '—' }}</td>
                                <td data-et="Tipo de nómina">{{ $a->tipoNomina?->nombre ?? '—' }}</td>
                                <td data-et="De dónde viene">{{ $fuentes[$a->fuente] ?? $a->fuente }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-ui.panel>

    <div class="ui-dos ui-dos-arriba ui-panel-espacio">
        @if($veDatosPersonales)
            <x-ui.panel titulo="Datos personales" pista="Opcionales; RH los llena cuando los tenga. Se enseñan enmascarados.">
                @if($personales && collect($personales)->filter()->isNotEmpty())
                    <dl class="ui-datos">
                        @foreach($personales as $etiqueta => $valor)
                            @if($valor)<dt>{{ $etiqueta }}</dt><dd class="ui-mono">{{ $valor }}</dd>@endif
                        @endforeach
                    </dl>
                @else
                    <p class="ui-vacio ui-sin-margen">No registrados todavía.</p>
                @endif
            </x-ui.panel>
        @endif

        <x-ui.panel titulo="Su cuenta" pista="Entra con su matrícula. Por ahora una cuenta de trabajador solo ve «Mi cuenta».">
            @if($cuenta)
                <dl class="ui-datos">
                    <dt>Entra con</dt><dd class="ui-mono">{{ $cuenta->matricula ?? $cuenta->email }}</dd>
                    <dt>Estado</dt>
                    <dd>
                        @if(! $cuenta->activo)<x-ui.estatus tipo="revision">Inactiva</x-ui.estatus>
                        @elseif($cuenta->password === null)<x-ui.estatus tipo="pendiente">Sin contraseña: todavía no puede entrar</x-ui.estatus>
                        @elseif($cuenta->debe_cambiar_contrasena)<x-ui.estatus tipo="pendiente">Con contraseña temporal, sin cambiar</x-ui.estatus>
                        @else<x-ui.estatus tipo="ok">Activa</x-ui.estatus>@endif
                    </dd>
                    <dt>Último acceso</dt><dd>{{ $cuenta->ultimo_acceso_en?->timezone(config('app.timezone'))->format('d/m/Y H:i') ?? 'nunca' }}</dd>
                </dl>
            @else
                <p class="ui-vacio ui-sin-margen">No tiene cuenta. La carga de la plantilla de RH las crea; también se puede crear aquí.</p>
            @endif
            @if($puedeCuenta)
                <form method="post" action="{{ route('personal.cuenta', $empleado) }}" class="ui-form"
                    data-confirmar="{{ $cuenta ? '¿Generar una contraseña temporal nueva? La que tenga deja de servir.' : '¿Crear su cuenta y generarle una contraseña temporal?' }}">
                    @csrf
                    <button type="submit" class="ui-btn ui-btn-borde">{{ $cuenta ? 'Generar contraseña temporal' : 'Crear cuenta y contraseña temporal' }}</button>
                    <small class="ui-campo-ayuda">Se enseña una sola vez; la persona la cambia al entrar (vence a los {{ \App\Domains\Seguridad\Services\Cuentas::DIAS_TEMPORAL }} días).</small>
                </form>
            @endif
        </x-ui.panel>
    </div>
@endsection
