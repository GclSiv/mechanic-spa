# Auditoría de datos reales y preparación fiscal

Estado: AUDITORÍA VALIDADA / IMPLEMENTACIÓN FISCAL-READY EN PROGRESO

Este documento es una auditoría previa a implementación. No es una especificación final cerrada. Recoge lo observado en los archivos históricos y las decisiones provisionales de arquitectura. Ningún cambio de código, migración o importación se derivó de él en esta fase.

## 1. Alcance y fuentes

Se analizaron cuatro archivos de Excel exportados del sistema anterior (clientes, clientes2, ordenes, banco) y una Constancia de Situación Fiscal (CSF) de persona física, usada solo como referencia para entender la estructura fiscal del emisor. La CSF no se reproduce en este documento.

La conversión a CSV se hizo con LibreOffice, y el análisis con herramientas de texto y Perl. Las cifras indicadas deben confirmarse con los originales.

## 2. Estructura observada en los archivos históricos

| Archivo | Filas de datos | Columnas | Contenido real |
|---|---|---|---|
| clientes.xls | 144 | 50 | Maestro de clientes |
| clientes2.xls | 249 | 51 | Export de órdenes; idéntico byte a byte a ordenes.xls |
| ordenes.xls | 249 | 51 | Órdenes con totales de cabecera |
| banco.xls | 178 | 35 | Maestro cliente-vehículo (137 claves distintas) |

Hallazgos relevantes:

- `clientes2` no es un archivo de clientes sino un duplicado del export de órdenes.
- `banco` no contiene movimientos bancarios ni de caja. Es un maestro de clientes con datos de vehículo.
- Solo se convirtió la primera hoja de cada `.xls`. No se han verificado los nombres ni el número de hojas.

## 3. Mapeo de clientes

Del archivo clientes:

- Todas las filas tienen `Activo = 1`.
- La columna `Tipo` está vacía en todas las filas.
- La CURP está vacía en todas las filas y no se importa.
- Comentario y correo de CFDI están vacíos.
- RFC vacío en 1 fila; celular vacío en 25 filas; correo vacío en 121 filas.
- Régimen fiscal informado en 39 filas (códigos 601, 603, 612, 625, 626).
- Uso CFDI informado en 39 filas (G01 y G03).
- Forma de pago informada en 29 filas (01, 03, 04, 28).
- Estado informado en 52 filas.
- El país aparece con dos grafías (MEXICO y MÉXICO) y debe normalizarse.

Matriz de mapeo provisional. Las acciones permitidas son importar directo, normalizar, deduplicar, crear campo nuevo, conservar como nota o ignorar.

| Origen | Destino propuesto | Acción |
|---|---|---|
| Clave | código de importación | conservar como referencia legacy |
| Razón Social | nombre (persona) o razón social (moral) | normalizar |
| RFC | rfc | normalizar a mayúsculas, sin sobrevalidar |
| Teléfono / Celular | phone | normalizar; descartar marcadores como "111111" |
| Email | email | normalizar a minúsculas |
| Dirección, Colonia, CP, Ciudad, Estado | address y ubicación | importar directo |
| Régimen fiscal | fiscal_regime_code | crear campo nuevo |
| Uso CFDI | cfdi_use_code | crear campo nuevo |
| Forma de pago | nota o valor por defecto de factura | conservar como nota |
| CURP | — | ignorar |
| Límite de crédito, días de crédito, compras | — | conservar como nota |
| Fecha de alta | created_at | importar directo |
| Comentario, horario de pagos, vendedor | — | ignorar |

## 4. Estado actual del modelo

Según la migración de clientes y el modelo `Client`, la tabla `clients` tiene `first_name`, `last_name`, `email`, `phone`, `address`, `rfc`, `country` y `client_status_id`. No tiene campos fiscales.

La misma migración contiene columnas de vehículo (`plate`, `vin`, `brand_id`, `vehicle_model_id`, `engine`, `year`, `miles`). Falta confirmar si pertenecen a una tabla `vehicles` dentro de ese archivo o si son restos legados. `settings` tiene `company_name`, `address`, `email`, `phone`, `license_number`, `logo_path`, `clauses` y colores, pero no campos fiscales. No se ha revisado `settings` completo.

## 5. Estrategia de deduplicación

Orden de prioridad:

1. RFC exacto, excluyendo los genéricos XAXX010101000 y XEXX010101000.
2. Correo normalizado.
3. Teléfono normalizado.
4. Nombre más teléfono.
5. Revisión manual.

