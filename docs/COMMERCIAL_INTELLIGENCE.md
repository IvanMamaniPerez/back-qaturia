# Motor comercial v1

Implementación backend del hito determinista del plan `PLN-BACK-QATURIA-MOTOR-COMERCIAL-V1_1.md`. Reutiliza QAT-04 en `main`, Sanctum, los permisos LIVE, UUID y catálogo CRM existentes. No necesita video ni catálogo para interpretar. Está apagado por defecto; este cambio no migra datos del entorno habitual ni activa captura.

## Alcance y gates

| Área | Entrega | Límite de validación |
|---|---|---|
| B0 | Integración sobre ingesta canónica, ACK original, recuperación después de fallos de publicación | HTTP real contra un servidor y worker separados en PostgreSQL desechable; no acredita conexión externa a TikTok |
| B1–B2 | 23 intenciones multilabel, entidades, normalización, spans Unicode, versiones, jobs y corpus sintético | Corpus de regresión revisable; requiere anotación humana de un holdout de piloto antes de prometer precisión |
| B3 | SKU y alias exactos, candidatos FTS/trigram PostgreSQL, contexto del mismo autor/sesión, demanda y correcciones | Candidato aproximado nunca confirma por sí solo. Disponibilidad comercial no es stock |
| B4–B5 | Política opcional, capacidad/consentimiento con TTL, polling, ACK, resultados locales y caducidad | Mantener flags OFF hasta aprobar el corpus y validar el consumidor real |
| B6 | Upload deshabilitado; no hay endpoints de upload ni objetos públicos | Requiere decisión explícita de privacidad y retención, como establece el plan |
| B7 / N7–N10 / 3B | Abstención y router con motivo explícito; cero llamadas LLM | Sin modelo entrenado, embeddings, proveedor LLM, automatización de mensajes ni visión. Requieren benchmark, presupuesto, permisos y configuración posteriores |

Los estudios y tecnologías descritos en el plan son candidatos de adopción, no modelos ya entrenados ni resultados medidos para Qaturia. Esta versión utiliza reglas y omite ajustes de modelos o uploads sin implementación. Los modos LLM `shadow` u `opt_in` por sí solos no habilitan un proveedor; el router devuelve `LLM_BENCHMARK_AND_PROVIDER_APPROVAL_REQUIRED`. No se registran consumos ficticios ni se ofrecen estimaciones de ahorro.

## Persistencia y consistencia

La migración crea seis tablas: análisis, señales de demanda, capacidades, solicitudes de evidencia, feedback e índice de búsqueda. Intenciones, entidades y referencias de producto se conservan una sola vez dentro de `commercial_analyses.interpretation`; no se mantienen tablas espejo. Las decisiones están en el DTO versionado `CommercialInterpretation`; cada solicitud conserva el resultado tipado y su hash en la misma fila para cerrar resultado/estado atómicamente. No almacena bytes ni rutas locales.

Una revisión se identifica por negocio, evento canónico, versión del analizador y número de revisión. El original permanece en `live_events`, inmutable. El análisis guarda su proyección normalizada y la procedencia de cada entidad. `score` es `null`: no se publica confianza inventada. Los spans usan puntos de código Unicode, con fin exclusivo, sobre el texto original; no offsets UTF-16 ni bytes. La normalización conserva `ñ` y protege códigos al expandir el lexicón.

La ingesta crea el trabajo durable dentro de su transacción. Publica el job después del commit, capturando errores del transporte para conservar el ACK de recepción. `commercial:reconcile` recupera eventos sin análisis y trabajos pendientes/fallidos antiguos con un límite. Los workers bloquean la sesión y la revisión; estado, predicciones, demanda y decisión de evidencia se confirman juntos. PostgreSQL impone unicidad y pertenencia entre evento, análisis, sesión, negocio y conector. Una revisión antigua que termina tarde no sustituye una más reciente completada.

La caché contiene interpretación sin decisiones transaccionales, con HMAC del negocio, texto original, contexto relevante, catálogo y versiones. Los spans impiden reutilizar una entrada que solo parece equivalente tras normalizarla. Se revalida la pertenencia/actividad del catálogo al leerla. El bloqueo de sesión evita dobles efectos y permite funcionar sin Redis; una caída de caché usa reglas directamente. No hay inferencias premium a las que aplicar single-flight ni caché de prefijos de proveedor todavía.

