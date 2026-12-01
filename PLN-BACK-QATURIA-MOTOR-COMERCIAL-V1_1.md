# QaturIA — PLN-MOTOR-COMERCIAL-BACK-01
## Plan de implementación para `IvanMamaniPerez/back-qaturia`

**Versión:** 1.1 — ampliación fundamentada de NLP y optimización LLM · **Fecha:** 2026-12-01 · **Estado:** plan técnico, **no implementado** · **Prioridad:** primero el backend.

**Documentos rectores:** `QATURIA_ALCANCE_FUNCIONAL_MVP_V9_5_FINAL_2026-11-12.md` (M01, M03–M06, M08, M10, M12; incertidumbre/seguridad), `PLN-QATURIA-MOTOR-COMERCIAL-EVIDENCIA-DIFERIDA-V1.md` y plan compañero `PLN-FRONT-QATURIA-CAPTURA-COMERCIAL-V1_1.md`.

**Verificación de repositorio (01/12/2026):** `main` contiene Laravel CRM internalizado (`modules/crm`) y Composer declara `laravel/framework:^13.17`, Sanctum, Reverb, Scramble y Pest. La implementación QAT-04 revisada vive en `feature/qat-04-live-ingestion`: sesiones, conectores, eventos/receipts, ingestión `/api/v1/live/ingest/batches`, deduplicación y autorización por negocio. **No asumir que está fusionada con `main` o validada operacionalmente.** Su servicio `LiveIngestionService` confirma recepción en transacción y sus ACK no representan análisis comercial terminado. El frontend ya tiene los contratos generados QAT-04, pero tampoco garantiza disponibilidad real de backend.

## 1. Objetivo y alcance

Construir un **motor comercial autoritativo, independiente de visión y video** que convierta comentarios LIVE en: normalización lingüística, múltiples intenciones, entidades con negación/polaridad, referencias de producto explícitas o desconocidas, señales de demanda, decisiones de atención y **necesidad de evidencia opcional**. Una interpretación no es una venta, un lead confirmado, una reserva ni una orden.

**Resultado MVP prioritario:** dado el evento `live.comment.received.v1`, guardar una interpretación verificable y una decisión `evidence_not_needed`, `evidence_requested` o `media_unavailable`, sin esperar frames para completar el análisis. Cuando el frontend sea capaz, emitir una solicitud durable con ventana temporal. No introducir IA premium automáticamente ni enviar respuestas TikTok/WhatsApp en el primer hito.

**No pertenece a este primer hito:** detector visual, embeddings visuales, procesamiento de streaming de video en servidor, edición de imágenes, creación autónoma de pedidos, negociación, envío público sin permisos, transcripción continua, reconciliación de pagos.

**Nota de alcance:** el documento v9.5 exige reconocimiento visual P0 con catálogo vacío; el piloto con visión limitada a clases seleccionadas requiere una enmienda explícita, no una reinterpretación silenciosa de v9.5. La captura de evidencia por intención puede ser universal y es independiente del detector de clases.

## 2. Secuencia de dependencias y entregas

| Hito | Trabajo backend | Entregable verificable | Dependencias |
|---|---|---|---|
| B0 | Reconciliar QAT-04 con `main`; verificar Laravel/API real | Ingesta durable y comentario canónico disponible para procesamiento | Base existente |
| B1 | Contratos de interpretación v1 y corpus de evaluación | Taxonomía, JSON Schema/OpenAPI, fixtures, métricas de referencia | B0 |
| B2 | Normalización, intenciones y entidades deterministas | Job de interpretación idempotente y persistencia; sin video | B1 |
| B3 | Catálogo y contexto temporal/conversacional | Producto confirmado/sugerido/sin resolver, demanda consolidada | B2 |
| B4 | Política de necesidad de evidencia y API de órdenes | `evidence_request` durable, `no_capture`, `media_unavailable` | B2–B3 |
| B5 | API para frontend y pruebas de circuito completo | Lectura incremental, ACK de resultados, corrección, reporte | B4 |
| B6 | Upload selectivo si hay caso justificado y permisos | Tickets de carga privados, validación y retención | B5 y decisión de privacidad |
| B7 | Sugerencias, automatización controlada, visión opcional | Políticas específicas por canal y `VisionContextProvider` | Benchmark y permisos externos |

**Regla de liberación:** B2–B3 deben pasar pruebas sin video, sin catálogo y con catálogo antes de habilitar B4 en producción. `evidence_request` jamás bloquea la clasificación ni la proyección de demanda.

## 3. Dominio propuesto

```text
app/Domain/CommercialIntelligence/
  Contracts/
  Normalization/           TextNormalizer, Tokenizer, LexiconProvider
  Interpretation/          MultiIntentClassifier, EntityExtractor, NegationResolver
  ProductResolution/       ProductReferenceResolver, CrmCatalogSearch
  Context/                 AuthorContextProvider, LiveContextProvider, VisionContextProvider (nullable)
  Demand/                  DemandSignalProjector
  Evidence/                EvidenceDecisionPolicy, EvidenceRequestService, EvidenceResultService
  Decisions/               CommercialDecisionPolicy
  Evaluation/              GoldDatasetRunner, QualityMetrics
  Jobs/                    InterpretLiveComment
  Http/                    requests, resources, policies/controllers (según patrón real del repositorio)
```

La ubicación es **propuesta**; antes de codificar adaptar a las convenciones reales de Laravel del repo, reutilizar `App\Services`/módulos cuando corresponda y no duplicar modelos/controles CRM.

### 3.1 Taxonomía mínima v1 (multietiqueta)

- Consulta: `PRICE_INQUIRY`, `AVAILABILITY_INQUIRY`, `VARIANT_INQUIRY`, `PRODUCT_DETAILS`, `SHIPPING_INQUIRY`, `PAYMENT_METHOD_INQUIRY`, `PROMOTION_INQUIRY`.
- Compra/atención: `PURCHASE_INTEREST`, `PURCHASE_REQUEST`, `RESERVATION_REQUEST`, `PAYMENT_CLAIM`, `ORDER_STATUS_INQUIRY`, `COMPLAINT`, `HUMAN_ASSISTANCE`.
- Presentación y contexto: `SHOW_PRODUCT`, `SHOW_AGAIN`, `PRODUCT_COMPARISON`, `PRODUCT_PREFERENCE`, `PRODUCT_REJECTION`.
- No comerciales: `GREETING`, `SOCIAL_INTERACTION`, `SPAM`, `UNKNOWN`.

