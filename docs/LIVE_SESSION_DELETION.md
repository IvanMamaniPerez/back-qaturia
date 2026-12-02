# Borrado definitivo de sesiones del laboratorio LIVE

Fecha: 2026-12-02. Rama: `feature/commercial-engine`. Implementación backend para el laboratorio Desktop de desarrollo. No implementa el botón, transporte ni persistencia de intenciones de borrado de `front-qaturia`; no se declara completado el borrado Desktop.

## Contrato para el consumidor

Operación nueva y única de borrado: **`live.v1.sessions.destroy.delete`**.

```http
DELETE /api/v1/live/sessions/by-client/{clientSessionId}
Accept: application/json
Authorization: Bearer <token>
X-Team-ID: <negocio-guardado-en-la-intencion>
```

`clientSessionId` es el UUID generado y conservado por el capturador; **no es** el UUID interno `live_sessions.id`. No se envía un body y no hay que crear primero una sesión vacía. El negocio se obtiene de la autenticación; `X-Team-ID`, si se envía, solo puede confirmar el negocio vigente.

Solo está disponible en entornos Laravel `local` y `testing`. En otros entornos responde 404. Reutiliza Sanctum, `EnsureApiTokenSessionIsValid`, `EnsureLiveAccess` y el límite de frecuencia LIVE. Requiere `live.ingest` tanto en autorización del usuario como en las abilities del bearer cuando estén restringidas. Además, el usuario debe ser el creador de la sesión o el propietario autorizado del negocio. Esto se verifica para **cada descendiente** antes de retirar una identidad o borrar datos. Otro operador no obtiene acceso por tener `live.ingest`.

Respuesta final 200, siempre JSON, sin caché:

```json
{
  "clientSessionId": "aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa",
  "outcome": "deleted",
  "deletedSessionCount": 3,
  "deletedImageCount": 2
}
```

`outcome`:

| Valor | Significado |
|---|---|
| `deleted` | Se eliminaron físicamente las sesiones encontradas y todos los datos definidos en este documento |
| `already_deleted` | Esa identidad ya había completado el borrado; reintentar tras un ACK perdido es seguro. Los contadores de este intento son cero |
| `absent` | No había sesión ni descendientes explícitamente vinculados en este negocio. Se retiró la identidad igualmente para impedir un POST retrasado |

Los contadores corresponden a este intento y no son un historial retenido. Cualquier 200 significa finalización del ámbito definido; no hay un 202 que el frontend deba interpretar como eliminación terminada.

Errores:

| HTTP | Significado y comportamiento |
|---|---|
| 401 | Credencial ausente, vencida o revocada; conservar la intención local de borrado |
| 403 | Falta permiso/ability LIVE o la afirmación de negocio no coincide |
| 404 | Ruta no disponible en ese entorno, UUID inválido o identidad no accesible al actor. No se devuelve información del creador ni de recursos ajenos |
| 429 | Límite LIVE existente; reintentar después del plazo indicado |
| 503, `LIVE_SESSION_CLEANUP_FAILED` | No terminó la limpieza de Storage, caché o DB. Identidad retirada, referencias conservadas; repetir el mismo DELETE. `Retry-After: 5` |
| 503, `LIVE_LEGACY_CACHE_EXPIRING` | Hay análisis anteriores sin clave de caché registrada. Esperar `Retry-After` y repetir el mismo DELETE |

Los errores de dominio del DELETE incluyen `code` y `message`, ambos con el identificador estable anterior. Los errores de autenticación/middleware conservan su formato previo. No se devuelven paths privados ni excepciones de Storage.

## Replays vinculados, incluso sin sesión fuente persistida

La creación existente acepta un campo opcional:

```http
POST /api/v1/live/sessions
```

```json
{
  "clientSessionId": "bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb",
  "sourceClientSessionId": "aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa",
  "platform": "tiktok",
  "sourceRoomId": "test-replay-identidad-generada"
}
```

La fuente no tiene que haberse sincronizado. El campo vincula explícitamente el replay a esa identidad fuente dentro del mismo negocio y creador. También admite descendientes de un replay; se rechazan ciclos. Una identidad fuente todavía no persistida queda reclamada por sus replays: otro operador no puede posteriormente apropiarse de ella. El propietario del negocio conserva autorización de borrado, sin recibir autorización para crear replays a nombre de otros creadores.

