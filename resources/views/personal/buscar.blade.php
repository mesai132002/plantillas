{{--
    Personas (2026-12-18, A7b). GET /personal?buscar= → Web\FichaController@buscar (asistencia.ver). Buscar por matrícula o nombre;
    una matrícula exacta abre su ficha directo. RH ve a todos; el jefe, a quien está o estuvo en sus áreas.
    2026-12-21: sin búsqueda, la lista (RH: todas las personas; el jefe: su personal de hoy).
    2026-12-23 (Alejandro): filtros por área, tipo de nómina y estatus ($filtro, $areas, $tipos, $tipoPorPersona).
    Datos: $buscar, $personas (paginadas), $todas (true = RH, ve a todos), $areasPorPersona (id => área de hoy).
--}}
@extends('layouts.app')

@section('titulo', 'Personas')

@section('contenido')
    <div class="ui-bienvenida">
        <div>
            <p class="ui-volver"><a class="ui-enlace" href="{{ route('asistencia') }}">← Asistencia</a></p>
            <h1>Personas</h1>
            <p class="ui-sub">Busca por matrícula o por nombre para abrir su ficha: dónde trabaja, su horario y de dónde viene.</p>
        </div>
    </div>

    <form method="get" action="{{ route('personal') }}" class="ui-form ui-form-linea ui-filtros" role="search" aria-label="Buscar persona">
        <x-ui.campo etiqueta="Persona" nombre="buscar" tipo="search" :valor="$buscar" maxlength="100" placeholder="Matrícula o nombre" autofocus />
        <x-ui.seleccion etiqueta="Área" nombre="area" :opciones="$areas" :valor="$filtro['area']" :vacio="$todas ? 'Todas las áreas' : 'Todas mis áreas'" />
        <x-ui.seleccion etiqueta="Tipo de nómina" nombre="tipo" :opciones="$tipos" :valor="$filtro['tipo']" vacio="Todos" />
        <x-ui.seleccion etiqueta="Estatus" nombre="estatus" :opciones="['activo' => 'Activo', 'licencia' => 'Con licencia', 'baja' => 'Baja']" :valor="$filtro['estatus']" vacio="Todos" />
        <button type="submit" class="ui-btn ui-btn-vino">Buscar</button>
        @if($buscar !== '' || array_filter($filtro))<x-ui.boton tipo="borde" :href="route('personal')">Quitar filtros</x-ui.boton>@endif
    </form>

    @php($tituloLista = $buscar !== '' || array_filter($filtro) ? 'Resultados' : ($todas ? 'Todas las personas' : 'Tu personal de hoy'))
    <x-ui.panel class="ui-panel-espacio" :titulo="$tituloLista" :pista="$personas->total().' '.($personas->total() === 1 ? 'persona' : 'personas')">
        @if($personas->isEmpty())
            <p class="ui-vacio">{{ $buscar !== '' ? 'No encontré a nadie con «'.$buscar.'» entre las personas que puedes ver'.(array_filter($filtro) ? ' y esos filtros.' : '.') : (array_filter($filtro) ? 'No hay personas con esos filtros.' : 'No hay personas en tus áreas hoy.') }}</p>
        @else
            <div class="ui-tabla-caja">
                <table class="ui-tabla ui-tabla-corta">
                    <thead><tr><th scope="col">Persona</th><th scope="col">Área hoy</th><th scope="col">Tipo de nómina</th><th scope="col">Estatus</th></tr></thead>
                    <tbody>
                        @foreach($personas as $p)
                            <tr>
                                <td data-et="Persona" class="ui-t1"><a class="ui-enlace" href="{{ route('personal.ficha', $p) }}"><b>{{ $p->nombre_completo }}</b></a>
                                    <small class="ui-mono">{{ $p->matricula }}</small></td>
                                <td data-et="Área hoy">{{ $areasPorPersona[$p->id] ?? '—' }}</td>
                                <td data-et="Tipo de nómina">{{ $tipoPorPersona[$p->id] ?? '—' }}</td>
                                <td data-et="Estatus">{{ ucfirst($p->estatus) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <x-ui.paginacion :paginas="$personas" que="personas" />
        @endif
    </x-ui.panel>
@endsection
