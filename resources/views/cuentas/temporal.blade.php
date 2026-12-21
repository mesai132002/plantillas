{{--
    Contraseña temporal recién generada (2026-12-18, A7b, D15). La enseñan Web\CuentasController@temporal (superadmin) y
    Web\FichaController@temporal (RH, desde la ficha de la persona). Se ve UNA sola vez: no se guarda en la sesión ni en la
    bitácora; si se pierde, se genera otra. La persona entra con su matrícula (o correo) y esta contraseña, y la cambia al entrar.
    Datos: $cuenta (User), $clave (texto), $volver (URL).
--}}
@extends('layouts.app')

@section('titulo', 'Contraseña temporal')

@section('contenido')
    <div class="ui-bienvenida">
        <div>
            <h1>Contraseña temporal</h1>
            <p class="ui-sub">{{ $cuenta->nombre }}</p>
        </div>
        <x-ui.boton tipo="borde" :href="$volver">← Volver</x-ui.boton>
    </div>

    <x-ui.panel titulo="Entrégala a la persona" pista="Esta es la única vez que se ve. Si se pierde, genera otra.">
        <dl class="ui-datos">
            <dt>Entra con</dt>
            <dd class="ui-mono">{{ $cuenta->matricula ?? $cuenta->email }}</dd>
            <dt>Contraseña temporal</dt>
            <dd><b class="ui-mono ui-clave-temporal">{{ $clave }}</b></dd>
            <dt>Vence</dt>
            <dd>en {{ \App\Domains\Seguridad\Services\Cuentas::DIAS_TEMPORAL }} días si no la cambia</dd>
        </dl>
        <p class="ui-pista">Al entrar, el sistema le pide cambiarla por una suya (mínimo 12 caracteres) antes de dejarle ver otra página.
            Dásela en persona o en papel; no la mandes por un chat de grupo.</p>
        <button type="button" class="ui-btn ui-btn-borde" data-imprimir>Imprimir</button>
    </x-ui.panel>
@endsection
