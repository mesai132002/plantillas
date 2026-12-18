{{--
    Importar asistencia: revisión de un lote (2026-12-16, A3d). GET /asistencia/importar/{lote}?ver=errores|todas&pagina=
    → Web\ImportacionAsistenciaController@lote (asistencia.importar).
    Datos: $lote, $filas (paginadas de 50), $ver, $previa (ImportadorAsistencia::vistaPrevia, solo si está «validado»), $puedeAplicar,
    $usuarios (id => nombre), $codigos (por clave), $urlAsistencia (la cuadrícula en la primera fecha), $rango [primera, última fecha].
    Según el estado del lote:
      validado   «Qué pasará al aplicar» (conteos) + Aplicar (POST asistencia.importar.aplicar; motivo si cambia días validados)
                 + Descartar (POST asistencia.importar.descartar). Ambos piden confirmación (data-confirmar).
      rechazado  con errores: qué filas y por qué + «Subir el archivo corregido». Sin errores: fue descartado.
      aplicado   el resultado + «Ver en la asistencia».
    Tabla: cada fila del archivo con su renglón, número, fecha, código, hora, y lo que hará / lo que pasó / sus errores.
--}}
@extends('layouts.app')

@section('titulo', 'Lote #'.$lote->id)

@php
    $estado = $lote->estadoVisible();
    $porNumero = $codigos->keyBy('numero');
    $codigoDe = function ($valor) use ($codigos, $porNumero) {
        $v = strtoupper(trim((string) $valor));
        return $v === '' ? null : (ctype_digit($v) ? $porNumero->get((int) $v) : $codigos->get($v));
    };
    $fecha = function ($valor) {
        $d = \DateTime::createFromFormat('!Y-m-d', (string) $valor);
        return $d && $d->format('Y-m-d') === $valor ? $d->format('d/m/Y') : (string) $valor;
    };
    $efectos = [
        'nuevo' => ['Nuevo', 'ok'],
        'cambia' => ['Cambia', 'pendiente'],
        'cambia_validado' => ['Cambia un día validado', 'revision'],
        'igual' => ['Ya está así', null],
        'ya_importada' => ['Ya se importó antes', null],
        'rh_gana' => ['RH ya lo registró: se queda', 'revision'],
    ];
    $resultados = ['aplicada' => ['Registrada', 'ok'], 'duplicada' => ['Ya estaba así', null], 'conflicto' => ['Se quedó lo de RH', 'revision']];
    $conErrores = $lote->estatus === 'rechazado' && $lote->filas_con_error > 0;
    $paso = match ($lote->estatus) { 'validado' => 3, 'aplicado' => 3, default => 2 };
    $validas = $lote->filas_total - $lote->filas_con_error;
@endphp