No se deduplica solo por nombre.

Hallazgos:

- Un RFC de persona física aparece dos veces en clientes y coincide con el de la CSF del emisor. Debe revisarse si es un cliente registrado por error.
- Dos correos aparecen repetidos y afectan 8 filas en clientes.
- Ocho teléfonos aparecen repetidos y afectan 22 filas en clientes. Incluye un marcador "111111".
- En banco, el RFC se repite porque un mismo cliente tiene varios vehículos. Eso no es duplicidad de cliente.
- Hay nombres repetidos, incluido "Prueba1", que parece un registro de prueba y debe excluirse.

## 6. Tratamiento de vehículos

Los datos de vehículo aparecen en órdenes y en banco (placas, número de serie, marca, modelo, año, color, odómetro). Son la fuente para la tabla de vehículos.

Deduplicación propuesta: primero por número de serie, luego por placa, y revisión manual si no coinciden.

Hay valores marcadores que no deben importarse como datos reales: placas "xxxxxx", números de serie "xxxxxxxxx" y "00000000000", y cadenas de prueba como "123456789".

Pendiente: revisar la estructura actual de la tabla `vehicles` antes de decidir el mapeo.

## 7. Estrategia para órdenes históricas

Opciones evaluadas:

- A. Importar como órdenes normales.
- B. Tabla legacy separada.
- C. Híbrido: cabecera legacy con referencia a cliente y vehículo.

Recomendación provisional: B, o C con cabecera legacy. El export solo trae totales de cabecera y no trae líneas de conceptos, así que importar como órdenes normales obligaría a inventar conceptos. No se crean cotizaciones, pagos ni recibos a partir de estos datos.

Los totales y estatus se conservan como snapshot legacy sin alterar saldos. El estatus "Facturada" (178 filas) no debe convertirse en factura CFDI porque no existen UUID. El campo Comprobante contiene valores distintos por fila y debe tratarse como referencia legacy.

Las órdenes tienen 6 filas sin cliente y 31 sin estatus; se tratan aparte.

## 8. Banco / Caja

El archivo llamado Banco Caja no contiene movimientos. Por eso no se importa como payments.

Opciones evaluadas: A (payments), B (tabla histórica separada), C (saldo de apertura), D (no importar). Para pagos, la opción aplicable es D. A2 usa `payments` como fuente financiera y no debe alterarse con datos legacy.

Los datos de vehículo que contiene se tratan en la sección 6.

## 9. Preparación fiscal de clientes

Campos propuestos (nombres provisionales, no definitivos):

- `requires_invoice` (booleano, por defecto falso)
- `person_type` (física / moral, o nulo)
- `rfc` (ya existe)
- `fiscal_name`
- `fiscal_regime_code`
- `fiscal_zip_code`
- `cfdi_use_code`

La dirección fiscal se separa de la operativa. La forma de pago, el método de pago y el objeto de impuesto no son atributos fijos del cliente: pertenecen a cada factura o pago.

## 10. Separación entre datos operativos y fiscales

Los datos operativos (nombre de contacto, teléfono, dirección de servicio, historial de órdenes) y los datos fiscales (RFC, razón social fiscal, régimen, código postal fiscal, uso CFDI) se mantienen separados. Un cliente puede tener datos operativos sin requerir factura.

## 11. Catálogos SAT

Arquitectura recomendada: híbrida.

- Enum o configuración para valores cerrados del sistema (`person_type`, `requires_invoice`).
- Tablas `sat_regimenes_fiscales` y `sat_usos_cfdi` para catálogos que cambian en el tiempo, cargadas después.

Por ahora los códigos solo se validan por formato. No se descargan catálogos en esta fase. Códigos observados en datos (no confirmados contra catálogo oficial): regímenes 601, 603, 612, 625, 626; uso CFDI G01, G03; formas de pago 01, 03, 04, 28.

## 12. Principio de snapshot fiscal para CFDI

Cada factura futura debe guardar copia por valor de RFC, nombre fiscal, régimen, código postal fiscal y uso CFDI en el momento de emisión. Un cambio posterior en el cliente no altera facturas ya emitidas.

## 13. Datos del emisor y settings

La CSF utilizada como referencia corresponde a una persona física con actividad económica principal de reparación mecánica y régimen de actividades empresariales. Las órdenes históricas usan el nombre de sucursal "JVL MECÁNICA INTEGRAL" y un usuario de registro distinto.

