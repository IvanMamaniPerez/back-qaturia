# Motor comercial v1

Implementación backend del hito determinista del plan `PLN-BACK-QATURIA-MOTOR-COMERCIAL-V1_1.md`. Reutiliza QAT-04 en `main`, Sanctum, los permisos LIVE, UUID y catálogo CRM existentes. No necesita video ni catálogo para interpretar. Los flags están apagados por defecto. En el entorno local de pruebas ya están activados por el usuario. El estado actual, protocolo de imágenes, pruebas y pendientes están en [ESTADO-MOTOR-COMERCIAL-Y-PRUEBAS-FRONTEND.md](ESTADO-MOTOR-COMERCIAL-Y-PRUEBAS-FRONTEND.md).

## Piloto del copiloto: Jev / Laya System One

El proveedor por defecto en esta rama es `jev` (protocolo compatible con Laya local en CPU). No usa las intenciones regex como fallback. `rules` queda disponible exclusivamente como control de regresión y rollback explícito. El modelo recibe el comentario objetivo, hasta cinco comentarios anteriores del mismo autor y hasta ocho de otros espectadores del mismo LIVE (90 segundos, orden cronológico, anteriores también por recepción, máximo 160 caracteres cada uno). No se envían IDs de negocio, autor ni sesión. Se excluyen comentarios eliminados y bots configurados. No necesita imagen ni audio.

Una elección global de intención y seis familias con opción NONE se evalúan en una solicitud. Una familia solo aporta una intención si coincide con la global (probabilidad global mínima 0.25), o si tiene acuerdo secundario fuerte (global de esa intención ≥0.08 y familia ≥0.90). Las compras pasadas y negativas de compra tienen categorías internas explícitas; nunca se convierten en una compra actual. Las probabilidades no se consideran precisión medida: los umbrales iniciales (categoría no comercial 0.65, opción de familia 0.60, margen 0.15) requieren calibración sobre un holdout anotado. La abstención no genera señales. Una respuesta inválida o error de servicio falla el análisis y permite el reintento del job; no invoca regex. Se envía el comentario completo; si Laya informa truncamiento del estado o preguntas, el análisis falla sin publicar señales. La extracción literal de entidades y el catálogo se conservan como pasos posteriores, sin promover intenciones. La inferencia de talla por regex del contexto anterior se deshabilita en modo Jev.

```dotenv
COMMERCIAL_ANALYSIS_ENABLED=true
COMMERCIAL_DECISION_PROVIDER=jev
COMMERCIAL_JEV_URL=http://127.0.0.1:8090/v1/systemone
COMMERCIAL_JEV_MODEL=multilingual
COMMERCIAL_JEV_TIMEOUT_SECONDS=10
COMMERCIAL_JEV_GATE_THRESHOLD=0.65
COMMERCIAL_JEV_INTENT_THRESHOLD=0.60
COMMERCIAL_JEV_MINIMUM_MARGIN=0.15
COMMERCIAL_LLM_MODE=off
COMMERCIAL_EVIDENCE_ENABLED=false
```

La URL debe ser alcanzable **desde el worker Laravel**, no solo desde el host. Si ya se configuró un endpoint distinto, conservarlo; el modelo es configurable (por ejemplo `pt-es`). El token opcional se configura mediante `COMMERCIAL_JEV_API_KEY`. Luego de cambiar configuración, regenerar la caché de configuración si se usa y reiniciar workers de cola. La inferencia HTTP ocurre fuera del bloqueo de sesión. El copiloto y el resumen no mezclan señales de la versión histórica con las de `jev-v3`. El reconciliador no reclasifica masivamente análisis históricos; para hacerlo selectivamente usar `commercial:reconcile --event=UUID`.

Para el entorno Docker local cuando Laya ya escucha en el loopback del host, ejecutar en el host (fuera de Docker):

```bash
php artisan commercial:jev-bridge --no-interaction
```