El índice lexical conserva únicamente negocio, producto, variante y texto normalizado de búsqueda, además de su clave técnica. Los identificadores públicos se leen del CRM al responder, y la revisión del catálogo se calcula con los datos vigentes. Se deduplican los alias equivalentes después de normalizarlos. No almacena copias de IDs externos, código, alias original ni hashes por fila. El índice referencia productos existentes. Los observers actualizan solo el producto afectado; para catálogo anterior al despliegue y cambios hechos mediante SQL o actualizaciones masivas se requiere `commercial:reindex-catalog <business-uuid>`. PostgreSQL instala `unaccent` y `pg_trgm`, una columna generada `tsvector` en español y dos índices GIN; la aplicación mantiene el texto normalizado sin redefinir `unaccent()` como inmutable. SQLite soporta reglas y coincidencias exactas para pruebas reproducibles. La recuperación aproximada se prueba separadamente en PostgreSQL.

La demanda cuenta señales por comentario canónico; distingue polaridad y autores seudonimizados por negocio/sesión. Las revisiones sustituyen la proyección, sin duplicarla. Los comentarios moderados se excluyen del resumen. Los autores de bots propios deben configurarse mediante `commercial.business_overrides.<business>.bot_author_ids`; el payload QAT-04 no permite demostrar por sí solo que un autor es un bot. No se asocia identidad entre plataformas.

## API y autorización

Todos los recursos están bajo `/api/v1/live/sessions/{session}/commercial`:

| Método | Sufijo | Función |
|---|---|---|
| GET | `analyses` | Cambios de análisis: `queued`, `processing`, `completed`, `failed`, revisiones activas e históricas |
| GET | `summary` | Consultas, preferencias/rechazos, cobertura y señales; nunca ventas confirmadas |
| GET | `config` | Flags públicos y política `local_only` |
| PUT | `capabilities` | Heartbeat autenticado de capacidad y consentimiento, independiente de grabación/visión |
| GET | `evidence-requests` | Cambios de comandos de una instancia/epoch/generación |
| POST | `evidence-requests/{evidenceRequest}/ack` | Tomar el comando |
| POST | `evidence-requests/{evidenceRequest}/result` | Resultado tipado, exclusivamente metadatos |
| PATCH | `analyses/{analysis}/feedback` | Corrección humana auditada, revisión y reproyección |

Los contratos oficiales describen los campos y enumeraciones. Consultarlos mediante `api:contracts search 'commercial' --limit=10` y después `api:contracts operation <operationId>`. El origen HTTP se descubre con `/.well-known/api-contracts`; no generar clientes desde una operación selectiva, sino desde el artefacto OpenAPI completo y sus pins de hash/revisión.

Se conservan `EnsureApiTokenSessionIsValid` y los permisos/abilities `live.read`/`live.ingest`. Feedback requiere además ser dueño o tener `live.review`; el seeder crea ese permiso sin concederlo automáticamente. Los IDs de producto/variante publicados son los `external_id` del CRM; sesión, evento, análisis, conector y comando usan los UUID canónicos de LIVE. No hay importes transaccionales en estas operaciones; una mención de dinero conserva su cantidad decimal como texto y su moneda explícita.

Las listas usan `per_page` (1–100), `cursor`, `nextCursor` y `hasMore`. El cursor está firmado y vinculado a sesión, negocio y filtro; en evidencia también a instancia, epoch y generación. Conservar `nextCursor` incluso en la última página y enviarlo en el siguiente polling. Los cambios posteriores de estado reaparecen por `updated_at`; un consumidor debe aplicar upserts por ID. Un cursor de otro ámbito o malformado devuelve 422.

Éxito: 200. Errores: 401 para credencial ausente/revocada, 403 para permiso/ability insuficiente, 404 para objeto ajeno/no autorizado, 409 para conflicto de revisión, generación o idempotencia, 422 para validación, y límites LIVE 413/429. El ACK `accepted`/`duplicate` de ingesta no acredita análisis terminado.

## Captura opcional local

Antes de poder recibir un comando, el dispositivo anuncia `connectorInstanceId`, `connectionEpoch`, `streamGeneration`, disponibilidad, consentimiento, habilitación, horizonte y capacidad restante. El servidor fija la expiración del anuncio; no confía en un TTL elegido por el dispositivo. Esta información es declarada, no una garantía de que podrá decodificar un frame.

La política prioriza compra/reserva y preguntas referenciales sin producto resuelto. Saludos, spam, envío general, pago declarado y producto confirmado no disparan captura. Se exige coincidencia de negocio/sesión/usuario/dispositivo y del epoch del receipt canónico. El presupuesto se consume bajo el mismo bloqueo de sesión que crea la solicitud. Se conserva la interpretación si el medio falta, está deshabilitado, venció la ventana o se agotó el cupo.

Los replays y revisiones no crean otra solicitud del mismo evento. El protocolo actual no contiene un identificador verificable del episodio/producto mostrado: no se agrupan comentarios distintos por proximidad temporal, porque podría reutilizarse evidencia de otro artículo. La agrupación entre eventos requiere ese contexto verificable en una ampliación posterior del contrato.

