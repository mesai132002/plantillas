{{--
    Horarios por capas (2026-12-16, A3f). GET /asistencia/horarios → Web\HorariosController@index (asistencia.horarios: RH y superadmin).
    Datos: $horarios (vigentes o todos), $ver, $hoy, $consulta = ['buscar', 'fecha', 'persona', 'cadena' (ResolutorHorario::cadena)].
    Partes:
      1. «¿Qué horario le toca a…?»: persona + fecha → las seis capas, cuál gana y por qué.
      2. La lista: a quién aplica, horas, descanso, tolerancias, vigencia; «Editar» y «Terminar» (pone el último día; no se borra).
    2026-12-23 (Alejandro): la lista se filtra por a quién aplica, área, tipo de nómina o texto ($filtro, $areas, $tipos) y va por páginas;
    «Nuevo horario» lleva elegidos el área y el tipo del filtro.
    Orden de las capas (gana la primera con horario vigente): persona › puesto › área y tipo de nómina › área › tipo de nómina › general (2026-12-18: tipo de nómina, antes tipo de trabajador).
--}}
@extends('layouts.app')

@section('titulo', 'Horarios')

@php
    $capas = \App\Domains\Asistencia\Models\Horario::CAPAS;
    $conFiltro = array_filter($filtro);
    $fechaCorta = fn ($f) => $f ? $f->format('d/m/Y') : null;
@endphp