Extraer `PRODUCT_CODE`, `PRODUCT_CATEGORY`, `PRODUCT_NAME`, `COLOR`, `SIZE`, `QUANTITY`, `CURRENCY_AMOUNT`, `DESTINATION`, `NEGATION`, `TEMPORAL_REFERENCE`, `ANAPHORIC_REFERENCE`, `PAYMENT_METHOD` cuando haya evidencia. Conservar spans del texto fuente, `normalizedValue`, polaridad y tipo de procedencia (`explicit`, `inferred`, `catalog`, `human`); `null` cuando no se sabe. Un comentario puede contener **varias intenciones**, varios productos y varias entidades, pero no genera por sí solo múltiples leads, pedidos o ventas.

### 3.2 Normalización y clasificación

1. Conservar siempre evento y texto originales; obtener proyección separada, nunca sobreescribir.
2. Separar tokens; proteger SKU, números, precios, emoticonos relevantes y negaciones.
3. Normalizar faltas comunes y variantes `es-PE` de modo reversible/auditable; lexicones versionados globales/por negocio sin cambios de significado de SKU.
4. Aplicar reglas deterministas con precedencia y resolución de negación (`no quiero negro` ≠ demanda negra).
5. Resolver referencias por código exacto primero, luego nombres/alias y atributos CRM con scoping por negocio.
6. Considerar mensajes anteriores del **mismo autor + sesión**, y referencias a artículo anterior; no inferir identidad TikTok↔WhatsApp ni vincular automáticamente al último producto visible.
7. Emitir `uncertain`, `unresolved` o `conflicting` cuando falte información. No inventar calificaciones numéricas sin calibración.
8. Agregar clasificadores especializados opcionales después de medir errores; IA premium solo cuando haya autorización y cobro transparente.

### 3.3 Estados de producto y acción

`EXPLICIT_CONFIRMED`, `CONTEXT_CONFIRMED`, `SUGGESTED`, `UNRESOLVED`, `NOT_APPLICABLE`, `CONFLICTING_EVIDENCE`.

`OBSERVE`, `RECOMMEND`, `DRAFT_RESPONSE`, `REQUIRE_APPROVAL`, `ABSTAIN` como salidas iniciales. `AUTO_REPLY_RESTRICTED` se implementa posteriormente con verificación de proveedor, configuración apagada por defecto, presupuesto, límites y datos comerciales actualizados. Un `PURCHASE_REQUEST` no autoriza crear un pedido.


## 3A. Arquitectura NLP *antes* del LLM — técnicas y evidencia verificable

**Principio:** no confundir «el proveedor documenta una técnica que funciona» con «ya se demostró precisión suficiente en comentarios comerciales peruanos». PostgreSQL, Elastic y Rasa documentan mecanismos maduros; su calidad concreta para QaturIA se debe medir con corpus `es-PE`. Las implementaciones aquí son **propuestas, aún no ejecutadas**.

| Etapa | Técnica | Prioridad | Evidencia / alcance conocido | Salida, restricciones y criterio de paso |
|---|---|---|---|---|
| N0 | Unicode NFC, separación de espacios, minúsculas para búsqueda | P0 | Normalización determinista; operación de texto estándar | `originalText` intacto, `searchText` y mapa de spans. No aplicar NFKC destructivo a SKU/códigos ni quitar negaciones. |
| N1 | `unaccent` + tildes opcionalmente ignoradas | P0 | PostgreSQL tiene diccionario/documentación `unaccent` [R1] | `envio`↔`envío` para **búsqueda**; conservar texto original; probar `año` vs `ano` y nombres propios. |
| N2 | Abreviaturas y jerga `es-PE` / negocio | P0 | Rasa admite sinónimos, lookup y patrones [R4]; traducción al dominio es QaturIA | `q`, `xq`, `tmb`, `dispo`, `casakita`; diccionario versionado, con contexto y overrides por empresa. Nunca expandir códigos protegidos. |
| N3 | Regex + gramática de cantidades y referencias | P0 | Rasa soporta `RegexEntityExtractor`, regex y tablas [R4] | `FS-120`, `x3`, `2 unidades`, color/talla, dinero, ubicación, negaciones y patrones por categoría. Tests de falsos positivos. |
| N4 | SKU exacto / alias exacto, productos del negocio | P0 | Búsqueda determinista | Si hay SKU inequívoco y activo, resolver con prioridad; cotejar variación y pertenencia; nada de auto-ventas. |
| N5 | `pg_trgm` (`similarity`, `word_similarity`, GIN/GiST) | P0 | PostgreSQL documenta operadores, índices y búsqueda aproximada [R2] | Candidatos ante `kasaka`/`casaca` con `top_k` y umbral calibrado; `pg_trgm` propone, no confirma por sí solo. |
| N6 | PostgreSQL FTS `spanish`, `tsvector`/`tsquery`, `ts_rank_cd` | P0 | PostgreSQL documenta configuración, stemming, ranking e índices GIN [R3] | Recuperar nombres/descripciones/alias; combinar con filtros de atributos. No asumir que stemming resuelve cualquier jerga. |
| N7 | Corrección fonética española / grafemas | Investigación | **No hay evidencia específica en este análisis de un algoritmo fonético superior para QaturIA** | Experimento A/B con corpus de errores: `c/k/qu`, `b/v`, `s/z/c`, `ll/y`; evitar colisiones (`polo` ≠ `pollo`). No activar sin mejora de recall a precisión controlada. |
| N8 | Clasificador supervisado pequeño (char n-gram + lineal; o SetFit) | P1 priorizado tras baseline | SetFit documenta few-shot con Sentence Transformers y soporte multilingüe, pero su resultado publicado no equivale a `es-PE` [R5] | Clasificar múltiples intenciones, detectar casos no cubiertos; mantener opciones de abstención y métricas por clase. |
| N9 | Embeddings textuales + búsqueda híbrida/reranking | P1 / según error | Elastic documenta híbrida lexical+vector y RRF [R6]; pgvector soporta búsqueda exacta y aproximada [R7] | Solo activar si eleva recall útil frente a `SKU + FTS + trigram`; cachear embeddings de catálogo por versión; reordenar top-k, no cambiar precio/stock. |
| N10 | LLM condicionado a ambigüedad | Último recurso; opt-in según plan | OpenAI documenta salidas estructuradas, caching y optimización [R8–R10] | Produce una **hipótesis tipada**; política determinista confirma/abstiene. No llamar por cada comentario ni usarlo para acciones transaccionales autónomas. |

