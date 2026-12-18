<?php

namespace Tests\Feature;

use App\Domains\Asistencia\Models\AsistenciaDiaria;
use App\Domains\Asistencia\Models\CodigoAsistencia;
use App\Domains\Asistencia\Models\DiaFestivo;
use App\Domains\Asistencia\Models\Horario;
use App\Domains\Asistencia\Services\RegistroAsistencia;
use App\Domains\Nomina\Models\PeriodoNomina;
use App\Domains\Personal\Models\Empleado;
use App\Domains\Personal\Models\Incidencia;
use App\Domains\Personal\Models\TipoIncidencia;
use App\Domains\Seguridad\Models\EventoBitacora;
use App\Domains\Seguridad\Models\Rol;
use Database\Seeders\CatalogosSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A6 (2026-12-17): permisos y periodos. Los Permisos «PED» (12, día completo) y «PEH» (13, por horas; 2026-12-18, antes un
 * solo «PE»), apartar días (también futuros), RH autoriza, cambia o rechaza
 * (los días regresan o quedan como Falta), nada descuenta solo, el rol «Capturista de área» y «Lo que falta». Datos 100 %
 * sintéticos: SYN-900 en el área A, SYN-901 en la B; horario general 09:00–16:00 con sábado y domingo de descanso.
 * La fecha se fija en el 30 de diciembre de 2026 (travelTo) para que «Lo que falta» no dependa del día en que se corran.
 */
class PermisosPeriodosWebTest extends TestCase
{
    use RefreshDatabase;

    private const RH = ['asistencia.ver', 'asistencia.capturar', 'asistencia.validar', 'asistencia.importar', 'asistencia.todas_las_areas',
        'asistencia.cerrar', 'asistencia.permisos_autorizar'];

    private const JEFE = ['asistencia.ver', 'asistencia.capturar', 'asistencia.validar', 'asistencia.importar', 'asistencia.cerrar'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-30 10:00:00');
        $this->seed(CatalogosSeeder::class);
        PeriodoNomina::create(['anio' => 2026, 'numero' => 24, 'periodicidad' => 'quincenal', 'tipo' => 'ordinaria',
            'fecha_inicio' => '2026-12-16', 'fecha_fin' => '2026-12-31', 'fecha_pago' => '2026-12-31', 'estatus' => 'abierto']);
        Horario::create(['nombre' => 'GENERAL SINTETICO', 'entrada' => '09:00', 'salida' => '16:00', 'descanso' => 'S,D',
            'tolerancia_min' => 10, 'limite_falta_min' => 30, 'tolerancia_salida_min' => 5, 'vigente_desde' => '2026-01-01']);
    }

    public function test_los_codigos_ped_y_peh_y_el_rol_capturista_estan_en_el_catalogo(): void
    {
        $ped = CodigoAsistencia::where('numero', 12)->firstOrFail();
        $peh = CodigoAsistencia::where('numero', 13)->firstOrFail();
        $this->assertSame(['PED', 'Permiso de día completo', false, false, false], [$ped->clave, $ped->nombre, $ped->descuenta_en_nomina, $ped->cuenta_como_asistencia, $ped->cuenta_como_retardo]);
        $this->assertSame(['PEH', 'Permiso por horas', false, false, false], [$peh->clave, $peh->nombre, $peh->descuenta_en_nomina, $peh->cuenta_como_asistencia, $peh->cuenta_como_retardo]);
        $this->assertFalse($ped->admiteHoras(), 'El de día completo no lleva horas.');
        $this->assertTrue($peh->admiteHoras(), 'El de horas guarda llegada y salida.');
        $this->assertSame(['PERMISO' => 'PED', 'PERMISO_HORAS' => 'PEH'], TipoIncidencia::with('codigoAsistencia')->whereIn('clave', ['PERMISO', 'PERMISO_HORAS'])
            ->orderBy('clave')->get()->mapWithKeys(fn ($t) => [$t->clave => $t->codigoAsistencia->clave])->all());
        $this->assertFalse(CodigoAsistencia::where('clave', 'PE')->exists(), 'Ya no hay un «PE» suelto.');
        $this->assertSame('Pendiente', CodigoAsistencia::where('clave', 'P')->value('nombre'), 'La «P» sigue siendo Pendiente, como en RH.');
        $this->assertSame(['asistencia.capturar', 'asistencia.importar', 'asistencia.ver'],
            Rol::where('clave', 'capturista_area')->firstOrFail()->permisos()->orderBy('clave')->pluck('clave')->all());
    }

