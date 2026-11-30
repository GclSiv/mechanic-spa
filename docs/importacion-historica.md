# Importación histórica (fase 1: preview / dry-run)

Estado: **solo preview**. No escribe en `clients`, `vehicles`, `client_fiscal_profiles`, `legacy_service_orders`, `legacy_import_references`, `repair_orders` ni `payments`.

## Acceso

- Ruta: `GET /importaciones/historico` y `POST /importaciones/historico/preview`.
- Middleware: `auth`, `role:admin` (incluye owner), `module:importar_clientes`. Mecánico recibe 403.

## Formatos

- Solo CSV (`.csv` / `.txt`, máximo 5 MB, 2000 filas por archivo). Delimitador detectado en la primera línea.
- Archivos binarios OLE (`.xls`) se rechazan. Soportar `.xls` requiere agregar `phpoffice/phpspreadsheet`; no está instalado y queda como decisión pendiente.
- Fuentes en la UI: Banco Caja (obligatorio, maestro cliente-vehículo) y Órdenes históricas (opcional). Clientes CSV y clientes2 existen solo en backend por compatibilidad; la UI no los ofrece. La plantilla de /clientes/importar no se usa aquí.
- Los archivos no se guardan en disco permanentemente ni se registran en logs. Solo se muestran nombres de campo y conteos.

## Normalización (`App\Support\Historico\Normalizador`)

- RFC: sin espacios, mayúsculas; 12 caracteres moral, 13 física; genéricos `XAXX010101000` y `XEXX010101000` no sirven como identificador; formato inválido se conserva y se reporta.
- Correo: minúsculas; inválido no se usa para comparar.
- Teléfono: se conserva el original; se compara por últimos 10 dígitos; placeholders (`111111`, `0000000000`) no se usan.
- País: MEXICO / MÉXICO / México → MX; desconocido se reporta.
- Placa: sin espacios ni guiones; placeholders explícitos o caracteres repetidos no sirven.
- VIN: 17 caracteres válidos (sin I, O, Q) sirven; placeholders y series que no son VIN se conservan sin deduplicar.
- Año: 4 dígitos entre 1950 y el año siguiente. Kilometraje y montos: números sin separadores.

## Categorías

- Clientes: `new`, `safe_match`, `possible_match`, `conflict`, `invalid`, `test_record`.
- Vehículos: `new`, `safe_match`, `possible_match`, `conflict`, `invalid`.
- Órdenes: `new`, `already_imported`, `duplicate_source_row`, `invalid`.

Los nombres de prueba (`PRUEBA`, `TEST`, `DEMO`, `EJEMPLO`) se marcan como `test_record`; nunca se eliminan automáticamente.

## Deduplicación

- Cliente: coincidencia por RFC válido (de `clients.rfc` y `client_fiscal_profiles.rfc`), correo válido, teléfono válido o referencia legacy. Varias coincidencias con RFC distinto producen `conflict`. Un RFC genérico nunca deduplica.
- Coincidencia segura (`safe_match`) requiere señal fuerte y nombre compatible.
- Vehículo: VIN válido o placa válida; si apunta a un vehículo de otro cliente, `conflict`.
- Órdenes: folio de `Folio Operación` repetido en el archivo → `duplicate_source_row`; folio ya presente en `legacy_service_orders` → `already_imported`.

## Advertencias relevantes

`rfc_formato_invalido`, `rfc_generico`, `email_invalido`, `telefono_placeholder`, `telefono_corto`, `pais_desconocido`, `placa_placeholder`, `vin_placeholder`, `serie_no_vin`, `anio_invalido`, `kilometraje_invalido`, `estatus_facturada_sin_cfdi`, `orden_cancelada`, `total_no_cuadra`, `duplicate_source_row`, `cliente_legacy_no_encontrado`, `vehiculo_legacy_no_encontrado`.

`estatus_facturada_sin_cfdi` indica que la orden figura como facturada en el origen pero no existe CFDI en el sistema. El preview no genera ni valida CFDI.

## Privacidad

- La página solo la ve owner/admin; no se loguean filas completas.
- Las rutas de archivos locales no aparecen en la respuesta.
- Los tests usan fixtures sintéticos.