Configurar `COMMERCIAL_JEV_DOCKER_SOCKET=/run/qaturia-jev/systemone.sock` en `.env` y recrear `app`, `queue` y `scheduler` con `docker compose up -d --no-deps app queue scheduler`. Compose monta el socket privado; no expone Laya a la red. Mantener el puente y Laya activos durante las pruebas. El puente requiere `pcntl`, limita cada conexión a 20 segundos de inactividad y retira su socket con SIGTERM/SIGINT. Si se interrumpe con SIGKILL, comprobar que no queda un puente activo antes de retirar manualmente el socket residual. `COMMERCIAL_JEV_UNIX_SOCKET` es la alternativa para un proceso PHP con su propia ruta de montaje; dejarlo vacío en el host que usa TCP. Para un Laya alcanzable por red, dejar ambas variables de socket vacías y usar la URL existente.

El DTO mantiene los valores históricos y añade acciones específicas; `analyzerVersion=jev-v3`, `taxonomyVersion=commercial-v2`, `reasonCodes=JEV_INTENT_ACCEPTED/JEV_ABSTAINED/JEV_NONCOMMERCIAL`, `score=null`, `origin=rules` representa el mapeo de política del contrato v1 (no la fuente regex), y `llm.called=false` porque Jev es un modelo de decisión. La evidencia visual continúa siendo opcional.

### Fase 1: orientación comercial accionable

- El análisis nuevo emite una acción concreta, `actionCategory`, `intentStage` y `objectionCodes`. Jev decide seis objeciones específicas (precio, envío, pago, confianza, disponibilidad y producto) con la misma política de acuerdo y abstención. Una consulta neutra no se convierte en objeción ni en intención de compra.
- `GET /api/v1/live/sessions/{session}/commercial/recommendations` conserva el límite de tres recomendaciones agrupadas y la ventana de 180 segundos. Cada tarjeta devuelve categoría, acción, motivo, siguiente paso, prioridad (1–4), puntuación de prioridad (0–100, heurística no probabilística), atributos solicitados, asociación de catálogo y etapas/transiciones agregadas. Cierre, reserva, pago, reclamo u objeción explícita pueden activarse con un autor identificado; los consejos generales requieren dos autores distintos. Se ponderan urgencia, autores, antigüedad y avance observado.
- Se calcula la transición únicamente para el mismo autor, producto confirmado y variante compatible, con cronología estricta. Un bloqueo o rechazo posterior del mismo producto evita repetir un cierre previo. No se expone el identificador del autor ni se afirma que una pregunta fue respondida o que un pago se verificó.
- `demand` muestra hasta veinte grupos de demanda observada por producto/variante, o atributos textuales sin asociación confirmada. `purchaseIntentAuthors` cuenta autores con señal de compra/reserva en la ventana; no es una cantidad vendida ni un estado actual de inventario. Las decisiones mantienen idempotencia, enfriamiento y reapertura con evidencia nueva.
- Los valores antiguos como `RECOMMEND` se aceptan en los resultados históricos; los análisis nuevos no los emiten. Los clientes deben regenerar Orval con el hash de contrato actualizado y mostrar las nuevas acciones. No se crean ventas, pagos, reservas, mensajes ni descuentos a raíz de una recomendación.

La prueba HTTP simulada de esta fase verifica el contrato y la política del backend, no la precisión de Jev v3. La disponibilidad del checkpoint real y su evaluación sobre un corpus anotado son necesarias para validar el comportamiento semántico en producción.

Pruebas sin persistencia:

```bash
php artisan commercial:evaluate --text='con cuanto'
php artisan commercial:evaluate --text='con cuanto' --context='{"sameAuthorComments":[{"text":"tienes casacas?","seconds_before_target":10}],"nearbyComments":[{"text":"precio de las casacas","seconds_before_target":5}]}'
php artisan commercial:evaluate --dataset=/ruta/corpus-revisado.json
```

El corpus admite `items[].context` con esas dos listas. Comparar las métricas con una ejecución de control `COMMERCIAL_DECISION_PROVIDER=rules` (sin caché de configuración), y revisar precisión comercial, falsos positivos, abstención y latencia antes de habilitar el piloto en producción. El resultado del test HTTP simulado prueba la integración, no la calidad real del checkpoint. La prueba opcional `COMMERCIAL_JEV_LIVE_URL=http://127.0.0.1:8090/v1/systemone php artisan test --compact tests/Feature/CommercialJevLiveModelTest.php` consulta el checkpoint local y no persiste análisis ni demanda. El runner cuenta abstenciones por `ABSTAIN`/`UNKNOWN`; un producto aún no identificado no equivale a abstención semántica.

