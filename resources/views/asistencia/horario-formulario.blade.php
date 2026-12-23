{{--
    Alta y cambio de un horario (2026-12-16, A3f). Web\HorariosController@create / @edit (asistencia.horarios).
    Datos: $horario (nuevo con valores sugeridos, o el que se edita), $areas, $tipos, $puestos (id => nombre).
    Al crear (2026-12-23): se pueden marcar varias áreas (departamentos[]) o pegar varias matrículas (matriculas); se crea uno por cada una.
    «¿A quién aplica?» (capa) enseña solo los campos de esa capa: [data-elige] + [data-solo-si="area area_tipo"] → public/js/tablero-ui.js
    (parte 8; sin JavaScript se ven todos y el servidor ignora los que no son de la capa).
    Se guarda: POST asistencia.horarios.guardar o PUT asistencia.horarios.actualizar. Reglas: HorariosController::validar.
--}}
@extends('layouts.app')

@php
    $nuevo = ! $horario->exists;
    $capaActual = old('capa', $horario->capa());   // nuevo: general, o el área y el tipo que llegaron del filtro
    $marcadas = array_map('intval', (array) old('departamentos', array_filter([$horario->departamento_id])));
    $descanso = old('descanso', array_filter(array_map('trim', explode(',', (string) $horario->descanso))));
    $explica = [
        'general' => 'Todo el Ayuntamiento: lo que aplica si nada más particular aplica.',
        'tipo' => 'Por ejemplo, toda la nómina de confianza.',
        'area' => 'Todas las personas adscritas a un área.',
        'area_tipo' => 'Un área, pero solo un tipo de nómina (p. ej. lista de raya de Limpia).',
        'puesto' => 'Un puesto en cualquier área (p. ej. veladores).',
        'persona' => 'Una o varias personas, por matrícula: gana sobre todo lo demás.',
    ];
@endphp

@section('titulo', $nuevo ? 'Nuevo horario' : 'Editar horario')