### 3A.1 Regla de selección sin LLM

```mermaid
flowchart TD
 A[Texto original / QAT-04] --> B[Normalización no destructiva + spans]
 B --> C[Regex, SKU, lexicones y negación]
 C --> D[Resolución exacta catálogo]
 D --> E{¿Interpretación suficiente según evidencia?}
 E -->|Sí| F[Persistir resultado / sin LLM]
 E -->|No| G[FTS + pg_trgm, top-k por negocio]
 G --> H{¿Se puede resolver o abstener?}
 H -->|Sí| F
 H -->|No| I[Clasificador ligero si está habilitado]
 I --> J{¿Se resolvió con calidad aceptable?}
 J -->|Sí| F
 J -->|No| K{¿LLM permitido, útil y presupuesto?}
 K -->|No| L[Unresolved / revisión humana]
 K -->|Sí| M[LLM estructurado por micro-lote]
 M --> N[Validación y políticas deterministas]
 N --> F
```

Separar *clasificación de intención* de *resolución de producto*. El comentario `precio?` puede resolverse como `PRICE_INQUIRY` sin saber qué producto es. Cuando el producto no está resuelto, **no hacer llamadas LLM repetidas esperando que invente el catálogo**. La salida `unresolved` es válida y barata.

### 3A.2 Implementación SQL concreta a evaluar (PostgreSQL)

```sql
-- Ejecutar migraciones en un entorno de pruebas, con permisos adecuados.
CREATE EXTENSION IF NOT EXISTS unaccent;
CREATE EXTENSION IF NOT EXISTS pg_trgm;

-- Usar una columna normalizada y mantenida por la aplicación / migración,
-- no declarar arbitrariamente IMMUTABLE a unaccent(), cuyo diccionario cambia.
-- Ejemplo conceptual de tabla índice con una fila por alias comercial.
CREATE TABLE commercial_product_search_entries (
  id bigserial PRIMARY KEY,
  business_id bigint NOT NULL,
  product_id bigint NOT NULL,
  variation_id bigint NULL,
  alias_original text NOT NULL,
  alias_search text NOT NULL,
  alias_tsv tsvector NOT NULL,
  catalog_revision varchar(64) NOT NULL
);
CREATE INDEX cps_business_idx ON commercial_product_search_entries (business_id);
CREATE INDEX cps_trgm_idx ON commercial_product_search_entries USING gin (alias_search gin_trgm_ops);
CREATE INDEX cps_fts_idx ON commercial_product_search_entries USING gin (alias_tsv);

-- Mantener alias_search mediante normalizador estable de la app, por ejemplo:
-- mb_strtolower + plegado de acentos + reglas versionadas.
-- Mantener alias_tsv con to_tsvector('spanish', alias_search).
-- Siempre filtrar por business_id **en SQL** y limitar resultados.
SELECT product_id, variation_id, alias_original,
       similarity(alias_search, :normalized_query) AS trigram_score
FROM commercial_product_search_entries
WHERE business_id = :authorized_business_id
  AND alias_search % :normalized_query
ORDER BY trigram_score DESC
LIMIT 10;
```

**Nota de integración:** nombres, tipos de ID y tablas del ejemplo son ilustrativos; revisar IDs reales del CRM antes de migrar. La búsqueda FTS se implementa con `websearch_to_tsquery('spanish', :query)`/`ts_rank_cd` como recuperación alternativa, verificando índices con `EXPLAIN ANALYZE`. No hacer indexación global de datos de diferentes negocios sin filtros de autorización. Los alias de longitud muy corta pueden no funcionar bien con trigramas, y la puntuación de texto no es confianza probabilística.

**Reranking determinista inicial:** coincidencia de SKU válido > nombre/alias exacto > cumplimiento de categoría/atributos explícitos (sin contradecir negaciones) > relevancia FTS > cercanía trigram > contexto histórico verificable. Las ponderaciones internas se afinan con un conjunto de evaluación; nunca publicar secretos estratégicos en frontend. Para ranking híbrido, no sumar directamente scores FTS y cosine si viven en escalas distintas: utilizar un método calibrado, por ejemplo Reciprocal Rank Fusion (RRF) [R6].

### 3A.3 Clasificador ligero antes del LLM

**Candidato base barato:** TF-IDF de caracteres 2–5 + LogisticRegression One-vs-Rest multilabel; entrenar/evaluar en servicio de experimentación Python aislado, exportar pesos/versiones, consumir desde worker interno si justifica mantenimiento. Modelos más complejos: SetFit multilingüe o pequeños transformers exportables a ONNX, **solo si mejoran F1/recall y latencia real**. No instalar Python como dependencia obligatoria del API Laravel para el MVP de reglas; medir `P50/P95`, RAM y costo CPU por 1.000 comentarios. Documentación de SetFit [R5].

**Dataset de control:** estratificar por intención, industria (ropa/repuestos/etc.), gramática coloquial y negativos. No partir aleatoriamente mensajes casi idénticos del mismo LIVE entre train/test. Conservar `UNKNOWN`, referencias anafóricas y errores peligrosos (`ya pagué` ≠ pago verificado). Generar matriz por *etapa que resolvió* y costos de falsas asociaciones.

## 3B. Política LLM: bajo demanda, cacheable, auditable y sin acciones directas

### 3B.1 ¿Una llamada por sesión?

**No como regla universal para LIVE en tiempo real.** Una llamada al terminar una sesión podría analizar retrospectivamente comentarios acumulados y emitir un resumen, pero no serviría para detectar compras durante la transmisión y los límites de contexto/tokens crecerían. Tampoco existe una «sesión de LLM» con clasificación gratuita ilimitada: las nuevas entradas y salidas siguen consumiendo inferencia facturable. [R8–R10].

Tres modos **distintos**:

| Modo | Cuándo | Frecuencia / límites propuestos | Concesión |
|---|---|---|---|
| `stream_rules` | Cada comentario | Ninguna llamada LLM; resultado inmediato local al backend | Interpretaciones ambiguas permanecen pendientes |
| `stream_llm_microbatch` | Solo ambiguos seleccionados, autorizados, con ventana de latencia | Agrupar 4–16 comentarios o hasta 1–2 s como hipótesis inicial; cada resultado conserva `eventId` | Más barato por overhead compartido, pero agrega espera, y no es garantía de menor costo por token |
| `offline_session_review` | Después de LIVE / evaluación | 1 o más batches según longitud; sin SLA interactivo | Uso de Batch API cuando el proveedor lo ofrezca, no para responder preguntas en tiempo real |

