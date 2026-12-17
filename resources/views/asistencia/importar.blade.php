{{--
    Importar asistencia: subir el archivo (2026-12-16, A3d). GET /asistencia/importar → Web\ImportacionAsistenciaController@index
    (asistencia.importar). Datos: $lotes (los 15 más recientes; RH ve todos, los demás solo los suyos), $usuarios (id => nombre),
    $comoRh, $columnas (ayuda del formato), $codigos, $maxFilas.
    Partes: 1) los tres pasos (x-ui.pasos-importar); 2) subir el archivo (POST asistencia.importar.subir; el nombre elegido lo pinta
    public/js/tablero-ui.js, parte 7); 3) cómo debe venir el archivo + plantilla (2026-12-16, A3f: Excel con listas desplegables, o
    el CSV simple con ?formato=csv); 4) importaciones recientes.
    El formato es PROVISIONAL hasta tener los encabezados de RH: se cambia en App\Domains\Asistencia\Services\LectorArchivoAsistencia.
--}}
@extends('layouts.app')

@section('titulo', 'Importar asistencia')

@section('contenido')
    <div class="ui-bienvenida">
        <div>
            <p class="ui-volver"><a class="ui-enlace" href="{{ session('asistencia.volver', route('asistencia')) }}">← Volver a la asistencia</a></p>
            <h1>Importar asistencia</h1>
            <p class="ui-sub">Sube un archivo CSV o de Excel (XLSX). Primero se revisa; no se registra nada hasta que tú lo apliques.</p>
        </div>
    </div>

    <x-ui.pasos-importar :paso="1" />

    <div class="ui-importar">
        <x-ui.panel titulo="Subir archivo" :pista="$comoRh ? 'Se importa como RH: lo de RH gana sobre lo del área.' : 'Se importa como tu área: solo puede traer personas de tus áreas.'">
            <form method="post" action="{{ route('asistencia.importar.subir') }}" enctype="multipart/form-data" class="ui-form">
                @csrf
                <label class="ui-archivo @error('archivo') ui-archivo-error @enderror" for="campo-archivo">
                    <span class="ui-archivo-icono" aria-hidden="true">⇪</span>
                    <b data-archivo-nombre>Elige o arrastra aquí tu archivo</b>
                    <small>CSV o XLSX · hasta 5 MB y {{ number_format($maxFilas) }} filas</small>
                    <input id="campo-archivo" type="file" name="archivo" accept=".csv,.xlsx,text/csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"
                        required data-archivo @error('archivo') aria-invalid="true" aria-describedby="campo-archivo-error" @enderror>
                </label>
                @error('archivo')
                    <p id="campo-archivo-error" class="ui-mensaje ui-mensaje-error ui-sin-margen" role="alert">{{ $message }}</p>
                @enderror
                <button type="submit" class="ui-btn ui-btn-vino ui-btn-ancho">Revisar archivo</button>
                <small class="ui-campo-ayuda">Al revisar verás qué hará cada fila (nueva, cambia, ya estaba) y los errores, si los hay.</small>
            </form>
        </x-ui.panel>

        <x-ui.panel titulo="Cómo debe venir el archivo" pista="La primera fila son los encabezados; una fila por persona y día">
            <x-slot:accion>
                <span class="ui-plantilla-botones">
                    <x-ui.boton tipo="dorado" :href="route('asistencia.importar.plantilla')" icono="↓">Plantilla de Excel</x-ui.boton>
                    <a class="ui-enlace" href="{{ route('asistencia.importar.plantilla', ['formato' => 'csv']) }}">o CSV simple</a>
                </span>
            </x-slot:accion>
            <p class="ui-pista ui-plantilla-pista">La plantilla de Excel trae listas desplegables (persona, código y horas) y ayuda en cada columna.
                Al subirla solo se leen los valores de la hoja «Capturas».</p>
            <div class="ui-tabla-caja">
                <table class="ui-tabla ui-tabla-corta">
                    <thead><tr><th scope="col">Columna</th><th scope="col">Qué lleva</th><th scope="col">Ejemplo</th></tr></thead>
                    <tbody>
                        @foreach($columnas as [$nombre, $obligatoria, $que, $ejemplo])
                            <tr>
                                <td><span class="ui-mono">{{ $nombre }}</span>@if($obligatoria) <x-ui.estatus tipo="revision">Obligatoria</x-ui.estatus>@endif</td>
                                <td>{{ $que }}</td>
                                <td class="ui-mono">{{ $ejemplo }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <details class="ui-plegable ui-importar-codigos">
                <summary><span><b>Códigos</b><small>Se escribe la letra o el número</small></span><span class="ui-plegable-flecha" aria-hidden="true">⌄</span></summary>
                <ul class="ui-mes-resumen">
                    @foreach($codigos as $c)
                        <li><x-ui.codigo :clave="$c->clave" :color="$c->color" :estatus="null" :detalle="$c->nombre" /> {{ $c->numero }} · {{ $c->nombre }}</li>
                    @endforeach
                </ul>
            </details>
            <ul class="ui-importar-notas">
                <li>Mayúsculas, acentos y espacios en los encabezados no importan.</li>
                <li>Las columnas que no están en la tabla (por ejemplo, nombres) se ignoran y <b>no se guardan</b>.</li>
                <li>Si una sola fila tiene error, no se aplica ninguna: corriges el archivo y lo vuelves a subir.</li>
            </ul>
        </x-ui.panel>
    </div>

    <x-ui.panel :titulo="$comoRh ? 'Importaciones recientes' : 'Tus importaciones recientes'" class="ui-panel-espacio">
        @if($lotes->isEmpty())
            <p class="ui-vacio">Todavía no hay importaciones.</p>
        @else
            <div class="ui-tabla-caja">
                <table class="ui-tabla">
                    <thead>
                        <tr>
                            <th scope="col">Lote</th><th scope="col">Archivo</th><th scope="col">Subido</th>
                            @if($comoRh)<th scope="col">Por</th>@endif
                            <th scope="col">Filas</th><th scope="col">Estado</th><th scope="col"><span class="ui-oculto">Abrir</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($lotes as $l)
                            @php $e = $l->estadoVisible(); @endphp
                            <tr>
                                <td><b>#{{ $l->id }}</b></td>
                                <td>{{ $l->nombre_archivo ?? 'Envío por API' }}</td>
                                <td>{{ $l->created_at?->format('d/m/Y H:i') }}</td>
                                @if($comoRh)<td>{{ $usuarios[$l->subido_por] ?? '—' }}</td>@endif
                                <td>{{ number_format($l->filas_total) }}@if($l->filas_con_error && $l->estatus === 'rechazado') <small class="ui-cierre-falta">({{ $l->filas_con_error }} con error)</small>@endif</td>
                                <td><x-ui.estatus :tipo="$e['tipo']">{{ $e['texto'] }}</x-ui.estatus></td>
                                <td><a class="ui-enlace" href="{{ route('asistencia.importar.lote', $l) }}">{{ $l->estatus === 'validado' ? 'Revisar y aplicar →' : 'Ver →' }}</a></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-ui.panel>
@endsection
