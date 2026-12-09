<?php

namespace Tests\Feature;

use App\Actions\Recepciones\AgregarFotosRecepcionAction;
use App\Models\Client;
use App\Models\Gender;
use App\Models\Mechanic;
use App\Models\MechanicType;
use App\Models\Part;
use App\Models\Payment;
use App\Models\Recepcion;
use App\Models\RecepcionEvidencia;
use App\Models\RepairOrder;
use App\Models\RepairOrderStatus;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Vehicle;
use App\Support\FotosRecepcion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * REC-FOTO-01 y R1: incorporación posterior de fotografías de recepción, por rutas HTTP reales.
 * Disco 'local' simulado: ningún archivo real se escribe fuera de la prueba.
 * Los archivos de imagen se generan con GD (contenido real), no con UploadedFile::fake(), cuyo MIME
 * es declarado por nombre y no representa el contenido.
 */
class RecepcionEvidenciasFoto01Test extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    protected function tearDown(): void
    {
        RecepcionEvidencia::flushEventListeners();
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    /** @return array{0: User, 1: Mechanic} */
    private function mecanico(string $nombre): array
    {
        $usuario = User::factory()->create(['role' => User::ROLE_MECHANIC]);
        $mecanico = Mechanic::create([
            'name' => $nombre,
            'user_id' => $usuario->id,
            'gender_id' => Gender::query()->firstOrCreate(['name' => 'Masculino'])->id,
            'mechanic_type_id' => MechanicType::query()->firstOrCreate(['name' => 'General'])->id,
            'is_active' => true,
        ]);

        return [$usuario, $mecanico];
    }

    /** Recepción con fotos originales opcionales (rutas en el disco simulado). */
    private function recepcion(?array $fotos = null): Recepcion
    {
        $cliente = Client::factory()->create(['phone' => '5551234567', 'first_name' => 'Ana', 'last_name' => 'Pérez']);
        $vehiculo = Vehicle::factory()->create(['client_id' => $cliente->id]);

        return Recepcion::factory()->create([
            'client_id' => $cliente->id,
            'vehicle_id' => $vehiculo->id,
            'symptoms' => 'Ruido al frenar',
            'fuel_level' => '1/2',
            'photos' => $fotos,
        ]);
    }

    /** Foto histórica: contenido de imagen real en el disco y ruta en recepcions.photos, sin fila de trazabilidad. */
    private function fotoHistorica(string $ruta): string
    {
        Storage::disk('local')->put($ruta, file_get_contents($this->imagenTemporal('jpg')));

        return $ruta;
    }

    /** Estado con el nombre y slug reales; reutiliza el existente (patrón firstOrCreate de ClosedOrderGuardTest). */
    private function estado(string $slug): RepairOrderStatus
    {
        return RepairOrderStatus::firstOrCreate(
            ['slug' => $slug],
            ['name' => $slug, 'color_class' => 'bg-gray-500'],
        );
    }

    private function orden(Recepcion $recepcion, string $slug, ?Mechanic $mecanico = null): RepairOrder
    {
        return RepairOrder::factory()->create([
            'client_id' => $recepcion->client_id,
            'vehicle_id' => $recepcion->vehicle_id,
            'recepcion_id' => $recepcion->id,
            'status_id' => $this->estado($slug)->id,
            'mechanic_id' => $mecanico?->id,
            'tax_rate' => 16.0,
        ]);
    }

    /** Archivo temporal con contenido real de imagen generado por GD. */
    private function imagenTemporal(string $formato): string
    {
        $ruta = tempnam(sys_get_temp_dir(), 'foto01');
        $lienzo = imagecreatetruecolor(120, 120);
        match ($formato) {
            'png' => imagepng($lienzo, $ruta),
            'webp' => imagewebp($lienzo, $ruta),
            default => imagejpeg($lienzo, $ruta),
        };

        return $ruta;
    }

    private function imagen(string $nombre = 'frente.jpg'): UploadedFile
    {
        $formato = strtolower(pathinfo($nombre, PATHINFO_EXTENSION));
        $formato = $formato === 'jpeg' ? 'jpg' : $formato;

        return new UploadedFile($this->imagenTemporal($formato), $nombre, null, null, true);
    }

    /** Archivo con contenido arbitrario y nombre elegido; el contenido manda, no el nombre. */
    private function archivoConContenido(string $nombre, string $contenido): UploadedFile
    {
        $ruta = tempnam(sys_get_temp_dir(), 'contenido01');
        file_put_contents($ruta, $contenido);

        return new UploadedFile($ruta, $nombre, null, null, true);
    }

    private function subir(Recepcion $recepcion, array $archivos, ?User $quien = null)
    {
        return $this->actingAs($quien ?? $this->admin())
            ->post(route('recepcion.fotos.store', $recepcion), ['photos' => $archivos]);
    }

    private function fotosEnDisco(): array
    {
        return Storage::disk('local')->allFiles('recepciones');
    }

    // 1. Recepción sin fotos
    public function test_agrega_fotos_a_una_recepcion_sin_imagenes(): void
    {
        $recepcion = $this->recepcion(null);

        $this->subir($recepcion, [$this->imagen('a.jpg')])->assertSessionHasNoErrors();

        $recepcion->refresh();
        $this->assertCount(1, $recepcion->photos);
        Storage::disk('local')->assertExists($recepcion->photos[0]);
    }

    // 2. Recepción con fotos existentes: se conservan
    public function test_agrega_fotos_conservando_las_existentes_sin_reordenarlas(): void
    {
        $historica = $this->fotoHistorica('recepciones/historica-1.jpg');
        $recepcion = $this->recepcion([$historica]);

        $this->subir($recepcion, [$this->imagen('b.jpg')])->assertSessionHasNoErrors();

        $photos = $recepcion->fresh()->photos;
        $this->assertCount(2, $photos);
        $this->assertSame($historica, $photos[0]);
        Storage::disk('local')->assertExists($historica);
    }

    // 3. Carga múltiple válida
    public function test_carga_multiple_valida_anexa_todas_las_fotos_en_orden(): void
    {
        $recepcion = $this->recepcion(null);

        $this->subir($recepcion, [$this->imagen('1.jpg'), $this->imagen('2.png'), $this->imagen('3.jpg')])
            ->assertSessionHasNoErrors();

        $this->assertCount(3, $recepcion->fresh()->photos);
        $this->assertCount(3, RecepcionEvidencia::where('recepcion_id', $recepcion->id)->get());
    }

    // 4. Persistencia tras recargar
    public function test_las_fotos_persisten_y_se_muestran_tras_recargar_el_formulario(): void
    {
        $recepcion = $this->recepcion(null);
        $this->subir($recepcion, [$this->imagen('p.jpg')])->assertSessionHasNoErrors();

        $this->actingAs($this->admin())
            ->get(route('recepcion.edit', $recepcion))
            ->assertInertia(fn ($pagina) => $pagina
                ->component('Recepciones/Edit')
                ->has('fotos', 1)
                ->where('fotos.0.indice', 0)
                ->where('fotosBloqueadas', false));

        $this->actingAs($this->admin())
            ->get(route('recepcion.foto', [$recepcion, 0]))
            ->assertOk();
    }

    // 5. Autor y fecha de incorporación
    public function test_registra_autor_y_fecha_de_incorporacion_distinta_de_captura(): void
    {
        $admin = $this->admin();
        $recepcion = $this->recepcion(null);
        $antes = now()->subSecond();

        $this->subir($recepcion, [$this->imagen('autor.jpg')], $admin)->assertSessionHasNoErrors();

        $fila = RecepcionEvidencia::where('recepcion_id', $recepcion->id)->firstOrFail();
        $this->assertSame($admin->id, (int) $fila->user_id);
        $this->assertNotNull($fila->incorporated_at);
        $this->assertTrue($fila->incorporated_at->gte($antes));
        $this->assertSame($recepcion->fresh()->photos[0], $fila->path);
    }

    // 6. Compatibilidad con fotos históricas sin metadatos
    public function test_fotos_historicas_sin_metadatos_siguen_consultables_y_sin_autor_inventado(): void
    {
        $historica = $this->fotoHistorica('recepciones/vieja.jpg');
        $recepcion = $this->recepcion([$historica]);

        $this->actingAs($this->admin())
            ->get(route('recepcion.edit', $recepcion))
            ->assertInertia(fn ($pagina) => $pagina->where('fotos.0.incorporacion', null));

        $this->actingAs($this->admin())->get(route('recepcion.foto', [$recepcion, 0]))->assertOk();
        $this->assertSame(0, RecepcionEvidencia::where('recepcion_id', $recepcion->id)->count());

        $marcas = FotosRecepcion::paraPdf($recepcion->fresh());
        $this->assertNull($marcas[0]['posterior']);
    }

    // 7. Recepción con orden activa
    public function test_agrega_fotos_con_orden_activa_sin_tocar_la_orden_ni_los_datos_de_ingreso(): void
    {
        [, $mec] = $this->mecanico('Ruiz');
        $recepcion = $this->recepcion(null);
        $orden = $this->orden($recepcion, 'en-reparacion', $mec);
        $estadoAntes = $orden->status_id;

        $this->subir($recepcion, [$this->imagen('orden.jpg')])->assertSessionHasNoErrors();

        $orden->refresh();
        $this->assertSame($mec->id, (int) $orden->mechanic_id);
        $this->assertSame($estadoAntes, $orden->status_id);
        $recepcion->refresh();
        $this->assertSame('Ruido al frenar', $recepcion->symptoms);
        $this->assertSame('1/2', $recepcion->fuel_level);
    }

    // 8. Orden cerrada: restricción existente se respeta
    public function test_orden_cerrada_no_admite_fotos_nuevas_y_no_guarda_archivos(): void
    {
        $historica = $this->fotoHistorica('recepciones/cerrada.jpg');
        $recepcion = $this->recepcion([$historica]);
        $this->orden($recepcion, 'entregado');

        $this->subir($recepcion, [$this->imagen('nueva.jpg')])->assertSessionHasErrors('photos');

        $this->assertSame([$historica], $recepcion->fresh()->photos);
        $this->assertSame(0, RecepcionEvidencia::where('recepcion_id', $recepcion->id)->count());
        $this->assertSame(['recepciones/cerrada.jpg'], $this->fotosEnDisco());
    }

    // 9. Ejecutable con extensión de imagen
    public function test_rechaza_ejecutables_disfrazados_de_imagen(): void
    {
        $recepcion = $this->recepcion(null);

        $this->subir($recepcion, [$this->archivoConContenido('virus.php', '<?php system($_GET["c"]);')])
            ->assertSessionHasErrors('photos.0');
        $this->subir($recepcion, [$this->archivoConContenido('script.jpg', "MZ\x90\x00\x03\x00\x00\x00")])
            ->assertSessionHasErrors('photos.0');

        $this->assertNull($recepcion->fresh()->photos);
        $this->assertSame([], $this->fotosEnDisco());
    }

    // 10. SVG activo, con o sin extensión de imagen
    public function test_rechaza_svg_activos_aunque_tengan_extension_de_imagen(): void
    {
        $recepcion = $this->recepcion(null);
        $svg = '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>';

        $this->subir($recepcion, [$this->archivoConContenido('activo.svg', $svg)])->assertSessionHasErrors('photos.0');
        $this->subir($recepcion, [$this->archivoConContenido('activo.png', $svg)])->assertSessionHasErrors('photos.0');

        $this->assertNull($recepcion->fresh()->photos);
    }

    // 11. Contenido no válido con extensión de imagen
    public function test_rechaza_contenido_invalido_con_extension_de_imagen(): void
    {
        $recepcion = $this->recepcion(null);

        $this->subir($recepcion, [$this->archivoConContenido('falsa.jpg', 'esto no es una imagen')])
            ->assertSessionHasErrors('photos.0');
        $this->assertNull($recepcion->fresh()->photos);
    }

    // 11b. Imagen real con extensión incompatible
    public function test_rechaza_imagen_real_cuya_extension_no_corresponde_al_formato(): void
    {
        $recepcion = $this->recepcion(null);
        $png = file_get_contents($this->imagenTemporal('png'));

        $this->subir($recepcion, [$this->archivoConContenido('disfrazada.jpg', $png)])
            ->assertSessionHasErrors('photos.0');
        $this->assertNull($recepcion->fresh()->photos);
    }

    // 12. Archivo que excede el límite por archivo
    public function test_rechaza_archivos_que_exceden_el_tamano_maximo(): void
    {
        $recepcion = $this->recepcion(null);
        $grande = $this->archivoConContenido('grande.jpg', file_get_contents($this->imagenTemporal('jpg')).str_repeat('0', 6 * 1024 * 1024));

        $this->subir($recepcion, [$grande])->assertSessionHasErrors('photos.0');
        $this->assertNull($recepcion->fresh()->photos);
    }

    // 12b. Cantidad máxima por solicitud
    public function test_rechaza_mas_de_diez_archivos_por_solicitud(): void
    {
        $recepcion = $this->recepcion(null);
        $archivos = [];
        for ($i = 0; $i < 11; $i++) {
            $archivos[] = $this->imagen("m{$i}.jpg");
        }

        $this->subir($recepcion, $archivos)->assertSessionHasErrors('photos');
        $this->assertNull($recepcion->fresh()->photos);
    }

    // 13. Usuario sin permiso administrativo
    public function test_mecanico_asignado_no_puede_incorporar_fotos(): void
    {
        [$usuario, $mec] = $this->mecanico('Asignado');
        $recepcion = $this->recepcion(null);
        $this->orden($recepcion, 'en-reparacion', $mec);

        $this->subir($recepcion, [$this->imagen('mec.jpg')], $usuario)->assertForbidden();
        $this->assertNull($recepcion->fresh()->photos);
    }

    // 14. Acceso directo a archivos privados
    public function test_acceso_directo_a_foto_privada_exige_autenticacion_y_asignacion(): void
    {
        $recepcion = $this->recepcion([$this->fotoHistorica('recepciones/privada.jpg')]);

        $this->get(route('recepcion.foto', [$recepcion, 0]))->assertRedirect();

        [$ajeno] = $this->mecanico('Ajeno');
        $this->actingAs($ajeno)->get(route('recepcion.foto', [$recepcion, 0]))->assertForbidden();
    }

    // 15. Lote con un archivo inválido: nada se guarda ni se pierde
    public function test_lote_con_archivo_invalido_no_guarda_nada_y_conserva_las_existentes(): void
    {
        $historica = $this->fotoHistorica('recepciones/intacta.jpg');
        $recepcion = $this->recepcion([$historica]);

        $this->subir($recepcion, [$this->imagen('ok.jpg'), $this->archivoConContenido('malo.php', '<?php echo 1;')])
            ->assertSessionHasErrors('photos.1');

        $this->assertSame([$historica], $recepcion->fresh()->photos);
        $this->assertSame(['recepciones/intacta.jpg'], $this->fotosEnDisco());
        $this->assertSame(0, RecepcionEvidencia::where('recepcion_id', $recepcion->id)->count());
    }

    // 15b. Fallo de almacenamiento después de guardar una foto nueva
    public function test_fallo_de_almacenamiento_tras_guardar_una_foto_conserva_originales_y_limpia_la_nueva(): void
    {
        $historica = $this->fotoHistorica('recepciones/original-almacen.jpg');
        $recepcion = $this->recepcion([$historica]);
        $this->discoQueFallaEnEscritura(2);

        $this->subir($recepcion, [$this->imagen('x1.jpg'), $this->imagen('x2.jpg')])
            ->assertSessionHasErrors('photos');

        $this->assertSame([$historica], $recepcion->fresh()->photos);
        $this->assertSame(['recepciones/original-almacen.jpg'], $this->fotosEnDisco());
        $this->assertSame(0, RecepcionEvidencia::where('recepcion_id', $recepcion->id)->count());
    }

    // 15c. Fallo de persistencia después de guardar archivos nuevos
    public function test_fallo_de_persistencia_limpia_archivos_nuevos_y_no_deja_metadatos_parciales(): void
    {
        $historica = $this->fotoHistorica('recepciones/original-bd.jpg');
        $recepcion = $this->recepcion([$historica]);
        RecepcionEvidencia::creating(function () {
            throw new \RuntimeException('Fallo simulado de persistencia');
        });

        $this->withoutExceptionHandling();
        try {
            app(AgregarFotosRecepcionAction::class)->execute($recepcion, [$this->imagen('nueva-bd.jpg')], $this->admin());
            $this->fail('Se esperaba el fallo de persistencia.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Fallo simulado de persistencia', $e->getMessage());
        }

        $this->assertSame([$historica], $recepcion->fresh()->photos);
        $this->assertSame(['recepciones/original-bd.jpg'], $this->fotosEnDisco());
        $this->assertSame(0, RecepcionEvidencia::where('recepcion_id', $recepcion->id)->count());
    }

    // 16. Sin referencias a archivos inexistentes
    public function test_toda_ruta_persistida_tiene_archivo_existente(): void
    {
        $recepcion = $this->recepcion(null);
        $this->subir($recepcion, [$this->imagen('x.jpg'), $this->imagen('y.png')])->assertSessionHasNoErrors();

        foreach ($recepcion->fresh()->photos as $ruta) {
            Storage::disk('local')->assertExists($ruta);
        }
    }

    // 17. Datos originales de la recepción
    public function test_conserva_datos_originales_de_la_recepcion_y_del_cliente(): void
    {
        $recepcion = $this->recepcion(null);
        $clienteAntes = $recepcion->client->only(['first_name', 'last_name', 'phone']);
        $vehiculoAntes = $recepcion->vehicle->only(['plate', 'vin']);

        $this->subir($recepcion, [$this->imagen('datos.jpg')])->assertSessionHasNoErrors();

        $recepcion->refresh();
        $this->assertSame('Ruido al frenar', $recepcion->symptoms);
        $this->assertSame('1/2', $recepcion->fuel_level);
        $this->assertSame($clienteAntes, $recepcion->client->fresh()->only(['first_name', 'last_name', 'phone']));
        $this->assertSame($vehiculoAntes, $recepcion->vehicle->fresh()->only(['plate', 'vin']));
    }

    // 18. Mecánico seleccionado y asignado se conservan
    public function test_conserva_el_mecanico_seleccionado_y_el_asignado_a_la_orden(): void
    {
        [, $mec] = $this->mecanico('Conservado');
        $recepcion = $this->recepcion(null);
        $recepcion->update(['mechanic_id' => $mec->id]);
        $orden = $this->orden($recepcion, 'en-reparacion', $mec);

        $this->subir($recepcion, [$this->imagen('mec2.jpg')])->assertSessionHasNoErrors();

        $this->assertSame($mec->id, (int) $recepcion->fresh()->mechanic_id);
        $this->assertSame($mec->id, (int) $orden->fresh()->mechanic_id);
    }

    // 19. Sin movimientos financieros ni de inventario
    public function test_no_genera_pagos_ni_movimientos_de_inventario(): void
    {
        $recepcion = $this->recepcion(null);
        $pagos = Payment::count();
        $stock = Part::sum('stock');
        $movimientos = StockMovement::count();

        $this->subir($recepcion, [$this->imagen('fin.jpg')])->assertSessionHasNoErrors();

        $this->assertSame($pagos, Payment::count());
        $this->assertSame($stock, Part::sum('stock'));
        $this->assertSame($movimientos, StockMovement::count());
    }

    // 20. Carga inválida no modifica JSON, metadatos ni almacenamiento
    public function test_carga_invalida_no_modifica_json_metadatos_ni_almacenamiento(): void
    {
        $historica = $this->fotoHistorica('recepciones/estable.jpg');
        $recepcion = $this->recepcion([$historica]);
        $archivosAntes = $this->fotosEnDisco();

        $this->subir($recepcion, [$this->archivoConContenido('x.svg', '<svg/>')])->assertSessionHasErrors('photos.0');

        $this->assertSame([$historica], $recepcion->fresh()->photos);
        $this->assertSame($archivosAntes, $this->fotosEnDisco());
        $this->assertSame(0, RecepcionEvidencia::count());
    }

    // 21. Fecha de incorporación: UTC en BD, zona de negocio en pantalla y PDF (determinista)
    public function test_fecha_de_incorporacion_se_guarda_en_utc_y_se_muestra_en_zona_de_negocio(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-10 18:30:00', 'UTC'));
        $recepcion = $this->recepcion(null);

        $this->subir($recepcion, [$this->imagen('tiempo.jpg')])->assertSessionHasNoErrors();

        $fila = RecepcionEvidencia::where('recepcion_id', $recepcion->id)->firstOrFail();
        $this->assertSame('2026-12-10 18:30:00', $fila->getRawOriginal('incorporated_at'));

        $esperadoPantalla = Carbon::parse('2026-12-10 18:30:00', 'UTC')
            ->timezone(config('business.timezone', 'America/Mexico_City'))
            ->toIso8601String();
        $this->actingAs($this->admin())
            ->get(route('recepcion.edit', $recepcion))
            ->assertInertia(fn ($pagina) => $pagina->where('fotos.0.incorporacion.fecha', $esperadoPantalla));

        $this->assertSame('10/12/2026 12:30', FotosRecepcion::paraPdf($recepcion->fresh())[0]['posterior']);
    }

    // 22. PDF: inclusión, identificación, aislamiento entre recepciones y autorización
    public function test_pdf_incluye_fotos_originales_y_posteriores_sin_mezclar_recepciones(): void
    {
        $original = $this->fotoHistorica('recepciones/pdf-original.jpg');
        $recepcion = $this->recepcion([$original]);
        $otra = $this->recepcion([$this->fotoHistorica('recepciones/pdf-ajena.jpg')]);

        $this->subir($recepcion, [$this->imagen('pdf-nueva.jpg')])->assertSessionHasNoErrors();

        $marcas = FotosRecepcion::paraPdf($recepcion->fresh());
        $this->assertCount(2, $marcas);
        $this->assertSame($original, $marcas[0]['ruta']);
        $this->assertNull($marcas[0]['posterior']);
        $this->assertNotNull($marcas[1]['posterior']);

        $rutasOtra = array_column(FotosRecepcion::paraPdf($otra->fresh()), 'ruta');
        $this->assertSame(['recepciones/pdf-ajena.jpg'], $rutasOtra);

        $this->actingAs($this->admin())
            ->get(route('recepcion.pdf', $recepcion))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');

        [$usuario, $mec] = $this->mecanico('SinPdf');
        $this->orden($recepcion, 'en-reparacion', $mec);
        $this->actingAs($usuario)->get(route('recepcion.pdf', $recepcion))->assertForbidden();
    }

    // 23. Privacidad del portal: invitado, payload Inertia real (sin el catálogo de rutas de Ziggy)
    public function test_el_portal_de_seguimiento_no_publica_rutas_ni_fotos_de_recepcion(): void
    {
        $original = $this->fotoHistorica('recepciones/portal-original.jpg');
        $recepcion = $this->recepcion([$original]);
        $admin = $this->admin();
        $this->subir($recepcion, [$this->imagen('portal-nueva.jpg')], $admin)->assertSessionHasNoErrors();
        $recepcion->refresh();
        $rutaNueva = $recepcion->photos[1];
        $orden = $this->orden($recepcion, 'en-reparacion');
        $token = Str::random(48);
        $orden->forceFill(['tracking_token' => $token])->save();

        // Invitado: se cierra la sesión del administrador que hizo la carga.
        $this->app['auth']->forgetGuards();
        session()->flush();

        $respuesta = $this->get(route('tracking.show', $token));
        $respuesta->assertOk();

        $pagina = $respuesta->viewData('page');
        $this->assertSame('Tracking/Show', $pagina['component']);
        $props = $pagina['props'];
        $this->assertArrayHasKey('auth', $props);
        $this->assertNull($props['auth']['user'], 'El portal debe verse como invitado.');

        // El catálogo de rutas de Ziggy no son datos del cliente: se excluye y se inspecciona el resto.
        unset($props['ziggy']);
        $this->assertArrayNotHasKey('recepcion', $props);
        $this->assertArrayNotHasKey('recepcion', $props['orden']);
        $this->assertArrayNotHasKey('fotos', $props);

        $json = json_encode($props, JSON_UNESCAPED_SLASHES);
        $this->assertIsString($json);
        $this->assertStringNotContainsString(basename($original), $json);
        $this->assertStringNotContainsString(basename($rutaNueva), $json);
        $this->assertStringNotContainsString('recepciones/', $json);
        $this->assertStringNotContainsString('recepcion_evidencias', $json);
        $this->assertStringNotContainsString('incorporacion', $json);
        $this->assertStringNotContainsString('user_id', $json);
        $this->assertStringNotContainsString($admin->name, $json);
        $this->assertStringNotContainsString(route('recepcion.foto', [$recepcion, 0], false), $json);

        // Acceso directo sin autenticación sigue denegado.
        $this->get(route('recepcion.foto', [$recepcion, 0]))->assertRedirect();
    }

    // 11c. Cabecera válida con datos truncados: la decodificación completa la rechaza
    public function test_rechaza_jpg_truncado_con_cabecera_valida(): void
    {
        $bytes = file_get_contents($this->imagenTemporal('jpg'));
        $truncada = substr($bytes, 0, intdiv(strlen($bytes), 2));
        $recepcion = $this->recepcion(null);

        $this->subir($recepcion, [$this->archivoConContenido('truncada.jpg', $truncada)])->assertSessionHasErrors('photos.0');
        $this->assertNull($recepcion->fresh()->photos);
    }

    // 11d. Cabecera PNG con dimensiones excesivas: se rechaza antes de decodificar
    public function test_rechaza_dimensiones_excesivas_antes_de_decodificar(): void
    {
        $ihdr = pack('N', 20000).pack('N', 20000)."\x08\x02\x00\x00\x00";
        $png = "\x89PNG\r\n\x1a\n".pack('N', 13).'IHDR'.$ihdr.pack('N', 0);
        $recepcion = $this->recepcion(null);

        $this->subir($recepcion, [$this->archivoConContenido('enorme.png', $png)])->assertSessionHasErrors('photos.0');
        $this->assertNull($recepcion->fresh()->photos);
    }

    // ── REC-FOTO-01-R2A: snapshot histórico del autor autorizado ──

    private function adminNombrado(string $nombre): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN, 'name' => $nombre]);
    }

    private function editarComo(User $quien, Recepcion $recepcion)
    {
        return $this->actingAs($quien)->get(route('recepcion.edit', $recepcion));
    }

    // R2A-1. Snapshot obtenido del usuario autenticado
    public function test_snapshot_del_autor_se_captura_del_usuario_autenticado(): void
    {
        $admin = $this->adminNombrado('Autor Servidor');
        $recepcion = $this->recepcion(null);
        $this->subir($recepcion, [$this->imagen('s1.jpg')], $admin)->assertSessionHasNoErrors();

        $fila = RecepcionEvidencia::where('recepcion_id', $recepcion->id)->firstOrFail();
        $this->assertSame('Autor Servidor', $fila->author_name_snapshot);
        $this->assertSame($admin->id, (int) $fila->user_id);
    }

    // R2A-2. Snapshot persistido para cada foto de un lote
    public function test_cada_foto_de_un_lote_conserva_su_snapshot(): void
    {
        $admin = $this->adminNombrado('Lote Autor');
        $recepcion = $this->recepcion(null);
        $this->subir($recepcion, [$this->imagen('l1.jpg'), $this->imagen('l2.png'), $this->imagen('l3.jpg')], $admin)
            ->assertSessionHasNoErrors();

        $filas = RecepcionEvidencia::where('recepcion_id', $recepcion->id)->get();
        $this->assertCount(3, $filas);
        foreach ($filas as $fila) {
            $this->assertSame('Lote Autor', $fila->author_name_snapshot);
        }
    }

    // R2A-3. Imposibilidad de falsificar el autor desde la solicitud
    public function test_no_se_puede_falsificar_el_autor_desde_la_solicitud(): void
    {
        $real = $this->adminNombrado('Autor Real');
        $otro = $this->adminNombrado('Suplantado');
        $recepcion = $this->recepcion(null);

        $this->actingAs($real)->post(route('recepcion.fotos.store', $recepcion), [
            'photos' => [$this->imagen('f.jpg')],
            'author_name_snapshot' => 'Suplantado',
            'user_id' => $otro->id,
            'usuario' => 'Suplantado',
        ])->assertSessionHasNoErrors();

        $fila = RecepcionEvidencia::where('recepcion_id', $recepcion->id)->firstOrFail();
        $this->assertSame('Autor Real', $fila->author_name_snapshot);
        $this->assertSame($real->id, (int) $fila->user_id);
    }

    // R2A-4. Cambio de nombre sin modificar el histórico
    public function test_cambio_de_nombre_no_modifica_la_autoria_historica(): void
    {
        $admin = $this->adminNombrado('Nombre Original');
        $recepcion = $this->recepcion(null);
        $this->subir($recepcion, [$this->imagen('n.jpg')], $admin)->assertSessionHasNoErrors();

        $admin->forceFill(['name' => 'Nombre Nuevo'])->save();

        $this->assertSame('Nombre Original', RecepcionEvidencia::where('recepcion_id', $recepcion->id)->firstOrFail()->author_name_snapshot);
        $this->editarComo($this->adminNombrado('Consultor'), $recepcion)
            ->assertInertia(fn ($p) => $p->where('fotos.0.incorporacion.usuario', 'Nombre Original'));
    }

    // R2A-5. Desactivación sin pérdida de autoría
    public function test_desactivacion_de_la_cuenta_no_pierde_la_autoria(): void
    {
        $admin = $this->adminNombrado('Desactivado');
        $recepcion = $this->recepcion(null);
        $this->subir($recepcion, [$this->imagen('d.jpg')], $admin)->assertSessionHasNoErrors();

        $admin->forceFill(['is_active' => false])->save();

        $fila = RecepcionEvidencia::where('recepcion_id', $recepcion->id)->firstOrFail();
        $this->assertSame($admin->id, (int) $fila->user_id);
        $this->assertSame('Desactivado', $fila->author_name_snapshot);
    }

    // R2A-6. Eliminación física: user_id null; foto, fecha y snapshot permanecen
    public function test_eliminacion_fisica_del_usuario_conserva_foto_fecha_y_snapshot(): void
    {
        $admin = $this->adminNombrado('Eliminado Después');
        $recepcion = $this->recepcion(null);
        $this->subir($recepcion, [$this->imagen('e.jpg')], $admin)->assertSessionHasNoErrors();
        $fila = RecepcionEvidencia::where('recepcion_id', $recepcion->id)->firstOrFail();
        $ruta = $fila->path;
        $fecha = $fila->getRawOriginal('incorporated_at');

        $admin->delete();

        $fila->refresh();
        $this->assertNull($fila->user_id);
        $this->assertSame('Eliminado Después', $fila->author_name_snapshot);
        $this->assertSame($fecha, $fila->getRawOriginal('incorporated_at'));
        $this->assertSame($ruta, $fila->path);
        Storage::disk('local')->assertExists($ruta);
        $this->assertSame(1, RecepcionEvidencia::count());
    }

    // R2A-7. Presentación administrativa del nombre histórico
    public function test_presentacion_administrativa_muestra_el_nombre_historico_tras_eliminar_la_cuenta(): void
    {
        $admin = $this->adminNombrado('Presentado Histórico');
        $recepcion = $this->recepcion(null);
        $this->subir($recepcion, [$this->imagen('p.jpg')], $admin)->assertSessionHasNoErrors();
        $admin->delete();

        $this->editarComo($this->adminNombrado('Revisor'), $recepcion)
            ->assertInertia(fn ($p) => $p->where('fotos.0.incorporacion.usuario', 'Presentado Histórico')
                ->whereType('fotos.0.incorporacion.fecha', 'string'));
    }

    // R2A-8. Ausencia del snapshot en el portal público
    public function test_el_snapshot_no_aparece_en_el_portal_publico(): void
    {
        $admin = $this->adminNombrado('Oculto Portal');
        $recepcion = $this->recepcion(null);
        $this->subir($recepcion, [$this->imagen('po.jpg')], $admin)->assertSessionHasNoErrors();
        $orden = $this->orden($recepcion, 'en-reparacion');
        $token = Str::random(48);
        $orden->forceFill(['tracking_token' => $token])->save();
        $this->app['auth']->forgetGuards();
        session()->flush();

        $respuesta = $this->get(route('tracking.show', $token))->assertOk();
        $props = $respuesta->viewData('page')['props'];
        unset($props['ziggy']);
        $json = json_encode($props, JSON_UNESCAPED_SLASHES);
        $this->assertStringNotContainsString('Oculto Portal', $json);
        $this->assertStringNotContainsString('author_name_snapshot', $json);
    }

    // R2A-9. Política PDF: sin nombre del trabajador; fecha de incorporación presente
    public function test_politica_pdf_omite_el_nombre_del_trabajador(): void
    {
        $admin = $this->adminNombrado('No En PDF');
        $recepcion = $this->recepcion([$this->fotoHistorica('recepciones/pdf-r2a.jpg')]);
        $this->subir($recepcion, [$this->imagen('pdf2.jpg')], $admin)->assertSessionHasNoErrors();

        $marcas = FotosRecepcion::paraPdf($recepcion->fresh());
        $this->assertSame(['ruta', 'posterior'], array_keys($marcas[1]));
        $this->assertNotNull($marcas[1]['posterior']);
        $this->assertStringNotContainsString('No En PDF', json_encode($marcas));

        $this->actingAs($this->admin())->get(route('recepcion.pdf', $recepcion))->assertOk();
    }

    // R2A-10. Fallo de operación: sin snapshot ni metadatos parciales
    public function test_fallo_de_operacion_no_deja_snapshot_ni_metadatos_parciales(): void
    {
        $admin = $this->adminNombrado('Fallido');
        $recepcion = $this->recepcion(null);
        $this->discoQueFallaEnEscritura(2);

        $this->actingAs($admin)->post(route('recepcion.fotos.store', $recepcion), [
            'photos' => [$this->imagen('ok-a.jpg'), $this->imagen('ok-b.jpg')],
        ])->assertSessionHasErrors('photos');

        $this->assertSame(0, RecepcionEvidencia::count());
        $this->assertNull($recepcion->fresh()->photos);
        $this->assertSame([], $this->fotosEnDisco());
    }

    // ── Fallos de almacenamiento: disco sustituido solo en la prueba ──

    /** Hace fallar la N-ésima escritura del disco 'local'. Solo existe en esta prueba. */
    private function discoQueFallaEnEscritura(int $numeroFallido): void
    {
        $real = Storage::disk('local');
        Storage::set('local', new class($real, $numeroFallido) {
            private int $escrituras = 0;

            public function __construct(private $real, private int $falla) {}

            public function putFile($carpeta, $archivo, ...$opciones)
            {
                $this->escrituras++;
                if ($this->escrituras === $this->falla) {
                    throw new \RuntimeException('Disco no disponible (simulado)');
                }

                return $this->real->putFile($carpeta, $archivo, ...$opciones);
            }

            public function __call($metodo, $argumentos)
            {
                return $this->real->{$metodo}(...$argumentos);
            }
        });
    }
}