La relación es inmutable. El frontend debe persistirla y enviarla en cada reintento de creación. Cambiar sala, plataforma o fuente para un `clientSessionId` existente devuelve 409 `SESSION_IDENTITY_CONFLICT`. Vincular una identidad consigo misma falla validación (422); un ciclo entre identidades devuelve 409 `LIVE_SESSION_SOURCE_CYCLE`. Nuevas creaciones de sesión devuelven 201; reintentos idénticos devuelven 200, como ocurría en ejecución antes de este cambio; el contrato ahora documenta ambos.

Borrar una fuente elimina la fuente que exista y **todos** sus descendientes vinculados, incluso si la fuente nunca tuvo fila propia. Borrar un replay elimina su subárbol, no sus ancestros. N emisiones del mismo usuario/sala permanecen independientes si no tienen ese vínculo explícito.

Una creación retrasada de la identidad retirada, o de un replay asociado a una fuente retirada, devuelve **410 `LIVE_SESSION_RETIRED`**. Los escritores vuelven a comprobar el retiro después de obtener el lock de sesión. Un recurso ya retirado se oculta en las lecturas del ámbito activo. Las carreras de escrituras previamente autorizadas pueden responder 410; una petición nueva a un recurso que ya no es accesible normalmente obtiene 404. El frontend debe detener esos envíos, no cambiar el UUID para recrear la captura que se estaba borrando.

## Datos eliminados y preservados

Se auditó el esquema real de PostgreSQL `back_qaturia`, las migraciones y los consumidores. Las FK entrantes a LIVE/comercial corresponden a 20 pares de tablas referenciadas. El servicio elimina en orden compatible:

1. Asociaciones `commercial_evidence_frames`, solicitudes y resultados `commercial_evidence_requests`.
2. Archivos privados y filas `commercial_evidence_images` que queden sin referencias supervivientes.
3. Toda la cadena de feedback `commercial_analysis_feedback`, señales `commercial_demand_signals` y todas las revisiones `commercial_analyses`.
4. Capacidades `commercial_device_capabilities`, estados `live_comment_states`, recibos completos con sus envelopes `live_event_receipts`, e intervalos `live_coverage_intervals`.
5. Eventos inmutables y payloads `live_events`, conectores `live_connectors`, sesión y proyección `live_sessions`.
6. Cachés comerciales del ámbito, según la estrategia descrita abajo.

El borrado deliberado de eventos utiliza el query builder dentro del servicio de borrado; no cambia la protección normal de inmutabilidad del modelo `LiveEvent`.

Si una imagen conserva referencias desde otra sesión, se elimina solamente la asociación de la sesión retirada. Se preservan el archivo y su fila para el consumidor superviviente. No se borra catálogo ni índice comercial, negocio, usuarios, tokens, dispositivos compartidos, otras sesiones ni emisiones de la misma sala. Los jobs comerciales pendientes solo contienen IDs; al ejecutarse después del borrado terminan sin reconstruir datos ni fallar repetidamente.

No se borraron sesiones de desarrollo compartidas para validar. La consulta de inventario encontró cero sesiones con sala `test-replay-*` en esta base en el momento de la auditoría; esto no demuestra relaciones ni permite conclusiones sobre otros entornos o capturas locales.

## Consistencia, fallo de Storage e idempotencia

La creación ya serializaba identidades por negocio. Creación y borrado ahora comparten ese lock; en PostgreSQL se usa `FOR NO KEY UPDATE` para permitir los locks de FK sobre el negocio. Se adquieren además los locks de las sesiones en orden estable, reutilizando la exclusión de ingesta, análisis, feedback y evidencias.

El borrado tiene dos fases síncronas:

1. Comprobar permisos de todo el subárbol y confirmar marcas mínimas de retiro. Esto bloquea nuevas escrituras, la creación tardía y nuevos replays.
2. Con locks de sesión/imagen, limpiar caché y archivos exclusivos, eliminar el grafo por FK y confirmar la finalización.

