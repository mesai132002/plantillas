<?php
namespace Tests\Feature;

use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/**
 * Portada / Tablero (2026-12-07). No tocan la base: la portada usa datos de muestra (PLANTILLAS_TABLERO_DATOS_REALES=false en phpunit.xml).
 */
class TableroTest extends TestCase
{
    public function test_la_portada_abre_con_el_diseno_y_los_datos_de_muestra(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertSee('Centro de control institucional')
            ->assertSee('Plantilla registrada')
            ->assertSee('Movimientos recientes')
            ->assertSee('SYN-0018')
            ->assertSee('Datos de muestra')
            ->assertSee('css/tablero-ui.css', false);
    }

    public function test_los_modulos_sin_pantalla_avisan_en_vez_de_llevar_a_una_pagina_que_no_existe(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertSee('data-aviso="Nómina · módulo en preparación"', false)
            ->assertSee('aria-current="page"', false);
    }

    public function test_en_el_servidor_la_pagina_solo_dice_plantillas(): void
    {
        // Simula el servidor: la marca de .env.servidor.example y una dirección que no es la de la laptop. Sin forceRootUrl los
        // enlaces salen con el APP_URL del .env de la laptop (la dirección .test de Herd) y la prueba falla aunque la página esté bien.
        // (Solo el host: con la subcarpeta /dev_imendoza/plantillas la petición de prueba no encontraría la ruta «/».)
        config(['plantillas.marca' => 'Plantillas', 'plantillas.nombre' => 'Plantillas de personal', 'app.name' => 'Plantillas',
            'app.url' => 'http://192.168.5.197']);
        URL::forceRootUrl('http://192.168.5.197');

        $html = $this->get('/')->assertOk()->assertSee('Plantillas')->getContent();

        // El nombre interno va escrito al revés (2026-12-08): así tampoco aparece tal cual en el repositorio que llega al servidor.
        $interno = strrev('gnis');
        $this->assertDoesNotMatchRegularExpression('/\b'.$interno.'\b/i', $html, 'El nombre interno no debe salir en el HTML del servidor.');
        $this->assertSame('Plantillas', $this->getJson('/estado')->assertOk()->json('application'));
    }
}