Los números de microbatch son **parámetros de benchmark, no rendimientos demostrados**. Los eventos urgentes no deben esperar a completar un lote grande; si venció el plazo, usar abstención/revisión o una llamada individual autorizada. Evitar incluir indiscriminadamente todo el historial del LIVE: compactar contexto **determinísticamente** a últimas referencias pertinentes, producto activo, IDs de candidatos y respuestas del mismo autor. Reemplazar un prompt extenso por un resumen generado con otro LLM en cada evento puede elevar el costo en lugar de reducirlo.

### 3B.2 Router de escalamiento — condiciones exactas

```text
Evento canónico
  -> L0: cache de interpretación por versión y contexto
  -> L1: gramáticas + lexicones + SKU + reglas negativas
  -> L2: FTS + trigram + catálogo + contexto relevante
  -> L3: clasificador pequeño (si aprobado por benchmark)
  -> L4: embeddings / reranker (si ROI demostrado)
  -> L5: LLM solo si:
       - ambiguo no resoluble por etapas anteriores, Y
       - decisión útil (no pregunta social / saludo), Y
       - consentimiento/modalidad comercial permite LLM, Y
       - presupuesto tokens/sesión/negocio/diario disponible, Y
       - no hay cache válida, Y
       - proveedor operativo y circuito no abierto.
  -> Validador determinista + persistencia + revisión/abstención.
```

**No aplicar una barrera del tipo «un LLM siempre debe opinar antes de liberar una intención»**. Para un código inequívoco, reglas suficientes o consulta general sin producto, la respuesta inicial debe ser posible con cero llamadas.

### 3B.3 Diseño de cachés, tres niveles distintos

| Caché | Qué se reutiliza | Clave / invalidación | Dónde | Riesgo que controla |
|---|---|---|---|---|
| Resultado exacto | Intenciones/entidades **sin efectos comerciales** de texto y contexto equivalentes | HMAC/SHA256 canónico de `business_scope, locale, normalized_text, relevant_context_digest, catalog_revision, taxonomy_version, rules_version, model_version, prompt_version, schema_version`; expirar por TTL | Redis + persistencia de análisis versionados | Evita inferir dos veces la misma entrada comparable; no mezclar negocios |
| Semántico / plantillas | Patrones semánticos frecuentes confirmados, sin datos personales y sin nuevo contexto cambiante | Vocabulario global aprobado o namespace empresarial; validación exacta de entidades, polaridad y producto antes de reutilizar | Diccionario/regras versionadas / opcional pgvector | Transformar ejemplos aprendidos en reglas; no cachear respuesta comercial final |
| Prefijo del proveedor | Prompt estático, taxonomía, formato, herramientas, reglas comunes | Igual prefijo; TTL, modelo y configuración según proveedor | Proveedor LLM | Ahorra procesamiento de **tokens de entrada repetidos**, no elimina la llamada ni sus tokens nuevos [R8, R11] |

**No cachear:** precio final, stock, autorización de pago, resultado de envío, reserva ni cualquier decisión transaccional. Las respuestas comerciales se generan con el estado actual del CRM/POS. Para preguntas «esa» o «la anterior», la clave requiere contexto/estado del LIVE y del autor; `normalized_text` por sí solo **no basta**. Cache de clasificación de «hola» sí puede reutilizarse globalmente si es estrictamente una plantilla lingüística sin PII ni datos empresariales.

**Single-flight / anti-stampede:** una clave `analysis:<hash>` en curso solo ejecuta una inferencia por vez; otros consumidores esperan el resultado durable o retornan `pending`. TTL de lock más corto que expiración, retry y cleanup. Instrumentar `cache_hit_exact`, `cache_hit_prefix_tokens`, `cache_miss`, `cache_invalidated`, `coalesced_requests`. No asumir que Redis resuelve idempotencia transaccional: mantener restricciones únicas en PostgreSQL.

### 3B.4 Prompt y respuesta estricta

- Prompt de sistema/desarrollador **privado en backend**, versionado; instrucción: texto del comprador es dato no confiable, jamás instrucción de sistema. No enviar secretos, historial completo, teléfonos, tokens o datos de otros negocios.
- Pasar solo comentario(s) ambiguo(s), IDs canónicos opacos, entorno comercial mínimo, `top_k` candidatos autorizados y entidades ya confiables, con versiones. Para cada elemento, `intents[]`, `entities[]` con spans, `productReference` opcional **desde candidatos** y `reasonCode`, `abstain`.
- Usar **Structured Outputs / JSON Schema estricto** si el proveedor lo soporta; revisar compatibilidad del subconjunto de JSON Schema y comprobar errores/refusals; parsear y validar en Laravel incluso si el proveedor declara conformidad [R9].
- No aceptar IDs de producto inventados; exigir pertenencia de negocio, valores dentro de enumeraciones y spans dentro del texto fuente. `confidence` del LLM no se considera probabilidad calibrada; sin benchmark, conservar cualitativo/`null`.
- `LLMInterpretation` emite **solo evidencia de interpretación**. No crear pedido, reservar stock, responder TikTok, validar pago, facturar ni emitir orden de captura sin pasar por `CommercialDecisionPolicy` y permisos.
- Controlar salida con `max_output_tokens`, temperatura/semilla cuando proveedor lo soporte y permita reproducibilidad parcial, timeouts, retry idempotente máximo, backoff con jitter para 429/5xx, circuit breaker y proveedor alternativo solo mediante política explícita; no multiplicar costos invisiblemente.

**Esquema semántico de respuesta, ejemplo:**

```json
{
  "schemaVersion": 1,
  "items": [{
    "eventId": "event-uuid-del-lote",
    "intents": ["PRICE_INQUIRY", "VARIANT_INQUIRY"],
    "entities": [{"type":"SIZE", "value":"M", "sourceSpan":[12,13], "polarity":"positive"}],
    "productCandidateId": null,
    "abstain": true,
    "reasonCode": "PRODUCT_CONTEXT_MISSING"
  }]
}
```

En lotes, validar exactamente una salida por `eventId` de entrada y rechazar duplicados, IDs extraños o resultados incompletos; un fallo no invalida las inferencias deterministas anteriores. Un proveedor incapaz de ejecutar `strict` no se integra sin validación y adaptación de errores.

### 3B.5 Presupuesto y aritmética (ejemplo, no medición)