Si Storage falla, no se pierden las filas necesarias para reintentar. DB y archivos no comparten transacción: puede haberse borrado un archivo antes de fallar otro. El grafo permanece, la identidad sigue retirada y el siguiente intento acepta archivos ya ausentes. No se responde 200 mientras falte la limpieza. Mientras una limpieza esté pendiente, el contenido permanece en DB para ese fin, oculto a los endpoints activos; se elimina físicamente al completarla. No es un soft delete del contenido terminado.

Excepción técnica persistente: `live_session_retirements` conserva solamente `business_id`, `client_session_id`, `created_by`, `retired_at` y `completed_at`. No guarda comentarios, sala, proyección, resultados, paths ni medios. Es necesaria para reconocer reintentos confirmados y evitar que `firstOrCreate` o una creación tardía resuciten un UUID retirado. Cada descendiente eliminado conserva su propia marca mínima.

No se añadieron colas ni infraestructura de purga. Se puede repetir el DELETE después de un fallo de red o reinicio sin requerir el UUID interno ni un nuevo POST.

## Caché de comentarios

Las entradas nuevas incluyen la sesión en su clave y registran la clave concreta en `commercial_analyses.cache_key`, que no se serializa públicamente. La escritura de caché ocurre después del commit y vuelve a obtener el lock y comprobar el retiro: un callback retrasado no puede restaurar contenido después del DELETE. El borrado olvida solo esas claves, comprueba su ausencia y conserva las entradas ajenas.

El código anterior usaba TTL fijo de 300 segundos y no guardaba las claves. No es posible localizar de forma inequívoca todos esos hashes con la información persistida. Para un análisis histórico que pueda tener caché sin clave registrada, el primer DELETE retira la identidad y devuelve `LIVE_LEGACY_CACHE_EXPIRING`, con una espera máxima inicial de `max(300, commercial.cache_ttl_seconds)` segundos. Se conserva el grafo y se exige reintento después de su expiración. No se declara éxito prematuro ni se vacía globalmente Redis. Las revisiones nuevas sin caché usan un marcador vacío; no requieren esa espera. En caché de base de datos se eliminan físicamente solo las filas comerciales vencidas del prefijo configurado; se conservan las entradas activas y las ajenas a ese namespace. La caché Redis usa su expiración nativa. Para un almacén legacy no soportado que pueda conservar bytes tras vencer (por ejemplo archivos), se rechaza el cierre con `LIVE_SESSION_CLEANUP_FAILED` y se mantiene el grafo para una limpieza específica autorizada; no se declara un borrado que no se pueda demostrar. Las entradas nuevas con clave registrada siguen usando su eliminación dirigida.

Al activar esta versión deben recargarse los procesos persistentes antiguos antes de usar el borrado. El plazo anterior corresponde al comportamiento versionado previo de este repositorio; no acredita TTL o copias creadas por implementaciones externas modificadas.

## Históricos sin vínculo y alcance de «permanente»

Los replays anteriores no guardaban la identidad fuente. Sala, creador, prefijo `test-replay`, proximidad temporal o checkpoint actual no constituyen evidencia inequívoca. No se hace backfill heurístico ni se borran masivamente otras emisiones.

Para esos históricos, el usuario debe identificar explícitamente todos los `clientSessionId` conocidos de la captura y sus pruebas y llamar a **la misma operación** por cada identidad. El historial LIVE existente publica `clientSessionId`. El backend no puede afirmar que borró replays cuya relación nunca recibió.

«Permanente» cubre el grafo operativo y los archivos privados asociados gestionados por este flujo. No purga backups, logs históricos ni copias exportadas/descargadas; su retención no está acreditada por esta implementación.

## Conexión posterior desde Desktop

