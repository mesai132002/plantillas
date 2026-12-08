{{--
    Componente: EVENTO de la actividad del sistema. 2026-12-07. Reutilizable.
    Props:  icono · titulo · detalle (quién · cuándo)
    (Pendiente) con datos reales sale de audit_events (App\Models\AuditEvent: action, user_id, created_at).
    Estilos: .ui-evento
--}}
@props(['icono' => '•', 'titulo', 'detalle' => null])
<div class="ui-evento">
    <i aria-hidden="true">{{ $icono }}</i>
    <div><b>{{ $titulo }}</b>@if($detalle)<small>{{ $detalle }}</small>@endif</div>
</div>