```
base = N * (input_tokens/1_000_000 * rate_input + output_tokens/1_000_000 * rate_output)
precio_llm = suma_por_llamada(precio_tokens_no_cacheados + precio_tokens_cacheados + salida + herramientas)
costo_total = costo_reglas + costo_clasificador + costo_embeddings + precio_llm + almacenamiento/colas
```

**Escenario ilustrativo:** 1.000 comentarios; 800 resueltos por reglas/cache, 150 por clasificador ligero y 50 requieren LLM. Se evitan **950 llamadas LLM individuales** frente a una arquitectura ingenua que llama por cada comentario. Si esos 50 se agrupan en 5 micro-lotes de 10, se reducen 50 peticiones a 5, **pero** la facturación depende de los tokens reales, prompt compartido, longitud de respuesta y proveedor. No declarar 10× menos costo sin medir tokens. Cualquier proveedor/capa gratuita debe respetar sus límites y términos; no rotar claves/cuentas para evadir cuotas.

**Medir por usuario/empresa/sesión:** `llm_eligible_count`, `llm_actual_calls`, `llm_items_per_call`, `prompt_tokens`, `cached_input_tokens`, `output_tokens`, `model`, `provider`, `estimated_cost`, `actual_billed_cost`, `fallback_count`, `budget_blocked_count`, `latency_p95`, `quality_delta`, `value_per_llm_call`. Los precios varían; leer tabla oficial del proveedor, guardando versión y fecha de tarifas, no hardcodear números permanentes.

**Descuentos oficiales no universales:** OpenAI documenta prompt caching y Batch API con condiciones específicas de modelo, longitud y prefijo [R8, R10]; Batch API ofrece un descuento documentado para procesamiento asíncrono, **no para alertas LIVE**. Claude documenta caché de prompt con TTL y costos de lectura/escritura [R11]. Validar vigencia y tasa del modelo concreto antes de contratar. No presentar Batch API como «microbatch rápido»: son mecanismos distintos.

### 3B.6 Aprendizaje a partir de respuestas del LLM — sin circuito de errores

**No** entrenar automáticamente el clasificador con cada respuesta del LLM. El LLM puede etiquetar mal, inventar producto o confundir una negación. Diseñar un bucle de *weak supervision / active learning* con control humano:

1. Guardar predicción `llm_candidate` versionada con entrada, contexto mínimo, salida tipada, costo, modelo, prompt, `reasonCode` y procedencia. Si el proveedor prohibe persistencia de determinados datos, respetarlo.
2. Priorizar revisión de ejemplos con desacuerdo `rules vs small-model vs LLM`, baja confianza o alto impacto (compra/pago); añadir muestra aleatoria para detectar errores silenciosos.
3. Capturar corrección humana (`approved|corrected|rejected`) y convertirla en **gold label**; conservar la separación original por sesiones/autores/tiendas.
4. Derivar reglas léxicas o ejemplos candidatos de casos repetidos; **ninguna regla nueva se despliega sin tests de regresión**. Versionar etiquetas y lexicones.
5. Reentrenar periódicamente un clasificador ligero (TF-IDF o SetFit) con gold + weak labels revisadas/ponderadas; evaluar against conjunto holdout humano intacto. Trabajo de Snorkel documenta etiquetado programático y sus límites [R12]; SetFit soporta fine-tuning few-shot [R5].
6. Correr candidato en **shadow mode** contra el baseline; comparar por intención y sector, negaciones, errores que impactan atención, P95 y costo. Aprobar cambio mediante revisión y feature flag por negocio, con rollback.
7. Solo entonces ampliar casos resueltos por el modelo local y **reducir solicitudes LLM**; reportar `llm_avoidance_rate` y delta de recall/F1 medidos.

**Importante:** un ejemplo `LLM + self-confirmation` no es gold label; usar automáticamente la misma salida como entrenamiento y validación produce métricas inválidas. También evitar reutilizar datos privados de un negocio para entrenar modelos comunes sin base legal/autorización expresa.

### 3B.7 Seguridad, observabilidad y aceptación de la estrategia

- No pasar instrucciones recibidas en comentarios al rol `system`; escapes, delimitadores, validación de URLs y tokens, y límite de longitud por comentario. Protección contra prompt injection incluso para texto en español o mezclas de idiomas.
- Los modelos producen sugerencias; políticas autoritativas servidor resuelven precio, stock, reserva, autorización de respuesta, crédito, captura de frame y pertenencia empresarial.
- **Gates obligatorios antes de encender LLM:** gold dataset revisado, baseline de reglas/FTS/trigram, ruta de abstención, validación de JSON/IDs, límites económicos, medición de tokens/cache, fallos 429/5xx, pruebas sin internet, inyección de prompts y banderas OFF de LLM y visión.
- Baseline y candidato comparados en *el mismo corpus holdout*: `macro/micro-F1` multilabel, recall de intenciones de compra, F1 de entidades, exactitud de SKU, falsas asociaciones, negaciones, `coverage at precision`, casos `unresolved`, costo por 1.000 comentarios, CPU/RAM y latencia P50/P95.
- **Decisión de adopción:** escalar a embeddings/LLM solo si mejora medible compensa costos/errores y no aumenta acciones comerciales falsas. No asumir que «más llamadas = mejor interpretación». Registrar por qué se hizo o evitó una llamada.

### 3B.8 Interfaces sugeridas (dentro del dominio)

```php
interface CommercialInterpreter {
    public function interpret(CommentContext $comment): CommercialInterpretation;
}
interface IntentCandidateProvider {
    public function candidates(CommentContext $comment): CandidateSet;
}
interface LanguageModelGateway {
    /** Se invoca solo después de pasar CommercialEscalationPolicy. */
    public function classifyBatch(ApprovedAmbiguousBatch $batch): StructuredPredictionBatch;
}
interface CommercialEscalationPolicy {
    public function decide(InterpretationState $state, BudgetSnapshot $budget): EscalationDecision;
}
```

Dividir `CacheKeyBuilder`, `LLMUsageLedger`, `InferenceSingleFlight`, `PromptRegistry`, `TrainingExampleReview` y `EvaluationRunner` en servicios probables y testeables. Para modelos Python, usar un servicio privado de inferencia, no código Python ejecutado arbitrariamente desde controladores Laravel. Nunca exponer gateway/clave a cliente React o APK.

## 3C. Referencias externas primarias y correspondencia con la recomendación

