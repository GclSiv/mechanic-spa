<?php

namespace Tests\Feature;

use App\Support\ArchivoPrivado;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * STORAGE-01 · Prueba REAL contra un servidor compatible con S3.
 *
 * Solo se ejecuta con ARCHIVOS_S3_PRUEBA=1 y un disco "s3" configurado con credenciales de PRUEBA.
 * Usa el prefijo pruebas-phpunit/ y borra lo que crea. Nunca debe apuntar a mechanic-erp-media
 * ni a producción: por eso exige además ARCHIVOS_S3_PRUEBA_BUCKET igual a AWS_BUCKET.
 */
class AlmacenamientoS3RealTest extends TestCase
{
    private const PREFIJO = 'pruebas-phpunit/';

    protected function setUp(): void
    {
        parent::setUp();

        if (env('ARCHIVOS_S3_PRUEBA') !== '1') {
            $this->markTestSkipped('Prueba real de S3 desactivada (define ARCHIVOS_S3_PRUEBA=1 con credenciales de prueba).');
        }
        if (env('ARCHIVOS_S3_PRUEBA_BUCKET') === null || env('ARCHIVOS_S3_PRUEBA_BUCKET') !== env('AWS_BUCKET')) {
            $this->fail('ARCHIVOS_S3_PRUEBA_BUCKET debe coincidir con AWS_BUCKET para ejecutar la prueba real.');
        }
        if (env('APP_ENV') === 'production' || env('AWS_BUCKET') === 'mechanic-erp-media') {
            $this->fail('La prueba real no debe ejecutarse contra el bucket de producción.');
        }

        config()->set('archivos.privado', 's3');
    }

    public function test_escribe_lee_y_elimina_en_s3_real(): void
    {
        $ruta = self::PREFIJO . 'prueba-' . bin2hex(random_bytes(6)) . '.txt';
        $disco = Storage::disk('s3');

        try {
            $this->assertTrue($disco->put($ruta, 'contenido de prueba'));
            $this->assertTrue($disco->exists($ruta));
            $this->assertSame('contenido de prueba', $disco->get($ruta));
            $this->assertSame(strlen('contenido de prueba'), $disco->size($ruta));
        } finally {
            $disco->delete($ruta);
        }

        $this->assertFalse($disco->exists($ruta));
        $this->assertNull(ArchivoPrivado::rutaAbsoluta($ruta));
    }
}