Medición local del 2026-12-04 con Laya 0.5.12, checkpoint `multilingual` revisión `ed6524f5ce8961e6b8dbd25004fa9b8ac8e80ec5`, sobre `tests/Fixtures/commercial-v1.json` (26 mensajes sintéticos, 31 etiquetas esperadas):

| Implementación | TP / FP / FN de intención | Precisión micro | Recall micro | F1 micro |
|---|---|---|---|---|
| Jev recibido (`jev-v1`) | 5 / 24 / 26 | 0.1724 | 0.1613 | 0.1667 |
| Jev afinado (`jev-v2`) | 11 / 16 / 20 | 0.4074 | 0.3548 | 0.3793 |

El corpus histórico de reglas sigue pasando íntegramente: fue construido para esa regresión, y estas cifras no demuestran superioridad de Jev sobre regex ni precisión de producción. La latencia observada de v2 fue p50 2865 ms / p95 2971 ms; no es una prueba de carga. Persisten errores con mensajes ambiguos y omisiones de intenciones comerciales; hace falta un corpus real anotado y calibración o entrenamiento del checkpoint antes de promover su precisión. No se entrenó ni modificó el modelo. Las pruebas reales de integración cubren precio, saludos, compras pasadas, negativas y conversación personal; las pruebas HTTP simuladas cubren las garantías de aislamiento y persistencia del backend.

Los apartados siguientes documentan la implementación histórica basada en reglas; lo anterior prevalece para el piloto Jev.

## Alcance y gates

| Área | Entrega | Límite de validación |
|---|---|---|
| B0 | Integración sobre ingesta canónica, ACK original, recuperación después de fallos de publicación | HTTP real contra un servidor y worker separados en PostgreSQL desechable; no acredita conexión externa a TikTok |
| B1–B2 | 23 intenciones multilabel, entidades, normalización, spans Unicode, versiones, jobs y corpus sintético | Corpus de regresión revisable; requiere anotación humana de un holdout de piloto antes de prometer precisión |
| B3 | SKU y alias exactos, candidatos FTS/trigram PostgreSQL, contexto del mismo autor/sesión, demanda y correcciones | Candidato aproximado nunca confirma por sí solo. Disponibilidad comercial no es stock |
| B4–B5 | Política opcional, capacidad/consentimiento con TTL, polling, ACK, plan de 1/3 imágenes y resultados durables | Validar capturador, consentimiento y corpus del piloto |
| B6 | Upload privado autorizado por el usuario, preflight, deduplicación, lectura autenticada y purga | Integración del capturador, cuotas de bytes y retiro manual cuando corresponda |
| B7 / N7–N10 / 3B | Abstención y router con motivo explícito; cero llamadas LLM | Sin modelo entrenado, embeddings, proveedor LLM, automatización de mensajes ni visión. Requieren benchmark, presupuesto, permisos y configuración posteriores |

Los estudios y tecnologías descritos en el plan son candidatos de adopción, no modelos ya entrenados ni resultados medidos para Qaturia. Esta versión utiliza reglas y recepción de evidencia; no ejecuta modelos entrenados ni reconocimiento visual. Los modos LLM `shadow` u `opt_in` por sí solos no habilitan un proveedor; el router devuelve `LLM_BENCHMARK_AND_PROVIDER_APPROVAL_REQUIRED`. No se registran consumos ficticios ni se ofrecen estimaciones de ahorro.

## Persistencia y consistencia

