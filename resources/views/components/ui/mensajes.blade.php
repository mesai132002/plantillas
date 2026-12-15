{{--
    Componente: MENSAJES de la página (2026-12-09, A2). Va una vez en cada layout, arriba del contenido.
      - session('estado'): lo que salió bien (los controladores: ->with('estado', '…')), recuadro verde.
      - session('aviso'): lo que no se pudo por permisos o reglas, recuadro ámbar (2026-12-15).
      - $errors: si la validación falló, la lista completa en un recuadro (role="alert"); cada campo además pinta el suyo (x-ui.campo).
    Prop: errores (true) · false en formularios cortos donde cada campo ya pinta su error (p. ej. sesion/entrar).
    Estilos: .ui-mensaje, .ui-mensaje-ok, .ui-mensaje-error
--}}
@props(['errores' => true])
@if(session('estado'))
    <p class="ui-mensaje ui-mensaje-ok" role="status">{{ session('estado') }}</p>
@endif
{{-- 2026-12-15 (comentario de Ivan): lo que no se pudo hacer por permisos o reglas (otra área, día de RH, día cerrado) se avisa
     aquí, en ámbar, sin sacar a la persona de la pantalla. Los controladores: ->with('aviso', '…'). --}}
@if(session('aviso'))
    <p class="ui-mensaje ui-mensaje-aviso" role="status">{{ session('aviso') }}</p>
@endif
@if($errores && $errors->any())
    <div class="ui-mensaje ui-mensaje-error" role="alert">
        <b>Revisa lo siguiente:</b>
        <ul>
            @foreach($errors->all() as $error)
                <li>{{ $error }}</li>
            @endforeach
        </ul>
    </div>
@endif
