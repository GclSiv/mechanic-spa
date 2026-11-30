# Despliegue seguro en producción (CarbaFix / mechanic-spa)

Política de despliegue para staging y producción en Laravel Cloud. Aplica a cualquier release, incluido el bloque de usuarios y activación de clientes.

## Reglas no negociables

- Nunca ejecutar en una base real de cliente: `migrate:fresh`, `migrate:refresh`, `db:wipe`, `demo:reset`, `db:seed` con datos de demostración ni comandos que truncan tablas.
- `demo:reset` está bloqueado por código fuera de `local`, `staging` y `testing` (`DemoResetAction::ENTORNOS_PERMITIDOS`). No se modifica esa regla para producción.
- Las migraciones históricas no se editan ni se renombran. Los cambios nuevos son migraciones aditivas con guardas `Schema::hasColumn`.
- Ninguna contraseña fija se escribe en código, seeders, `.env.example` ni Git.

## Actualización normal

Antes de desplegar:

1. Respaldo verificado de la base de datos, etiquetado con fecha y commit.
2. Respaldo de los discos persistentes listados abajo.
3. Confirmar el commit exacto que se despliega.
4. Suite de pruebas en verde en un entorno de prueba.

Despliegue:

```
composer install --no-dev --optimize-autoloader
npm ci
npm run build
php artisan migrate --force
php artisan config:cache
php artisan route:cache
php artisan view:cache
```

`php artisan down` solo si una migración altera tablas en uso. `migrate --force` nunca va precedido de `migrate:fresh` ni de `db:wipe`.

## Migraciones de este bloque

- `2026_11_29_000002_add_is_active_to_users_and_clients_table`: agrega `users.is_active` y `clients.is_active`, ambos booleanos con default `true` y no nulos. No modifica roles, correos ni contraseñas. El `down()` elimina las dos columnas; es seguro solo antes de usar el módulo de activación.
- `2026_11_29_000003_deactivate_legacy_password123_accounts`: ver sección de contraseñas. Solo desactiva; no escribe contraseñas. Su `down()` es no reversible a propósito: no sabe qué cuentas estaban activas antes, así que no reactiva a nadie automáticamente.

## Almacenamiento persistente

Estos datos son operativos del cliente o configuración y deben respaldarse y sobrevivir cada despliegue.

| Ruta | Contenido | Tipo | Disco |
|---|---|---|---|
| `clientes/{cliente}` | Fotos del cliente | operativo | local |
| `notas/{orden}` | Evidencia de seguimiento | operativo | local |
| `avance/{orden}` | Fotos de avance de la orden | operativo | local |
| `tool-media/{herramienta}` | Multimedia de herramientas | catálogo | local |
| `testigos/` | Iconos personalizados de testigos | catálogo | local |
| `logos/` | Logotipo de la empresa | configuración | public |
| `recepciones/` | Prefijo listado por `demo:reset`; no existe escritura en el código actual. Verificar en disco antes de asumir que hay datos. | — | — |

El disco `public` es el legado de `ArchivoPrivado` (comando `MigratePrivateMedia`). Antes de liberar cambios de archivos, confirmar en Laravel Cloud que `local` persiste entre despliegues.

## Contraseñas y cuentas legacy

- La migración `2026_07_24_000002` creó cuentas de mecánico con `password123`. La migración `2026_11_29_000003` las desactiva: criterio `role = mechanic`, `is_active = true` y `Hash::check('password123', password)` verdadero. No cambia contraseñas, no toca admin ni owner, y no afecta mecánicos cuya contraseña ya cambió.
- Un admin u owner que aún tuviera `password123` NO queda cubierto por la migración. Revisarlo manualmente en la base antes de liberar.
- Tras el despliegue, el owner revisa en Usuarios las cuentas desactivadas, restablece contraseñas por un medio seguro y reactiva solo las necesarias.
- Política de contraseña temporal: el owner la asigna y la comparte por canal seguro, nunca por chat ni correo sin cifrar. Se guarda solo con `Hash::make`. No se devuelve en respuestas, no se registra en logs ni en auditoría. Los errores de validación no la reenvían: Laravel excluye los campos de contraseña del input flash.
- `must_change_password` no está implementado para no alterar el flujo de Breeze. Pendiente como mejora.
- Las sesiones están en base de datos (`SESSION_DRIVER=database`). Desactivar una cuenta o restablecer su contraseña elimina sus sesiones.

## Registro público

El registro de usuarios está deshabilitado (rutas de `RegisteredUserController` comentadas en `routes/auth.php`). Verificarlo en cada release: ninguna ruta de alta pública debe quedar activa.

## Verificación posterior al despliegue

- Login de cuenta desactivada y de mecánico sin registro o con perfil inactivo muestra el mensaje genérico.
- Un admin no ve ni edita owner ni admin (403 en backend).
- Ningún mecánico con `password123` queda activo.
- `GET /usuarios` responde 403 para mecánicos.

## Incidentes

Si una cuenta puede estar comprometida: desactivarla desde Usuarios (cierra sesiones), restablecer contraseña y revisar movimientos de inventario y órdenes asociadas. No eliminar una cuenta con historial.