    public function test_vacaciones_apartadas_toman_su_letra_sin_pisar_lo_validado_y_rh_las_cambia_y_las_anula(): void
    {
        [$a] = $this->muestra();
        $rh = $this->usuarioCon(self::RH);
        $jefe = $this->usuarioCon(self::JEFE, [$a]);
        $syn900 = Empleado::where('numero_empleado', 'SYN-900')->firstOrFail();
        DiaFestivo::create(['fecha' => '2026-12-22', 'nombre' => 'FESTIVO SINTETICO', 'fundamento' => 'SINTÉTICO']);
        // El 17 ya está validado con «A»; el 18 tiene «A» por validar.
        $registro = app(RegistroAsistencia::class);
        $registro->validar($registro->guardar($syn900, '2026-12-17', ['codigo' => 'A', 'fuente' => 'area', 'departamento_id' => $a->id], $jefe)['registro'], $jefe);
        $registro->guardar($syn900, '2026-12-18', ['codigo' => 'A', 'fuente' => 'area', 'departamento_id' => $a->id], $jefe);

        // Del jueves 17 al miércoles 23: laborables 17, 18, 21 y 23 (19-20 descanso, 22 festivo). El 17 no se toca (validado).
        $this->actingAs($jefe)->post('/asistencia/permisos', ['tipo' => 'VACACIONES', 'numero_empleado' => 'SYN-900', 'fecha_inicio' => '2026-12-17',
            'fecha_fin' => '2026-12-23', 'folio' => 'SYN-VAC-1', 'motivo' => 'Vacaciones sintéticas'])
            ->assertRedirect('/asistencia/permisos')->assertSessionHas('estado', fn ($m) => str_contains($m, 'Queda por autorizar')
                && str_contains($m, '3 días quedaron con su letra') && str_contains($m, 'No se tocó 1 día') && str_contains($m, 'ya estaba validado'));
        $vac = Incidencia::firstOrFail();
        $this->assertSame(['por_autorizar', '4.00'], [$vac->estado(), (string) $vac->dias]);
        $this->assertSame(['2026-12-17' => 'A', '2026-12-18' => 'V', '2026-12-21' => 'V', '2026-12-23' => 'V'], $this->codigos($syn900));

        // Lo que falta (RH): un periodo por autorizar, con el porqué.
        $this->actingAs($rh)->get('/asistencia/permisos')->assertOk()->assertSee('1 permiso o periodo por autorizar')
            ->assertSee('no están confirmados hasta que RH los autoriza')->assertSee('Vacaciones');

        // RH: en realidad fue incapacidad → sus días cambian de letra y queda autorizado.
        $this->actingAs($rh)->post("/asistencia/permisos/{$vac->id}/cambiar", ['tipo_nuevo' => 'INCAPACIDAD'])->assertSessionHasErrors('motivo_cambio');
        $this->actingAs($rh)->post("/asistencia/permisos/{$vac->id}/cambiar", ['tipo_nuevo' => 'INCAPACIDAD', 'motivo_cambio' => 'Presentó incapacidad sintética'])
            ->assertSessionHas('estado');
        $this->assertSame(['autorizado', 'INCAPACIDAD'], [$vac->fresh()->estado(), $vac->fresh()->tipo->clave]);
        $this->assertSame(['2026-12-17' => 'A', '2026-12-18' => 'I', '2026-12-21' => 'I', '2026-12-23' => 'I'], $this->codigos($syn900));

        // RH lo anula y deja los días como Falta.
        $this->actingAs($rh)->post("/asistencia/permisos/{$vac->id}/rechazar", ['motivo_rechazo' => 'No presentó documento', 'como_falta' => '1'])
            ->assertSessionHas('estado', fn ($m) => str_contains($m, 'anulado') && str_contains($m, 'quedaron como Falta'));
        $this->assertSame('rechazado', $vac->fresh()->estado());
        $this->assertSame(['2026-12-17' => 'A', '2026-12-18' => 'F', '2026-12-21' => 'F', '2026-12-23' => 'F'], $this->codigos($syn900));

        foreach (['registrado' => 1, 'cambiado' => 1, 'anulado' => 1] as $accion => $n) {
            $this->assertSame($n, EventoBitacora::where('accion', "asistencia.permiso_{$accion}")->count(), $accion);
        }
    }

