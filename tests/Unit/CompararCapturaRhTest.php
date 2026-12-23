<?php

namespace Tests\Unit;

use App\Domains\Personal\Services\CargaCapturasRh;
use PHPUnit\Framework\TestCase;

/** ¿Qué hacer con una captura del Excel de RH si ese día ya tiene registro? (2026-12-22). Sin base de datos. */
class CompararCapturaRhTest extends TestCase
{
    private const FILA = ['_empleado' => 7, '_fuente' => 'rh', 'fecha' => '2026-12-01', 'codigo' => 'R', 'hora_llegada' => '09:20'];

    /** La huella que ImportadorAsistencia guarda en clave_origen: fuente|persona|fecha|código (con las horas si el Excel cambió solo la hora). */
    private function huella(string $extra = '', string $codigo = 'R'): string
    {
        return hash('sha256', "rh|7|2026-12-01|{$codigo}{$extra}");
    }

    private function registro(array $datos = []): object
    {
        return (object) ($datos + ['codigo' => 'R', 'fuente' => 'rh', 'clave_origen' => null, 'hora_llegada' => '09:20:00', 'hora_salida' => null,
            'observaciones' => null, 'con_origen' => false, 'origen_llegada' => null, 'origen_salida' => null, 'origen_observaciones' => null]);
    }

    private function cargado(array $datos = []): object
    {
        return $this->registro($datos + ['clave_origen' => $this->huella(), 'con_origen' => true, 'origen_llegada' => '09:20']);
    }

    public function test_un_dia_sin_registro_es_nuevo_y_uno_ya_cargado_no_se_repite(): void
    {
        $this->assertSame('nueva', CargaCapturasRh::comparar(self::FILA, null));
        $this->assertSame('igual', CargaCapturasRh::comparar(self::FILA, $this->cargado()));
        $this->assertSame('igual', CargaCapturasRh::comparar(self::FILA, $this->registro()), 'Capturado en pantalla con lo mismo.');
        $this->assertSame('igual', CargaCapturasRh::comparar(self::FILA, $this->registro(['hora_salida' => '16:00:00'])), 'El Excel no trae la salida: no la borra.');
    }

    public function test_si_el_excel_cambio_se_carga(): void
    {
        $this->assertSame('cambia', CargaCapturasRh::comparar(['hora_llegada' => '09:40'] + self::FILA, $this->cargado()));
        $this->assertSame('cambia', CargaCapturasRh::comparar(['codigo' => 'A', 'hora_llegada' => null] + self::FILA, $this->cargado()));
        $this->assertSame('cambia', CargaCapturasRh::comparar(self::FILA + ['hora_salida' => '16:00'], $this->cargado()));

        // El cambio de hora ya cargado (huella con horas) no se vuelve a cargar.
        $this->assertSame('igual', CargaCapturasRh::comparar(['hora_llegada' => '09:40'] + self::FILA,
            $this->registro(['clave_origen' => $this->huella('|09:40||'), 'con_origen' => true, 'hora_llegada' => '09:40:00', 'origen_llegada' => '09:40'])));
    }

    public function test_lo_que_alguien_corrigio_en_el_sistema_se_respeta(): void
    {
        // Una corrección a mano conserva clave_origen y borra datos_origen.
        $aMano = ['clave_origen' => $this->huella()];
        $this->assertSame('corregida_aqui', CargaCapturasRh::comparar(self::FILA, $this->registro($aMano + ['codigo' => 'J'])));
        $this->assertSame('corregida_aqui', CargaCapturasRh::comparar(self::FILA, $this->registro($aMano + ['hora_llegada' => '09:05:00'])));
    }

    public function test_rh_gana_sobre_el_area_y_un_choque_se_registra_una_sola_vez(): void
    {
        $this->assertSame('cambia', CargaCapturasRh::comparar(self::FILA, $this->registro(['fuente' => 'area'])), 'RH toma el día aunque diga lo mismo.');
        $delArea = ['_fuente' => 'area'] + self::FILA;
        $this->assertSame('choque', CargaCapturasRh::comparar($delArea, $this->registro()));
        $this->assertSame('igual', CargaCapturasRh::comparar($delArea, $this->registro(), yaChoco: true));
    }
}
