<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Recepcion;
use App\Models\Setting;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use App\Support\ArchivoPrivado;
use App\Support\FotosRecepcion;
use App\Support\ImagenPdf;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * STORAGE-01-R3 · PDF, compensación e integridad.
 *
 * SIMULADAS: los discos son Storage::fake. La prueba real contra S3 está en AlmacenamientoS3RealTest.
 */
class AlmacenamientoPdfYCompensacionR3Test extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::fake('public');
        Storage::fake('s3');
    }

    /** JPEG de ruido de tamaño controlado: se ajusta la calidad hasta quedar entre $min y $max bytes. */
    private function jpegDeTamano(int $ancho, int $alto, int $min, int $max): string
    {
        $img = imagecreatetruecolor($ancho, $alto);
        for ($x = 0; $x < $ancho; $x++) {
            for ($y = 0; $y < $alto; $y++) {
                imagesetpixel($img, $x, $y, random_int(0, 0xFFFFFF));
            }
        }

        $bytes = '';
        foreach ([95, 90, 85, 80, 75, 70, 60] as $calidad) {
            ob_start();
            imagejpeg($img, null, $calidad);
            $bytes = (string) ob_get_clean();
            if (strlen($bytes) >= $min && strlen($bytes) <= $max) {
                break;
            }
        }
        unset($img);

        return $bytes;
    }

    private function jpegPequeno(): string
    {
        $img = imagecreatetruecolor(120, 90);
        ob_start();
        imagejpeg($img, null, 80);
        $bytes = (string) ob_get_clean();
        unset($img);

        return $bytes;
    }

    public function test_imagen_valida_de_mas_de_2mb_se_representa_sin_modificar_el_original(): void
    {
        $original = $this->jpegDeTamano(1800, 1400, 2 * 1024 * 1024 + 1, 5 * 1024 * 1024);
        $this->assertGreaterThan(2 * 1024 * 1024, strlen($original), 'El fixture debe superar 2 MB.');
        $this->assertLessThanOrEqual(5 * 1024 * 1024, strlen($original), 'El fixture debe quedar dentro de 5 MB.');

        config()->set('archivos.privado', 's3');
        Storage::disk('s3')->put('recepciones/grande.jpg', $original);
        $hashAntes = hash('sha256', Storage::disk('s3')->get('recepciones/grande.jpg'));

        $resultado = ImagenPdf::preparar(['recepciones/grande.jpg']);

        $this->assertSame(ImagenPdf::OK, $resultado['recepciones/grande.jpg']['estado']);
        $dato = $resultado['recepciones/grande.jpg']['dato'];
        $this->assertStringStartsWith('data:image/jpeg;base64,', $dato);

        $medidas = getimagesizefromstring(base64_decode(substr($dato, strlen('data:image/jpeg;base64,'))));
        $this->assertLessThanOrEqual(ImagenPdf::LADO_SALIDA, max($medidas[0], $medidas[1]));
        $this->assertEqualsWithDelta(1800 / 1400, $medidas[0] / $medidas[1], 0.02, 'Debe conservar la proporción.');

        $this->assertSame($hashAntes, hash('sha256', Storage::disk('s3')->get('recepciones/grande.jpg')), 'El original no cambia.');
    }

    public function test_pdf_con_varias_imagenes_representa_todas_las_validas_con_dompdf(): void
    {
        config()->set('archivos.privado', 's3');
        Storage::disk('s3')->put('recepciones/r3-1.jpg', $this->jpegPequeno());
        Storage::disk('s3')->put('recepciones/r3-2.jpg', $this->jpegDeTamano(1800, 1400, 2 * 1024 * 1024 + 1, 5 * 1024 * 1024));
        Storage::disk('s3')->put('recepciones/r3-3.jpg', $this->jpegPequeno());

        $cliente = Client::factory()->create(['first_name' => 'Ana', 'last_name' => 'Pérez']);
        $vehiculo = Vehicle::factory()->create(['client_id' => $cliente->id]);
        $recepcion = Recepcion::factory()->create([
            'client_id' => $cliente->id,
            'vehicle_id' => $vehiculo->id,
            'photos' => ['recepciones/r3-1.jpg', 'recepciones/r3-2.jpg', 'recepciones/r3-3.jpg'],
        ]);

        $fotos = FotosRecepcion::paraPdf($recepcion->fresh());
        $this->assertSame(['ruta', 'posterior'], array_keys($fotos[0]), 'El contrato del PDF no cambia.');

        $imagenes = FotosRecepcion::imagenes($fotos);
        $this->assertCount(3, $imagenes);
        foreach ($fotos as $foto) {
            $this->assertSame(ImagenPdf::OK, $imagenes[$foto['ruta']]['estado'], $foto['ruta']);
        }

        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $respuesta = $this->actingAs($admin)->get(route('recepcion.pdf', $recepcion));

        $respuesta->assertOk();
        $this->assertStringStartsWith('application/pdf', (string) $respuesta->headers->get('Content-Type'));
    }

    public function test_presupuesto_acumulado_omite_lo_que_excede_sin_error(): void
    {
        config()->set('archivos.privado', 's3');
        Storage::disk('s3')->put('recepciones/a.jpg', $this->jpegDeTamano(700, 600, 100 * 1024, 2 * 1024 * 1024));
        Storage::disk('s3')->put('recepciones/b.jpg', $this->jpegDeTamano(700, 600, 100 * 1024, 2 * 1024 * 1024));

        $primera = ImagenPdf::preparar(['recepciones/a.jpg']);
        config()->set('archivos.pdf_acumulado_max', strlen($primera['recepciones/a.jpg']['dato']) + 10);

        $resultado = ImagenPdf::preparar(['recepciones/a.jpg', 'recepciones/b.jpg']);

        $this->assertSame(ImagenPdf::OK, $resultado['recepciones/a.jpg']['estado']);
        $this->assertSame(ImagenPdf::LIMITE, $resultado['recepciones/b.jpg']['estado']);
    }

    public function test_faltante_invalido_y_error_de_almacenamiento_son_estados_distintos(): void
    {
        config()->set('archivos.privado', 's3');
        Storage::disk('s3')->put('recepciones/svg.jpg', '<svg><script>x</script></svg>');

        $this->assertSame(ImagenPdf::FALTANTE, ImagenPdf::preparar(['recepciones/no-existe.jpg'])['recepciones/no-existe.jpg']['estado']);
        $this->assertSame(ImagenPdf::INVALIDA, ImagenPdf::preparar(['recepciones/svg.jpg'])['recepciones/svg.jpg']['estado']);

        Storage::set('s3', new class {
            public function exists(string $ruta): bool
            {
                throw new \RuntimeException('conectividad simulada');
            }
        });

        $this->assertSame(ImagenPdf::ERROR, ImagenPdf::preparar(['recepciones/x.jpg'])['recepciones/x.jpg']['estado']);
    }

    public function test_respuesta_no_oculta_un_error_de_almacenamiento_como_404(): void
    {
        config()->set('archivos.privado', 's3');
        Storage::set('s3', new class {
            public function exists(string $ruta): bool
            {
                throw new \RuntimeException('conectividad simulada');
            }
        });

        try {
            ArchivoPrivado::respuesta('clientes/1/a.jpg');
            $this->fail('Debió lanzar error de almacenamiento.');
        } catch (HttpException $e) {
            $this->fail('Un error de conectividad no debe responder 404.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Error de almacenamiento', $e->getMessage());
        }
    }

    public function test_orden_de_resolucion_privado_historico_legado_sin_colisiones(): void
    {
        config()->set('archivos.privado', 's3');
        Storage::disk('s3')->put('avance/7/x.jpg', 'remoto');
        Storage::disk('local')->put('avance/7/x.jpg', 'historico');
        Storage::disk('public')->put('avance/7/x.jpg', 'legado');

        $this->assertSame('s3', ArchivoPrivado::discoDe('avance/7/x.jpg'));
        Storage::disk('s3')->delete('avance/7/x.jpg');
        $this->assertSame('local', ArchivoPrivado::discoDe('avance/7/x.jpg'));
        Storage::disk('local')->delete('avance/7/x.jpg');
        $this->assertSame('public', ArchivoPrivado::discoDe('avance/7/x.jpg'));
    }

    public function test_compensacion_solo_borra_del_disco_donde_se_escribio(): void
    {
        config()->set('archivos.privado', 's3');
        Storage::disk("s3")->put("recepciones/n.jpg", "nuevo");
        Storage::disk('public')->put('recepciones/n.jpg', 'historico');

        $this->assertTrue(ArchivoPrivado::eliminarEnDisco('recepciones/n.jpg'));

        Storage::disk('s3')->assertMissing('recepciones/n.jpg');
        Storage::disk('public')->assertExists('recepciones/n.jpg');
    }

    public function test_eliminar_no_se_interpreta_como_exitoso_si_el_proveedor_no_confirma(): void
    {
        config()->set('archivos.privado', 's3');
        Storage::set('s3', new class {
            public function exists(string $ruta): bool
            {
                return true;
            }

            public function delete(string $ruta): bool
            {
                return false;
            }
        });

        $this->expectException(\RuntimeException::class);
        ArchivoPrivado::eliminar('notas/1/n.jpg');
    }

    public function test_eliminarEnDisco_informa_fallo_sin_ocultar_el_error_original(): void
    {
        config()->set('archivos.privado', 's3');
        Storage::set('s3', new class {
            public function exists(string $ruta): bool
            {
                return true;
            }

            public function delete(string $ruta): bool
            {
                throw new \RuntimeException('proveedor caído');
            }
        });

        $this->assertFalse(ArchivoPrivado::eliminarEnDisco('recepciones/n.jpg'));
    }

    public function test_pdf_recepcion_incorpora_las_imagenes_en_el_html_renderizado(): void
    {
        config()->set('archivos.privado', 's3');
        Storage::disk('s3')->put('recepciones/r5-1.jpg', $this->jpegPequeno());
        Storage::disk('s3')->put('recepciones/r5-2.jpg', $this->jpegPequeno());
        Storage::disk('s3')->put('recepciones/r5-3.jpg', $this->jpegPequeno());

        $cliente = Client::factory()->create(['first_name' => 'Ana', 'last_name' => 'Pérez']);
        $vehiculo = Vehicle::factory()->create(['client_id' => $cliente->id]);
        $recepcion = Recepcion::factory()->create([
            'client_id' => $cliente->id,
            'vehicle_id' => $vehiculo->id,
            'photos' => ['recepciones/r5-1.jpg', 'recepciones/r5-2.jpg', 'recepciones/r5-3.jpg'],
        ]);
        $recepcion->load(['client', 'vehicle.brand', 'vehicle.vehicleModel', 'items']);

        $html = view('pdf.recepcion', [
            'recepcion' => $recepcion,
            'settings' => Setting::current(),
            'testigos' => collect(),
        ])->render();

        $this->assertGreaterThanOrEqual(3, substr_count($html, 'data:image/jpeg;base64,'));
        foreach ([ImagenPdf::FALTANTE, ImagenPdf::INVALIDA, ImagenPdf::ERROR, ImagenPdf::MEMORIA, ImagenPdf::LIMITE] as $estado) {
            $this->assertStringNotContainsString(ImagenPdf::etiqueta($estado), $html, $estado);
        }
    }
}