1. Descargar el OpenAPI completo por descubrimiento y pins de revisión/hash; revisar los cambios y regenerar Orval. Autorizar explícitamente esta operación en el transporte Desktop. No se modificó la allowlist del frontend desde este repositorio.
2. Antes de borrar, pausar la captura y el sincronizador/reproductor. Persistir una intención de borrado ligada a backend, usuario, negocio y captura. Cambiar de cuenta o reiniciar no debe reactivar sus envíos. Enviar como `X-Team-ID` el negocio guardado en esa intención y comprobar también usuario/backend antes de cada envío; no sustituirlo por el negocio recién seleccionado tras un cambio de cuenta.
3. Recoger todos los `clientSessionId` de las partes/colas y los históricos conocidos de esa captura. No depender solo del checkpoint más reciente. Persistir `sourceClientSessionId` para cada nuevo replay.
4. Ejecutar los DELETE correspondientes. Un 503 exige reintento y conservación de los archivos locales; un timeout tampoco demuestra que el servidor no recibió la petición.
5. Solo después de confirmar los 200 remotos, borrar archivos, descriptor, checkpoints y resultados locales del ámbito. Si falla la limpieza local, repetir la misma operación remota sigue siendo seguro.
6. Refrescar historial y resumen. Probar reinicios, ACK perdido, cambio de cuenta, falta de permisos, Storage fallido y preservación de otras capturas con Laravel real en una base desechable.

La UI y las pruebas Desktop/TikTok pertenecen a `front-qaturia` y siguen pendientes de integrar este contrato.

## Aplicación y validación

La migración nueva añade `source_client_session_id`, la clave interna de caché y la tabla de retiros. No reescribe migraciones publicadas ni elimina datos al migrar. En el entorno local que vaya a consumir el nuevo contrato, aplicar migraciones y recargar Octane/queue antes del primer borrado:

```bash
php artisan migrate --force --no-interaction
php artisan octane:reload --no-interaction
php artisan queue:restart --no-interaction
```

Las pruebas funcionales usan SQLite temporal con Storage fake. Las de concurrencia exigen una base nueva que cumpla `qaturia_commercial_test_<numero>` y el perfil existente:

```bash
DB_DATABASE=qaturia_commercial_test_NUMERO vendor/bin/pest --configuration=phpunit.commercial-pgsql.xml --compact
```

El cierre contractual sigue el perfil SQLite temporal migrado de `docs/API_CONTRACTS.md` y `composer api:docs`. No se usan artefactos Scramble alternativos ni se modifica la línea base de 44 diagnósticos.

## Revisión de contrato y comandos ejecutados

`API contract changed` respecto de `ce285afb248aa0a5a57d856e5718fe57ee7179d4e3b2ca3228062b99877701cb`.

**`contract_sha256=fc1779f1bf8d12be9583eda051309c1ccdbc98c724f89002a5dfe05f364069bd`**. Hay 97 operaciones. Los cuatro artefactos se generaron mediante el flujo del repositorio; no se editaron a mano. La allowlist backend añade únicamente el DELETE autorizado; la del frontend no se modificó.

| Tipo | Operaciones |
|---|---|
| Agregada | `live.v1.sessions.destroy.delete` |
| Modificadas LIVE | `live.v1.sessions.index.get`, `live.v1.sessions.show.get`, `live.v1.sessions.store.post`, `live.v1.connectors.store.post`, `live.v1.connectors.destroy.delete`, `live.v1.events.ingest.post` |
| Modificadas comerciales | `live.v1.commercial.analyses.feedback.patch`, `live.v1.commercial.capabilities.update.put`, `live.v1.commercial.evidence.ack.post`, `live.v1.commercial.evidence.result.post`, `live.v1.commercial.images.prepare.post`, `live.v1.commercial.images.store.post` |
| Eliminadas | Ninguna |

Esquema agregado: `LiveSessionDeletionResult`. Modificados: `LiveSessionResource` y `StoreLiveSessionRequest`. Las operaciones de escritura documentan 410 para la identidad retirada; sesión publica el vínculo opcional y ambos estados de creación/reintento. Los 77 contratos CRM permanecen sin cambios.

El gate conservador produjo `requires_review=true` por esas modificaciones. Se revisaron contra el encargo explícito de borrado, rechazo de resurrección y vínculo fuente; se generó sin `--fail-on-breaking` para esos cambios autorizados y se ejecutó `api:contracts check`. La regeneración posterior con **`composer api:docs` pasó y devolvió `API contract unchanged`** respecto del nuevo contrato ya generado. No se cambió la línea base de diagnósticos: 44 conservados; agregados/modificados/eliminados: 0/0/0. Se actualizaron solamente los seis pins LIVE afectados del fixture de revisiones aceptadas; no los contratos CRM ni los diagnósticos.