    public function test_el_permiso_pone_ped_no_descuenta_y_al_rechazarlo_o_cancelarlo_el_dia_regresa(): void
    {
        [$a] = $this->muestra();
        $rh = $this->usuarioCon(self::RH);
        $jefe = $this->usuarioCon(self::JEFE, [$a]);
        $syn900 = Empleado::where('numero_empleado', 'SYN-900')->firstOrFail();
        app(RegistroAsistencia::class)->guardar($syn900, '2026-12-23', ['codigo' => 'R', 'fuente' => 'area', 'departamento_id' => $a->id,
            'hora_llegada' => '09:25', 'minutos_retardo' => 25], $jefe);

        $this->actingAs($jefe)->post('/asistencia/permisos', ['tipo' => 'PERMISO', 'numero_empleado' => 'SYN-900', 'fecha_inicio' => '2026-12-23',
            'fecha_fin' => '2026-12-23', 'motivo' => 'Asunto personal sintético'])->assertSessionHas('estado');
        $permiso = Incidencia::firstOrFail();
        $this->assertSame(['2026-12-23' => 'PED'], $this->codigos($syn900));

        // El día lo explica y «Lo que falta» lo pide a RH (día con Permiso sin autorizar).
        $this->actingAs($jefe)->get("/asistencia/persona/{$syn900->id}?dia=2026-12-23")->assertOk()
            ->assertSee('no descuenta por sí solo')->assertSee('Permiso de día completo')->assertSee('Por autorizar');
        $this->actingAs($rh)->get('/asistencia?dia=2026-12-23')->assertOk()->assertSee('1 día con Permiso sin autorizar')->assertSee('Lo que falta');

        // RH lo rechaza: el día regresa a «R» con su hora y sus minutos.
        $this->actingAs($rh)->post("/asistencia/permisos/{$permiso->id}/rechazar", ['motivo_rechazo' => 'Sin aviso previo'])
            ->assertSessionHas('estado', fn ($m) => str_contains($m, 'rechazado') && str_contains($m, 'regresó a lo que tenía'));
        $dia = AsistenciaDiaria::with('codigo')->where('empleado_id', $syn900->id)->where('fecha', '2026-12-23')->firstOrFail();
        $this->assertSame(['R', '09:25', 25], [$dia->codigo->clave, substr((string) $dia->hora_llegada, 0, 5), (int) $dia->minutos_retardo]);

        // Un permiso en un día sin registro, cancelado por quien lo registró: el día vuelve a quedar vacío.
        $this->actingAs($jefe)->post('/asistencia/permisos', ['tipo' => 'PERMISO', 'numero_empleado' => 'SYN-900', 'fecha_inicio' => '2026-12-24',
            'fecha_fin' => '2026-12-24', 'motivo' => 'Otro asunto sintético'])->assertSessionHas('estado');
        $otro = Incidencia::where('fecha_inicio', '2026-12-24')->firstOrFail();
        $this->assertSame('PED', $this->codigos($syn900)['2026-12-24']);
        $this->actingAs($jefe)->delete("/asistencia/permisos/{$otro->id}")->assertSessionHas('estado');
        $this->assertArrayNotHasKey('2026-12-24', $this->codigos($syn900));
        $this->assertSoftDeleted($otro);

        // No se enciman; el jefe no registra en otra área; lo que registra RH queda autorizado de una vez.
        $this->actingAs($jefe)->post('/asistencia/permisos', ['tipo' => 'PERMISO', 'numero_empleado' => 'SYN-900', 'fecha_inicio' => '2026-12-28',
            'fecha_fin' => '2026-12-29', 'motivo' => 'Dos días sintéticos'])->assertSessionHas('estado');
        $this->actingAs($jefe)->post('/asistencia/permisos', ['tipo' => 'VACACIONES', 'numero_empleado' => 'SYN-900', 'fecha_inicio' => '2026-12-29',
            'fecha_fin' => '2026-12-30', 'motivo' => 'Se encima'])->assertSessionHas('aviso', fn ($m) => str_contains($m, 'Se encima'));
        $this->actingAs($jefe)->post('/asistencia/permisos', ['tipo' => 'PERMISO', 'numero_empleado' => 'SYN-901', 'fecha_inicio' => '2026-12-28',
            'fecha_fin' => '2026-12-28', 'motivo' => 'Otra área'])->assertSessionHas('aviso');
        $this->actingAs($rh)->post('/asistencia/permisos', ['tipo' => 'DIA_ECONOMICO', 'numero_empleado' => 'SYN-901', 'fecha_inicio' => '2027-01-04',
            'fecha_fin' => '2027-01-04', 'motivo' => 'Día económico apartado'])->assertSessionHas('estado', fn ($m) => str_contains($m, 'Quedó autorizado'));
        $this->assertSame('DE', $this->codigos(Empleado::where('numero_empleado', 'SYN-901')->firstOrFail())['2027-01-04'], 'Se aparta un día futuro.');

        // Nada descuenta solo: ningún Permiso cuenta como falta.
        $this->assertSame([false, false], CodigoAsistencia::whereIn('clave', CodigoAsistencia::PERMISOS)->orderBy('numero')->pluck('descuenta_en_nomina')->all());
    }

