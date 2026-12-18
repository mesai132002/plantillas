{{--
    Componente: LO QUE FALTA (2026-12-17, A6; Ivan, P7: «siempre pon qué falta y por qué, para que se vuelva costumbre»). Reutilizable.
    Props:  avisos  lista de [tipo (estatus: pendiente · revision · ok), titulo, porque, enlace => [texto, url] o null]
                    (App\Domains\Asistencia\Services\PendientesAsistencia::para)
            titulo  encabezado (por defecto «Lo que falta»)
    Sin avisos: una línea verde «Al día».
    Ejemplo: <x-ui.pendientes :avisos="$pendientes" />
    Estilos: .ui-pendientes (CSS §24)
--}}
@props(['avisos' => [], 'titulo' => 'Lo que falta'])
<section {{ $attributes->merge(['class' => 'ui-pendientes']) }} aria-label="{{ $titulo }}">
    @if($avisos === [])
        <p class="ui-pendientes-al-dia"><x-ui.estatus tipo="ok">✓ Al día</x-ui.estatus> No falta nada de lo que le toca a tu cuenta en este periodo.</p>
    @else
        <h2 class="ui-pendientes-titulo">{{ $titulo }} <small>({{ count($avisos) }})</small></h2>
        <ul>
            @foreach($avisos as $a)
                <li>
                    <div>
                        <x-ui.estatus :tipo="$a['tipo']">{{ $a['titulo'] }}</x-ui.estatus>
                        <small><b>Por qué:</b> {{ $a['porque'] }}</small>
                    </div>
                    @if($a['enlace'])
                        <a class="ui-btn ui-btn-borde" href="{{ $a['enlace'][1] }}">{{ $a['enlace'][0] }} →</a>
                    @endif
                </li>
            @endforeach
        </ul>
    @endif
</section>