La migración inicial crea seis tablas: análisis, señales de demanda, capacidades, solicitudes de evidencia, feedback e índice de búsqueda. Intenciones, entidades y referencias de producto se conservan una sola vez dentro de `commercial_analyses.interpretation`; no se mantienen tablas espejo. Las decisiones están en el DTO versionado `CommercialInterpretation`; cada solicitud conserva el resultado tipado y su hash en la misma fila para cerrar resultado/estado atómicamente. La nueva migración añade imágenes privadas y asociaciones de posiciones; los bytes se guardan en disco privado, nunca dentro de la ingesta ni del JSON de resultados.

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
| GET | `config` | Flags públicos y política `private_upload` y límites públicos de imágenes |
| PUT | `capabilities` | Heartbeat autenticado de capacidad y consentimiento, independiente de grabación/visión |
| GET | `evidence-requests` | Cambios de comandos de una instancia/epoch/generación |
| POST | `evidence-requests/{evidenceRequest}/ack` | Tomar el comando |
| POST | `evidence-requests/{evidenceRequest}/result` | Resultado tipado, exclusivamente metadatos |
| POST | `evidence-requests/{evidenceRequest}/images/prepare` | Reutilizar una imagen o emitir ticket de carga |
| POST | `evidence-requests/{evidenceRequest}/images` | Cargar un archivo multipart y asociarlo |
| GET | `images/{image}` | Leer bytes privados con autenticación |
| PATCH | `analyses/{analysis}/feedback` | Corrección humana auditada, revisión y reproyección |

Los contratos oficiales describen los campos y enumeraciones. Consultarlos mediante `api:contracts search 'commercial' --limit=10` y después `api:contracts operation <operationId>`. El origen HTTP se descubre con `/.well-known/api-contracts`; no generar clientes desde una operación selectiva, sino desde el artefacto OpenAPI completo y sus pins de hash/revisión.

Se conservan `EnsureApiTokenSessionIsValid` y los permisos/abilities `live.read`/`live.ingest`. Feedback requiere además ser dueño o tener `live.review`; el seeder crea ese permiso sin concederlo automáticamente. Los IDs de producto/variante publicados son los `external_id` del CRM; sesión, evento, análisis, conector y comando usan los UUID canónicos de LIVE. No hay importes transaccionales en estas operaciones; una mención de dinero conserva su cantidad decimal como texto y su moneda explícita.

Las listas usan `per_page` (1–100), `cursor`, `nextCursor` y `hasMore`. El cursor está firmado y vinculado a sesión, negocio y filtro; en evidencia también a instancia, epoch y generación. Conservar `nextCursor` incluso en la última página y enviarlo en el siguiente polling. Los cambios posteriores de estado reaparecen por `updated_at`; un consumidor debe aplicar upserts por ID. Un cursor de otro ámbito o malformado devuelve 422.

Éxito: 200. Errores: 401 para credencial ausente/revocada, 403 para permiso/ability insuficiente, 404 para objeto ajeno/no autorizado, 409 para conflicto de revisión, generación o idempotencia, 422 para validación, y límites LIVE 413/429. El ACK `accepted`/`duplicate` de ingesta no acredita análisis terminado.

## Captura selectiva e imágenes privadas

Antes de poder recibir un comando, el dispositivo anuncia `connectorInstanceId`, `connectionEpoch`, `streamGeneration`, disponibilidad, consentimiento, habilitación, horizonte y capacidad restante. El servidor fija la expiración del anuncio; no confía en un TTL elegido por el dispositivo. Esta información es declarada, no una garantía de que podrá decodificar un frame.

La política prioriza compra/reserva y preguntas referenciales sin producto resuelto. Saludos, spam, envío general, pago declarado y producto confirmado no disparan captura. Se exige coincidencia de negocio/sesión/usuario/dispositivo y del epoch del receipt canónico. El presupuesto se consume bajo el mismo bloqueo de sesión que crea la solicitud. Se conserva la interpretación si el medio falta, está deshabilitado, venció la ventana o se agotó el cupo.

Los replays y revisiones no crean otra solicitud del mismo evento. Cada solicitud nueva prescribe inicio/medio/fin o solo medio cuando el intervalo dura menos de 3000 ms. La reutilización entre comentarios exige contenido equivalente, mismo ámbito de stream e intervalos superpuestos; no se agrupa por mera proximidad. El servidor comprueba huellas propias al recibir bytes. El protocolo y las limitaciones de las huellas declaradas en preflight están detallados en el informe de estado.

