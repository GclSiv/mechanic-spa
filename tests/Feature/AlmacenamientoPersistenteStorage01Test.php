<?php

namespace Tests\Feature;

use App\Console\Commands\CopiarMediaPersistente;
use App\Models\Category;
use App\Models\Client;
use App\Models\ClientPhoto;
use App\Models\Location;
use App\Models\Setting;
use App\Models\Tool;
use App\Models\ToolMedia;
use App\Models\User;
use App\Support\ArchivoPrivado;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * STORAGE-01 · Pruebas con discos simulados (Storage::fake).
 *
 * SIMULADAS: el disco "s3" es un disco local falso (Storage::fake). Estas pruebas NO acreditan conectividad
 * real con S3 ni persistencia entre despliegues; para eso existe AlmacenamientoS3RealTest (opt-in).
 */
class AlmacenamientoPersistenteStorage01Test extends TestCase
{
    use RefreshDatabase;

    /** JPEG mínimo válido (1x1). */
    private const JPEG_1X1 = '/9j/4AAQSkZJRgABAQEAYABgAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA=';

    private function jpeg(): string
    {
        return base64_decode(self::JPEG_1X1) ?: "\xFF\xD8\xFF\xD9";
    }

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::fake('public');
        Storage::fake('s3');
    }

    private function usarRemotoPrivado(): void
    {
        config()->set('archivos.privado', 's3');
    }

    public function test_por_defecto_el_disco_privado_es_local_para_herd(): void
    {
        $this->assertSame('local', ArchivoPrivado::disco());
        $this->assertTrue(ArchivoPrivado::esLocal(ArchivoPrivado::disco()));
    }

    public function test_guardar_escribe_en_el_disco_configurado(): void
    {
        $this->usarRemotoPrivado();
        $archivo = UploadedFile::fake()->createWithContent('foto.jpg', $this->jpeg());

        $ruta = ArchivoPrivado::guardar($archivo, 'clientes/1');

        Storage::disk('s3')->assertExists($ruta);
        Storage::disk('local')->assertMissing($ruta);
    }

    public function test_rutas_inseguras_no_se_resuelven(): void
    {
        foreach (['../secreto.jpg', '/etc/passwd', 'a\\b.jpg', "x\0.jpg", ''] as $ruta) {
            $this->assertNull(ArchivoPrivado::rutaSegura($ruta), "Debe rechazar: {$ruta}");
        }
        $this->assertSame('clientes/1/a.jpg', ArchivoPrivado::rutaSegura('clientes/1/a.jpg'));
    }

    public function test_respuesta_sirve_imagen_remota_sin_ruta_fisica_y_sin_cache_publica(): void
    {
        $this->usarRemotoPrivado();
        Storage::disk('s3')->put('clientes/1/a.jpg', $this->jpeg());

        $respuesta = ArchivoPrivado::respuesta('clientes/1/a.jpg', 'a.jpg');

        $this->assertInstanceOf(BinaryFileResponse::class, $respuesta);
        $this->assertSame(200, $respuesta->getStatusCode());
        $this->assertSame('image/jpeg', $respuesta->headers->get('Content-Type'));
        $this->assertStringContainsString('no-store', (string) $respuesta->headers->get('Cache-Control'));
        $this->assertStringNotContainsString('public', (string) $respuesta->headers->get('Cache-Control'));
    }

    public function test_respuesta_remota_rechaza_archivo_que_no_es_imagen(): void
    {
        $this->usarRemotoPrivado();
        Storage::disk('s3')->put('clientes/1/falso.jpg', '<svg><script>x</script></svg>');

        $this->expectException(HttpException::class);
        ArchivoPrivado::respuesta('clientes/1/falso.jpg');
    }

    public function test_respuesta_inexistente_responde_404(): void
    {
        $this->usarRemotoPrivado();

        try {
            ArchivoPrivado::respuesta('clientes/1/nada.jpg');
            $this->fail('Debió responder 404.');
        } catch (HttpException $e) {
            $this->assertSame(404, $e->getStatusCode());
        }
    }

    public function test_datoImagen_devuelve_data_uri_y_respeta_el_limite(): void
    {
        $this->usarRemotoPrivado();
        Storage::disk('s3')->put('recepciones/a.jpg', $this->jpeg());

        $dato = ArchivoPrivado::datoImagen('recepciones/a.jpg');
        $this->assertNotNull($dato);
        $this->assertStringStartsWith('data:image/jpeg;base64,', $dato);

        $this->assertNull(ArchivoPrivado::datoImagen('recepciones/a.jpg', 10));
    }

    public function test_datoImagen_rechaza_contenido_no_permitido_y_archivos_faltantes(): void
    {
        $this->usarRemotoPrivado();
        Storage::disk('s3')->put('recepciones/x.jpg', '<svg/>');

        $this->assertNull(ArchivoPrivado::datoImagen('recepciones/x.jpg'));
        $this->assertNull(ArchivoPrivado::datoImagen('recepciones/falta.jpg'));
        $this->assertNull(ArchivoPrivado::datoImagen('../fuera.jpg'));
    }

    public function test_lectura_conserva_el_legado_publico(): void
    {
        Storage::disk('public')->put('avance/9/legado.jpg', $this->jpeg());

        $this->assertSame('public', ArchivoPrivado::discoDe('avance/9/legado.jpg'));
        $this->assertNotNull(ArchivoPrivado::datoImagen('avance/9/legado.jpg'));
    }

    public function test_eliminar_borra_la_copia_del_disco_configurado_y_la_legada(): void
    {
        $this->usarRemotoPrivado();
        Storage::disk('s3')->put('notas/1/n.jpg', 'x');
        Storage::disk('public')->put('notas/1/n.jpg', 'x');

        ArchivoPrivado::eliminar('notas/1/n.jpg');

        Storage::disk('s3')->assertMissing('notas/1/n.jpg');
        Storage::disk('public')->assertMissing('notas/1/n.jpg');
    }

    public function test_logo_usa_el_disco_configurado_y_no_expone_ruta_fisica_remota(): void
    {
        config()->set('archivos.logo', 's3');
        Storage::disk('s3')->put('logos/logo.jpg', $this->jpeg());

        $setting = new Setting(['logo_path' => 'logos/logo.jpg']);

        $this->assertTrue($setting->hasLogo());
        $this->assertNull($setting->logoFilePath());
        $this->assertStringStartsWith('data:image/jpeg;base64,', (string) $setting->logoDataUri());
    }

    public function test_reemplazo_del_logotipo_escribe_el_nuevo_y_borra_el_anterior_tras_confirmar(): void
    {
        config()->set('archivos.logo', 's3');
        Storage::disk('s3')->put('logos/anterior.jpg', $this->jpeg());
        $setting = Setting::current();
        $setting->update(['logo_path' => 'logos/anterior.jpg']);

        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $response = $this->actingAs($admin)->put(route('settings.update'), $this->datosConfiguracion([
            'logo' => UploadedFile::fake()->createWithContent('nuevo.jpg', $this->jpeg()),
        ]));

        $response->assertSessionHasNoErrors();
        $nuevo = Setting::current()->logo_path;
        $this->assertNotSame('logos/anterior.jpg', $nuevo);
        Storage::disk('s3')->assertExists($nuevo);
        Storage::disk('s3')->assertMissing('logos/anterior.jpg');
    }

    public function test_evidencia_de_herramienta_con_disco_remoto_conserva_rangos(): void
    {
        config()->set('archivos.medios', 's3');
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $herramienta = Tool::create($this->datosHerramienta());
        $ruta = 'tool-media/' . $herramienta->id . '/video.mp4';
        Storage::disk('s3')->put($ruta, '0123456789abcdef');
        $medio = ToolMedia::create([
            'tool_id' => $herramienta->id, 'path' => $ruta, 'media_type' => ToolMedia::TIPO_VIDEO,
            'original_name' => 'video.mp4', 'mime_type' => 'video/mp4', 'size' => 16, 'uploaded_by' => $admin->id,
        ]);

        $respuesta = $this->actingAs($admin)
            ->withHeaders(['Range' => 'bytes=0-7'])
            ->get(route('tools.media.show', [$herramienta, $medio]));

        $respuesta->assertStatus(206);
        $this->assertSame('bytes 0-7/16', $respuesta->headers->get('Content-Range'));
    }

    public function test_simulacion_del_comando_no_escribe_nada(): void
    {
        $this->sembrarFotoLocal();

        $this->artisan('app:copiar-media-persistente', ['--destino' => 's3'])
            ->assertExitCode(CopiarMediaPersistente::SUCCESS);

        Storage::disk('s3')->assertMissing('clientes/1/a.jpg');
        Storage::disk('local')->assertExists('clientes/1/a.jpg');
    }

    public function test_ejecucion_copia_verifica_y_conserva_originales_y_es_idempotente(): void
    {
        $this->sembrarFotoLocal();

        $this->artisan('app:copiar-media-persistente', ['--destino' => 's3', '--ejecutar' => true])
            ->assertExitCode(CopiarMediaPersistente::SUCCESS);

        Storage::disk('s3')->assertExists('clientes/1/a.jpg');
        Storage::disk('local')->assertExists('clientes/1/a.jpg');
        $this->assertSame(Storage::disk('local')->get('clientes/1/a.jpg'), Storage::disk('s3')->get('clientes/1/a.jpg'));

        $this->artisan('app:copiar-media-persistente', ['--destino' => 's3', '--ejecutar' => true])
            ->expectsOutputToContain('Idénticos: 1')
            ->assertExitCode(CopiarMediaPersistente::SUCCESS);
    }

    public function test_conflicto_de_contenido_no_se_sobrescribe_y_falla(): void
    {
        $this->sembrarFotoLocal();
        Storage::disk('s3')->put('clientes/1/a.jpg', 'contenido distinto');

        $this->artisan('app:copiar-media-persistente', ['--destino' => 's3', '--ejecutar' => true])
            ->assertExitCode(CopiarMediaPersistente::FAILURE);

        $this->assertSame('contenido distinto', Storage::disk('s3')->get('clientes/1/a.jpg'));
    }

    public function test_faltantes_se_informan_sin_fallar_el_comando(): void
    {
        $cliente = Client::factory()->create();
        ClientPhoto::create(['client_id' => $cliente->id, 'path' => 'clientes/9/perdida.jpg', 'label' => 'x']);

        $this->artisan('app:copiar-media-persistente', ['--destino' => 's3', '--ejecutar' => true])
            ->expectsOutputToContain('Faltantes: 1')
            ->assertExitCode(CopiarMediaPersistente::SUCCESS);
    }

    private function sembrarFotoLocal(): void
    {
        $cliente = Client::factory()->create();
        Storage::disk('local')->put('clientes/1/a.jpg', $this->jpeg());
        ClientPhoto::create(['client_id' => $cliente->id, 'path' => 'clientes/1/a.jpg', 'label' => 'x']);
    }

    private function datosConfiguracion(array $extra = []): array
    {
        return array_merge([
            'company_name' => 'Taller Prueba',
            'address' => 'Calle 1', 'phone' => '555', 'license_number' => 'LIC-1',
            'primary_color' => '#111111', 'secondary_color' => '#222222', 'clauses' => 'x',
            'warranty_service_enabled' => false, 'warranty_service_days' => 0,
            'warranty_parts_enabled' => false, 'warranty_parts_days' => 0,
        ], $extra);
    }

    private function datosHerramienta(): array
    {
        return [
            'category_id'   => Category::where('type', Category::TYPE_TOOL)->value('id'),
            'location_id'   => Location::where('name', 'Almacén')->value('id'),
            'name'          => 'Multímetro STORAGE-01',
            'brand'         => 'Fluke',
            'model'         => '117',
            'serial_number' => 'SN-S01',
            'internal_code' => 'HER-S01',
            'purchase_date' => '2026-01-15',
            'purchase_cost' => 2500.50,
            'status'        => 'disponible',
            'condition'     => 'buena',
        ];
    }
}
