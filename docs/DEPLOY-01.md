# DEPLOY-01.1 · Preparación del despliegue (mechanic-spa)

Estado: procedimiento para revisión y autorización. No se ejecuta nada automáticamente.
Sin credenciales, correos, hashes ni identificadores reales.

## 0. Estado definitivo de validaciones

| Tema | Estado |
|---|---|
| Error MySQL 1553 (prueba DDL `MechanicUserUniqueMigracionTest`) | Corregido solo en la prueba (índice de soporte temporal). Pendiente de ejecución en Windows. No aprobado hasta ver `OK (1 test)`. |
| Migración `2026_11_30_000002` (UNIQUE) | Aplicada (lote 20). No editada. `down()` tiene limitación conocida (sección 2). |
| Cuenta ID 1 (owner) | Activa. Sin cambios. |
| Cuenta ID 3 (Joos Jarquin, admin) | Activa, rol admin. Sin cambios. Pendiente: inicio de sesión y permisos efectivos. |
| Contraseñas legacy `password123` (owner/admin) | Pendiente de comprobación manual y de solo lectura (sección 6). |
| Service Worker | Estrategia aceptada: generado en build. `.gitignore` ya ignora `/public/sw.js`. `git rm --cached` pendiente de autorización. |
| Manifest PWA precacheado | Bloqueador P1 (sección 4). |
| Suite completa tras cambios de esta fase | Pendiente de ejecución en Windows. |
| Laravel Cloud | Sin acceso al panel. Pendiente de verificación manual. |

## 1. Pruebas MySQL

Aislamiento (implementado): `phpunit.mysql.xml` carga `tests/bootstrap-mysql.php` antes de la aplicación. Aborta si `APP_ENV` no es `testing`, `DB_CONNECTION` no es `mysql`, `DB_DATABASE` no es `mechanic_spa_test`, `DB_HOST` no es `127.0.0.1` o `DB_URL` no está vacío. Variables críticas con `force="true"`.

Riesgo residual: la cuenta de `.env` puede tener permisos sobre `mechanic_spa`. Cuenta de pruebas propuesta (la crea un administrador de MySQL, fuera de la aplicación):

```sql
CREATE USER 'mechanic_test'@'127.0.0.1' IDENTIFIED BY '<contraseña-del-gestor>';
GRANT ALL PRIVILEGES ON `mechanic_spa_test`.* TO 'mechanic_test'@'127.0.0.1';
SHOW GRANTS FOR 'mechanic_test'@'127.0.0.1';   -- no debe aparecer mechanic_spa
```

Prueba DDL corregida (`tests/Feature/MechanicUserUniqueMigracionTest.php`): en MySQL, si no hay índice no único sobre `user_id`, crea `mechanics_user_id_soporte_fk_test` solo en la base de pruebas, antes de `down()`. Conserva la FK. En `finally` restaura el UNIQUE, retira el índice temporal y elimina las filas de prueba. Tras la limpieza comprueba UNIQUE presente, índice temporal ausente, sin perfiles de prueba y sin cuenta de prueba.

Comandos (PowerShell, raíz del proyecto):

```
php -d memory_limit=512M vendor\bin\phpunit -c phpunit.mysql.xml tests\Feature\MechanicUserUniqueMigracionTest.php
php -d memory_limit=512M vendor\bin\phpunit tests\Feature\MechanicUserUniqueMigracionTest.php
php -d memory_limit=512M vendor\bin\phpunit
```

Esperado: `OK (1 test, ...)`, `OK (1 test, ...)` y la suite completa sin fallos ni errores.

Comprobaciones posteriores en `mechanic_spa_test` (solo lectura):

```sql
SHOW INDEX FROM mechanics WHERE Key_name = 'mechanics_user_id_unique';             -- Non_unique = 0
SHOW INDEX FROM mechanics WHERE Key_name = 'mechanics_user_id_soporte_fk_test';    -- 0 filas
SELECT user_id, COUNT(*) FROM mechanics WHERE user_id IS NOT NULL GROUP BY user_id HAVING COUNT(*) > 1; -- 0 filas
SELECT COUNT(*) FROM mechanics;                                                     -- 0 tras la prueba
SELECT CONSTRAINT_NAME FROM information_schema.KEY_COLUMN_USAGE
 WHERE TABLE_SCHEMA = 'mechanic_spa_test' AND TABLE_NAME = 'mechanics' AND COLUMN_NAME = 'user_id'
   AND REFERENCED_TABLE_NAME IS NOT NULL;                                           -- mechanics_user_id_foreign
```

Ausencia de cambios en `mechanic_spa` (solo lectura, antes y después):

```sql
SELECT COUNT(*) FROM mechanic_spa.users;     -- 2
SELECT COUNT(*) FROM mechanic_spa.clients;   -- 133
SELECT COUNT(*) FROM mechanic_spa.vehicles;  -- 154
SELECT COUNT(*) FROM mechanic_spa.services;  -- 3
```

## 2. Limitación conocida: reversibilidad de la migración UNIQUE

- `up()` es correcta: verifica duplicados, aborta sin modificar datos y no toca la FK.
- `down()` no es reversible en MySQL cuando la FK `mechanics_user_id_foreign` no tiene índice propio: `DROP INDEX mechanics_user_id_unique` falla con 1553 y no deja cambios parciales.
- Impacto: solo afecta a rollbacks. No afecta a la integridad de los datos ni al despliegue.
- Decisión: no usar el rollback de esta migración como estrategia de recuperación en producción. La recuperación es restauración desde respaldo más la versión compatible del código (sección 5).
- La migración aplicada no se edita. Si algún día se necesita revertirla, se hará con una migración nueva que cree primero un índice no único sobre `user_id` y después retire el UNIQUE.

## 3. Estrategia de Git

- Un único commit de consolidación, por dependencias compartidas entre usuarios, comisiones, seguridad, rutas y navegación. Un commit intermedio dejaría rutas o clases sin su contraparte.
- No usar `git add -- $(...)` ni `git add .` ni `git add -A`. Lista explícita (sección 7).
- Cambio incluido en el commit: `.gitignore` (regla `/public/sw.js`).
- `public/sw.js` sigue rastreado hasta que se ejecute `git rm --cached`, que se hace en el mismo commit tras autorización.
- Archivos fuera de Git: `.env` (ignorado), `backup_settings_configs.sql` (ignorado por `*.sql`; no subir), `public/build/` (ignorado), `public/workbox-*.js` (ignorado por `workbox-*.js`), `vendor/`, `node_modules/`, `storage/app/private` y `storage/app/public`.