El polling incluye identidad de instancia/epoch/generación. Tras recibir el comando, enviar ACK y luego el resultado. `captured_local` requiere `evidenceId`, SHA-256, dimensiones y calidad temporal; `localHandle`, si existe, es un UUID opaco del dispositivo. Se rechazan URLs, paths, imágenes y campos arbitrarios. Un retry idéntico devuelve el resultado existente; uno diferente devuelve 409. El resultado no prueba contenido visual ni precio/stock.

La rotación de generación, retirada de consentimiento o revocación cancela solicitudes anteriores; otras solicitudes vencen por tiempo UTC del servidor. `not_needed` no ordena borrar segmentos locales. No se envían HLS URLs ni timestamps PTS supuestamente exactos. Polling es el transporte implementado; Reverb queda como mejora opcional de notificación, sin dependencia para operar.

## Operación y evaluación

Configuración inicial:

```dotenv
COMMERCIAL_ANALYSIS_ENABLED=false
COMMERCIAL_LEXICON_VERSION=es-PE-v1
COMMERCIAL_LLM_MODE=off
COMMERCIAL_EVIDENCE_ENABLED=false
```

Desplegar las migraciones con el procedimiento normal de respaldo y revisión del entorno. Para probar sin tocar datos actuales, usar una base temporal dedicada. Inicializar permisos con el seeder LIVE y reconstruir el índice de cada negocio existente. Después de aprobar los gates, habilitar primero análisis, iniciar el worker de la cola configurada y el scheduler Laravel. Habilitar evidencia requiere además validar el consumidor y sus consentimientos. El scheduler omite esta tarea mientras ambos flags están apagados.

Comandos internos disponibles:

```bash
php artisan commercial:evaluate --text='quiero dos casakitas negras M' --no-interaction
php artisan commercial:evaluate --no-interaction
php artisan commercial:evaluate --dataset=/ruta/corpus-revisado.json --no-interaction
php artisan commercial:reindex-catalog BUSINESS_UUID --no-interaction
php artisan commercial:reconcile --limit=100 --no-interaction
php artisan commercial:reconcile --event=CANONICAL_EVENT_UUID --no-interaction
```

El último comando crea una revisión explícita sin captura. Para trabajos `failed`, revisar `failure_code`, logs y la cola fallida antes de reintentarlos. La creación y publicación de revisiones se concentra en `CommercialAnalysis`, compartida por workers y correcciones humanas. Las escrituras HTTP comparten la validación de campos permitidos. El estado `processing` es transaccional y puede no ser visible entre dos lecturas. El reconciliador no interpreta el historial de otras plataformas ni inventa referencias si llegaron comentarios fuera de orden; esos casos pueden revisarse o reprocesarse después.

`tests/Fixtures/commercial-v1.json` tiene 26 ejemplos sintéticos separados por grupos de sesión/autor. Su split `regression` es explícito: no es entrenamiento ni holdout de piloto. El evaluador informa micro/macro-F1 de intenciones, métricas por clase, coincidencia de tipo/valor/polaridad de entidades, errores de negación, falsas solicitudes, abstención y latencia local P50/P95. Los spans, SKU, pertenencia y efectos se prueban aparte. No mide exactitud visual, ahorro LLM, costos facturados, RAM de modelos ni latencia de producción.

Para la suite de concurrencia, crear una base nueva cuyo nombre cumpla `qaturia_commercial_test_<número>`, pasar `DB_DATABASE` y ejecutar `vendor/bin/pest --configuration=phpunit.commercial-pgsql.xml --compact`. Los workers heredan esa base; el arnés rechaza nombres operativos. El cierre contractual sigue exclusivamente el perfil temporal migrado de `docs/API_CONTRACTS.md` y `composer api:docs`.

## Evidencia local de implementación (2026-12-01)

- 100 pruebas focalizadas del motor, evidencia, contratos, ingesta QAT-04 y aislamiento pasan.
- 6 pruebas PostgreSQL pasan (47 aserciones): unicidad bajo concurrencia, commit/rollback antes de publicación, pertenencia, candidatos FTS/trigram y HTTP real con worker de cola separado.
- PostgreSQL 16.15, `current_database() = qaturia_commercial_test_2026120101`. Los índices GIN FTS/trigram existen. `EXPLAIN ANALYZE` sobre el catálogo mínimo de prueba utilizó el índice de negocio y filtrado lexical; no es un benchmark de catálogo de producción.
- El corpus sintético de 26 muestras pasa sin llamadas de red. Las métricas observadas se conservan en `tests/Fixtures/commercial-baseline-metrics.json`; no representan precisión de un piloto.
- La suite general ejecutada pasó 354 pruebas y detectó una expectativa del seeder que todavía enumeraba dos permisos LIVE. Se actualizó para incluir `live.review` y comprobar que ninguno de los tres recibe concesiones automáticas; esa prueba pasó al repetirla de forma focalizada.
- PHPStan pasa y el chequeo de formato completo pasa en el contenedor. El runtime del host restringe los sockets locales usados por el modo paralelo; no se alteró la configuración del proyecto para evadirlo.
- La liberación de captura, modelo ligero, embeddings, LLM, upload, visión y respuestas públicas sigue requiriendo los gates descritos arriba y en el plan original.