Decisión pendiente: quién es el emisor fiscal (persona física o moral, nombre comercial, domicilio fiscal). No se asume en este documento. Los datos del emisor deben ir a `settings` solo después de esa decisión.

## 14. Diseño del importador (propuesta)

Flujo: subir archivo, prevalidar (formato, hojas, columnas obligatorias), normalizar, detectar duplicados, mostrar vista previa con reporte de conflictos, importar en transacción, y generar reporte final. Nada se escribe antes de confirmar la vista previa.

## 15. Seguridad y privacidad

Los archivos contienen datos personales de clientes (teléfonos, correos, direcciones). Solo se importan los campos con uso operativo o fiscal demostrado.

La CURP no se almacena porque los archivos de clientes no la contienen y no hay uso demostrado. La CSF no se almacena completa; solo se extraen los campos fiscales necesarios para el emisor, y solo tras la decisión de la sección 13.

No se copian en este documento: CURP, sellos digitales, cadenas originales ni domicilios fiscales completos de personas.

## 16. Decisiones todavía pendientes

1. Confirmar las hojas originales de los archivos Excel (solo se convirtió la primera).
2. Confirmar que `clientes2` debe descartarse por ser duplicado del archivo de órdenes.
3. Revisar completamente `settings`.
4. Revisar la estructura actual de `vehicles`.
5. Confirmar el emisor fiscal real.
6. Resolver los registros duplicados o conflictivos (RFC repetido, correos y teléfonos repetidos, registro "Prueba1").
7. Decidir la estructura definitiva para el historial de órdenes legacy (opción B o C).
8. Confirmar los códigos SAT contra catálogos oficiales antes de implementar facturación.

## 17. Hallazgos confirmados en la base viva

Conteos de la base `mechanic_spa` verificados en solo lectura. No incluyen datos personales.

- clients: 7 registros; 7 con RFC; 7 con teléfono; 4 con correo; 2 con vehículos.
- vehicles: 2 registros; 2 con placa; 2 con VIN; sin placas, VIN ni identificadores duplicados.
- client_fiscal_profiles: 6 perfiles; 0 perfiles huérfanos.
- RFC repetidos entre perfiles: 2 valores, uno con 3 perfiles de 3 clientes distintos y otro con 2 perfiles de 2 clientes distintos. Son datos de desarrollo y requieren limpieza posterior.
- Columnas legacy de vehículo en clients (plate, vin, brand_id, vehicle_model_id, engine, miles, etc.): sin datos en los 7 clientes actuales. Son candidatas a eliminación en una migración posterior, después de respaldo y validación.
- Hay una persona moral real registrada en los datos actuales.

## 18. Estado de implementación fiscal-ready

Migraciones creadas (no ejecutadas aún en Windows):

- `2026_12_01_000001_add_historical_identity_to_clients_table`: agrega `client_type` y `business_name` nullable; `last_name` y `phone` pasan a nullable.
- `2026_12_01_000002_extend_client_fiscal_profiles_table`: agrega `fiscal_regime_code`, `fiscal_zip_code`, `cfdi_use_code` e `is_default`. Sin UNIQUE sobre RFC.
- `2026_12_01_000003_add_regimen_fiscal_code_to_settings_table`: agrega `regimen_fiscal_code`. Se conserva `regimen_fiscal`.
- `2026_12_01_000004_create_legacy_import_references_table`: UNIQUE compuesto (source_system, source_entity, legacy_key).
- `2026_12_01_000005_create_legacy_service_orders_table`: cabecera histórica sin relación con pagos ni órdenes activas.

Decisiones de diseño:

- Persona moral: `business_name` guarda la razón social y `last_name` queda null. `first_name` sigue NOT NULL y se llena con la razón social, para no romper búsquedas ni la restricción actual.
- Los formularios de alta no se relajaron. La recepción ya acepta teléfono nulo en su request, así que no hubo cambio de UI.
- El importador histórico todavía no está implementado. `ImportClientsAction` se mantiene sin cambios.
- No se implementó facturación.

Contrato de snapshot para CFDI: una factura futura debe copiar RFC, `razon_social`, `fiscal_regime_code`, `fiscal_zip_code` y `cfdi_use_code` en el momento de timbrar, y nunca leerlos después del cliente.

Pendientes antes de importar:

1. Limpiar los RFC repetidos de desarrollo y decidir si se agrega UNIQUE.
2. Resolver el conflicto de identidad de la persona moral.
3. Eliminar columnas legacy de clients en una migración posterior, con respaldo.
4. Confirmar el catálogo SAT de régimen y uso CFDI antes de facturar.