## 4. Service Worker y assets generados

Estrategia aceptada: `sw.js` y los archivos Workbox se generan en `npm run build` (vite-plugin-pwa 1.2.0, `generateSW`, `outDir: 'public'`). No se modifica la arquitectura PWA.

Verificación realizada en el equipo:

- Todas las rutas `build/assets/*` precacheadas por `sw.js` existen en `public/build/assets/` (80 archivos).
- `workbox-d9149dca.js` (importado por `sw.js`) existe en `public/` y está ignorado por Git.
- `registerSW` se importa desde `resources/js/app.js` (`virtual:pwa-register`).

Hallazgo P1: `sw.js` precachea `manifest.webmanifest` en la raíz (`/manifest.webmanifest`), pero el archivo se genera en `public/build/manifest.webmanifest` y no en la raíz. Ningún archivo de `resources/views` enlaza el manifest. Consecuencia probable en producción: la precarga del service worker falla con 404, el worker no se activa y no hay caché offline. La aplicación sigue funcionando en línea. Riesgo adicional: en dispositivos donde la PWA ya estaba instalada, el service worker anterior puede seguir sirviendo assets que el despliegue elimina. Decisión pendiente: corregir la configuración de `vite.config.js` para que el manifest no se precachee o se sirva desde la raíz (cambio de configuración de PWA, requiere autorización y validación de build), o aceptar el riesgo y documentarlo.

Comprobaciones requeridas en Cloud tras el build (no verificables desde aquí):

- `public/sw.js` y `public/workbox-*.js` existen en el artefacto desplegado.
- Cada URL precacheada existe en el artefacto (`build/assets/*`, `images/pwa-*.png`, `manifest.webmanifest`).
- `npm ci && npm run build` es el build command configurado en Cloud.

## 5. Respaldo, recuperación y restauración

Principio: la recuperación es restauración desde respaldo más la versión compatible del código. No se usa rollback de migraciones en producción.

Respaldo MySQL (local o Cloud, antes de cualquier cambio remoto):

```
mysqldump --single-transaction --routines --triggers -u <usuario> -p mechanic_spa > C:\Backups\mechanic_spa_AAAAMMDD_HHMM.sql
```

Guardar fuera del repositorio. Nunca subir a Git. Registrar el tamaño y el hash SHA-256 del archivo (`Get-FileHash`) para verificar integridad.

Respaldo de archivos: copiar completos `storage/app/private` (fotos, PDFs privados) y `storage/app/public` a una ubicación cifrada fuera del repositorio. Anotar el commit desplegado.

Restauración aislada (nunca sobre la operativa):

```
CREATE DATABASE mechanic_spa_restore_check;
mysql -u <usuario> -p mechanic_spa_restore_check < C:\Backups\mechanic_spa_AAAAMMDD_HHMM.sql
```

Comparar los conteos de la sección 1 y `SELECT COUNT(*) FROM migrations`, `SHOW TABLES` y roles de `users`. Verificar compatibilidad de versiones MySQL (local 8.0.20 frente a Cloud).

Procedimiento de recuperación ante fallo tras el despliegue:

1. Dejar la base operativa tal cual, sin rollback de migraciones.
2. Restaurar el respaldo en una base nueva y comprobar conteos.
3. Redesplegar el commit anterior conocido como estable junto con esa base restaurada, o corregir hacia delante con un commit nuevo.
4. Registrar la causa y repetir las pruebas de aceptación.

## 6. Contraseñas legacy (solo lectura, manual)

Ejecutar en PowerShell desde la raíz del proyecto. Muestra solo ID, rol, estado y si la contraseña es `password123`. No muestra hashes ni contraseñas:

```
php artisan tinker --execute='App\Models\User::select("id","role","is_active","password")->orderBy("id")->get()->each(fn($u) => print($u->id." ".$u->role." ".($u->is_active ? "activo" : "inactivo")." legacy=".(\Illuminate\Support\Facades\Hash::check("password123", $u->password) ? "SI" : "no")."\n"));'
```

Si un owner o admin aparece con `legacy=SI`: restablecer su contraseña desde Usuarios → Editar, con una contraseña nueva, única y guardada en el gestor. No usar SQL. Preservar ID 1 (owner) e ID 3 (admin operativo).

## 7. Inventario definitivo para el commit (98 archivos: 96 + .gitignore + vite.config.js)

Lista explícita, verificada contra `git ls-files -m -o --exclude-standard` excluyendo `public/sw.js`.

Grupo A · Seguridad, cuentas y usuarios:
app/Actions/Usuarios/CambiarEstadoCuentaAction.php, app/Http/Controllers/UserController.php, app/Http/Controllers/MechanicController.php, app/Http/Middleware/EnsureAccountIsActive.php, app/Http/Requests/Auth/LoginRequest.php, app/Models/User.php, app/Models/Mechanic.php, app/Policies/UserPolicy.php, bootstrap/app.php, resources/js/Pages/Usuarios/Create.vue, resources/js/Pages/Usuarios/Edit.vue, resources/js/Pages/Usuarios/Index.vue

Grupo B · Migraciones de activación y UNIQUE:
database/migrations/2026_11_29_000002_add_is_active_to_users_and_clients_table.php, database/migrations/2026_11_29_000003_deactivate_legacy_password123_accounts.php, database/migrations/2026_11_29_000004_add_is_active_to_mechanics_table.php, database/migrations/2026_11_30_000002_add_unique_user_id_to_mechanics_table.php

Grupo C · Clientes y recepciones (activación):
app/Http/Controllers/ClientController.php, app/Http/Controllers/RecepcionController.php, app/Http/Requests/StoreRecepcionRequest.php, app/Models/Client.php, app/Policies/ClientPolicy.php, resources/js/Pages/Clients/Index.vue, resources/js/Pages/Clients/Show.vue, resources/js/Pages/Recepciones/Create.vue

Grupo D · Comisiones, historial, exportaciones y privacidad:
app/Actions/Comisiones/ComisionesPeriodoAction.php, app/Http/Controllers/ComisionesController.php, app/Http/Controllers/MisComisionesController.php, app/Http/Controllers/MechanicProductivityController.php, app/Http/Controllers/DashboardController.php, app/Support/CsvExport.php, app/Support/PeriodoNegocio.php, resources/js/Pages/Comisiones/Index.vue, resources/js/Pages/Comisiones/Historial.vue, resources/js/Pages/MisComisiones/Index.vue, resources/views/pdf/comisiones_historial.blade.php