Comandos de validación ejecutados, con logs fuera del repositorio:

```bash
php artisan test --compact tests/Feature/LiveSessionDeletionTest.php
php artisan test --compact tests/Feature/LiveSessionDeletionTest.php tests/Feature/CommercialIntelligenceTest.php tests/Feature/LiveIngestionTest.php
php artisan test --compact tests/Feature/LiveSessionDeletionTest.php tests/Feature/CommercialEvidenceTest.php tests/Feature/CommercialEvidenceImageTest.php
php artisan test --compact
vendor/bin/pint --dirty --format agent
PHPSTAN_RESTART=1 composer types:check -- --debug --memory-limit=1G
docker compose exec -T app composer lint:check
docker compose exec -T -e DB_DATABASE=qaturia_commercial_test_2026120203 app vendor/bin/pest --configuration=phpunit.commercial-pgsql.xml --compact
```

La suite general del host detectó un problema de entorno: no tenía `APP_KEY`; 358 pruebas pasaron y 29 fallaron por esa ausencia. La primera repetición usó una clave manual de longitud incorrecta y se corrigió generando exactamente 32 bytes, sin cambiar `.env` ni la clave real de la aplicación. Repetición de los seis archivos afectados:

```bash
task_test_key=$(php -r 'echo "base64:".base64_encode(str_repeat("t",32));')
APP_KEY="$task_test_key" php artisan test --compact \
  tests/Feature/CrmFrontendAssetsTest.php tests/Feature/CrmTimezoneTest.php \
  tests/Feature/CrmUuidActionsTest.php tests/Feature/CrmUuidFlowsTest.php \
  tests/Feature/ProductVariantMatrixTest.php tests/Tenancy/BusinessIsolationTest.php
```

En la activación local se guardó `/tmp/back-qaturia-before-live-deletion-20261202.dump` con permisos 0600, se aplicó únicamente la migración nueva y se recargaron Octane y el worker existente. No se llamó al DELETE para validar contra la base compartida. Las tres bases PostgreSQL de pruebas contenían solamente fixtures sintéticos y se retiraron tras sus comprobaciones.

## Resultados finales

- Borrado específico: **15 pruebas correctas, 124 aserciones**. Cubren grafo/FK, feedback y revisiones, archivos exclusivos/compartidos, caché dirigida y legacy física, rechazo de otro operador/token, idempotencia, ausencia, replays sin fuente persistida, ciclos, fallos parciales de Storage/caché, trabajos tardíos, falta de resurrección y exclusión del reconciliador durante limpieza pendiente.
- PostgreSQL aislado: **12 pruebas correctas, 97 aserciones**. Incluyen carreras reales por locks, creación de replay contra retiro de fuente, ingesta/job contra DELETE, escritura de caché después del commit, limpieza física de caché y **HTTP autenticado real** con reintento y POST tardío.
- Regresión general: primera ejecución **358 correctas de 387**, con 29 errores por `APP_KEY` ausente. Los seis archivos afectados se repitieron con una clave desechable válida: **113 pruebas correctas, 799 aserciones**. Los conteos se solapan; no se suman ni se presentan como una sola ejecución íntegra con la misma configuración.
- PHPStan: **0 errores**. Pint sobre cambios correcto y `composer lint:check` sobre **1154 archivos** correcto. `git diff --check` y validación JSON Schema OpenAPI correctos.
- `composer api:docs` final correcto: **API contract unchanged** frente al contrato de borrado recién generado; SHA `fc1779f1bf8d12be9583eda051309c1ccdbc98c724f89002a5dfe05f364069bd`. Diagnósticos nuevos/modificados: **0**; 44 de base conservados.
- Base compartida verificada después de la activación: `back_qaturia`, caché `redis`, columna de fuente presente y **0 filas de retiro**. No se ejecutaron pruebas destructivas contra sus sesiones.
- Rama conservada: `feature/commercial-engine`. No se cambió `main`, no se hizo push ni se generó un cliente de frontend.

La suite de regresión, las pruebas específicas y PostgreSQL son evidencia backend. Falta integrar y probar el borrado desde Desktop, incluyendo su intención local duradera, autorización explícita del transporte y todas las identidades históricas conocidas.