El polling incluye identidad de instancia/epoch/generación. Tras el ACK se prepara cada imagen, se carga solo si hace falta y se finaliza con `uploaded` cuando están todas las posiciones. Las solicitudes históricas sin plan conservan `captured_local` y sus metadatos anteriores. El endpoint de resultado sigue sin recibir archivos; los recibe únicamente el endpoint multipart. Un retry idéntico devuelve el resultado existente; uno diferente devuelve 409. La imagen no prueba variante, precio ni stock.

La rotación de generación, retirada de consentimiento o revocación cancela solicitudes anteriores; otras solicitudes vencen por tiempo UTC del servidor. `not_needed` no ordena borrar segmentos locales. No se envían HLS URLs ni timestamps PTS supuestamente exactos. Polling es el transporte implementado; Reverb queda como mejora opcional de notificación, sin dependencia para operar.

## Operación y evaluación

Configuración inicial:

```dotenv
COMMERCIAL_ANALYSIS_ENABLED=false
COMMERCIAL_LEXICON_VERSION=es-PE-v1
COMMERCIAL_LLM_MODE=off
COMMERCIAL_EVIDENCE_ENABLED=false
```

Desplegar las migraciones con el procedimiento normal de respaldo y revisión del entorno. Para probar sin tocar datos actuales, usar una base temporal dedicada. Inicializar permisos con el seeder LIVE y reconstruir el índice de cada negocio existente. Después de aprobar los gates, habilitar primero análisis, iniciar el worker de la cola configurada y el scheduler Laravel. Habilitar evidencia requiere además validar el consumidor y sus consentimientos. El scheduler omite el reconciliador mientras ambos flags están apagados; la purga de imágenes vencidas sigue ejecutándose.

Comandos internos disponibles:

```bash
php artisan commercial:evaluate --text='quiero dos casakitas negras M' --no-interaction
php artisan commercial:evaluate --no-interaction
php artisan commercial:evaluate --dataset=/ruta/corpus-revisado.json --no-interaction
php artisan commercial:reindex-catalog BUSINESS_UUID --no-interaction
php artisan commercial:purge-images --limit=100 --no-interaction
php artisan commercial:reconcile --limit=100 --no-interaction
php artisan commercial:reconcile --event=CANONICAL_EVENT_UUID --no-interaction
```

El último comando crea una revisión explícita sin captura. Para trabajos `failed`, revisar `failure_code`, logs y la cola fallida antes de reintentarlos. La creación y publicación de revisiones se concentra en `CommercialAnalysis`, compartida por workers y correcciones humanas. Las escrituras HTTP comparten la validación de campos permitidos. El estado `processing` es transaccional y puede no ser visible entre dos lecturas. El reconciliador no interpreta el historial de otras plataformas ni inventa referencias si llegaron comentarios fuera de orden; esos casos pueden revisarse o reprocesarse después.

`tests/Fixtures/commercial-v1.json` tiene 26 ejemplos sintéticos separados por grupos de sesión/autor. Su split `regression` es explícito: no es entrenamiento ni holdout de piloto. El evaluador informa micro/macro-F1 de intenciones, métricas por clase, coincidencia de tipo/valor/polaridad de entidades, errores de negación, falsas solicitudes, abstención y latencia local P50/P95. Los spans, SKU, pertenencia y efectos se prueban aparte. No mide exactitud visual, ahorro LLM, costos facturados, RAM de modelos ni latencia de producción.

Para la suite de concurrencia, crear una base nueva cuyo nombre cumpla `qaturia_commercial_test_<número>`, pasar `DB_DATABASE` y ejecutar `vendor/bin/pest --configuration=phpunit.commercial-pgsql.xml --compact`. Los workers heredan esa base; el arnés rechaza nombres operativos. El cierre contractual sigue exclusivamente el perfil temporal migrado de `docs/API_CONTRACTS.md` y `composer api:docs`.

## Validación histórica anterior a la recepción de imágenes (2026-12-01)

