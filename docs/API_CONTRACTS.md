# Contratos HTTP y OpenAPI del API backend Qaturia

**Antes de analizar controladores para descubrir cómo consumir un endpoint, consulta el índice OpenAPI y su operación correspondiente.**

Este repositorio se desarrolla como un backend de servicios HTTP JSON. Esta guía cubre la publicación, consulta, mantenimiento y validación de sus contratos; la integración de consumidores externos se describe en [la guía independiente de descubrimiento](FRONTEND_API_DISCOVERY.md).

La fuente contractual es `contracts/openapi.json`, generada con Scramble desde las rutas, validaciones y Resources. `operations-index.json` permite descubrir operaciones sin cargar la especificación completa. Los metadatos manuales describen comportamiento existente; no cambian validaciones, permisos ni lógica comercial.

## Auditoría inicial — 17 de noviembre de 2026

| Área | Resultado verificado |
|---|---|
| Runtime | PHP CLI 8.5.12, Composer 2.8.12, Laravel 13.40.0 |
| Autenticación | Sanctum 4.3.3: bearer con sesión de tokens/refresh propia; acceso por sesión con CSRF para las rutas que lo implementan |
| Registro de rutas | `bootstrap/app.php` registra web, consola, broadcasting y salud. `bootstrap/providers.php` carga el proveedor CRM, que monta `modules/crm/src/Http/api-routes.php` bajo el prefijo configurable `crm/api/v2` |
| Superficie API | 68 rutas registradas, 77 operaciones al separar PUT y PATCH. HEAD implícito de GET no se duplica |
| Dominios | Productos, variantes/opciones, leads, deals, personas, organizaciones, cotizaciones, pedidos y facturas; registro, login, logout, refresh y recuperación de contraseña |
| Inventario/POS | Sin API REST de stock, reservas, movimientos, POS o pagos. La disponibilidad del catálogo sigue siendo `unknown`; no equivale a stock disponible |
| Contratos existentes | No había Scramble, L5-Swagger ni otro generador OpenAPI. Había documentación narrativa de variantes en `docs/API/VARIANTES_V2.md` |
| Arquitectura | Controladores v2 y FormRequests en el módulo CRM, controladores de cuenta en `app/`. Resources JSON v2 con relaciones condicionales. Payloads internos construidos como objetos/arrays; sin una capa DTO pública uniforme |
| Multiempresa | Empresa derivada del usuario y scopes/policies. IDs de recursos públicos generalmente `external_id`; los campos de propietario y algunas referencias usan sus UUID internos según la validación concreta |
| Boost | 2.10.4, habilitado con configuración local `boost.json`, MCP y skills Laravel. No se reemplazó su configuración ni se ejecutaron hooks de actualización del CRM |
| Pruebas y CI previos | Pest 5.3.5, PHPUnit con SQLite `:memory:`, pruebas HTTP y de aislamiento. Workflow `tests.yml`: formato, PHPStan y pruebas. Pruebas PostgreSQL separadas |
| Seguridad de Scramble | 0.13.55 acepta Laravel 13 y PHP 8.5. Se incorporó también `spatie/laravel-package-tools` 1.93.3. Composer no actualizó otras dependencias y su auditoría no encontró avisos conocidos |