## Fuera de esta fase

- Importación definitiva (botón deshabilitado: "Importación definitiva se habilitará después de validar el preview.").
- Soporte `.xls` (decisión pendiente).
- Confirmación del formato de fecha (se asume `m/d/Y H:i:s`, con fallback `m/d/Y`).
- Eliminación de columnas legacy de `clients` tras respaldo.
- UNIQUE sobre RFC o VIN tras limpieza de datos.

## Clientes desde Banco Caja

- Banco genera una entrada de cliente por clave legacy (`Clave`), aunque tenga una fila por vehículo. Las filas del mismo cliente se agrupan.
- Encabezados esperados en Banco: `Clave`, `Razón Social`, `RFC`, `Vehículo ID`, `Placas`, `No Serie`, `Marca`, `Modelo`, `Ano`, `Odometro` (y opcionalmente `Email`, `Teléfono`, `País`). Si falta `Clave` o `Razón Social`, aparece una advertencia `encabezado_*_no_encontrado`.
- Nombre o RFC distintos entre filas del mismo cliente => `conflict` (`nombre_inconsistente_entre_filas` / `rfc_inconsistente_entre_filas`). No se elige una fila arbitrariamente.
- Correo o teléfono distintos entre filas => advertencia, no conflicto.
- Los vehículos siguen siendo una fila por vehículo.

## Órdenes y precedencia

- Folio: encabezado `Folio Operación` (clave normalizada `foliooperacion`).
- Orden de clasificación: `invalid` (sin folio) > `already_imported` > `duplicate_source_row` > `new`.

## Pruebas manuales (Windows)

1. Ejecuta `php artisan test --filter=HistoricalImport` y `npm run build`.
2. Si la UI no refleja cambios: rebuild, hard refresh (Ctrl+F5), desregistra el service worker de `mechanic-spa.test` en DevTools > Application, y luego "Clear site data".
3. No se modificó la estrategia PWA; estos pasos son solo para descartar caché.
4. Entra desde el menú Administración > Importación histórica, selecciona `Banco Caja - Sheet.csv`, confirma que "Analizar archivos" se habilita, agrega `ORDENES DE SERVICIO - Sheet.csv`, analiza y confirma que `Importar` sigue deshabilitado.

## Fase 2: importación definitiva (controlada e idempotente)

- Ruta: `POST /importaciones/historico/importar` (owner/admin, módulo `importar_clientes`).
- El import vuelve a analizar los mismos archivos con el preview y exige que las huellas SHA-256 enviadas coincidan con las del último análisis. Si cambiaron, se rechaza.
- Requiere confirmación explícita: `CONFIRMAR IMPORTACIÓN HISTÓRICA` (checkbox + botón en la UI).
- Clientes: se crean solo `new`; `safe_match` se vincula sin duplicar. `conflict`, `possible_match`, `invalid` y `test_record` no se importan.
- RFC real repetido (en BD o dentro del mismo lote) bloquea el registro. RFC genéricos se pueden repetir y no generan perfil fiscal.
- Perfil fiscal: se crea solo para RFC real de cliente nuevo. Para `safe_match`, solo si el RFC no pertenece a otro cliente.
- Vehículos: solo `new` con cliente resuelto, placa y año válidos, y sin placa ni VIN existentes. Se crean con `identifier_type` `vin` o `serial`.
- Órdenes: solo a `legacy_service_orders` (sin `repair_orders`, recepciones, cotizaciones, pagos ni CFDI). `Facturada` es estado legacy.
- Idempotencia: cada entidad se busca en `legacy_import_references` (`sistema_anterior`, `cliente|vehiculo|orden`, `legacy_key`) antes de crearse.
- Transacción: todo el lote va en una sola `DB::transaction`. Cualquier excepción revierte todo.
- Lote: `HIST-AAAAMMDD-NNN` guardado en `import_batch` de las referencias y en `raw_metadata` de las órdenes.
- Pendiente: kilometraje histórico no se persiste (no hay ubicación apropiada); vehículos `safe_match` no se reutilizan todavía; el número de lote no es seguro ante importaciones concurrentes.