Grupo E · Navegación, rutas e infraestructura de pruebas:
routes/web.php, resources/js/Layouts/AppShellLayout.vue, phpunit.xml, phpunit.mysql.xml, tests/bootstrap-mysql.php, tests/TestCase.php

Grupo F · Pruebas de cuentas, seguridad, comisiones y privacidad (nuevas):
tests/Feature/ClientActivoTest.php, tests/Feature/RecepcionClienteInactivoTest.php, tests/Feature/EnsureAccountIsActiveTest.php, tests/Feature/LegacyPassword123RemediationTest.php, tests/Feature/MechanicUserUniqueMigracionTest.php, tests/Feature/MechanicUserUniqueTest.php, tests/Feature/UserEscalacionPrivilegiosTest.php, tests/Feature/UserManagementTest.php, tests/Feature/UsuarioPuedeIniciarSesionTest.php, tests/Feature/UsuariosBajaLogicaTest.php, tests/Feature/ComisionesAdministracionTest.php, tests/Feature/ComisionesPeriodoTest.php, tests/Feature/ComisionesRedondeoTest.php, tests/Feature/MecanicoPayloadPrivacidadTest.php, tests/Feature/MisComisionesPrivacidadTest.php

Grupo G · Fases anteriores (modificadas, validadas en la suite):
database/factories/BrandFactory.php, database/factories/MechanicFactory.php, database/factories/UserFactory.php, database/factories/VehicleModelFactory.php, tests/Feature/ClientCotizacionesServiciosTest.php, tests/Feature/ClientExpedienteTest.php, tests/Feature/ClientImportTest.php, tests/Feature/ClientIndexShowUi7aTest.php, tests/Feature/ClientManagementTest.php, tests/Feature/ClientServiciosTest.php, tests/Feature/ConfiguracionV2Test.php, tests/Feature/DashboardUi1StatsTest.php, tests/Feature/EmpresaConfiguracionPantallaTest.php, tests/Feature/EmpresaConfiguracionTest.php, tests/Feature/FinanceCuentasTest.php, tests/Feature/FinancePaymentSecurityTest.php, tests/Feature/HistoricalImportCommitTest.php, tests/Feature/HistoricalImportPreviewTest.php, tests/Feature/LaborComisionFijaTest.php, tests/Feature/MechanicDashboardScopeTest.php, tests/Feature/ModulosV2Test.php, tests/Feature/PaymentAuthorizationTest.php, tests/Feature/PersonalUi10Test.php, tests/Feature/PortalMobileFinalTest.php, tests/Feature/ProfileV2Test.php, tests/Feature/RecepcionUi6bIntegridadTest.php, tests/Feature/RecepcionV2BusquedaTest.php, tests/Feature/RecepcionV2Test.php, tests/Feature/RecepcionesUi6aTest.php, tests/Feature/ReportsV2Test.php, tests/Feature/RolesMatrixRc1Test.php, tests/Feature/SecurityUxZeroTest.php, tests/Feature/ServicesUi10Test.php, tests/Feature/StockKardexUi8bTest.php, tests/Feature/ToolsTest.php, tests/Feature/ToolsUi9Test.php, tests/Feature/VehicleHistoryTest.php, tests/Feature/VehiculoFaseBCatalogosTest.php

Grupo H · Documentación y configuración:
vite.config.js, docs/DEPLOY-01.md, docs/deployment-production.md, .gitignore


## 8. Verificación previa al commit (sin add)

Comandos PowerShell de solo lectura:

```
git status --porcelain
git ls-files -m -o --exclude-standard | Where-Object { $_ -ne 'public/sw.js' } | Sort-Object
```

La salida debe coincidir exactamente con las secciones 7 y el archivo de inventario. Cualquier diferencia se resuelve antes de añadir.

## 9. Aceptación manual por roles

Propietario (ID 1): iniciar sesión; crear, editar, activar, desactivar, restablecer y dar de baja usuarios; ver Comisiones; abrir historial; descargar PDF y CSV.

Administrador (ID 3, Joos Jarquin): iniciar sesión; clientes, vehículos, recepciones, órdenes, cotizaciones, pagos, servicios y comisiones; sin gestión de propietarios ni cambio de roles.

Mecánico: iniciar sesión; dashboard solo con sus órdenes; sin precios, subtotales, pagos, saldos ni porcentajes; Mis comisiones con total y detalle.

Cifras: el PDF muestra los mismos totales que la pantalla; el CSV abre en Excel con columnas separadas y números como importes.

Cliente: las comisiones históricas se calculan sobre la base acumulada del mecánico y redondean una vez; el detalle por orden es informativo y puede diferir en centavos.

## 10. Riesgos y decisiones abiertas

- Manifest PWA precacheado (P1, sección 4): decisión pendiente.
- Inferencia de tasa: un mecánico que conoce su tasa histórica puede deducir la base de mano de obra. Comunicarlo al cliente.
- Corte mensual por zona de negocio: reportes anteriores pueden clasificar distinto registros de fin de mes. No se reclasifica automáticamente.
- `down()` de la migración UNIQUE: limitación conocida (sección 2).

## 11. DEPLOY-01.2 · Validación confirmada y puntos añadidos

Validaciones recibidas en Windows (no repetir salvo cambio de código):
- Suite SQLite completa: 1190 pruebas, 6886 aserciones, 0 fallos, 0 errores, 7 omitidas justificadas.
- Prueba DDL MySQL `MechanicUserUniqueMigracionTest`: 1 prueba, 11 aserciones, 0 errores, 0 fallos.
- MySQL timezone (ejecución anterior): 5 pruebas, 10 aserciones. No afectada por los cambios de esta fase.
- `npm run build` aprobado anteriormente (895 módulos, PWA generada); `git diff --check` limpio.

Comprobaciones de integridad de la base de pruebas: `mechanics_user_id_unique` con Non_unique = 0, `user_id` que admite NULL, índice temporal ausente, cero duplicados y cero registros residuales. La FK se valida con INFORMATION_SCHEMA (sección 1).

Almacenamiento y privacidad (verificado en el equipo):
- Disco privado `local` = `storage/app/private`: fotos de recepciones, avances, fotos de clientes y medios de herramientas. Protegido por `storage/app/.gitignore` y `storage/app/private/.gitignore`, ambos rastreados. No entra al commit.
- Disco público `public` = `storage/app/public`: logotipo (intencional) y, como legado, fotos de recepciones. Hallazgo P0: las fotos de recepciones en `storage/app/public/recepciones` son accesibles por URL. Localmente hay 2 archivos. No se deben desplegar ni dejar en el disco público.
- Procedimiento: ejecutar `php artisan app:migrate-private-media` (copia y verifica por SHA-256, no borra y no toca la base). Después, solo con autorización, `php artisan app:migrate-private-media --retirar` para borrar el original público verificado. Confirmar que el disco público no contiene fotos de clientes antes de desplegar.
- No se usan atributos cifrados (no hay `encrypted` en modelos). `APP_KEY` afecta sesiones y cookies firmadas; cambiarla no pierde datos de negocio pero cierra todas las sesiones. Aun así debe respaldarse y conservarse en el gestor.