@section('contenido')
    <div class="ui-bienvenida">
        <div>
            <p class="ui-volver"><a class="ui-enlace" href="{{ route('asistencia.importar') }}">← Importaciones</a></p>
            <h1>Lote #{{ $lote->id }} <x-ui.estatus :tipo="$estado['tipo']">{{ $estado['texto'] }}</x-ui.estatus></h1>
            <p class="ui-sub">
                {{ $lote->nombre_archivo ?? 'Envío por API' }} · subido por {{ $usuarios[$lote->subido_por] ?? '—' }} el {{ $lote->created_at?->format('d/m/Y H:i') }}
                · como {{ $lote->fuente === 'rh' ? 'RH' : 'área' }} · {{ number_format($lote->filas_total) }} {{ $lote->filas_total === 1 ? 'fila' : 'filas' }}
                @if($rango) · del {{ $fecha($rango[0]) }} al {{ $fecha($rango[1]) }}@endif
            </p>
        </div>
    </div>

    <x-ui.pasos-importar :paso="$paso" :error="$conErrores" :hecho="$lote->estatus === 'aplicado'" />

    {{-- Lo que toca hacer según el estado --}}
    @if($puedeAplicar && $previa)
        <x-ui.panel titulo="Qué pasará al aplicar" :pista="'Las '.number_format($lote->filas_total).' filas pasaron la revisión. Nada se ha registrado todavía.'">
            <ul class="ui-efectos">
                @foreach($efectos as $clave => [$texto, $tipo])
                    @if($previa['conteo'][$clave] > 0)
                        <li class="ui-efecto-{{ $clave }}"><b>{{ number_format($previa['conteo'][$clave]) }}</b> {{ $texto }}</li>
                    @endif
                @endforeach
            </ul>
            @if($previa['conteo']['rh_gana'] > 0)
                <p class="ui-campo-ayuda">«RH ya lo registró»: esos días los capturó RH y lo del área no los cambia; el intento queda en su historial.</p>
            @endif
            <form method="post" action="{{ route('asistencia.importar.aplicar', $lote) }}" class="ui-form ui-importar-aplicar"
                data-confirmar="¿Aplicar las {{ number_format($lote->filas_total) }} filas del lote #{{ $lote->id }}? Lo importado queda por validar.">
                @csrf
                @if($previa['pide_motivo'])
                    <x-ui.campo etiqueta="Motivo del cambio" nombre="motivo" requerido minlength="5" maxlength="500"
                        :ayuda="number_format($previa['conteo']['cambia_validado']).' '.($previa['conteo']['cambia_validado'] === 1 ? 'fila cambia un día' : 'filas cambian días').' ya validados: el motivo queda en el historial de cada uno.'"
                        placeholder="P. ej. corrección de incapacidades enviada por el área" />
                @endif
                <div class="ui-importar-botones">
                    <button type="submit" class="ui-btn ui-btn-vino">Aplicar {{ $lote->filas_total === 1 ? 'la fila' : 'las '.number_format($lote->filas_total).' filas' }}</button>
                    <small class="ui-campo-ayuda">Se aplica todo o nada. Después se validan en la asistencia, como siempre.</small>
                </div>
            </form>
            <form method="post" action="{{ route('asistencia.importar.descartar', $lote) }}" class="ui-importar-descartar"
                data-confirmar="¿Descartar el lote #{{ $lote->id }}? No se registra nada.">
                @csrf
                <button type="submit" class="ui-btn ui-btn-borde ui-btn-peligro">Descartar</button>
            </form>
        </x-ui.panel>
    @elseif($conErrores)
        <x-ui.aviso titulo="No se aplicó nada.">
            {{ number_format($lote->filas_con_error) }} de {{ number_format($lote->filas_total) }}
            {{ $lote->filas_total === 1 ? 'fila tiene' : 'filas tienen' }} error (abajo dice cuál y por qué).
            Corrige tu archivo y vuelve a subirlo completo{{ $validas > 0 ? ': las '.number_format($validas).' que estaban bien también se aplican entonces' : '' }}.
            <p class="ui-sin-margen ui-importar-otra"><x-ui.boton tipo="vino" :href="route('asistencia.importar')" icono="⇪">Subir el archivo corregido</x-ui.boton></p>
        </x-ui.aviso>
    @elseif($lote->estatus === 'rechazado')
        <x-ui.aviso titulo="Lote descartado:">no se registró nada. El mismo archivo se puede volver a subir.</x-ui.aviso>
    @elseif($lote->estatus === 'aplicado')
        <x-ui.panel titulo="Aplicado" :pista="'El '.$lote->aplicado_en?->format('d/m/Y H:i').' por '.($usuarios[$lote->aplicado_por] ?? '—')">
            <ul class="ui-efectos">
                <li class="ui-efecto-nuevo"><b>{{ number_format($lote->filas_aplicadas) }}</b> registradas</li>
                @if($lote->filas_duplicadas)<li class="ui-efecto-igual"><b>{{ number_format($lote->filas_duplicadas) }}</b> ya estaban así</li>@endif
                @if($lote->conflictos)<li class="ui-efecto-rh_gana"><b>{{ number_format($lote->conflictos) }}</b> con RH</li>@endif
            </ul>
            <p class="ui-campo-ayuda">Lo registrado quedó «por validar»: valídalo en la asistencia (un día a la vez o «Validar los N del día»).</p>
            @if($urlAsistencia)
                <p class="ui-importar-otra"><x-ui.boton tipo="vino" :href="$urlAsistencia">Ver en la asistencia →</x-ui.boton></p>
            @endif
        </x-ui.panel>
    @endif

    {{-- Las filas --}}
    <x-ui.panel titulo="Filas del archivo" class="ui-panel-espacio" :pista="'El número de fila es el renglón en tu archivo (el 1 son los encabezados).'">
        @if($lote->filas_con_error > 0)
            <x-slot:accion>
                <nav class="ui-pestanas" aria-label="Qué filas ver">
                    <a href="{{ route('asistencia.importar.lote', [$lote, 'ver' => 'errores']) }}" @if($ver === 'errores') aria-current="page" @endif>Con error ({{ number_format($lote->filas_con_error) }})</a>
                    <a href="{{ route('asistencia.importar.lote', [$lote, 'ver' => 'todas']) }}" @if($ver === 'todas') aria-current="page" @endif>Todas ({{ number_format($lote->filas_total) }})</a>
                </nav>
            </x-slot:accion>
        @endif
        <div class="ui-tabla-caja">
            <table class="ui-tabla ui-tabla-lote">
                <thead>
                    <tr>
                        <th scope="col">Fila</th><th scope="col">Número</th><th scope="col">Fecha</th><th scope="col">Código</th>
                        <th scope="col">Llegada – salida</th><th scope="col">{{ $lote->estatus === 'aplicado' ? 'Qué pasó' : ($puedeAplicar ? 'Qué hará' : 'Revisión') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($filas as $f)
                        @php
                            $d = $f->datos;
                            $c = $codigoDe($d['codigo'] ?? null);
                            $p = $previa['por_fila'][$f->id] ?? null;
                        @endphp
                        <tr @class(['ui-fila-error' => $f->estatus === 'error'])>
                            <td class="ui-mono">{{ $f->numero_fila }}</td>
                            <td class="ui-mono">{{ $d['matricula'] ?? $d['numero_empleado'] ?? '' }}</td>
                            <td>{{ $fecha($d['fecha'] ?? '') }}</td>
                            <td>
                                @if($c)
                                    <x-ui.codigo :clave="$c->clave" :color="$c->color" :estatus="null" :detalle="$c->clave.' · '.$c->nombre" />
                                @else
                                    <span class="ui-mono">{{ $d['codigo'] ?? '' }}</span>
                                @endif
                            </td>
                            <td>
                                {{ filled($d['hora_llegada'] ?? null) ? substr($d['hora_llegada'], 0, 5) : '' }}@if(filled($d['hora_salida'] ?? null)) – {{ substr($d['hora_salida'], 0, 5) }}@endif
                                @if(filled($d['minutos_retardo'] ?? null) && $d['minutos_retardo'] !== '0') <small>({{ $d['minutos_retardo'] }} min)</small>@endif
                            </td>
                            <td>
                                @if($f->estatus === 'error')
                                    <ul class="ui-fila-errores">@foreach((array) $f->errores as $error)<li>{{ $error }}</li>@endforeach</ul>
                                @elseif(isset($resultados[$f->estatus]))
                                    @php [$texto, $tipo] = $resultados[$f->estatus]; @endphp
                                    @if($tipo)<x-ui.estatus :tipo="$tipo">{{ $texto }}</x-ui.estatus>@else<span class="ui-gris">{{ $texto }}</span>@endif
                                @elseif($p)
                                    @php [$texto, $tipo] = $efectos[$p['efecto']]; @endphp
                                    @if($tipo)<x-ui.estatus :tipo="$tipo">{{ $texto }}</x-ui.estatus>@else<span class="ui-gris">{{ $texto }}</span>@endif
                                    @if(in_array($p['efecto'], ['cambia', 'cambia_validado'], true))
                                        <small class="ui-gris">{{ $p['antes'] }} → {{ $p['ahora'] }}</small>
                                    @endif
                                @else
                                    <span class="ui-gris">Sin error</span>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        @if($filas->isEmpty())<p class="ui-vacio">No hay filas que mostrar.</p>@endif
        <x-ui.paginacion :paginas="$filas" que="filas" />
    </x-ui.panel>
@endsection