    public function test_el_capturista_registra_pero_no_valida_ni_cierra_y_lo_que_falta_dice_por_que(): void
    {
        [$a] = $this->muestra();
        $jefe = $this->usuarioCon(self::JEFE, [$a]);
        $capturista = $this->usuarioCon(Rol::where('clave', 'capturista_area')->firstOrFail()->permisos()->pluck('clave')->all(), [$a]);
        $syn900 = Empleado::where('numero_empleado', 'SYN-900')->firstOrFail();

        $this->actingAs($capturista)->put("/asistencia/persona/{$syn900->id}/dia", ['fecha' => '2026-12-28', 'codigo' => 'A'])->assertSessionHas('estado');
        $this->actingAs($capturista)->post('/asistencia/permisos', ['numero_empleado' => 'SYN-900', 'fecha' => '2026-12-29', 'hora_inicio' => '09:00',
            'hora_fin' => '10:00', 'motivo' => 'Permiso por horas sintético'])->assertSessionHas('estado');
        $this->assertSame('PEH', $this->codigos($syn900)['2026-12-29'], 'El permiso por horas pone «PEH».');

        // No valida ni cierra.
        $this->actingAs($capturista)->post('/asistencia/validar-dia', ['fecha' => '2026-12-28'])->assertForbidden();
        $this->actingAs($capturista)->post('/asistencia/cerrar-dia', ['fecha' => '2026-12-28', 'departamento_id' => $a->id])->assertForbidden();
        $this->actingAs($capturista)->post('/asistencia/permisos/'.Incidencia::firstOrFail()->id.'/autorizar')->assertForbidden();

        // Lo que falta, según la cuenta: el capturista espera; el jefe valida y luego cierra.
        $this->actingAs($capturista)->get('/asistencia')->assertOk()->assertSee('1 permiso tuyo espera a RH')
            ->assertSee('2 registros esperan validación')->assertSee('tu cuenta captura pero no valida');
        $this->actingAs($jefe)->get('/asistencia')->assertOk()->assertSee('2 registros por validar en el periodo')
            ->assertSee('Solo lo validado cuenta para la nómina');
        $this->actingAs($jefe)->post('/asistencia/validar-dia', ['fecha' => '2026-12-28'])->assertSessionHas('estado');
        $this->actingAs($jefe)->get('/asistencia')->assertOk()->assertSee('1 día de área listo para cerrar')
            ->assertSee('nadie lo cambia sin reabrirlo');
    }

    /** Dos áreas y dos personas sintéticas. */
    private function muestra(): array
    {
        $a = $this->area('A');
        $b = $this->area('B');
        $this->persona('SYN-900', $a);
        $this->persona('SYN-901', $b);

        return [$a, $b];
    }

    /** fecha => letra de los días registrados de una persona. */
    private function codigos(Empleado $e): array
    {
        return AsistenciaDiaria::with('codigo')->where('empleado_id', $e->id)->orderBy('fecha')->get()
            ->mapWithKeys(fn ($r) => [$r->fecha->format('Y-m-d') => $r->codigo->clave])->all();
    }
}