- 100 pruebas focalizadas del motor, evidencia, contratos, ingesta QAT-04 y aislamiento pasan.
- 6 pruebas PostgreSQL pasan (47 aserciones): unicidad bajo concurrencia, commit/rollback antes de publicación, pertenencia, candidatos FTS/trigram y HTTP real con worker de cola separado.
- PostgreSQL 16.15, `current_database() = qaturia_commercial_test_2026120101`. Los índices GIN FTS/trigram existen. `EXPLAIN ANALYZE` sobre el catálogo mínimo de prueba utilizó el índice de negocio y filtrado lexical; no es un benchmark de catálogo de producción.
- El corpus sintético de 26 muestras pasa sin llamadas de red. Las métricas observadas se conservan en `tests/Fixtures/commercial-baseline-metrics.json`; no representan precisión de un piloto.
- La suite general ejecutada pasó 354 pruebas y detectó una expectativa del seeder que todavía enumeraba dos permisos LIVE. Se actualizó para incluir `live.review` y comprobar que ninguno de los tres recibe concesiones automáticas; esa prueba pasó al repetirla de forma focalizada.
- PHPStan pasa y el chequeo de formato completo pasa en el contenedor. El runtime del host restringe los sockets locales usados por el modo paralelo; no se alteró la configuración del proyecto para evadirlo.
- En esa validación anterior aún no se había implementado el upload; consultar el informe de estado para la entrega actual y sus pendientes.

## Contrato histórico anterior a imágenes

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

Durante la simplificación anterior, la migración comercial seguía pendiente en `back_qaturia`; se simplificó la migración local original, sin crear migraciones adicionales ni modificar la base habitual.

| Tabla conservada | Responsabilidad |
|---|---|
| `commercial_analyses` | Única copia del resultado completo por revisión: intenciones, entidades, referencias y decisión de evidencia. |
| `commercial_demand_signals` | Proyección para consultar conteos por sesión/autor/polaridad. Guarda solamente las claves necesarias para esos conteos; se elimina su JSON duplicado. |
| `commercial_device_capabilities` | Capacidad y consentimiento anunciados por un conector, con expiración. |
| `commercial_evidence_requests` | Comando durable y resultado original de captura, con su control de reintentos. |
| `commercial_analysis_feedback` | Auditoría de correcciones humanas e idempotencia. |
| `commercial_product_search_entries` | Índice reconstruible con IDs internos y texto de búsqueda; PostgreSQL agrega el vector generado para FTS. |

Se retiraron `commercial_intent_predictions`, `commercial_entity_mentions` y `commercial_product_references`, que repetían el JSON de análisis y no tenían lectores funcionales. El índice también deja de copiar `public_product_id`, `public_variation_id`, `code`, `alias_original` y `catalog_revision`. Ambos IDs públicos se obtienen del producto/variante CRM vigente al responder. La revisión del índice se calcula a partir de su contenido y del código CRM actual; reindexar los mismos datos no altera esa revisión.

Workers y correcciones comparten la creación/publicación de revisiones. Las consultas de catálogo comparten el filtro de negocio y actividad; las escrituras HTTP comparten la validación de campos permitidos. La exclusión de comentarios propios/bots se aplica desde una sola regla a demanda y evidencia. Las correcciones obtienen directamente la clave del autor, sin volver a consultar el historial que no utilizan. Los alias se deduplican después de normalizarlos. En esa simplificación se retiraron los ajustes sin uso para modelos y uploads que entonces no estaban implementados.

Se conservan deliberadamente las revisiones históricas, la auditoría, los hashes de idempotencia y las claves de pertenencia por negocio/sesión. La proyección de demanda atiende consultas agregadas; el índice de catálogo atiende búsquedas. Ambos son datos derivados con consumidores efectivos y responsabilidades distintas del resultado histórico.

Validación de esta simplificación: 116 pruebas focalizadas (964 aserciones), 57 pruebas de integración CRM (579 aserciones) y 6 PostgreSQL (47 aserciones) correctas; seis tablas comerciales comprobadas en una base PostgreSQL desechable. PHPStan, Pint y `composer api:docs` correctos. `API contract unchanged`; operaciones agregadas/modificadas/eliminadas: ninguna; esquemas afectados: ninguno; diagnósticos nuevos/modificados: 0. El hash del contrato permanece `84f2e553f920be2ae6719ff3795bdb5af3ed996cb8b706b0bd02c07269cc1424`.