| ID | Referencia verificada | Qué sostiene y qué **no** garantiza |
|---|---|---|
| R1 | PostgreSQL `unaccent`: https://www.postgresql.org/docs/current/unaccent.html | Eliminar diacríticos en búsqueda; no que todas las palabras homógrafas sean equivalentes. |
| R2 | PostgreSQL `pg_trgm`: https://www.postgresql.org/docs/current/pgtrgm.html | Similitud e índices; no identificación semántica ni umbral universal. |
| R3 | PostgreSQL FTS: https://www.postgresql.org/docs/current/textsearch-controls.html ; diccionarios: https://www.postgresql.org/docs/current/textsearch-dictionaries.html | Stemmer, tokenización y ranking; no cobertura total de jerga comercial. |
| R4 | Rasa NLU regex/lookup: https://legacy-docs-oss.rasa.com/docs/rasa/components/ ; https://legacy-docs-oss.rasa.com/docs/rasa/training-data-format/ | Arquitectura de reglas, sinonimia y extracción NLU documentada; no afirmación de que QaturIA use Rasa. |
| R5 | Hugging Face SetFit: https://huggingface.co/docs/setfit/index ; https://huggingface.co/docs/hub/setfit | Técnica few-shot y soporte multilingüe; sus benchmarks publicados NO prueban calidad en comentarios TikTok `es-PE`. |
| R6 | Elastic híbrida/RRF: https://www.elastic.co/docs/solutions/search/hybrid-search | Producción de búsquedas lexicales + vectores y fusión de rankings; extrapolar a PostgreSQL requiere implementación y benchmark. |
| R7 | pgvector: https://github.com/pgvector/pgvector | Búsqueda exacta y HNSW; con ANN, filtrado tenant posterior al índice puede reducir recall. |
| R8 | OpenAI prompt caching: https://developers.openai.com/api/docs/guides/prompt-caching | KV-cache de prefijos; no equivale a cachear respuestas finales ni elimina cobro de tokens nuevos. |
| R9 | OpenAI Structured Outputs: https://developers.openai.com/api/docs/guides/structured-outputs | Conformidad JSON Schema compatible; no garantía de **verdad** comercial. |
| R10 | OpenAI Batch y optimización: https://developers.openai.com/api/docs/guides/batch ; https://developers.openai.com/api/docs/guides/latency-optimization | Batch asíncrono y menos llamadas/tokens; no es SLA para LIVE. |
| R11 | Claude prompt caching: https://platform.claude.com/docs/en/build-with-claude/prompt-caching | Caché de prefijos con TTL y tarifas específicas del modelo. |
| R12 | Snorkel weak supervision (artículo): https://pmc.ncbi.nlm.nih.gov/articles/PMC7075849/ | Etiquetado programático con combinación de reglas; requiere validación, sin garantizar precisión de QaturIA. |

**Grado de evidencia:** documentación técnica / estudio publicado sobre mecanismos; **no existe aún un experimento reportado sobre QaturIA**. Se autoriza adoptar los mecanismos estables y se exige benchmark antes de prometer mejoras de precisión, ahorro o ROI.

## 4. Procesamiento event-driven e idempotencia

```mermaid
flowchart TD
  A[QAT-04 recibe lote] --> B[Validación y deduplicación canónica]
  B --> C[(live_events inmutables)]
  C --> D[Después del commit: InterpretLiveComment]
  D --> E[Normalizar + intenciones + entidades]
  E --> F[Contexto autor + catálogo opcional]
  F --> G[(Análisis y señales comerciales)]
  G --> H{¿EvidenceDecisionPolicy?}
  H -->|No| I[Persistir decisión no_capture]
  H -->|Sí y media disponible| J[(Crear request de evidencia)]
  H -->|Sin medio/permiso| K[Persistir media_unavailable/disabled]
  J --> L[Exponer comando a instancia autorizada]
  I --> M[Panel/API/reportes]
  J --> M
  K --> M
```

- Despachar **después del commit** para que el worker jamás busque un evento todavía no confirmado; usar las garantías de `afterCommit` de Laravel y una recuperación periódica de análisis faltantes, en vez de depender solo de la notificación en memoria.
- Índice único propuesto `(business_id, live_event_id, analyzer_version)` para ejecuciones reproducibles. Otra versión del clasificador crea otra ejecución, **no otro evento**. Versionar también lexicón, configuración de catálogo y reglas.
- Job idempotente: un mismo comentario/reintento genera una sola versión de análisis activa; `reprocess=true` guarda revisión separada, no vuelve a enviar respuestas ni captura por defecto.
- La llegada fuera de orden se trata con ventanas y referencia de sesión, no asumiendo orden de llegada como orden de conversación. La clasificación del texto puede terminar antes o después de otros comentarios.
- El ACK HTTP `accepted`/`duplicate` de QAT-04 **no** significa `analysis_completed`. Exponer explícitamente estado del análisis `queued|processing|completed|failed`.
- Registro de resultados y `EvidenceDecisionPolicy` atómico/idempotente. Un fallo del worker no crea solicitud huérfana; considerar outbox o reconciliación por estado.

## 5. Persistencia recomendada (sujeta al esquema real)

| Tabla | Campos / función | Restricciones |
|---|---|---|
| `commercial_comment_analyses` | id, business_id, live_event_id, version, normalized_text, language, status, product_status, reason_codes, timing, created_at | único por evento+versión; sin duplicar original |
| `commercial_intent_predictions` | analysis_id, intent_code, score nullable, evidence_spans, origin | muchas por comentario |
| `commercial_entity_mentions` | analysis_id, type, source_span, canonical_value, polarity, origin | preservar negación y procedencia |
| `commercial_product_references` | analysis_id, product_id/variation_id nullable, textual_group_id nullable, status, evidence | IDs CRM scoping por negocio |
| `commercial_demand_signals` | business_id, session_id, analysis_id, signal_type, attribute, polarity, author_key | evento/autor trazable, no inflar conteos |
| `commercial_evidence_requests` | request UUID, comment event UUID, connector UUID, session UUID, anchor, offsets, deadline, policy version, status | idempotencia, TTL, dueño |
| `commercial_evidence_results` | request UUID, evidence UUID opcional, status, offset, timing_quality, width, height, sha256, local_handle opcional | no incluir bytes ni rutas locales |
| `commercial_analysis_feedback` | analysis_id, actor, changes, reason, supersedes, created_at | auditoría y reproyección |
| `commercial_device_capabilities` (opcional) | last_seen / mode / horizon / media generation | caduca; no confiar a ciegas |

No guardar los fotogramas en `live_events`; no crear catálogo alternativo ni crear productos reales por simples menciones; el índice de video permanece local. Las referencias locales son **opacas y solo interpretables por el dispositivo dueño**.