Estrategia del Service Worker (aceptada): `public/sw.js`, `public/workbox-*.js` y `public/build/` se generan en el build de Cloud (`npm ci && npm run build`). Ninguno se versiona. `.gitignore` ya contiene `/public/sw.js`. `git rm --cached -- public/sw.js` queda pendiente de autorización. Sin acceso al panel de Cloud no se puede confirmar que el build command esté configurado así ni que el artefacto incluya estos archivos: queda como verificación pendiente. Hallazgo P1 sin cambios: `manifest.webmanifest` precacheado en la raíz.

Procedimiento ordenado (DATA-01 y DEPLOY-02):
1. Consolidar Git con los comandos de la sección 7 (sin `git add .`).
2. Autorizar commit. Verificar staging (`git diff --cached --name-status`, sin `.env`, `.sql`, `public/build`, `public/sw.js`, `workbox`, `storage`).
3. Autorizar push a la rama indicada por Cloud.
4. Identificar en Cloud la rama de despliegue y si el despliegue es automático.
5. Respaldar la base local (`mysqldump --single-transaction --routines --triggers`) y registrar SHA-256.
6. Respaldar `storage/app/private` y `storage/app/public` fuera del repositorio.
7. Respaldar la base remota de Cloud con el mecanismo del proveedor, comprobar su contenido (conteos, migraciones) antes de cualquier cambio.
8. Restaurar en base aislada (`mechanic_spa_restore_check`), comparar conteos, `SHOW TABLES`, `migrations` y roles.
9. Verificar migraciones pendientes e integridad; no sobrescribir la base remota sin respaldo verificable.
10. Configurar almacenamiento persistente para `storage/` y `php artisan storage:link` para el disco público.
11. Ejecutar `app:migrate-private-media` (sin `--retirar`), verificar y desplegar la versión candidata.
12. Ejecutar la aceptación por roles (sección 9).
13. Entregar el acceso al cliente.

Configuración de Cloud a verificar (sin acceso al panel, no asumida): rama y despliegue automático; PHP 8.4; MySQL; build `npm ci && npm run build`; deploy `php artisan migrate --force` solo tras respaldo; `APP_KEY` persistente; `APP_DEBUG=false`; `APP_URL` HTTPS; `SESSION_SECURE_COOKIE=true`; driver `database`; almacenamiento persistente; `storage:link`; respaldos automáticos.

## 12. DEPLOY-01.3 · Corrección PWA, fotografías, SQL y entrega

### 12.1 Corrección PWA (aplicada en `vite.config.js`, sin commit)

Problema: `sw.js` precachea `manifest.webmanifest` en la raíz. El archivo se genera en `public/build/manifest.webmanifest`, la ruta devuelve 404 y el Service Worker no se instala. Ninguna vista enlaza el manifest.

Corrección mínima: `workbox.manifestTransforms` excluye esa entrada del precache. No cambia base URL, rutas, registro del worker ni arquitectura, y no se edita `public/sw.js` a mano. El manifest sigue generándose en `public/build/`.

Auditoría de privacidad del Service Worker:
- `globPatterns` solo precachea `build/**/*.{js,css}` e `images/pwa-*.png`. No se cachean HTML, JSON ni respuestas del backend.
- `navigateFallback: null`: no se sirven páginas desde caché.
- `runtimeCaching`: fuentes de Bunny (CacheFirst) y `/build/` (StaleWhileRevalidate). No hay rutas de datos, PDF, CSV, fotos ni sesión.
- Sin riesgo de respuestas autenticadas, información financiera, expedientes, fotos privadas, exportaciones ni datos de sesiones anteriores.
- Mejora opcional no aplicada (no es un riesgo real): acotar la expresión `/\/build\/.*/` a `^https?://[^/]+/build/` para no capturar URLs de datos que contengan `/build/`. No existen tales rutas.

Comprobaciones para Windows (PowerShell, raíz del proyecto), no ejecutadas por mí:

```
npm run build
Get-ChildItem public\sw.js, public\workbox-*.js, public\build\manifest.webmanifest
php artisan serve
```

Con el servidor en `http://127.0.0.1:8000`, en el navegador (DevTools):
- `/build/manifest.webmanifest` responde 200 con JSON válido.
- `/sw.js` responde 200 y no contiene `manifest.webmanifest` en el precache.
- `/workbox-*.js` responde 200.
- Application → Service Workers: el worker queda "activated and running", sin error de instalación.
- Network: ningún 404 de assets precacheados (`build/assets/*`, `images/pwa-*.png`).
- Actualización de una PWA instalada antes: abrir la app con el worker anterior, recargar, comprobar que se instala el nuevo worker y que la app carga sin caché vieja (Application → Clear storage antes de la prueba si hace falta).
- Verificar en la consola que no aparece un error de precache por 404.

No declarar aprobada la compilación hasta que `npm run build` termine sin error.

### 12.2 Fotografías privadas (procedimiento exacto, Windows)

Hallazgo verificado: `storage/app/public/recepciones` contiene fotos de recepciones (2 archivos localmente). La ruta pública es accesible por URL. El acceso autorizado está en `RecepcionController::foto` (rol admin o mecánico asignado) mediante `ArchivoPrivado`, que busca primero en el disco privado y después en el público.

Implementación existente: `app/Console/Commands/MigratePrivateMedia.php` (`app:migrate-private-media`).
- Origen: rutas de `ClientPhoto`, `RepairOrderPhoto`, `Recepcion::photos` y `FollowUp::evidence_photos` en el disco `public`.
- Destino: el mismo path relativo en el disco `local` (`storage/app/private`).
- Copia con verificación SHA-256; si el destino existe con otro contenido, lo reporta como conflicto y no lo sobrescribe.
- Idempotente: una segunda ejecución cuenta los archivos como `ya_migradas`.
- No modifica la base de datos.
- Solo borra el original público con `--retirar`, y únicamente tras verificar la copia privada.
- Rutas faltantes se cuentan como `faltantes` sin interrumpir.

Procedimiento:

```
# 1. Respaldo previo de la carpeta pública, fuera del repositorio
New-Item -ItemType Directory -Force C:\Backups\fotos-publicas-AAAAMMDD | Out-Null
Copy-Item -Recurse storage\app\public C:\Backups\fotos-publicas-AAAAMMDD\public
Get-ChildItem -Recurse -File C:\Backups\fotos-publicas-AAAAMMDD | Get-FileHash -Algorithm SHA256 | Export-Csv C:\Backups\fotos-publicas-AAAAMMDD\hashes.csv -NoTypeInformation

# 2. Copia a disco privado (no borra nada)
php artisan app:migrate-private-media

# 3. Segunda ejecución: debe mostrar copiadas = 0 y errores = 0
php artisan app:migrate-private-media

# 4. Verificación archivo a archivo: el hash del origen y del destino deben coincidir
Get-ChildItem -Recurse -File storage\app\public\recepciones | Get-FileHash -Algorithm SHA256
Get-ChildItem -Recurse -File storage\app\private\recepciones | Get-FileHash -Algorithm SHA256
```

Después, pedir autorización explícita y solo entonces:

```
php artisan app:migrate-private-media --retirar
```

Comprobaciones posteriores a la retirada:
- `GET /storage/recepciones/<archivo>` debe responder 404.
- Como administrador, `GET /recepciones/{id}/fotos/0` debe mostrar la imagen.
- Como mecánico no asignado a la recepción, la misma URL debe responder 403.
- Los archivos del disco público han desaparecido, pero el respaldo de la sección 1 permanece.

Nada se elimina sin respaldo. Ningún archivo histórico se borra salvo el original público verificado y autorizado. No se crea otro comando ni otro sistema de almacenamiento.

Cloud: el disco público de Cloud es independiente del local. Ejecutar el mismo comando allí tras el respaldo remoto, y confirmar que `faltantes` no oculta fotos de clientes.

### 12.3 Respaldo SQL fuera del repositorio

El archivo `backup_settings_configs.sql` está ignorado por `*.sql`, pero no debe quedar en la carpeta del proyecto. Procedimiento que preserva el contenido (sin eliminar nada, solo mover tras verificar el hash), a ejecutar tras autorización:

```
$origen = "$HOME\...\mechanic-spa\backup_settings_configs.sql"   # ruta local real
$destino = "C:\Backups\mechanic-spa-privado\backup_settings_configs.sql"
New-Item -ItemType Directory -Force C:\Backups\mechanic-spa-privado | Out-Null
$antes = (Get-FileHash $origen -Algorithm SHA256).Hash
Move-Item -LiteralPath $origen -Destination $destino
$despues = (Get-FileHash $destino -Algorithm SHA256).Hash
if ($antes -ne $despues) { throw "Hash distinto tras mover: no continuar" }
```

Ninguna copia se borra. Nunca subir archivos `.sql` a GitHub.

### 12.4 Inventario Git actualizado

98 archivos: los 97 de la sección 7 más `vite.config.js` (grupo H). `public/sw.js` no se incluye como cambio de contenido: su eliminación del índice aparecerá como `D` en `git diff --cached --name-status`, y es esperada. No se incluyen `public/build/`, `public/workbox-*.js`, `storage/`, `.env` ni `*.sql`.

Comando para el grupo H actualizado (sustituye al de la entrega anterior):

```
git add -- vite.config.js docs/DEPLOY-01.md docs/deployment-production.md .gitignore
```

Los demás grupos (A a G) no cambian.

### 12.5 Recuperación sin rollback destructivo

Principio: la recuperación es restauración desde respaldo verificado más la versión de código compatible. No se usa `migrate:rollback` ni `down()` en producción.

1. Si el despliegue falla: no se toca la base operativa ni la remota.
2. Restaurar el respaldo verificado en una base aislada y comparar conteos y migraciones.
3. Redesplegar el commit anterior estable, o corregir hacia delante con un commit nuevo.
4. Si hay que devolver la base remota a un estado anterior, hacerlo con su respaldo verificado en una base nueva, y solo después de confirmar el contenido.
5. Registrar causa, commit y respaldo usados.

### 12.6 Estado de validaciones y cuentas

Confirmado por el usuario en Windows: suite SQLite de 1190 pruebas (1183 aprobadas, 0 fallos, 0 errores, 7 omitidas justificadas); DDL MySQL de 1 prueba (11 aserciones); MySQL timezone de 5 pruebas; índice `mechanics_user_id_unique` con Non_unique = 0; clave foránea `mechanics_user_id_foreign` confirmada; cero perfiles duplicados; cero registros residuales; índice temporal ausente. Base operativa sin cambios: 133 clientes, 154 vehículos, 2 usuarios, 3 servicios. ID 1 owner activo y ID 3 admin activo. Comprobación `Hash::check`: owner y admin sin `password123`. No repetir ni modificar.

### 12.7 Bloqueadores restantes

- P0: migración de las 2 fotos legadas y retirada del disco público (requiere autorización para `--retirar`).
- P0: base remota de Cloud sin verificar ni respaldar.
- P0: configuración de Cloud sin verificar (ver sección 7).
- P1: verificación de la PWA en Windows (sección 12.1) pendiente de ejecución.
- P1: `git rm --cached public/sw.js` y el commit, pendientes de autorización.
- Limitación conocida, no bloqueante: `down()` de la migración UNIQUE.

## 13. DEPLOY-01.4 · Manifest PWA y fotografías huérfanas

### 13.1 Causa raíz verificada en el código instalado

- `vite-plugin-pwa` 1.2.0 emite `manifest.webmanifest` en el outDir de Vite (`public/build/`) y lo añade a `workbox.additionalManifestEntries` con la URL `manifest.webmanifest` (raíz). Línea 133-142 de `node_modules/vite-plugin-pwa/dist/index.js`.
- `workbox-build` 7.4.0 (`lib/transform-manifest.js`) aplica `manifestTransforms` y después `additionalManifestEntriesTransform`, que vuelve a añadir todas las entradas adicionales. Por eso mi filtro en `manifestTransforms` no eliminaba la entrada: se aplicaba antes de que esa entrada se reinsertara.
- El `sw.js` generado contenía `{url:"manifest.webmanifest"}` porque la entrada se reinserta después del filtro.

### 13.2 Corrección mínima aplicada (`vite.config.js`)

- Eliminado el `manifestTransforms` sin efecto.
- Añadido el plugin `manifestRaizPwa`, que en `closeBundle` (solo en build) copia `public/build/manifest.webmanifest` a `public/manifest.webmanifest`. Si el origen no existe, el build falla.
- Así la entrada de precache existe en la raíz y el Service Worker se instala. La arquitectura PWA, el registro, `base`, `outDir`, `globPatterns` y las dependencias no cambian. `public/sw.js` no se edita a mano.
- Añadida la regla `/public/manifest.webmanifest` a `.gitignore` (copia generada, no se versiona).