@section('contenido')
    <div class="ui-bienvenida">
        <div>
            <p class="ui-volver"><a class="ui-enlace" href="{{ route('asistencia.horarios') }}">← Horarios</a></p>
            <h1>{{ $nuevo ? 'Nuevo horario' : $horario->nombre }}</h1>
            <p class="ui-sub">{{ $nuevo ? 'Elige a quién aplica, sus horas y desde cuándo.' : 'Los cambios quedan en la bitácora. Si el horario cambia desde una fecha, mejor termina este y crea otro.' }}</p>
        </div>
    </div>

    <form method="post" action="{{ $nuevo ? route('asistencia.horarios.guardar') : route('asistencia.horarios.actualizar', $horario) }}" class="ui-form">
        @csrf
        @unless($nuevo)
            @method('put')
        @endunless

        <x-ui.panel titulo="¿A quién aplica?" pista="Si a una persona le aplican varios, gana el de más abajo en esta lista">
            <fieldset class="ui-capa-opciones" data-elige>
                <legend class="ui-oculto">A quién aplica</legend>
                @foreach(array_reverse(\App\Domains\Asistencia\Models\Horario::CAPAS, true) as $clave => $texto)
                    <label>
                        <input type="radio" name="capa" value="{{ $clave }}" @checked($capaActual === $clave) required>
                        <span><b>{{ $texto }}</b><small>{{ $explica[$clave] }}</small></span>
                    </label>
                @endforeach
                @error('capa')<small class="ui-campo-error">{{ $message }}</small>@enderror
            </fieldset>
            <div class="ui-form-linea">
                <div data-solo-si="area area_tipo">
                    @if($nuevo)
                        <fieldset class="ui-varias">
                            <legend>Áreas (una o varias)</legend>
                            <div class="ui-varias-barra">
                                <div class="ui-campo"><input type="search" data-filtra="#lista-areas" autocomplete="off" placeholder="Buscar un área" aria-label="Buscar un área"></div>
                                <button type="button" class="ui-btn ui-btn-borde" data-marca-todas="#lista-areas">Marcar las que se ven</button>
                            </div>
                            <ul id="lista-areas" class="ui-varias-lista">
                                @foreach($areas as $id => $nombre)
                                    <li><label class="ui-casilla"><input type="checkbox" name="departamentos[]" value="{{ $id }}" @checked(in_array($id, $marcadas, true))> {{ $nombre }}</label></li>
                                @endforeach
                            </ul>
                            @error('departamento_id')<small class="ui-campo-error">{{ $message }}</small>@enderror
                        </fieldset>
                    @else
                        <x-ui.seleccion etiqueta="Área" nombre="departamento_id" :opciones="$areas" :valor="$horario->departamento_id" vacio="Elige el área" />
                    @endif
                </div>
                <div data-solo-si="tipo area_tipo">
                    <x-ui.seleccion etiqueta="Tipo de nómina" nombre="tipo_nomina_id" :opciones="$tipos" :valor="$horario->tipo_nomina_id" vacio="Elige el tipo" />
                </div>
                <div data-solo-si="puesto">
                    <x-ui.seleccion etiqueta="Puesto" nombre="puesto_id" :opciones="$puestos" :valor="$horario->puesto_id" vacio="Elige el puesto" />
                </div>
                <div data-solo-si="persona">
                    @if($nuevo)
                        <x-ui.texto-largo etiqueta="Matrículas (una o varias)" nombre="matriculas" ayuda="Una por renglón o separadas con comas; puedes pegar una columna de Excel." placeholder="SYN-0001, SYN-0002" />
                    @else
                        <x-ui.campo etiqueta="Matrícula" nombre="matricula" :valor="$horario->empleado?->matricula" maxlength="30" placeholder="SYN-0001" />
                    @endif
                </div>
            </div>
        </x-ui.panel>

        <div class="ui-dos ui-dos-arriba ui-panel-espacio">
            <x-ui.panel titulo="Horas y descanso">
                <x-ui.campo etiqueta="Nombre del horario" nombre="nombre" :valor="$horario->nombre" requerido maxlength="80" placeholder="P. ej. Matutino 08:00–15:00" />
                <div class="ui-form-linea ui-sin-margen">
                    <x-ui.campo etiqueta="Entrada" nombre="entrada" tipo="time" :valor="substr((string) $horario->entrada, 0, 5)" requerido />
                    <x-ui.campo etiqueta="Salida" nombre="salida" tipo="time" :valor="substr((string) $horario->salida, 0, 5)" requerido
                        ayuda="Si es antes que la entrada, es un turno que termina al día siguiente." />
                </div>
                <fieldset class="ui-dias-descanso">
                    <legend>Días de descanso</legend>
                    @foreach(\App\Domains\Asistencia\Models\Horario::DIAS as $letra => $dia)
                        <label class="ui-casilla"><input type="checkbox" name="descanso[]" value="{{ $letra }}" @checked(in_array($letra, $descanso, true))> {{ ucfirst($dia) }}</label>
                    @endforeach
                </fieldset>
            </x-ui.panel>

            <x-ui.panel titulo="Tolerancias y vigencia">
                <div class="ui-form-linea ui-sin-margen">
                    <x-ui.campo etiqueta="Tolerancia de entrada (min)" nombre="tolerancia_min" tipo="number" :valor="$horario->tolerancia_min" requerido min="0" max="120"
                        ayuda="Hasta aquí, llegar tarde no cuenta." />
                    <x-ui.campo etiqueta="Falta después de (min)" nombre="limite_falta_min" tipo="number" :valor="$horario->limite_falta_min" requerido min="0" max="720"
                        ayuda="Más tarde que esto, el sistema propone «F»." />
                    <x-ui.campo etiqueta="Tolerancia de salida (min)" nombre="tolerancia_salida_min" tipo="number" :valor="$horario->tolerancia_salida_min" requerido min="0" max="120"
                        ayuda="Salir antes hasta aquí no se avisa." />
                </div>
                <div class="ui-form-linea ui-sin-margen">
                    <x-ui.campo etiqueta="Primer día" nombre="vigente_desde" tipo="date" :valor="$horario->vigente_desde?->toDateString()" requerido />
                    <x-ui.campo etiqueta="Último día (opcional)" nombre="vigente_hasta" tipo="date" :valor="$horario->vigente_hasta?->toDateString()"
                        ayuda="Vacío: sin fecha de fin." />
                </div>
                @if($nuevo)
                    <label class="ui-casilla"><input type="checkbox" name="reemplazar" value="1" @checked(old('reemplazar'))>
                        <span>Reemplazar el que ya tengan <small>El anterior termina un día antes de que empiece este. Sin marcar, si alguien ya tiene uno no se guarda ninguno.</small></span></label>
                @endif
                <x-ui.campo etiqueta="Fundamento (opcional)" nombre="fundamento" :valor="$horario->fundamento" maxlength="200" placeholder="Oficio, acuerdo o reglamento" />
            </x-ui.panel>
        </div>

        <div class="ui-acciones ui-acciones-abajo">
            <button type="submit" class="ui-btn ui-btn-vino">{{ $nuevo ? 'Guardar horario' : 'Guardar cambios' }}</button>
            <x-ui.boton tipo="borde" :href="route('asistencia.horarios')">Cancelar</x-ui.boton>
        </div>
    </form>
@endsection