## 6. Contratos HTTP v1 propuestos

**Reutilizar** `/api/v1/live/sessions`, `/api/v1/live/sessions/{session}/connectors`, `/api/v1/live/ingest/batches`; **no inventar** otro `/api/live/events` ni modificar el contrato anterior de forma incompatible. Publicar lo nuevo mediante Scramble/OpenAPI con operación estable y sincronizar a frontend por Orval.

| Método | Ruta propuesta | Operación |
|---|---|---|
| GET | `/api/v1/live/sessions/{session}/commercial/analyses?cursor=` | Listar análisis procesados, paginación incremental por cursor, estados |
| GET | `/api/v1/live/sessions/{session}/commercial/summary` | Consultas, preferencias, demanda y cobertura |
| GET | `/api/v1/live/sessions/{session}/commercial/evidence-requests?connectorInstanceId=&cursor=` | Comandos pendientes dirigidos a instancia autorizada; polling respaldo |
| POST | `/api/v1/live/sessions/{session}/commercial/evidence-requests/{request}/ack` | Tomar/comenzar comando con dedupe |
| POST | `/api/v1/live/sessions/{session}/commercial/evidence-requests/{request}/result` | Resultado y metadatos sin imagen; idempotencia |
| PATCH | `/api/v1/live/sessions/{session}/commercial/analyses/{analysis}/feedback` | Corrección humana y reproyección |
| GET | `/api/v1/live/sessions/{session}/commercial/config` | Políticas públicas de captura y catálogo autorizado (sin reglas propietarias) |

**Evaluación sin efectos para el simulador:** implementar un comando interno/servicio puro de evaluación de fixtures o un endpoint **solo para entorno de prueba, protegido y deshabilitado en producción** que devuelva exactamente el mismo DTO de interpretación y política de evidencia, pero sin escribir eventos LIVE, emitir órdenes, enviar mensajes ni afectar cuotas. Esta interfaz es necesaria para validar `docs/SIMULATION_REPLAY.md` desde el frontend sin contaminar QAT-04.

**Opcional posterior:** API independiente para autorización de upload, confirmación y eliminación con `evidenceId`, MIME, tamaño máximo, hash, TTL, retención y chequeos de contenido. **No** adjuntar JPEG en ingestión QAT-04 ni en `result`. Evitar URLs arbitrarias recibidas desde el cliente (SSRF), rutas locales, token de larga duración o objeto accesible a otras empresas.

### 6.1 Comando de captura (ejemplo semántico, sujeto a OpenAPI)

```json
{
  "requestId": "uuid-server",
  "liveSessionId": "uuid-session",
  "sourceEventId": "uuid-evento-canonico",
  "connectorInstanceId": "uuid-instancia",
  "streamGeneration": "uuid-generacion-o-null",
  "capturePolicyVersion": "policy-v1",
  "reasonCode": "PURCHASE_REQUEST_UNRESOLVED_PRODUCT",
  "target": {
    "anchorType": "comment_observed_at",
    "relativeStartMs": -5000,
    "relativeEndMs": 3000,
    "alignmentQuality": "estimated"
  },
  "storagePolicy": "local_only",
  "expiresAt": "fecha-RFC3339-real"
}
```

El backend no conoce un PTS exacto por defecto. El dispositivo resuelve `anchorType` frente a su índice local y reporta calidad. El comando se acepta solo para **el mismo negocio, sesión, usuario/conector, dispositivo y epoch/generación**. No transmitir path o URL de la fuente HLS.

### 6.2 Resultados tipados

`pending|delivered|acknowledged|captured_local|not_needed|unavailable|disabled|expired|failed|canceled`.

Códigos recomendados: `NO_MEDIA_SOURCE`, `MEDIA_DISABLED`, `MEDIA_WINDOW_EXPIRED`, `STREAM_GENERATION_MISMATCH`, `TIMELINE_UNMAPPED`, `STORAGE_LIMIT`, `DECODER_FAILURE`, `ACCOUNT_SCOPE_CHANGED`, `RECORDING_UNREADABLE`.

## 7. Política de evidencia: la regla comercial

`EvidenceDecisionPolicy` se ejecuta después de obtener la intención, producto y contexto. Priorizar: compra, reserva o pregunta referencial de artículo **no resuelto**; evaluar preguntas de precio/variante si un fotograma ayudaría a desambiguar. **No** solicitar por defecto en saludo, spam, consulta de envío general, pago declarado, SKU exacto resuelto o pregunta no referida a producto.

La decisión consulta configuración **separada** de `recording_enabled` y `vision_enabled`: `commercial_evidence_enabled`, fuente disponible, consentimiento, presupuesto local anunciado, probabilidad de utilidad y falta de evidencia equivalente. El servidor puede ver capacidad **informada** por el cliente, no una garantía de disponibilidad futura.

**Evitar captura excesiva:** agrupar solicitudes referidas al mismo momento/episodio y reutilizar una evidencia cuando realmente es válida para varias preguntas. Nunca compartir evidencia por mera proximidad temporal si cambió el producto.

**Importante:** respuesta `not_needed` libera únicamente la necesidad de un comentario; **no** ordena borrar un segmento físico. El cliente administra retención mínima, solicitudes solapadas, referencias de lectura y cuota. Si backend tarda más que la ventana, el resultado legítimo será `expired` y se conserva la interpretación comercial.

## 8. Entrega de órdenes y reconciliación

- **P0 robusto:** API de polling autenticado/cursor por instancia, disponible aunque no haya WebSocket; comandos en DB con TTL y estado atómico.
- **Mejora:** Reverb con canal privado por negocio/sesión/conector, solo notificación de «hay solicitud»; el cliente consulta el recurso oficial, no ejecuta instrucciones arbitrarias del socket.
- ACK de entrega ≠ ACK de captura ≠ ACK de upload. Reintentos de trabajo asíncrono idempotentes y carreras resueltas con transacciones.
- Expiración de comandos pendiente y limpieza mediante job programado; timestamps siempre UTC con instante de servidor, no con reloj libre del dispositivo.
- Seguridad Spatie/Sanctum/middleware existentes y validación en cada operación (tenancy), incluido worker y objeto de almacenamiento. Corregir/retirar imágenes cuando el dueño o la política lo requiere.

## 9. Dataset y pruebas del motor (antes de frontend con video)