### 13.3 Validación en Windows (PowerShell, raíz del proyecto)

```
npm run build
Test-Path public\manifest.webmanifest
node -e "const fs=require('fs');const s=fs.readFileSync('public/sw.js','utf8');const urls=[...s.matchAll(/url:\"([^\"]+)\"/g)].map(m=>m[1]);const faltan=urls.filter(u=>!fs.existsSync('public/'+u));console.log('entradas precache:',urls.length,'| faltan:',faltan.length?faltan.join(', '):'ninguna');"
Select-String -Path public\sw.js -SimpleMatch 'manifest.webmanifest'
php artisan serve
```

Con el servidor en `http://127.0.0.1:8000`:

```
Invoke-WebRequest http://127.0.0.1:8000/manifest.webmanifest -UseBasicParsing | Select-Object StatusCode
Invoke-WebRequest http://127.0.0.1:8000/sw.js -UseBasicParsing | Select-Object StatusCode
Get-ChildItem public\workbox-*.js
```

Esperado: `Test-Path` devuelve `True`; la comprobación de node muestra `faltan: ninguna`; los dos `StatusCode` son 200; DevTools → Application → Service Workers muestra el worker activado, sin error de precache 404. Una PWA instalada previamente debe actualizarse al nuevo worker al recargar.

No declarar aprobado hasta que estos comandos se ejecuten en Windows.

### 13.4 Selección de archivos de `app:migrate-private-media`

El comando procesa exclusivamente las rutas leídas de la base de datos en cuatro fuentes: `ClientPhoto::path`, `RepairOrderPhoto::path`, `Recepcion::photos` (JSON) y `FollowUp::evidence_photos` (JSON). Para cada ruta: valida la ruta, copia del disco `public` al disco `local` (`storage/app/private`) con el mismo path, verifica SHA-256, no sobrescribe conflictos y solo borra el origen con `--retirar`.

Consecuencia verificada: las dos ejecuciones devolvieron 0 en todos los contadores. Como cualquier ruta de la base que exista se contaría como copiada, ya migrada o faltante, el resultado 0 significa que ninguna de las cuatro fuentes tiene rutas de fotos. Eso confirma que el comando no referencia a los dos archivos.

Otras fuentes multimedia: `ToolMedia` usa el disco privado (`local`), `WarningLight` usa el disco `local`, y `Setting::logo_path` usa el disco público de forma intencional (logotipo). Ninguna de ellas usa el disco público para fotos de clientes.

### 13.5 Comprobación de huérfanas (solo lectura)

Hashes SHA-256 locales de las dos fotos (calculados sin modificarlas):
- `rS2mfcxRjhlW54eJTBkm2rBK8Pt02J19ivuFAFF8.jpg`: `c362602ec212a1530a0af09b7ddfb08c9db91f62067b194a1f4ea940304686c8`
- `sgTvl97LK6S2HLJyYWPROKwFaxoNYmRsVVzkKGb7.png`: `f4c9544c1c59a734bce4ff4b929ac20e03007787b10f5c15c3393f765a79dc02`

Búsqueda de referencias en toda la base, sin escribir ningún archivo (`mysqldump` por tubería y conteo de líneas coincidentes):

```
$ficheros = 'rS2mfcxRjhlW54eJTBkm2rBK8Pt02J19ivuFAFF8','sgTvl97LK6S2HLJyYWPROKwFaxoNYmRsVVzkKGb7'
mysqldump -u <usuario> -p --single-transaction --no-create-info mechanic_spa | Select-String -SimpleMatch $ficheros | Measure-Object | Select-Object -ExpandProperty Count
```

Esperado: `0` si son huérfanas. Si el número es mayor que 0, el volcado identifica la línea y la tabla de referencia; no modificar registros, y tratar la foto como referenciada (ver 13.6).

Consulta complementaria, también de solo lectura, sobre las tablas principales:

```sql
SELECT 'recepcions' AS origen, COUNT(*) AS referencias FROM recepcions WHERE photos LIKE '%rS2mfc%' OR photos LIKE '%sgTvl97%'
UNION ALL SELECT 'client_photos', COUNT(*) FROM client_photos WHERE path LIKE '%rS2mfc%' OR path LIKE '%sgTvl97%'
UNION ALL SELECT 'repair_order_photos', COUNT(*) FROM repair_order_photos WHERE path LIKE '%rS2mfc%' OR path LIKE '%sgTvl97%'
UNION ALL SELECT 'follow_ups', COUNT(*) FROM follow_ups WHERE evidence_photos LIKE '%rS2mfc%' OR evidence_photos LIKE '%sgTvl97%'
UNION ALL SELECT 'tool_media', COUNT(*) FROM tool_media WHERE path LIKE '%rS2mfc%' OR path LIKE '%sgTvl97%';
```

Si todas las referencias son 0 y el volcado da 0, los archivos son huérfanos.

### 13.6 Cuarentena (solo tras comprobación, respaldo verificado y autorización)

Si son huérfanos:
1. Verificar que el respaldo `C:\Respaldos\mechanic-spa\2026-11-30\storage` contiene los mismos hashes de 13.5.
2. Crear la carpeta de cuarentena fuera del repositorio y del disco público:

```
New-Item -ItemType Directory -Force C:\Cuarentena\mechanic-spa\2026-11-30\recepciones | Out-Null
```

3. Mover los dos archivos sin borrarlos y comprobar el hash en destino:

```
$origen = 'storage\app\public\recepciones\rS2mfcxRjhlW54eJTBkm2rBK8Pt02J19ivuFAFF8.jpg'
$destino = 'C:\Cuarentena\mechanic-spa\2026-11-30\recepciones\rS2mfcxRjhlW54eJTBkm2rBK8Pt02J19ivuFAFF8.jpg'
$antes = (Get-FileHash -LiteralPath $origen -Algorithm SHA256).Hash
Move-Item -LiteralPath $origen -Destination $destino
if ((Get-FileHash -LiteralPath $destino -Algorithm SHA256).Hash -ne $antes) { throw 'hash distinto: no continuar' }
```

Repetir para `sgTvl97LK6S2HLJyYWPROKwFaxoNYmRsVVzkKGb7.png`.

4. Comprobar que `GET /storage/recepciones/<archivo>` responde 404.
5. No transferir a Laravel Cloud: los archivos no se suben. La cuarentena y el respaldo se mantienen localmente.

