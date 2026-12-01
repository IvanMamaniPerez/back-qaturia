# Estado del motor comercial y preparación del frontend

Fecha: 2026-12-01. Referencia: [plan backend v1.1](../PLN-BACK-QATURIA-MOTOR-COMERCIAL-V1_1.md). Este informe describe código implementado y verificaciones del backend; las pruebas con el capturador real de Desktop/Android siguen siendo una entrega del consumidor.

## Qué existe actualmente

El backend recibe comentarios canónicos de QAT-04, interpreta texto mediante reglas, conserva revisiones, identifica múltiples intenciones y entidades con polaridad, consulta el catálogo CRM del negocio y proyecta demanda. Funciona sin catálogo, imágenes, video o LLM. Una intención de compra no crea una venta, reserva de stock, comprobante, pago validado ni mensaje público.

La identificación exacta de variantes depende de una referencia inequívoca de catálogo, como su código o alias único. Una descripción aproximada, color y talla aislados o «esa» no garantizan identificar la variante. Los candidatos aproximados permanecen sugeridos; falta ampliar y medir la resolución combinada de atributos y las referencias temporales más complejas. Recibir imágenes tampoco habilita reconocimiento visual de productos: estas imágenes son evidencia disponible para revisión o una integración de visión posterior.

| Hito del plan | Implementado | Pendiente para cerrar el alcance completo |
|---|---|---|
| B0 | Ingesta canónica durable; ACK independiente; procesamiento después del commit; pruebas HTTP y PostgreSQL | E2E con el frontend/capturador y una transmisión externa real. No declarar QAT-04 completado solo por estas pruebas |
| B1 | Taxonomía, DTO y OpenAPI; 26 muestras sintéticas versionadas; evaluador y métricas de regresión | Corpus real autorizado, desidentificado, anotado por personas y separado por sesión/autor; holdout independiente y umbrales aprobados |
| B2 | Normalización `es-PE`, lexicón, reglas multilabel, entidades, spans Unicode, negación, jobs, reintentos y revisiones idempotentes | Ampliar cobertura lingüística con errores del piloto; no hay modelo entrenado ni precisión de producción demostrada |
| B3 | Códigos/alias exactos; FTS/trigram PostgreSQL; candidatos; contexto anterior del mismo autor; demanda y feedback auditado | Resolución avanzada de variantes por atributos y grupos de productos; contexto de episodio/producto activo y referencias tardías; benchmark de catálogo real |
| B4 | Política opcional; consentimiento/capacidad con TTL; solicitudes durables; presupuesto; expiración y cancelación; plan de 1 o 3 fotogramas | Medir utilidad y falsas solicitudes con comentarios reales; agrupación anterior a la captura cuando exista contexto verificable |
| B5 | Polling incremental, ACK, resultado idempotente, lectura y correcciones; pruebas de circuito HTTP/worker | Integración del consumidor, capturador/índice temporal, UI de revisión y E2E real; Reverb comercial solo sería una mejora de notificación |
| B6 | Tickets de upload privados; recepción JPEG/PNG/WebP; validación de bytes/hash; deduplicación exacta y visual; asociaciones; lectura autenticada; retención y purga | UI/endpoint de retiro manual por el dueño si se requiere; afinar retención y cuotas de bytes con datos del piloto; almacenamiento remoto cuando corresponda |
| B7 / N7–N10 / sección 3B | Abstención y router que explica por qué no llama a un LLM | Clasificador ligero, embeddings/fonética experimentales, proveedor LLM, microbatches, presupuestos/ledger, entrenamiento revisado, visión y automatizaciones con permisos externos |

La configuración comercial de despliegue permanece en `config/commercial.php` y `.env`; no se ha añadido una tabla administrativa de políticas por negocio ni un panel de configuración. `business_overrides` ya existe para opciones específicas soportadas por el motor. No hay proveedor LLM ejecutándose aunque se cambie su modalidad a `shadow` u `opt_in`.