## Contrato publicado

`API contract changed` respecto de `main`; `contract_sha256=84f2e553f920be2ae6719ff3795bdb5af3ed996cb8b706b0bd02c07269cc1424`.

Operaciones agregadas:

- `live.v1.commercial.analyses.feedback.patch`
- `live.v1.commercial.analyses.index.get`
- `live.v1.commercial.capabilities.update.put`
- `live.v1.commercial.config.get`
- `live.v1.commercial.evidence.ack.post`
- `live.v1.commercial.evidence.index.get`
- `live.v1.commercial.evidence.result.post`
- `live.v1.commercial.summary.get`

Operaciones modificadas/eliminadas: ninguna. Esquemas nuevos: `AcknowledgeCommercialEvidenceRequest`, `CommercialAnalysis`, `CommercialAnalysisResource`, `CommercialEntityMention`, `CommercialEvidenceDecision`, `CommercialEvidenceResource`, `CommercialIntentPrediction`, `CommercialInterpretation`, `CommercialProductReference`, `StoreCommercialCapabilityRequest`, `StoreCommercialEvidenceResultRequest`, `UpdateCommercialFeedbackRequest`.

Diagnósticos nuevos/modificados/eliminados: 0/0/0; se preservan los 44 existentes. Compatibilidad conservadora: `requires_review=false` respecto del contrato aceptado. La regeneración final repite el mismo OpenAPI (`API contract unchanged`) y actualiza su huella de fuentes. Los cuatro artefactos y el snapshot de la revisión anterior están incluidos en el árbol de trabajo.

## Simplificación de datos y lógica

La migración comercial seguía pendiente en `back_qaturia` al revisar este cambio; se simplificó la migración local original, sin crear migraciones adicionales ni modificar la base habitual.

| Tabla conservada | Responsabilidad |
|---|---|
| `commercial_analyses` | Única copia del resultado completo por revisión: intenciones, entidades, referencias y decisión de evidencia. |
| `commercial_demand_signals` | Proyección para consultar conteos por sesión/autor/polaridad. Guarda solamente las claves necesarias para esos conteos; se elimina su JSON duplicado. |
| `commercial_device_capabilities` | Capacidad y consentimiento anunciados por un conector, con expiración. |
| `commercial_evidence_requests` | Comando durable y resultado original de captura, con su control de reintentos. |
| `commercial_analysis_feedback` | Auditoría de correcciones humanas e idempotencia. |
| `commercial_product_search_entries` | Índice reconstruible con IDs internos y texto de búsqueda; PostgreSQL agrega el vector generado para FTS. |

Se retiraron `commercial_intent_predictions`, `commercial_entity_mentions` y `commercial_product_references`, que repetían el JSON de análisis y no tenían lectores funcionales. El índice también deja de copiar `public_product_id`, `public_variation_id`, `code`, `alias_original` y `catalog_revision`. Ambos IDs públicos se obtienen del producto/variante CRM vigente al responder. La revisión del índice se calcula a partir de su contenido y del código CRM actual; reindexar los mismos datos no altera esa revisión.

Workers y correcciones comparten la creación/publicación de revisiones. Las consultas de catálogo comparten el filtro de negocio y actividad; las escrituras HTTP comparten la validación de campos permitidos. La exclusión de comentarios propios/bots se aplica desde una sola regla a demanda y evidencia. Las correcciones obtienen directamente la clave del autor, sin volver a consultar el historial que no utilizan. Los alias se deduplican después de normalizarlos. Se retiraron los ajustes sin uso para modelos y uploads aún no implementados.

Se conservan deliberadamente las revisiones históricas, la auditoría, los hashes de idempotencia y las claves de pertenencia por negocio/sesión. La proyección de demanda atiende consultas agregadas; el índice de catálogo atiende búsquedas. Ambos son datos derivados con consumidores efectivos y responsabilidades distintas del resultado histórico.

Validación de esta simplificación: 116 pruebas focalizadas (964 aserciones), 57 pruebas de integración CRM (579 aserciones) y 6 PostgreSQL (47 aserciones) correctas; seis tablas comerciales comprobadas en una base PostgreSQL desechable. PHPStan, Pint y `composer api:docs` correctos. `API contract unchanged`; operaciones agregadas/modificadas/eliminadas: ninguna; esquemas afectados: ninguno; diagnósticos nuevos/modificados: 0. El hash del contrato permanece `84f2e553f920be2ae6719ff3795bdb5af3ed996cb8b706b0bd02c07269cc1424`.