Scramble queda en `require-dev`: la generación corresponde al desarrollo y CI. La vulnerabilidad [CVE-2026-44262](https://github.com/advisories/GHSA-4rm2-28vj-fj39) afectaba 0.13.2–0.13.21 y fue corregida en 0.13.22; el constraint nuevo comienza en 0.13.55. La auditoría de dependencias es una comprobación puntual, no una garantía futura.

## Descubrimiento selectivo para agentes

Desde el backend:

```bash
php artisan api:contracts search 'products index' --limit=5
php artisan api:contracts search '/crm/api/v2/products' --limit=5
php artisan api:contracts operation crm.v2.products.index.get
php artisan api:contracts schema ProductResource
php artisan api:contracts check
```

`search` busca todos los términos, sin distinguir mayúsculas, en identificador, método, ruta, URL, tags, resumen y descripción. El límite admite 1–100 resultados. Cada fila incluye revisión SHA-256 de la operación y sus dependencias transitivas, además de estado y limitaciones.

`operation` devuelve método, path, parámetros heredados y propios, servidores, seguridad efectiva, body, respuestas y todos los componentes alcanzables. Conserva los `$ref` y adjunta sus definiciones una vez: así representa ciclos sin expandirlos indefinidamente. Incluye también los esquemas de seguridad, que OpenAPI referencia por nombre. `schema` resuelve un esquema y sus dependencias del mismo modo. No descarga referencias remotas: una referencia externa o inválida hace fallar la validación.

La salida por defecto está limitada a 128 KiB. Si se supera, el comando falla **sin truncar el contrato**. Solicitar un archivo completo o aumentar explícitamente el límite:

```bash
php artisan api:contracts operation crm.v2.products.options.apply.post --output=/tmp/operation.json
php artisan api:contracts operation crm.v2.products.options.apply.post --max-bytes=524288
```

Desde otra sesión o directorio, usar `php /ruta/al/backend/artisan ...`. `--directory=/ruta/a/contratos` permite consultar una copia externa sin inspeccionar controladores. `check` comprueba además el código del backend que ejecuta el comando; usarlo en el checkout productor, no para comparar una copia contra otro backend deliberadamente diferente.

## Acceso HTTP: descubrimiento, búsqueda y recuperación

La entrada de descubrimiento es **`GET /.well-known/api-contracts`**. Devuelve el hash del contrato, estado, número de operaciones/esquemas, límites y enlaces a las consultas. El consumidor sigue esos enlaces: no necesita conocer rutas comerciales, controladores, directorios del servidor ni descargar OpenAPI completo.

El endpoint único de consulta tiene por defecto la ruta `GET /docs/api/contracts`. Se puede cambiar con `API_CONTRACTS_HTTP_PATH`; el enlace devuelto por descubrimiento refleja automáticamente esa configuración. Las rutas tienen nombres `api-contracts.discovery` y `api-contracts.query`.

| Consulta GET | Resultado |
|---|---|
| Sin parámetros | Descriptor de descubrimiento y enlaces |
| `?q=products%20index&limit=5` o `?action=search&q=products&limit=5` | Búsqueda por identificador, ruta, tags, resumen o descripción |
| `?action=operation&operationId=crm.v2.products.index.get` | Contrato de una operación, seguridad, parámetros, body, respuestas y referencias transitivas |
| `?action=schema&schemaName=ProductResource` | Esquema solicitado y sus dependencias |
| `?action=changes&revision=SHA256_ANTERIOR` | Operaciones y esquemas añadidos, modificados o eliminados respecto de una revisión disponible |
| `?action=download&artifact=openapi.json` | Archivo OpenAPI completo, sin envoltura y listo para generadores de clientes |

Ejemplo con cURL y `jq`, utilizando una sesión autorizada ya guardada en un archivo de cookies. En local no hace falta la opción `--cookie`. `BACKEND_ORIGIN` debe contener el origen real del backend:

```bash
BACKEND_ORIGIN='http://localhost:8000'
COOKIE_JAR='/ruta/privada/sesion-autorizada.cookies'

curl --fail --silent --show-error --cookie "$COOKIE_JAR" \
  -H 'Accept: application/json' \
  "$BACKEND_ORIGIN/.well-known/api-contracts" > /tmp/qaturia-discovery.json

SEARCH_URL=$(jq -r '.links.search' /tmp/qaturia-discovery.json)
curl --fail --silent --show-error --get --cookie "$COOKIE_JAR" \
  -H 'Accept: application/json' \
  --data-urlencode 'q=products index' --data-urlencode 'limit=5' \
  "$SEARCH_URL" > /tmp/qaturia-search.json

OPERATION_ID=$(jq -r '.operations[0].operationId // empty' /tmp/qaturia-search.json)
OPERATION_URL=$(jq -r '.links.operation' /tmp/qaturia-discovery.json)
if [ -n "$OPERATION_ID" ]; then
  curl --fail --silent --show-error --get --cookie "$COOKIE_JAR" \
    -H 'Accept: application/json' \
    --data-urlencode "operationId=$OPERATION_ID" "$OPERATION_URL"
fi
```

El archivo de cookies contiene una sesión de acceso y debe permanecer fuera del control de versiones. Para agentes o procesos HTTP, reutilizar su mecanismo de cookie jar y seguir los enlaces de descubrimiento.

Estas consultas solo leen los artefactos generados. No generan documentación durante la petición ni ejecutan controladores comerciales. No aceptan directorios, rutas de archivos, salidas o acciones de escritura (`generate`/`sync`). La descarga admite únicamente los cuatro identificadores de artefacto publicados. Tampoco se agregan a la allowlist de operaciones comerciales del CRM.

### Descarga de artefactos completos

Descubrimiento devuelve `links.download` y un mapa `artifacts` con estas entradas permitidas:

| Artefacto | Uso |
|---|---|
| `openapi.json` | Especificación OpenAPI global que necesita Orval u otro generador |
| `operations-index.json` | Índice selectivo y revisiones de operaciones |
| `contract-version.json` | Revisión de código, hash del contrato y estado de validación |
| `diagnostics.json` | Limitaciones conocidas de inferencia asociadas al contrato |

Cada entrada incluye `url`, `sha256`, `bytes` y `media_type`. Seguir su URL de descarga, que ya contiene `action=download`, el identificador `artifact` y las comprobaciones `revision`/`sha256`. El endpoint también admite descargar el archivo actual sin esos dos pins, pero el consumidor debe usar los enlaces de descubrimiento para obtener un conjunto consistente.

La respuesta lleva `Content-Type: application/json`, `Content-Disposition: attachment`, `X-Contract-Revision` y `X-Artifact-SHA256`; el body son los bytes exactos del archivo, sin el objeto `contract` de las consultas selectivas. El backend valida y retiene en memoria el mismo conjunto de archivos que sirve, evitando releer otro contenido después de comprobar sus hashes. En particular, el SHA-256 de los bytes de `openapi.json` debe coincidir con el manifest.

Si cambió el contrato o el checksum de un archivo desde el descubrimiento, la descarga responde **409**. Volver a descubrir y descargar el conjunto completo. Los pins se aplican a la revisión actualmente publicada; no se reconstruyen archivos históricos a partir de metadatos incompletos.

La descarga conserva la misma sesión/gate y el límite de frecuencia que las consultas, sin generación dinámica. Tiene su propio límite de 16 MiB por archivo (`api-contracts.http.max_download_bytes`); no se aplica el límite de 128 KiB de las respuestas selectivas ni se trunca el archivo. Si excede el máximo de descarga, responde 413. Solo se publican los cuatro artefactos de la lista, nunca archivos arbitrarios del servidor.

### Seguridad compartida con Scramble

`EnsureApiDocumentationAccess` aplica la misma política de acceso que `RestrictedDocsAccess` de Scramble: **permite en `local`; fuera de local exige que `viewApiDocs` autorice al usuario**. Scramble y el nuevo endpoint usan ahora este mismo middleware de la aplicación. No depende de tener Scramble instalado para consultar artefactos en producción con `composer install --no-dev`.

El gate predeterminado usa la lista `API_DOCS_USER_IDS`, vacía por defecto. Para habilitar lectores fuera de local, configurar únicamente los UUID de los usuarios autorizados y actualizar la caché de configuración:

```dotenv
API_DOCS_USER_IDS=UUID_DE_USUARIO_AUTORIZADO,OTRO_UUID_AUTORIZADO
API_CONTRACTS_HTTP_PATH=docs/api/contracts
```

```bash
php artisan config:cache
```

Si el despliegue cachea rutas, reconstruir también esa caché después de cambiar `API_CONTRACTS_HTTP_PATH`. Recargar los procesos persistentes mediante el procedimiento habitual del despliegue para aplicar la configuración.

Los lectores deben iniciar sesión mediante el mecanismo de cookies existente del backend. Un token bearer comercial por sí solo no autentica estas rutas `web`. El gate se puede personalizar en los proveedores de la aplicación para aplicar otra política explícita; si ya existe al registrar el proveedor de contratos, se conserva. No se otorga acceso a todos los usuarios autenticados ni se crean permisos/roles comerciales nuevos. Para las integraciones HTTP con sesión, el backend mantiene `CORS_ALLOWED_ORIGINS`, `SANCTUM_STATEFUL_DOMAINS` y la configuración de cookies. Son parámetros del servicio y deben coincidir con el origen autorizado que inicia sesión.

En producción, un invitado o usuario no autorizado recibe **403**; las rutas de consulta están registradas pero denegadas por defecto. El visor `/docs/api` y la exportación dinámica `/docs/api.json` conservan su registro exclusivo en local. Habilitar lectores para consultas estáticas no habilita generación dinámica en producción. En local, tanto visor como consultas permiten acceso sin login, tal como Scramble.

- Límite compartido de 60 peticiones/minuto por usuario autenticado o IP local; excederlo devuelve **429**.
- `limit` admite 1–100 resultados y `q` hasta 200 caracteres. Parámetros desconocidos, identificadores inválidos o acciones de escritura devuelven **422**.
- Operación, esquema o revisión inexistente: **404**. Artefactos ausentes, mezclados o con hashes inválidos: **503**, sin revelar directorios del servidor.
- Si una descarga fijada cambió respecto a descubrimiento: **409**, volver a obtener sus enlaces y checksums.
- Respuesta selectiva por defecto hasta 128 KiB; `max_bytes` permite pedir hasta 1 MiB. Si no cabe, devuelve **413** con `required_bytes`, sin truncar datos; reintentar con un límite permitido mayor. Para obtener el contrato global usar la descarga del artefacto; para una consulta selectiva aún mayor sigue disponible CLI con `--output`.
- Las respuestas de datos llevan `Cache-Control: no-store, private`, `Vary: Cookie, Authorization` y `X-Contract-Revision` para identificar el contrato.

La CLI sigue disponible para automatización local o copias de artefactos. Para HTTP basta conocer el origen del backend y la entrada convencional de descubrimiento; seguir sus enlaces evita fijar la ruta configurable de consulta en cada consumidor.

## Generación reproducible y revisión

Usar el lockfile y una base **temporal dedicada** con el esquema migrado. Scramble utiliza los tipos de columnas; una base sin migraciones produce contratos incompletos. No hace falta sembrar datos comerciales. Este bloque mantiene los ajustes dentro de un subshell:

```bash
composer install --no-scripts --no-interaction --prefer-dist
php artisan package:discover --no-interaction
(
    contract_workspace=$(mktemp -d /tmp/qaturia-contracts.XXXXXX)
    export APP_ENV=testing APP_DEBUG=false APP_NAME=Laravel
    export SESSION_COOKIE=laravel-session LARAVEL_CRM_TEAMS=true
    export DB_CONNECTION=sqlite DB_DATABASE="$contract_workspace/schema.sqlite" DB_URL=
    export CACHE_STORE=array SESSION_DRIVER=array BROADCAST_CONNECTION=log
    touch "$DB_DATABASE"
    php artisan migrate --force --no-interaction
    composer api:docs
)
php artisan api:contracts check
python3 -m jsonschema -i contracts/openapi.json tests/Fixtures/openapi-3.1-schema.json
```

Las pruebas reservan 512 MiB de memoria en `phpunit.xml` porque la inferencia completa de Scramble y las pruebas HTTP comparten proceso. Esto no cambia el límite de producción.

El validador Python requiere `jsonschema` (CI fija 4.25.1). El esquema oficial OpenAPI 3.1 está guardado, con su `$id` de origen, en `tests/Fixtures/openapi-3.1-schema.json`. Valida la estructura OpenAPI; las referencias y los identificadores se verifican en PHP. No acredita el comportamiento del endpoint ni valida datos de negocio contra cada JSON Schema.

El perfil de generación fija el nombre de cookie y el prefijo predeterminado. Si se documenta otra configuración de despliegue, generar un artefacto separado y conservar sus metadatos. La URL del servidor es relativa y no contiene hosts privados ni credenciales. Los consumidores HTTP deben combinar el servidor declarado en OpenAPI con el path de la operación, conservando el prefijo `/crm/api/v2` cuando corresponda.

Comandos oficiales disponibles en la versión instalada, útiles para diagnosticar o exportar una selección:

```bash
php artisan scramble:analyze --fail-on-empty --fail-on-unknown
php artisan scramble:export --routes=laravel-crm.api.v2.products.index --stdout --fail-on-unknown
php artisan scramble:export --path=/tmp/openapi-raw.json
```

Estos comandos son solo diagnósticos y también requieren la base migrada. No publicar su exportación directa: `composer api:docs` es el único flujo principal de actualización y validación, basado en `api:contracts generate --fail-on-breaking` y `api:contracts check`. `scramble:analyze --fail-on-unknown` sigue fallando por las limitaciones conocidas y no es el gate de cierre.

### Cierre automático de tareas de agentes

Codex y Claude Code deben ejecutar el bloque reproducible anterior al cerrar cualquier tarea backend y adjuntar el conjunto actualizado al PR. No se necesita otro comando ni un segundo sistema. `AGENTS.md` define la política compartida; `CLAUDE.md` importa ese mismo archivo mediante `@AGENTS.md`, sin duplicar instrucciones. Esta [importación está documentada por Claude Code](https://code.claude.com/docs/en/memory#import-additional-files) y cubre también versiones que no cargan AGENTS directamente.

La generación compara con el conjunto íntegro de `--baseline=contracts` (predeterminado); al generar en otro directorio también usa esa línea base. Conserva los 44 diagnósticos conocidos. Compara identidad (contexto y ubicación) y contenido, incluidos mensaje, severidad y fuente: errores nuevos o modificados bloquean **antes de publicar**, incluso con `--allow-partial`. Las desapariciones se informan y no convierten automáticamente el borrador en estable. No cambiar el baseline para eludir el gate; una nueva línea base requiere revisión explícita y un conjunto íntegro. CI usa el conjunto de la rama base del PR, impidiendo aceptar errores nuevos solo editando los artefactos del PR.

Cada ejecución devuelve `message`, `contract_changed`, `source_changed`, `producer_metadata_changed`, `metadata_only`, diferencias de operaciones/esquemas, `requires_review` y diferencias de diagnósticos. Un cambio en fuentes internas puede producir `API contract unchanged` con `source_changed=true`. Solo `contract_sha256` determina si el consumidor necesita regenerar su cliente; los checksums de cada archivo siguen protegiendo todo el conjunto.

Se detectan rutas candidatas dentro del prefijo API configurado, incluso sin nombre. La tarea debe autorizar su exposición antes de incluirlas en `routes`; las rutas privadas con nombre se clasifican explícitamente en `excluded_routes`. Las candidatas sin clasificar bloquean sin exponerlas. No se documentan automáticamente rutas administrativas fuera del prefijo.

Los cambios en operaciones/esquemas existentes bloquean `composer api:docs` por su política conservadora. El informe identifica cuáles. Tras revisión y autorización explícita, generar con `php artisan api:contracts generate --no-interaction` y verificar con `php artisan api:contracts check --no-interaction`; no suprimir el gate de CI silenciosamente. Las adiciones independientes pueden publicarse sin ese bloqueo.

Ejemplo de cierre sin cambios: `API contract unchanged; contract_sha256=<hash>; operaciones agregadas/modificadas/eliminadas: ninguna; diagnósticos nuevos/modificados: 0; pruebas y composer api:docs correctos.` Con cambios, enumerar IDs y esquemas afectados, hash, revisión de compatibilidad y resultados de validación. Un fallo impide declarar el cierre completamente validado.

## Versionado, cambios y compatibilidad

```text
contracts/
  openapi.json
  operations-index.json
  contract-version.json
  diagnostics.json
  revisions/<SHA-256-anterior>/openapi.json  # aparece al regenerar una versión existente
```

El hash del contrato corresponde al JSON canónico ordenado y guardado en `openapi.json`; se puede verificar con `sha256sum`. Las listas conservan su orden y los objetos vacíos siguen siendo objetos. El índice y los diagnósticos llevan el mismo hash. El manifest añade versión del generador, commit productor, indicación de árbol sucio y un hash de los archivos fuente relevantes. El hash de fuentes permite asociar exactamente el borrador aunque se genere antes del commit que lo incorpora; no se pretende que un commit contenga su propio SHA.

No incluir `.env`, datos de clientes, tokens, credenciales o ejemplos reales. Las revisiones previas se archivan por hash antes de reemplazar la actual. Los lectores rechazan un conjunto mezclado y un lock cubre la generación completa para evitar dos escritores simultáneos. Antes de reemplazar archivos se prepara y verifica el conjunto completo en staging; una excepción de escritura restaura los bytes anteriores. No se reescriben archivos idénticos ni se archivan revisiones iguales. Ante una interrupción durante el reemplazo de archivos, restaurar el conjunto desde Git o regenerar en un directorio nuevo; no publicar un conjunto que falle `check`.

```bash
php artisan api:contracts changes SHA256_ANTERIOR
php artisan api:contracts changes --against=/tmp/contrato-anterior/openapi.json
php artisan api:contracts changes --against=/tmp/contrato-anterior/openapi.json --fail-on-breaking
```

La política de compatibilidad es **conservadora**: cualquier operación o esquema existente modificado o eliminado requiere revisión y devuelve código distinto de cero con `--fail-on-breaking`. Detecta modificaciones en esquemas compartidos, seguridad, parámetros y respuestas, incluso transitivas. Puede señalar cambios compatibles; no sustituye un análisis semántico de todos los casos OpenAPI. Las adiciones independientes no bloquean. CI compara contra el contrato de la rama base; el primer PR establece la línea inicial. Para cambios intencionales, coordinar una nueva versión API o revisar expresamente el cambio y el gate de compatibilidad, sin desactivarlo silenciosamente.

## Publicación de artefactos para consumidores externos

CI genera otra copia contra los diagnósticos aceptados de la base del PR, verifica su hash de fuentes y compara bytes de OpenAPI, índice y diagnósticos con el contrato versionado (el commit y estado del productor pueden diferir), ejecuta validaciones y pruebas HTTP y sube un artefacto **draft** ligado al SHA de Git. La revisión de compatibilidad y de operaciones parciales debe completarse antes de publicar una versión estable del contrato.

Para preparar una copia verificable en un directorio nuevo:

```bash
php artisan api:contracts sync --destination=/tmp/qaturia-contract-revision --allow-partial
php artisan api:contracts search products --directory=/tmp/qaturia-contract-revision
```

`sync` valida hashes antes y después, conserva estado y diagnósticos, y rechaza sobrescribir un destino existente. Publicar siempre `openapi.json`, `operations-index.json`, `contract-version.json` y `diagnostics.json` juntos. El consumidor puede descargarlos mediante `artifacts` de descubrimiento, recibir una copia verificada o usar el artefacto del workflow exitoso. Los consumidores deben fijar la revisión, comprobar su integridad y revisar las operaciones parciales.

El mantenimiento de este backend termina en el contrato publicado y sus validaciones de compatibilidad. La generación y configuración de clientes pertenece al repositorio consumidor; la guía independiente explica cómo descubrir las operaciones y utilizar el artefacto recibido.

## Autenticación, empresa y errores

Las rutas comerciales de esta sección son relativas al prefijo configurado del API, por defecto `/crm/api/v2`. La ruta CSRF de infraestructura se resuelve desde el origen del servicio.

- Bearer: `POST /auth/token` recibe email, password y device_name opcional. Devuelve token/access_token, tipo Bearer, vencimientos, refresh_token y usuario. Enviar `Authorization: Bearer ...` y `Accept: application/json`. Usar `/auth/refresh` para rotación y `/auth/token/logout` para revocar la familia. La implementación comprueba la sesión del token además de Sanctum.
- Sesión HTTP existente: obtener `GET /sanctum/csrf-cookie`, mantener el cookie jar y enviar Origin autorizado junto con `X-XSRF-TOKEN` al realizar `POST /crm/api/v2/auth/login`. La sesión se utiliza para acceder a la documentación protegida fuera de local. Un origen no autorizado o la ausencia de CSRF puede devolver 419; no sustituir este mecanismo por bearer sin una modificación explícita del backend.
- El usuario determina la empresa. `X-Team-ID` es una comprobación opcional de esa misma empresa, no permite cambiar de tenant. Hay condiciones adicionales de acceso CRM y permisos por operación.
- Se documentan 401 de autenticación, 403 de acceso/policy, 404 de binding/scoping, 422 de validación y 409 donde el catálogo comprueba versión, plan o idempotencia. El throttling puede devolver 429. No todos los endpoints tienen todos los estados.
- Los Resources conservan relaciones opcionales mediante `whenLoaded`, importes en unidades mayores y cantidades decimales. Productos incluyen como máximo 100 variantes y su indicador de truncamiento; usar la lista paginada para obtenerlas todas.

## Limitaciones verificadas y correcciones propuestas

El detalle exacto está en `contracts/diagnostics.json`; `get_operation` (acción `operation`) adjunta los diagnósticos aplicables y el índice marca `partial`. Ningún contrato se promueve automáticamente a estable. Los grupos pendientes son:

| Operaciones o campos | Problema y siguiente corrección concreta |
|---|---|
| `products.options.*`, `products.variations.generate*`, `products.legacy.*` | Comandos, planes y resultados construidos mediante arrays dinámicos. Scramble puede inferir `command` como lista en lugar de objeto y dejar campos desconocidos. Añadir tipos de forma reutilizables o un transformer específico a partir de las validaciones de `ProductVariantMatrixService::plan`, con pruebas por acción. Consultar también `docs/API/VARIANTES_V2.md` antes de consumir estas operaciones parciales |
| PATCH de opción y valor | `swatch_hex` depende del argumento `$value`: prohibido al editar una opción, nullable/regex al editar un valor. La inferencia genera VR002. Añadir metadatos condicionados a la ruta, conservando ambos comportamientos y pruebas de validación |
| Escrituras de quotes/orders/invoices | `subtotal` y `total` están prohibidos y se calculan en el servidor. Scramble no representa fielmente esa regla y genera tipos desconocidos. No enviarlos. Añadir un transformador para los valores vacíos permitidos por `prohibited`, o documentar su ausencia con pruebas sin debilitar la validación |
| Recursos y planes con helpers dinámicos | Algunos IDs/colecciones, defaults y valores de planes no tienen tipo completo en inferencia. Añadir PHPDoc de forma precisa en los helpers identificados por los diagnósticos y comprobar los Resources serializados |
| Campos aceptados frente a comportamiento | En productos, `active` se valida en el FormRequest pero no se traslada en `buildPayload`. No asumir que ese campo cambia el producto; requiere una corrección de negocio explícita y sus pruebas |

Las APIs de stock, reservas, POS y pagos no se inventaron. Backoffice Blade/Livewire, usuarios/roles administrativos, portales firmados, tracking, chat embed, broadcasting, salud y herramientas de desarrollo quedan fuera de la allowlist de documentación. Toda ruta pública nueva debe pasar revisión explícita antes de añadirse a `config/api-contracts.php`.

## Pedir o modificar endpoints

1. Buscar una operación existente y revisar contrato y estado; comprobar si cumple el caso de uso.
2. Si falta, describir actor/permisos, empresa, entrada, salida, errores, paginación y criterios de aceptación. Proponer la ruta como parte del contrato backend, sin inventar endpoints existentes.
3. Implementar el cambio autorizado con pruebas HTTP reales, incluyendo aislamiento y permisos cuando corresponda.
4. Añadir el nombre de ruta a la allowlist tras revisar su exposición; mantener el `operationId` estable mientras el contrato siga siendo el mismo.
5. Regenerar con esquema temporal, revisar diagnósticos y diff, ejecutar `check`, validación estructural y pruebas; coordinar cambios incompatibles con los consumidores externos.

## Evidencia local de esta implementación

- Validación previa de API y consultas: 90 pruebas focalizadas, 525 aserciones, todas correctas; incluye repositorio de contratos, generación real, las 23 pruebas HTTP de consulta, autenticación y matriz de variantes.
- Ampliación de descargas: 51 pruebas focalizadas y 278 aserciones correctas; cubre bytes exactos de los cuatro archivos, seguridad, pins de revisión/checksum, límites e integridad de snapshots.
- Ejemplo de descarga de la guía ejecutado por HTTP real: cuatro artefactos verificados, OpenAPI validado contra el esquema oficial, 332 archivos TypeScript generados por Orval y `tsc --noEmit` correcto.
- HTTP real en servidor temporal de loopback: descubrimiento, búsqueda y recuperación de operación/esquema con 200; perfil de producción anónimo con 403 y cuerpo JSON sin trazas ni directorios del servidor.
- 4 pruebas adicionales de aislamiento y registro: 26 aserciones, todas correctas.
- PHPStan completo: cero errores usando `--debug --memory-limit=1G` (el PHP estático local no puede cargar la extensión turbo y el sandbox restringe el socket del modo paralelo).
- Pint `--dirty --format agent`, `composer validate --strict` y esquema oficial OpenAPI: correctos.
- `composer audit --locked`: sin avisos ni paquetes abandonados en la consulta realizada.
- Compatibilidad del artefacto: Orval 8.48.0 generó 332 archivos TypeScript y `tsc --noEmit` los validó en un directorio temporal. Es una comprobación de interoperabilidad del contrato, sin dependencias de cliente añadidas al backend.
- Perfil exportado: 77 operaciones, 41 esquemas, 55 operaciones inferidas y 22 parciales. Se conservan 44 diagnósticos; son limitaciones conocidas y la comprobación estricta de Scramble sigue fallando.
- Descubrimiento de dos operaciones: 846 bytes; contrato completo de productos con dependencias: aproximadamente 26 KiB frente a la especificación global completa.
- En producción el visor `/docs/api` y la exportación dinámica `/docs/api.json` no se registran; las consultas HTTP de artefactos sí están registradas y exigen `viewApiDocs`.
- La suite general inicial sin APP_KEY tuvo errores de cifrado de entorno. Repetida con una clave exclusiva de pruebas: 210 pruebas, 208 correctas, 1757 aserciones y los dos fallos de traducciones/moneda reproducidos por separado también en el commit base.

## Evidencia automatizada

- `ApiContractRepositoryTest`: referencias compartidas/cíclicas, metadata heredada, búsquedas, hash canónico, referencias inválidas, duplicados y cambios de contratos transitivos.
- `ApiContractHttpTest`: descargas exactas protegidas, checksums/pins, límites de descarga, descubrimiento y consultas HTTP, gate/lectores en producción, límites, validación, referencias, revisiones e integridad de artefactos.
- `ApiContractsTest`: generación real desde el módulo, allowlist, PUT/PATCH, esquemas, respuestas, recuperación selectiva, límite de salida, integridad y ausencia HTTP fuera de local.
- Pruebas funcionales existentes de autenticación, catálogo y empresa: acreditan comportamiento real de endpoints; el contrato generado no las sustituye.
- `.github/workflows/api-contracts.yml`: auditoría Composer, pruebas funcionales, integridad/frescura, reproducibilidad, esquema oficial, generación real con Orval, revisión conservadora y artefacto draft.

Para actualizar solo la documentación no ejecutar migraciones contra una base compartida. Para verificar que está al día: `api:contracts check` y reproducir la generación en el perfil anterior. Los resultados locales y límites de herramientas se registran en el PR de esta implementación. La suite previa tiene dos fallos reproducidos también en un checkout temporal del commit base: desajuste de claves de traducción española y una expectativa de moneda distinta de PEN, aunque PEN es ahora el valor predeterminado. El workflow específico de contratos selecciona las pruebas de aislamiento API relacionadas; el workflow general conserva toda su cobertura y esos fallos no se ocultaron ni modificaron.

## Dominio LIVE v1 — QAT-04

LIVE publica ocho operaciones propias `live.v1.*`, tag `LIVE`, mediante el mismo generador e índice oficial. Sus paths completos `/api/v1/live/*` sobrescriben el servidor con `/`; las operaciones CRM conservan sus identificadores, paths y servidor anteriores. La detección de rutas sin clasificar también cubre el prefijo LIVE. No hay un generador ni allowlist automáticos adicionales.

El contrato normalizado, la autorización de instancias, la idempotencia PostgreSQL, las consultas y condiciones pendientes de integración están en [LIVE_API.md](LIVE_API.md). Las fixtures transferibles están en `tests/Fixtures/live-v1.batch.json`. La fixture Orval usa `getBaseUrlFromSpecification` para respetar el servidor de cada dominio. Los 44 diagnósticos originales siguen siendo la línea base; ninguna operación LIVE debe introducir diagnósticos nuevos o modificados.

## Motor comercial determinista LIVE v1

Las ocho operaciones `live.v1.commercial.*` amplían la superficie autorizada con análisis incrementales, resumen, configuración pública, heartbeat de capacidades locales, polling de evidencia, ACK, resultado exclusivamente de metadatos y corrección humana. El artefacto completo pasa de 85 a 93 operaciones; los contratos CRM y de ingesta anteriores conservan sus revisiones y los 44 diagnósticos existentes.

`CommercialInterpretation` publica taxonomía multilabel, entidades con spans/polaridad/procedencia, referencias CRM y la decisión de evidencia. Los comandos usan `local_only`; no se añade upload, proveedor LLM ni envío de respuestas. La configuración está OFF por defecto. Los detalles de autorización, cursores, revisión, rollout y límites del benchmark están en [COMMERCIAL_INTELLIGENCE.md](COMMERCIAL_INTELLIGENCE.md); la evaluación sin efectos para consumidores está en [SIMULATION_REPLAY.md](SIMULATION_REPLAY.md).