## Evidencia de imágenes implementada en esta entrega

Una solicitud nueva tiene `capturePolicyVersion=evidence-v2`, `storagePolicy=private_upload` y `capture`, la lista exacta de posiciones y offsets que debe resolver el dispositivo. El plan queda guardado en la solicitud; cambiar configuración después no altera los comandos ya emitidos.

- Duración del intervalo solicitado **menor de 3000 ms**: una imagen `middle`.
- Duración **desde 3000 ms**, incluido ese límite: `start`, `middle` y `end`.
- El punto medio es `floor((relativeStartMs + relativeEndMs) / 2)`.
- El intervalo predeterminado sigue siendo de −5000 a +3000 ms respecto de `target.anchorAt`: se solicitan −5000, −1000 y +3000 ms. La regla de ventana corta se aplica a la duración del intervalo de evidencia solicitado, no a la duración total del LIVE.
- El dispositivo debe esperar al último instante requerido, mapear el reloj al índice multimedia y conservar su buffer. El backend no captura la pantalla ni obtiene video por activar una variable.
- Cada captura informa `offsetMs` y calidad `exact` o `estimated`; se rechaza `unmapped` en un upload exitoso. Se admite desviación máxima de 1000 ms del punto solicitado, siempre dentro del intervalo. Si no puede mapearlo o ya no hay medio, debe comunicar un resultado de fallo tipado.

Los archivos se guardan fuera de los directorios públicos y fuera de `live_events`. No se reciben videos, HLS URLs, imágenes base64, rutas locales ni una URL arbitraria para descargar contenido. Los formatos aceptados son JPEG, PNG y WebP; máximo **5 MiB**, 4096×4096 y 16 megapíxeles. El servidor comprueba formato, decodificación, dimensiones y SHA-256 real antes de guardar.

La solicitud dura 120 segundos desde la recepción del comentario. El anuncio de capacidad dura 45 segundos: el frontend debe renovarlo, por ejemplo cada 20–30 segundos mientras tiene consentimiento y fuente disponible. `remainingCaptures` conserva su significado de **solicitudes/episodios disponibles**, no cantidad de imágenes; un comando consume una unidad y puede pedir tres fotogramas. El máximo actual es 100 solicitudes por sesión. No hay un límite acumulado de bytes por negocio implementado.

Las solicitudes antiguas con `capture_plan=null` conservan `local_only` y el resultado `captured_local`. Las nuevas solo pueden terminar exitosamente como `uploaded` cuando todas las posiciones requeridas están asociadas a imágenes disponibles. También pueden terminar en un fallo tipado sin perder la interpretación ni las señales de demanda.

## Cómo se evita duplicar almacenamiento y transferencias

Antes de subir cada imagen, el capturador consulta `images/prepare` con el SHA-256 de los bytes que tiene localmente. Puede añadir una huella visual y una firma de color. Si existe una imagen equivalente dentro del ámbito permitido, el backend crea la asociación y devuelve `uploadRequired=false`; **no se envían nuevamente los bytes**.

Para reutilizar se exige el mismo negocio, sesión, conector, epoch y generación del stream, intervalos de evidencia superpuestos y que el instante original de la imagen caiga dentro del nuevo intervalo. No se comparte evidencia entre negocios o streams por tener un hash parecido. Tampoco se reutiliza por proximidad temporal sin coincidencia de contenido.

Dos niveles de comparación:

1. SHA-256 idéntico: mismos bytes.
2. Huella perceptual: dHash de 64 bits con distancia Hamming máxima 2 **y** error absoluto medio RGB máximo 6 sobre una firma 8×8. La firma de color evita confundir, por ejemplo, superficies uniformes de colores distintos que tendrían el mismo dHash.

