{{--
    Importar asistencia: subir el archivo (2026-12-16, A3d). GET /asistencia/importar → Web\ImportacionAsistenciaController@index
    (asistencia.importar). Datos: $lotes (los 15 más recientes; RH ve todos, los demás solo los suyos), $usuarios (id => nombre),
    $comoRh, $columnas (ayuda del formato), $codigos, $maxFilas.
    Partes: 1) los tres pasos (x-ui.pasos-importar); 2) subir el archivo (POST asistencia.importar.subir; el nombre elegido lo pinta
    public/js/tablero-ui.js, parte 7); 3) cómo debe venir el archivo + plantilla (2026-12-16, A3f: Excel con listas desplegables, o
    el CSV simple con ?formato=csv); 4) importaciones recientes.
    2026-12-21 (A8b): la plantilla tiene las 12 columnas de la hoja Capturas del Excel de RH (PlantillaAsistencia) y el importador lee
    esos encabezados (LectorArchivoAsistencia). Parte 5 (solo RH, $excelRh): «El Excel de RH», el MISMO archivo que da RH, para
    «Actualizar el personal» (POST asistencia.importar.rh.personal.subir; también personal.editar: $excelRhPersonal) y «Actualizar las
    asistencias» (POST asistencia.importar.rh.asistencias.subir). El archivo sube en pedazos de 1 MB (form[data-por-partes] →
    POST asistencia.importar.rh.partes; public/js/tablero-ui.js, parte 10) porque PHP deja subir 2 MB. Datos: $excelRh,
    $excelRhPersonal, $lotesPlantilla (las 5 cargas más recientes de la plantilla), $aMedias (2026-12-22: cargas de asistencias que se
    cortaron, [id de la subida => archivo] → asistencia.importar.rh.asistencias, para seguirlas).
    2026-12-22 (Ivan subió el Excel de RH en el formulario de listas y salió «Content Too Large»): para RH, su Excel va primero; el
    formulario de listas revisa el peso antes de enviar (data-limite, parte 14 del JS) y ofrece pasar el archivo al panel correcto.
    $maxBytes/$maxTexto: lo que de verdad deja subir PHP (máximo 5 MB). $muyGrande: el servidor lo rechazó (?muy_grande=1).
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

    @if($muyGrande)
        {{-- El servidor rechazó el archivo por su peso antes de leerlo (bootstrap/app.php, PostTooLargeException) --}}
        <p class="ui-mensaje ui-mensaje-aviso" role="alert">El archivo pesa demasiado para «Subir una lista de asistencia» y no se subió.
            {{ $excelRh ? 'Si es el Excel completo de RH, súbelo en «Excel de RH: actualizar las asistencias» o «… actualizar el personal».' : 'Deja en él solo los días que vas a registrar, o divídelo en dos.' }}</p>
    @endif

    @foreach($aMedias as $id => $archivo)
        <x-ui.aviso titulo="Una carga se quedó a medias:" class="ui-panel-bajo">
            {{ $archivo }}. <a class="ui-enlace" href="{{ route('asistencia.importar.rh.asistencias', $id) }}">Seguir donde iba →</a>
        </x-ui.aviso>
    @endforeach

    @if($excelRh)
        {{-- 5. El Excel de RH (el mismo archivo que da RH, «Base de datos · Control de Asistencia Municipal»). Solo RH. --}}
        <div class="ui-importar ui-importar-rh">
            @if($excelRhPersonal)
                <x-ui.panel titulo="Excel de RH: actualizar el personal" pista="Altas, cambios de área, puesto o tipo de nómina, horarios y periodos">
                    <form method="post" action="{{ route('asistencia.importar.rh.personal.subir') }}" enctype="multipart/form-data" class="ui-form"
                        data-por-partes="{{ route('asistencia.importar.rh.partes') }}">
                        @csrf
                        <input type="hidden" name="subida" value="">
                        <label class="ui-archivo @error('personal') ui-archivo-error @enderror" for="campo-excel-personal">
                            <span class="ui-archivo-icono" aria-hidden="true">⇪</span>
                            <b data-archivo-nombre>Elige o arrastra aquí el Excel de RH</b>
                            <small>El archivo completo (.xlsx): se leen Plantilla_total, Horarios y Periodos</small>
                            <input id="campo-excel-personal" type="file" name="archivo" accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"
                                required data-archivo @error('personal') aria-invalid="true" aria-describedby="campo-excel-personal-error" @enderror>
                        </label>
                        @error('personal')
                            <p id="campo-excel-personal-error" class="ui-mensaje ui-mensaje-error ui-sin-margen" role="alert">{{ $message }}</p>
                        @enderror
                        <p class="ui-pista ui-sin-margen" data-por-partes-estado role="status" aria-live="polite" hidden></p>
                        <button type="submit" class="ui-btn ui-btn-vino ui-btn-ancho">Revisar el personal</button>
                        <small class="ui-campo-ayuda">Primero se revisa y nada cambia hasta que lo apliques. Quien ya no viene en el Excel solo se
                            avisa: nadie se da de baja solo. Los sueldos nunca se leen.</small>
                    </form>
                    @if($lotesPlantilla->isNotEmpty())
                        <ul class="ui-importar-notas">
                            @foreach($lotesPlantilla as $lp)
                                <li><a class="ui-enlace" href="{{ route('asistencia.importar.rh.personal', $lp) }}">#{{ $lp->id }} · {{ $lp->nombre_archivo }}</a>
                                    · corte {{ $lp->fecha_corte?->format('d/m/Y') ?? '—' }} · {{ ['revisado' => 'revisado, sin aplicar', 'aplicado' => 'aplicado', 'descartado' => 'descartado'][$lp->estatus] ?? $lp->estatus }}</li>
                            @endforeach
                        </ul>
                    @endif
                </x-ui.panel>
            @endif

            <x-ui.panel titulo="Excel de RH: actualizar las asistencias" pista="La hoja Capturas: se compara con lo que ya hay y solo se cargan las diferencias, por validar">
                <form method="post" action="{{ route('asistencia.importar.rh.asistencias.subir') }}" enctype="multipart/form-data" class="ui-form"
                    data-por-partes="{{ route('asistencia.importar.rh.partes') }}">
                    @csrf
                    <input type="hidden" name="subida" value="">
                    <label class="ui-archivo @error('asistencias') ui-archivo-error @enderror" for="campo-excel-asistencias">
                        <span class="ui-archivo-icono" aria-hidden="true">⇪</span>
                        <b data-archivo-nombre>Elige o arrastra aquí el Excel de RH</b>
                        <small>El archivo completo o la plantilla llena (.xlsx): se lee la hoja Capturas</small>
                        <input id="campo-excel-asistencias" type="file" name="archivo" accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"
                            required data-archivo @error('asistencias') aria-invalid="true" aria-describedby="campo-excel-asistencias-error" @enderror>
                    </label>
                    @error('asistencias')
                        <p id="campo-excel-asistencias-error" class="ui-mensaje ui-mensaje-error ui-sin-margen" role="alert">{{ $message }}</p>
                    @enderror
                    <p class="ui-pista ui-sin-margen" data-por-partes-estado role="status" aria-live="polite" hidden></p>
                    <button type="submit" class="ui-btn ui-btn-vino ui-btn-ancho">Revisar las asistencias</button>
                    <small class="ui-campo-ayuda">Sirve el Excel completo, aunque traiga miles de capturas. Antes de cargar ves qué es nuevo y qué cambia; lo que
                        ya está no se repite. La primera vez, sube antes el personal: una captura de alguien que no está no se carga.</small>
                </form>
            </x-ui.panel>
        </div>
    @endif

    <div class="ui-importar">
        <x-ui.panel titulo="Subir una lista de asistencia" :pista="$comoRh ? 'La plantilla llena o un CSV. Se importa como RH: lo de RH gana sobre lo del área.' : 'Se importa como tu área: solo puede traer personas de tus áreas.'">
            <form method="post" action="{{ route('asistencia.importar.subir') }}" enctype="multipart/form-data" class="ui-form" data-limite="{{ $maxBytes }}">
                @csrf
                <label class="ui-archivo @error('archivo') ui-archivo-error @enderror" for="campo-archivo">
                    <span class="ui-archivo-icono" aria-hidden="true">⇪</span>
                    <b data-archivo-nombre>Elige o arrastra aquí tu archivo</b>
                    <small>CSV o XLSX · hasta {{ $maxTexto }} y {{ number_format($maxFilas) }} filas</small>
                    <input id="campo-archivo" type="file" name="archivo" accept=".csv,.xlsx,text/csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"
                        required data-archivo @error('archivo') aria-invalid="true" aria-describedby="campo-archivo-error" @enderror>
                </label>
                @error('archivo')
                    <p id="campo-archivo-error" class="ui-mensaje ui-mensaje-error ui-sin-margen" role="alert">{{ $message }}</p>
                @enderror
                <div class="ui-mensaje ui-mensaje-aviso ui-sin-margen ui-limite" data-limite-aviso role="alert" hidden>
                    <b>Este archivo pesa <span data-limite-peso></span> y aquí caben hasta {{ $maxTexto }}.</b>
                    @if($excelRh)
                        <span>Si es el Excel completo de RH, ¿qué quieres actualizar?</span>
                        <span class="ui-limite-botones">
                            <button type="button" class="ui-btn ui-btn-vino" data-pasar-a="campo-excel-asistencias">Las asistencias</button>
                            @if($excelRhPersonal)<button type="button" class="ui-btn ui-btn-borde" data-pasar-a="campo-excel-personal">El personal</button>@endif
                        </span>
                    @else
                        <span>Deja en él solo los días que vas a registrar, o divídelo en dos.</span>
                    @endif
                </div>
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
            <p class="ui-pista ui-plantilla-pista">La plantilla de Excel tiene <b>las columnas de la hoja Capturas del Excel de RH</b> y, al final, HORA_SALIDA.
                Se escribe FECHA, MATRICULA y CLAVE; NOMBRE, AREA, CODIGO y ESTATUS se llenan solos. Trae listas desplegables y ayuda en cada columna.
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