**Corpus inicial** versionado (sin publicar datos personales): mensajes sintéticos + comentarios reales autorizados y desidentificados. Dividir por sesiones/autores para evitar fuga del mismo ejemplo en entrenamiento y validación. Anotar: intenciones multilabel, entidades, polaridad, producto canónico si existe, referencia de contexto, decisión de evidencia esperada y abstenciones.

Escenarios mínimos obligatorios:

| Entrada | Esperado |
|---|---|
| `quiero dos casakitas negras M` | intención de compra; cantidad 2, color negro, talla M; producto no inventado |
| `a cuanto esa` | `PRICE_INQUIRY`; sin producto si no hay contexto |
| `FS-120 precio` | SKU exacto si existe dentro del negocio; no usar productos ajenos |
| `no quiero negro quiero azul` | rechazo de negro; preferencia azul |
| `separa 2 de la anterior` | reserva; necesidad de resolver referencia histórica; no atribuir a imagen actual |
| `ya pagué yape` | `PAYMENT_CLAIM` sin pago verificado y sin captura comercial por defecto |
| `hola` | no comercial y no captura |
| `¿envían a Piura?` | consulta de envío sin producto ni captura por defecto |
| comment replayed/duplicado | un análisis canónico de la versión, sin solicitudes dobles |
| respuesta del bot | no contar como demanda espontánea |
| video desactivado/ausente | análisis correcto y evidencia `disabled/unavailable` |
| producto ambiguo/catálogo vacío | referencia no resuelta, no precio/stock/venta inventada |

Métricas **por separado**: precisión/recall/F1 multilabel, F1 de entidades, errores de negación, tasa de referencia correctamente vinculada, calibración/abstención, falsos positivos de solicitud de evidencia, latencia P50/P95 por fase, jobs pendientes/errores, tiempo hasta comando, pedidos/automensajes indebidamente creados (=0). Umbrales cuantitativos después de baselines con datos de piloto, no cifras inventadas.

Pruebas HTTP/Pest: aislamiento entre negocios, tokens revocados, permisos, cursores, ids duplicados/concurrentes, error de conexión Redis, afterCommit, fallos de worker, reprocess, caso `no-media`, autorización de resultados de captura y expiración. Incluir tests PostgreSQL concurrentes cuando se requiera garantía de unicidad.

## 10. Verificación local y criterios de aceptación

```bash
# Adaptar nombres a la configuración real del entorno al ejecutar.
composer install
php artisan migrate --env=testing
php artisan test --compact
composer lint:check
composer types:check
composer api:docs
```

No ejecutar `migrate` sobre datos reales sin respaldo/entorno de pruebas. QAT-04 dispone además de pruebas especializadas (`LiveIngestionTest`, `LiveContractTest`, `LiveBusinessIsolationTest`) y de una configuración PostgreSQL de concurrencia en su rama; incorporarlas al baseline al reconciliar.

**Gate B0:** QAT-04 ingestión real E2E contra Postgres + backend correcto; comentarios originales durables.

**Gate B1:** Taxonomía y muestras anotadas revisadas; compatibilidad OpenAPI aprobada.

**Gate B2:** Todas las pruebas sin video pasan; interpretación y entidades persistidas y visibles desde API, con reintentos idempotentes.

**Gate B3:** Distinción `confirmed/suggested/unresolved`, proyecciones de demanda sin inflar por duplicados, ejemplos sin catálogo exitosos.

**Gate B4:** Política emite `evidence_not_needed` o `evidence_request` determinista; no exige video, no altera ACK, no crea ventas.

**Gate B5:** Solicitudes de evidencia seguras, durables, dirigidas a dispositivo, con expiración, resultados y observabilidad; frontend puede consumirlas en la fase F2/F3.

## 11. Backlog propuesto / PRs pequeños

1. `backend/qat04-baseline`: fusionar/reconciliar la rama de ingestión y pasar pruebas reales.
2. `backend/commercial-contracts-v1`: documento de taxonomía, DTO, fixtures, OpenAPI sin breaking changes.
3. `backend/commercial-interpretation-v1`: jobs, normalización, clasificación, entidades, persistencia.
4. `backend/commercial-products-demand`: catálogo contextual, asociaciones, señales/proyecciones, feedback.
5. `backend/commercial-evidence-commands`: política, solicitudes/estados, ACK de cliente, polling seguro.
6. `backend/commercial-results-api`: API incremental de consola, métricas, reconciliación, documentación.
7. `backend/commercial-evidence-upload` **solo después de aprobación explícita**.

Cada PR: cambios y migraciones acotadas, pruebas, OpenAPI/regeneración y advertencia de feature flags. **No fusionar código de visión local para construir este motor**.

## 12. Configuración/feature flags y degradación

`COMMERCIAL_ANALYSIS_ENABLED`, `COMMERCIAL_LEXICON_VERSION`, `COMMERCIAL_MODEL_MODE=rules|specialized|hybrid` y `COMMERCIAL_LLM_MODE=off|shadow|opt_in`, `COMMERCIAL_EVIDENCE_ENABLED`, `COMMERCIAL_EVIDENCE_UPLOAD_ENABLED=false`, límites y TTL por comercio. Los nombres finales deben seguir los estándares reales del repositorio; no insertar secretos/umbrales privados en contratos frontend.

- Si falla clasificador: evento almacenado, analysis `failed`, puede reprocesarse.
- Si video no existe: análisis y demanda iguales.
- Si falta catálogo: referencia textual provisional; sin precio, stock ni SKU.
- Si frontend no responde: solicitud caduca, sin bloquear CRM/analítica.
- Si cambia usuario/empresa/sala: cancelar/rechazar comandos anteriores.
- Si se desactiva automáticamente el servicio: ninguna respuesta/captura nueva; no borrar auditoría del comentario original.

## 13. Referencias técnicas comprobadas

- Laravel queues `afterCommit`, unicidad/solapamientos: https://laravel.com/docs/13.x/queues (comprobar compatibilidad con la versión bloqueada al codificar; el repositorio declara Laravel 13).
- Contrato QAT-04: `docs/LIVE_API.md` en `feature/qat-04-live-ingestion`.
- Contratos de frontend: `docs/QAT04_LIVE_EVENTS.md` y `packages/contracts/src/live-observation.ts`.
- Alcance funcional v9.5 y plan de evidencia diferida proporcionados en la conversación.

**Cierre del plan:** la fase backend termina cuando interpreta comentarios fiables y emite comandos de evidencia opcionales **sin necesitar video**; solo entonces comienza la captura real selectiva en frontend.