La implementación de referencia es `CommercialImageFingerprint`. Algoritmo `dhash-rgb-v1`: decodificar RGB; redimensionar con `imagecopyresampled` de GD a 9×8; recorrer filas; emitir bit 1 si la luminancia `299R+587G+114B` del píxel izquierdo supera la del derecho; empaquetar cada fila en dos hexadecimales minúsculos, 16 caracteres en total. La firma es una segunda reducción a 8×8, RGB por filas, 192 bytes codificados en base64, 256 caracteres. Son parámetros internos del backend, no reglas privadas publicadas por el endpoint de configuración.

Las huellas de preflight son declaraciones del capturador autorizado, igual que su temporización. No demuestran por sí mismas procedencia ni contenido visual. Al recibir bytes nuevos el servidor calcula sus propias huellas; si el cliente omite las huellas visuales, sigue funcionando la consulta exacta y la deduplicación visual después de recibir el archivo. En este último caso se ahorra almacenamiento, pero esa primera transferencia similar sí ocurrió. El cliente necesita implementar el preflight con ambas huellas para evitar también esa transferencia.

La similitud es una heurística conservadora de imagen, no una prueba de identidad de producto o variante. Reutilizar evidencia no confirma un producto comercial. Debe medirse con capturas del piloto antes de ampliar sus umbrales.

Las cargas concurrentes se serializan por sesión: ambas pueden recibir un ticket inicialmente, pero al guardar se vuelve a buscar una imagen equivalente y solo se conserva un archivo. Por posición de solicitud existe una asociación única. Un retry idéntico es idempotente; cambiar el hash, offset o calidad de una posición ya registrada devuelve 409.

`sourceSha256` conserva el hash declarado para esa captura; `sha256` identifica los bytes efectivamente conservados. Pueden diferir al reutilizar una imagen visualmente similar. `offsetMs` conserva el instante declarado para la posición; `capturedAt` indica el instante declarado de la primera imagen física almacenada. Esta distinción evita atribuir al archivo reutilizado una nueva procedencia. La temporización sigue teniendo la calidad declarada por el dispositivo.

## Tablas y ausencia de duplicaciones innecesarias

| Tabla | Para qué se usa |
|---|---|
| `commercial_analyses` | Resultado completo y versionado del comentario: intenciones, entidades, referencias de producto y decisión de evidencia en un único JSON |
| `commercial_demand_signals` | Proyección para conteos por señal, autor y polaridad; una interpretación no es una venta |
| `commercial_device_capabilities` | Disponibilidad y consentimiento declarados por el conector, con TTL, epoch y generación |
| `commercial_evidence_requests` | Comando, intervalo, plan de captura, expiración, estado y resultado idempotente. `analysis_id` lo vincula al resultado del motor |
| `commercial_analysis_feedback` | Autor, motivo, cambios y cadena auditada de correcciones humanas |
| `commercial_product_search_entries` | Índice reconstruible de búsqueda con IDs internos CRM y texto normalizado. Los IDs públicos se obtienen del catálogo vigente |
| **Nueva: `commercial_evidence_images`** | Un archivo privado con hashes calculados, dimensiones, tamaño, primera temporización, path interno y retención. No replica las interpretaciones |
| **Nueva: `commercial_evidence_frames`** | Asociación de cada posición de solicitud con una imagen: offset, calidad y hash fuente. Varias solicitudes pueden apuntar a la misma imagen |

Se añadió una migración posterior; la migración inicial comprometida no se reescribió. La asociación al otro resultado se obtiene siguiendo `frames → evidence_request → analysis`. No se guarda otra copia de la imagen en cada análisis, ni otra tabla espejo de resultados de captura.

Retención inicial: siete días desde la última asociación. La consulta y la reutilización rechazan imágenes vencidas. El scheduler ejecuta `commercial:purge-images --limit=100` cada minuto incluso si se apagan los flags comerciales. Borra bytes vencidos y marca `purged_at`; mantiene las relaciones históricas para auditoría. `images[].available=false` permite mostrar que la evidencia ya no está disponible. `not_needed` no manda borrar segmentos del capturador.

## Secuencia del frontend