Nada se elimina: la cuarentena conserva el archivo y el respaldo de la sección 1 permanece intacto. No se ejecuta `--retirar`.

Si se encuentra alguna referencia real: no mover el archivo. Se mantiene en el disco privado mediante `app:migrate-private-media` (sin `--retirar`) y se accede solo por `RecepcionController::foto` o el endpoint correspondiente, con autorización.

### 13.7 Archivos modificados en esta fase

- `vite.config.js`: eliminado el filtro sin efecto y añadido el plugin `manifestRaizPwa`.
- `.gitignore`: regla `/public/manifest.webmanifest`.
- `docs/DEPLOY-01.md`: esta sección.

Inventario Git: 98 archivos, sin cambios respecto a DEPLOY-01.3, porque `vite.config.js` y `.gitignore` ya estaban incluidos. El nuevo `public/manifest.webmanifest` es generado e ignorado, no entra al commit.

### 13.8 Bloqueadores restantes

- P0: copia de Cloud pendiente; `npm run build` y la validación de 13.3 no se han ejecutado en Windows tras este cambio.
- P0: decidir sobre las dos fotos según 13.5 (cuarentena o referencia real).
- P0: base remota de Cloud sin verificar ni respaldar; configuración de Cloud sin verificar.
- P1: `git rm --cached public/sw.js` y el commit, pendientes de autorización.

## 14. DEPLOY-01.4 (cierre) · Manifest y fotografías

### 14.1 Por qué `sw.js` sigue mostrando la entrada `manifest.webmanifest`

Es esperado con la solución adoptada. La entrada permanece en el precache porque el manifiesto debe seguir instalando la PWA. Lo que se corrige es que la ruta exista. El criterio de aceptación no es que la entrada desaparezca de `sw.js`, sino que `public/manifest.webmanifest` exista y que todas las entradas precacheadas existan.

Tu salida de PowerShell (línea 95 con `manifestTransforms`) corresponde a la versión anterior de `vite.config.js`. En el equipo de trabajo la versión actual contiene `manifestRaizPwa` y no contiene `manifestTransforms` en código. Antes de volver a compilar, confirmar en Windows:

```
Select-String -Path vite.config.js -SimpleMatch 'manifestRaizPwa'
Select-String -Path vite.config.js -SimpleMatch 'manifestTransforms'
```

Esperado: la primera devuelve una línea; la segunda, solo el comentario del bloque (línea 9). Si no ocurre así, el archivo no está sincronizado.

### 14.2 Causa y corrección definitivas (verificadas en código)

- `vite-plugin-pwa` 1.2.0 añade `manifest.webmanifest` a `workbox.additionalManifestEntries` (`dist/index.js`, líneas 133–142). El archivo se emite en `public/build/`.
- `workbox-build` 7.4.0 aplica `manifestTransforms` y después `additionalManifestEntriesTransform`, que reinserta las entradas adicionales (`lib/transform-manifest.js`). Un filtro de `manifestTransforms` no puede eliminarla.
- Conclusión: la entrada no puede excluirse con `manifestTransforms`. Se corrige la ruta: `manifestRaizPwa` copia `public/build/manifest.webmanifest` a `public/manifest.webmanifest` tras el build.

Se elige corregir la ruta en lugar de excluir el manifest porque: (1) la PWA sigue siendo instalable con su manifest; (2) no hay que cambiar la configuración de Workbox ni la arquitectura; (3) la copia es estática y no contiene datos de usuario.

Iconos del manifest: `/images/pwa-192x192.png`, `/images/pwa-512x512.png`, `/images/pwa-maskable-512x512.png` y `/images/pwa-apple-180x180.png` existen en `public/images/` y están precacheados. `start_url` es `/dashboard` y `scope` es `/`.

Privacidad del Service Worker (verificada en configuración): precache solo de `build/**/*.{js,css}` e `images/pwa-*.png`; sin caché de HTML ni de respuestas autenticadas; `navigateFallback: null`; `runtimeCaching` solo para fuentes de Bunny y `/build/`. No hay caché de información financiera, expedientes, fotografías, PDF, CSV ni datos de sesiones anteriores.

### 14.3 Validación del build (Windows, PowerShell)

```
npm run build
Test-Path public\manifest.webmanifest
node -e "const fs=require('fs');const s=fs.readFileSync('public/sw.js','utf8');const urls=[...s.matchAll(/url:\"([^\"]+)\"/g)].map(m=>m[1]);const faltan=urls.filter(u=>!fs.existsSync('public/'+u));console.log('entradas precache:',urls.length,'| faltan:',faltan.length?faltan.join(', '):'ninguna');"
Select-String -Path public\sw.js -SimpleMatch 'manifest.webmanifest'
php artisan serve
Invoke-WebRequest http://127.0.0.1:8000/manifest.webmanifest -UseBasicParsing | Select-Object StatusCode
Invoke-WebRequest http://127.0.0.1:8000/sw.js -UseBasicParsing | Select-Object StatusCode
Get-ChildItem public\workbox-*.js
```

Esperado: `Test-Path` devuelve `True`; el recuento muestra `faltan: ninguna` (85 entradas); la última línea de `Select-String` muestra la entrada `manifest.webmanifest` (esperada); los dos códigos son 200; `workbox-*.js` existe. Después, DevTools → Application → Service Workers debe mostrar el worker activado, sin error de precache 404. La actualización de una PWA instalada previamente se comprueba recargando la página.

No declarar aprobado hasta ejecutar estos comandos con la versión sincronizada.

### 14.4 Fotografías: funcionamiento de `MigratePrivateMedia`

Procesa solo rutas leídas de la base en cuatro fuentes (`ClientPhoto`, `RepairOrderPhoto`, `Recepcion::photos` y `FollowUp::evidence_photos`). Copia con el mismo path del disco público al privado, verifica SHA-256 y no sobrescribe. Con `--retirar` borra el origen solo tras verificar. Los dos ejecuciones con todos los contadores en 0 confirman que ninguna de esas fuentes contiene estas rutas.

Verificado en el esquema: las únicas tablas con rutas de archivo son `client_photos`, `repair_order_photos`, `tool_media` (rutas), `recepcions` y `follow_ups` (JSON), además de `settings.logo_path` y `warning_lights.custom_icon_path`. `recepcion_items` no tiene columnas de archivo.

### 14.5 Consultas de referencias (solo lectura)

Ejecutar sobre `mechanic_spa` (operativa), sin modificar datos:

```sql
SELECT 'recepcions' AS origen, COUNT(*) AS referencias FROM recepcions
 WHERE photos LIKE '%rS2mfcxRjhlW54eJTBkm2rBK8Pt02J19ivuFAFF8%' OR photos LIKE '%sgTvl97LK6S2HLJyYWPROKwFaxoNYmRsVVzkKGb7%'
UNION ALL SELECT 'client_photos', COUNT(*) FROM client_photos
 WHERE path LIKE '%rS2mfcxRjhlW54eJTBkm2rBK8Pt02J19ivuFAFF8%' OR path LIKE '%sgTvl97LK6S2HLJyYWPROKwFaxoNYmRsVVzkKGb7%'
UNION ALL SELECT 'repair_order_photos', COUNT(*) FROM repair_order_photos
 WHERE path LIKE '%rS2mfcxRjhlW54eJTBkm2rBK8Pt02J19ivuFAFF8%' OR path LIKE '%sgTvl97LK6S2HLJyYWPROKwFaxoNYmRsVVzkKGb7%'
UNION ALL SELECT 'follow_ups', COUNT(*) FROM follow_ups
 WHERE evidence_photos LIKE '%rS2mfcxRjhlW54eJTBkm2rBK8Pt02J19ivuFAFF8%' OR evidence_photos LIKE '%sgTvl97LK6S2HLJyYWPROKwFaxoNYmRsVVzkKGb7%'
UNION ALL SELECT 'tool_media', COUNT(*) FROM tool_media
 WHERE path LIKE '%rS2mfcxRjhlW54eJTBkm2rBK8Pt02J19ivuFAFF8%' OR path LIKE '%sgTvl97LK6S2HLJyYWPROKwFaxoNYmRsVVzkKGb7%'
UNION ALL SELECT 'settings', COUNT(*) FROM settings
 WHERE logo_path LIKE '%rS2mfcxRjhlW54eJTBkm2rBK8Pt02J19ivuFAFF8%' OR logo_path LIKE '%sgTvl97LK6S2HLJyYWPROKwFaxoNYmRsVVzkKGb7%';
```

Búsqueda completa en el volcado, sin crear archivos:

```
$ficheros = 'rS2mfcxRjhlW54eJTBkm2rBK8Pt02J19ivuFAFF8','sgTvl97LK6S2HLJyYWPROKwFaxoNYmRsVVzkKGb7'
mysqldump -u <usuario> -p --single-transaction --no-create-info mechanic_spa | Select-String -SimpleMatch $ficheros | Measure-Object | Select-Object -ExpandProperty Count
```

Huérfanas: todas las consultas en 0 y el volcado en 0. Si alguna referencia es mayor que 0, no se mueven: se usa el procedimiento de migración privada (14.4, sin `--retirar`) y el acceso queda por los endpoints autorizados.

### 14.6 Cuarentena (solo tras autorización)

Destino: `C:\Respaldos\mechanic-spa\2026-11-30\cuarentena-media`. Ejecutar desde la raíz del proyecto.

```
$base = 'C:\Respaldos\mechanic-spa\2026-11-30'
$respaldo = "$base\storage\app\public\recepciones"
$cuarentena = "$base\cuarentena-media"
$archivos = @('rS2mfcxRjhlW54eJTBkm2rBK8Pt02J19ivuFAFF8.jpg', 'sgTvl97LK6S2HLJyYWPROKwFaxoNYmRsVVzkKGb7.png')
$origenDir = 'storage\app\public\recepciones'

# 1. Respaldo presente y SHA-256 del origen igual al respaldo
foreach ($a in $archivos) {
    if (-not (Test-Path -LiteralPath "$respaldo\$a")) { throw "falta respaldo: $a" }
    $o = (Get-FileHash -LiteralPath "$origenDir\$a" -Algorithm SHA256).Hash
    $r = (Get-FileHash -LiteralPath "$respaldo\$a" -Algorithm SHA256).Hash
    if ($o -ne $r) { throw "hash distinto entre origen y respaldo: $a" }
}

# 2. Sin sobrescritura: el destino no debe existir
New-Item -ItemType Directory -Force -Path $cuarentena | Out-Null
foreach ($a in $archivos) {
    if (Test-Path -LiteralPath "$cuarentena\$a") { throw "ya existe en cuarentena: $a" }
}

# 3. Mover (no borrar) y verificar hash en destino
foreach ($a in $archivos) {
    $hash = (Get-FileHash -LiteralPath "$origenDir\$a" -Algorithm SHA256).Hash
    Move-Item -LiteralPath "$origenDir\$a" -Destination "$cuarentena\$a"
    if ((Get-FileHash -LiteralPath "$cuarentena\$a" -Algorithm SHA256).Hash -ne $hash) { throw "hash distinto tras mover: $a" }
}
```

Comprobaciones posteriores:

```
Test-Path storage\app\public\recepciones\rS2mfcxRjhlW54eJTBkm2rBK8Pt02J19ivuFAFF8.jpg   # False
Test-Path storage\app\public\recepciones\sgTvl97LK6S2HLJyYWPROKwFaxoNYmRsVVzkKGb7.png   # False
Test-Path public\storage     # si existe, su destino debe ser storage\app\public; no debe contener recepciones
Invoke-WebRequest http://127.0.0.1:8000/storage/recepciones/rS2mfcxRjhlW54eJTBkm2rBK8Pt02J19ivuFAFF8.jpg -UseBasicParsing   # esperado 404
```

Nota: en este equipo no existe `public/storage` (no se ha ejecutado `storage:link`). Por eso el 404 solo prueba que la ruta no está servida; el criterio real es que el archivo ya no esté en `storage\app\public\recepciones`.

Laravel Cloud: no se transfiere. `storage/` está fuera de Git y la cuarentena vive en `C:\Respaldos`, así que ninguna copia se incluye en el despliegue. El disco público de Cloud debe comprobarse por separado.

No se elimina nada. `--retirar` no se ejecuta.

### 14.7 Archivos modificados en esta fase

- `vite.config.js`: versión sincronizada (manifestRaizPwa, sin manifestTransforms).
- `.gitignore`: regla `/public/manifest.webmanifest`.
- `docs/DEPLOY-01.md`: secciones 13 y 14.

Inventario Git: 98 archivos, sin cambios respecto a DEPLOY-01.3.

### 14.8 Veredicto para consolidación

NO-GO todavía. Única condición pendiente: ejecutar `npm run build` con la versión sincronizada de `vite.config.js` y obtener `faltan: ninguna` y `public/manifest.webmanifest` presente. Cumplido eso, GO para consolidación. Las fotografías no bloquean el commit: no están en Git y su decisión es de cuarentena, no de commit.