@section('contenido')
    <div class="ui-bienvenida">
        <div>
            <p class="ui-volver"><a class="ui-enlace" href="{{ route('asistencia') }}">← Asistencia</a></p>
            <h1>Horarios</h1>
            <p class="ui-sub">A qué hora entra y sale cada quien. Si a una persona le aplican varios, gana el más particular.</p>
        </div>
        <x-ui.boton :href="route('asistencia.horarios.nuevo', array_filter(['area' => $filtro['area'], 'tipo' => $filtro['tipo']]))" icono="+">Nuevo horario</x-ui.boton>
    </div>

    <ol class="ui-capas" aria-label="Qué horario gana, del más particular al más general">
        @foreach($capas as $clave => $texto)
            <li><b>{{ $loop->iteration }}</b> {{ $texto }}</li>
        @endforeach
    </ol>

    {{-- 1. ¿Qué horario le toca a…? --}}
    <x-ui.panel titulo="¿Qué horario le toca a…?" pista="Escribe una matrícula o un nombre y la fecha">
        <form method="get" action="{{ route('asistencia.horarios') }}" class="ui-form ui-form-linea" role="search">
            <input type="hidden" name="ver" value="{{ $ver }}">
            <x-ui.campo etiqueta="Persona" nombre="buscar" tipo="search" :valor="$consulta['buscar']" maxlength="100" placeholder="SYN-0001 o nombre" />
            <x-ui.campo etiqueta="Fecha" nombre="fecha" tipo="date" :valor="$consulta['fecha']" />
            <button type="submit" class="ui-btn ui-btn-vino">Ver</button>
        </form>
        @if($consulta['buscar'] !== '')
            @if(! $consulta['persona'])
                <p class="ui-vacio">No encontramos a nadie con «{{ $consulta['buscar'] }}».</p>
            @else
                <p class="ui-capas-persona"><b>{{ $consulta['persona']->nombre_completo }}</b> <span class="ui-mono">{{ $consulta['persona']->matricula }}</span>
                    · {{ date('d/m/Y', strtotime($consulta['fecha'])) }}</p>
                <ol class="ui-cadena">
                    @foreach($consulta['cadena'] as $paso)
                        <li @class(['ui-cadena-gana' => $paso['gana'], 'ui-cadena-vacia' => ! $paso['horario']])>
                            <span class="ui-cadena-capa">{{ $paso['titulo'] }}</span>
                            @if($paso['horario'])
                                <span><b>{{ $paso['horario']->horas() }}</b> {{ $paso['horario']->nombre }}</span>
                                @if($paso['gana'])
                                    <x-ui.estatus tipo="ok">✓ Este le toca</x-ui.estatus>
                                @else
                                    <small>También aplica, pero gana uno de arriba</small>
                                @endif
                            @else
                                <small>—</small>
                            @endif
                        </li>
                    @endforeach
                </ol>
                @unless(collect($consulta['cadena'])->contains('gana', true))
                    <x-ui.aviso titulo="Sin horario:">ese día no le aplica ninguno. Pon uno general o uno para su área.</x-ui.aviso>
                @endunless
            @endif
        @endif
    </x-ui.panel>

    {{-- 2. La lista --}}
    <x-ui.panel class="ui-panel-espacio" titulo="Horarios registrados" :pista="number_format($horarios->total()).' '.($horarios->total() === 1 ? 'horario' : 'horarios')">
        <x-slot:accion>
            <nav class="ui-pestanas" aria-label="Qué horarios ver">
                <a href="{{ route('asistencia.horarios', ['ver' => 'vigentes'] + $conFiltro) }}" @if($ver === 'vigentes') aria-current="page" @endif>Vigentes y próximos</a>
                <a href="{{ route('asistencia.horarios', ['ver' => 'todos'] + $conFiltro) }}" @if($ver === 'todos') aria-current="page" @endif>Todos</a>
            </nav>
        </x-slot:accion>
        <form method="get" action="{{ route('asistencia.horarios') }}" class="ui-form ui-form-linea ui-filtros" role="search" aria-label="Filtrar horarios">
            <input type="hidden" name="ver" value="{{ $ver }}">
            <x-ui.seleccion etiqueta="Aplica a" nombre="capa" :opciones="$capas" :valor="$filtro['capa']" vacio="Cualquiera" />
            <x-ui.seleccion etiqueta="Área" nombre="area" :opciones="$areas" :valor="$filtro['area']" vacio="Todas las áreas" />
            <x-ui.seleccion etiqueta="Tipo de nómina" nombre="tipo" :opciones="$tipos" :valor="$filtro['tipo']" vacio="Todos" />
            <x-ui.campo etiqueta="Buscar" nombre="de" tipo="search" :valor="$filtro['de']" maxlength="100" placeholder="Matrícula, persona, área, puesto u horario" />
            <button type="submit" class="ui-btn ui-btn-vino">Filtrar</button>
            @if($conFiltro)<x-ui.boton tipo="borde" :href="route('asistencia.horarios', ['ver' => $ver])">Quitar filtros</x-ui.boton>@endif
        </form>
        @if($horarios->isEmpty())
            <p class="ui-vacio">{{ $conFiltro ? 'No hay horarios con esos filtros.' : 'Todavía no hay horarios. Empieza por el general (todo el Ayuntamiento) y luego los particulares.' }}</p>
        @else
            <div class="ui-tabla-caja">
                <table class="ui-tabla ui-tabla-horarios">
                    <thead>
                        <tr><th scope="col">Aplica a</th><th scope="col">Horario</th><th scope="col">Descansa</th><th scope="col">Tolerancias</th>
                            <th scope="col">Vigencia</th><th scope="col"><span class="ui-oculto">Acciones</span></th></tr>
                    </thead>
                    <tbody>
                        @foreach($horarios as $h)
                            @php
                                $desde = $h->vigente_desde->toDateString();
                                $hasta = $h->vigente_hasta?->toDateString();
                                [$tipo, $estado] = match (true) {
                                    $hasta !== null && $hasta < $hoy => ['revision', 'Terminado'],
                                    $desde > $hoy => ['pendiente', 'Próximo'],
                                    default => ['ok', 'Vigente'],
                                };
                            @endphp
                            <tr>
                                <td data-et="Aplica a" class="ui-t1">
                                    <small class="ui-capa-etiqueta">{{ $capas[$h->capa()] }}</small>
                                    <b>{{ $h->aQuien() }}</b>
                                    <small class="ui-gris">«{{ $h->nombre }}»</small>
                                </td>
                                <td data-et="Horario"><b class="ui-mono">{{ $h->horas() }}</b></td>
                                <td data-et="Descansa">{{ $h->descansoTexto() }}</td>
                                <td data-et="Tolerancias"><small>entrada {{ $h->tolerancia_min }} min · falta después de {{ $h->limite_falta_min }} min · salida {{ $h->tolerancia_salida_min }} min</small></td>
                                <td data-et="Vigencia">
                                    <x-ui.estatus :tipo="$tipo">{{ $estado }}</x-ui.estatus>
                                    <small class="ui-gris">desde {{ $fechaCorta($h->vigente_desde) }}@if($h->vigente_hasta) hasta {{ $fechaCorta($h->vigente_hasta) }}@endif</small>
                                </td>
                                <td data-et="Acciones" class="ui-horario-acciones">
                                    <x-ui.boton tipo="borde" :href="route('asistencia.horarios.editar', $h)">Editar</x-ui.boton>
                                    @if($hasta === null || $hasta >= $hoy)
                                        <details class="ui-quitar">
                                            <summary>Terminar</summary>
                                            <form method="post" action="{{ route('asistencia.horarios.terminar', $h) }}" class="ui-form"
                                                data-confirmar="¿Terminar «{{ $h->nombre }}»? Después de ese día dejará de aplicar (no se borra).">
                                                @csrf
                                                <div class="ui-campo">
                                                    <label for="hasta-{{ $h->id }}">Último día que aplica</label>
                                                    <input id="hasta-{{ $h->id }}" type="date" name="hasta" required value="{{ max($hoy, $desde) }}" min="{{ $desde }}">
                                                </div>
                                                <button type="submit" class="ui-btn ui-btn-borde ui-btn-peligro">Terminar horario</button>
                                            </form>
                                        </details>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <x-ui.paginacion :paginas="$horarios" que="horarios" />
        @endif
    </x-ui.panel>

    <x-ui.aviso titulo="Cómo se usa:">
        con la hora de llegada y la de salida de cada día, la asistencia avisa si alguien llegó tarde o salió antes sin un permiso
        autorizado. Solo avisa: quien valida decide. Cambiar un horario no cambia los códigos ya registrados.
    </x-ui.aviso>
@endsection