Todas las rutas siguientes parten de `/api/v1/live/sessions/{session}/commercial`. Usar el cliente generado desde OpenAPI y la autenticación Sanctum existente; no inventar rutas ni enviar `business_id`. Ante cambios de `contract_sha256`, volver a descargar los artefactos fijados por revisión y regenerar el cliente.

1. Crear/recuperar sesión y conector mediante las rutas QAT-04 existentes. El epoch de los comentarios y capacidades debe coincidir.
2. Consultar `GET config`. `uploadEnabled` exige análisis y evidencia habilitados. No sustituye el consentimiento del dispositivo.
3. Anunciar `PUT capabilities` con `connectorInstanceId`, `connectionEpoch`, `streamGeneration`, `mediaAvailable`, `consent`, `captureEnabled`, `horizonMs` y `remainingCaptures`.
4. Ingerir comentarios como antes. Consultar `GET analyses` para el resultado y `GET evidence-requests` con identidad y cursor para los comandos. Conservar el cursor incluso cuando no haya más páginas. Aplicar upsert por ID.
5. Tomar el comando mediante `POST evidence-requests/{evidenceRequest}/ack` con la identidad.
6. Obtener localmente las posiciones indicadas por `capture`. Para cada imagen ejecutar el preflight siguiente.
7. Si `uploadRequired=true`, cargar multipart con `uploadToken` e `image`. Si es `false`, la imagen ya quedó asociada y se continúa con la siguiente posición.
8. Después de completar todas las posiciones, enviar `POST evidence-requests/{evidenceRequest}/result` con identidad y `status=uploaded`. Si no se pudo capturar, comunicar el fallo tipado (`unavailable`, `expired`, `failed`, etc.) y su `reasonCode`.
9. Leer los bytes mediante `GET images/{image}` o el `contentPath` devuelto, enviando autorización. Un `<img src>` con bearer ausente no basta: descargar con el cliente autenticado y crear una URL blob para visualizar cuando corresponda.

Preflight JSON (`position` y `offsetMs` salen de `capture`):

```json
{
  "connectorInstanceId": "uuid-instancia",
  "connectionEpoch": "uuid-epoch",
  "streamGeneration": "uuid-generacion",
  "position": "middle",
  "offsetMs": -1000,
  "timingQuality": "estimated",
  "sha256": "64-hex-minusculas"
}
```

Ruta: `POST evidence-requests/{evidenceRequest}/images/prepare`. Los campos opcionales `perceptualHash` y `visualSignature` deben enviarse juntos. Respuesta 200: `{uploadRequired, uploadToken, evidence}`. El ticket está cifrado, vinculado a usuario, comando y captura; vence con el comando y se vuelven a verificar consentimiento/generación al usarlo.

Upload: `POST evidence-requests/{evidenceRequest}/images`, `multipart/form-data`, campos `uploadToken` e `image` (archivo binario). Respuesta 200: `{reused, evidence}`. No fijar manualmente el boundary del multipart. Repetir `prepare` es seguro; después de un timeout de upload se puede reintentar con el mismo ticket y bytes.

Finalización:

```json
{
  "connectorInstanceId": "uuid-instancia",
  "connectionEpoch": "uuid-epoch",
  "streamGeneration": "uuid-generacion",
  "status": "uploaded"
}
```

El backend rechaza finalización exitosa incompleta con `EVIDENCE_IMAGES_REQUIRED` (409). El ACK tardío no revierte una captura completada a `expired`. Cambios de consentimiento/generación cancelan órdenes abiertas. Un resultado idéntico puede repetirse sin duplicarlo.

Errores: 401 sin credencial vigente; 403 sin permiso/ability; 404 para sesión/conector/imagen ajenos o imagen vencida; 409 para estado cerrado, generación, consentimiento o idempotencia; 422 para imagen/hash/posición inválidos; 413 por tamaño total; 429 por límites LIVE existentes. Las lecturas privadas envían `Cache-Control: private, no-store` y `X-Content-Type-Options: nosniff`.

## Entorno preparado y comprobaciones

La base habitual verificada es `back_qaturia` (PostgreSQL). Se guardó un respaldo previo en `/tmp/back-qaturia-before-commercial-images.dump`, permisos 0600, y se aplicó únicamente la nueva migración pendiente. No se usó `migrate:fresh` sobre esa base. Se reconstruyeron los índices comerciales de los dos negocios existentes.

Los valores del `.env` observados son `COMMERCIAL_ANALYSIS_ENABLED=true`, `COMMERCIAL_EVIDENCE_ENABLED=true`, `COMMERCIAL_LEXICON_VERSION=es-PE-v1` y `COMMERCIAL_LLM_MODE=off`. Se conservan; no se añade un proveedor LLM. La aplicación utiliza Octane/FrankenPHP, Redis como cola y scheduler Laravel. Los servicios persistentes necesitan reiniciarse para tomar variables y código nuevos.

El archivo único `docker/php/commercial-uploads.ini` se monta en los servicios de Compose y se copia al construir la imagen Docker. Establece los límites PHP `upload_max_filesize=5M` y `post_max_size=6M`; el endpoint acepta un archivo por petición. El middleware conserva el límite de ingesta QAT-04 y permite el tamaño mayor exclusivamente en el endpoint multipart comercial.

Verificación automatizada de esta entrega:

- Pruebas HTTP de carga privada y lectura de bytes, tres posiciones y límite de 3000 ms, finalización incompleta, retries, hashes/formato/tamaño inválidos, consentimiento, generaciones y aislamiento.
- Deduplicación por SHA y huellas visuales antes de transferir; deduplicación del servidor después de transferir; intervalos disjuntos no reutilizados; purga y conservación de asociaciones.
- PostgreSQL dedicado: `qaturia_commercial_test_202612011750`, siete pruebas correctas, 64 aserciones en la repetición final. Incluye HTTP real + worker separado y uploads concurrentes de dos comentarios que conservan un solo archivo. También se repitió en `qaturia_commercial_test_202612011745`; ambas bases temporales se eliminaron después de la validación.
- Validación de respuestas reales contra JSON Schema/OpenAPI; se mantienen las revisiones de las 85 operaciones anteriores al motor.
- Formato completo: 1148 archivos correctos. PHPStan: cero errores. `git diff --check`: correcto. Validación estructural OpenAPI 3.1 y `composer api:docs`: correctos.

## Qué debe probarse ahora con el consumidor

Sí: continuar con el frontend/capturador. Puede integrar las rutas publicadas y ejercitar el circuito completo, pero todavía debe implementar la extracción temporal de imágenes y el preflight; el backend no puede hacerlo dentro del dispositivo.

Probar al menos: consulta de producto sin catálogo; SKU inequívoco; color/talla ambiguos; comentario duplicado; tres posiciones y ventana corta; dos comentarios superpuestos con una imagen reutilizada; imágenes distintas del mismo intervalo que se conservan separadas; stream/generación distintos; buffer agotado; captura deshabilitada; retiro de consentimiento; reconexión, timeout y retries; token revocado; aislamiento de negocio; visualización autenticada; expiración del archivo.

Después del circuito técnico, revisar datos reales autorizados y construir el corpus humano. Faltan las mediciones de precisión/recall/F1 del piloto, errores de asociación de variante, falsos positivos de evidencia, calidad de sincronización de los fotogramas, latencias P50/P95, almacenamiento y recursos en Desktop/Android. Las métricas del corpus sintético y las pruebas backend no sustituyen esas mediciones.

## Contrato de esta entrega

`API contract changed` respecto de `84f2e553f920be2ae6719ff3795bdb5af3ed996cb8b706b0bd02c07269cc1424`.

`contract_sha256=ce285afb248aa0a5a57d856e5718fe57ee7179d4e3b2ca3228062b99877701cb`.

Operaciones agregadas: `live.v1.commercial.images.prepare.post`, `live.v1.commercial.images.store.post`, `live.v1.commercial.images.show.get`.

Operaciones modificadas: `live.v1.commercial.config.get`, `live.v1.commercial.evidence.index.get`, `live.v1.commercial.evidence.ack.post`, `live.v1.commercial.evidence.result.post`. Eliminadas: ninguna. Esquemas nuevos: `CommercialEvidenceFrame`, `PrepareCommercialEvidenceImageRequest`, `StoreCommercialEvidenceImageRequest`. Modificados: `CommercialEvidenceResource` y `StoreCommercialEvidenceResultRequest`.

La revisión conservadora señaló `requires_review=true` para los cuatro contratos modificados: se revisaron los cambios y corresponden a la instrucción explícita de recibir imágenes y solicitar tres posiciones. El consumidor nuevo debe soportar `private_upload`, `capture`, `images` y `uploaded`; las solicitudes antiguas locales siguen soportadas. Las operaciones de CRM e ingesta QAT-04 se mantienen. Diagnósticos nuevos/modificados/eliminados: 0/0/0; se conservan los 44 diagnósticos de la línea base sin ocultarlos.


## Cierre verificado

- Suite focalizada de motor, evidencia, contratos y LIVE: **103 pruebas correctas, 719 aserciones**. Después se añadió y ejecutó la prueba de aislamiento de reutilización entre generaciones; el archivo completo de imágenes terminó con **10 pruebas correctas, 122 aserciones**. Las suites se solapan y sus conteos no deben sumarse.
- PostgreSQL final: **7 pruebas correctas, 64 aserciones**, incluyendo uploads concurrentes y circuito HTTP/cola.
- `vendor/bin/pint --dirty --format agent`, `composer lint:check` (1148 archivos), PHPStan y JSON Schema OpenAPI correctos.
- `composer api:docs` ejecutado con SQLite temporal migrado y límite CLI de memoria 512 MiB: **API contract unchanged** respecto del contrato de imágenes ya publicado; hash `ce285afb248aa0a5a57d856e5718fe57ee7179d4e3b2ca3228062b99877701cb`. Los cuatro artefactos están actualizados. No hay diagnósticos nuevos/modificados; se mantienen los 44 de la línea base.
- `app`, `queue` y `scheduler` fueron recreados con la configuración montada. App saludable; `/up` responde 200; descubrimiento responde 200 con 96 operaciones y el hash anterior; una petición LIVE sin credencial responde 401. El preflight CORS del upload acepta `http://localhost:5173`, POST y cabeceras `authorization,content-type` (204).
- El seeder asegura `live.ingest`, `live.read` y `live.review` sin concederlos automáticamente. Se reconstruyeron los dos índices de negocio.
- Se recuperó el backlog y el worker procesa comentarios nuevos: en la última lectura se observaron **537 análisis completados, cero pendientes/fallidos y cola vacía**. Son valores puntuales; cambian al llegar nuevos comentarios.
- Flags efectivos: análisis y evidencia activos; LLM `off`. PHP efectivo: upload 5M, post 6M; GD disponible. Las columnas `capture_plan` y `captured_at` están verificadas en `back_qaturia`.
- No fue necesario sustituir la imagen de runtime existente: se canceló una reconstrucción completa que volvía a descargar dependencias y se aplicó el INI versionado mediante Compose. La operación verificada es sobre esa imagen existente con el código y configuración montados; no se declara validada una nueva imagen completa construida desde cero.

La simulación sin efectos está disponible mediante `php artisan commercial:evaluate`; no se añadió un endpoint HTTP público de simulación. El consumidor que necesite ese modo debe integrar el mecanismo de prueba correspondiente, sin confundirlo con la ingesta LIVE durable.

Backend listo para probar el protocolo descrito con el frontend. El capturador y la evaluación del piloto siguen pendientes; no se declara terminado todo el plan ni implementada visión o inteligencia LLM.
