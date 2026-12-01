# Replay comercial sin efectos

El simulador externo puede invocar el backend por CLI durante desarrollo. No existe un endpoint de simulación habilitado en producción ni se necesita introducir eventos ficticios en QAT-04.

```bash
php artisan commercial:evaluate --text='a cuanto esa' --no-interaction
```

La salida stdout es un único `CommercialInterpretation` JSON, con las mismas intenciones, entidades y política de evidencia que usa el worker. `PRICE_INQUIRY` puede coexistir con `productStatus=UNRESOLVED`. Sin un anuncio de capacidad, una necesidad útil termina en `media_unavailable`; no se genera ninguna orden. El comando no escribe eventos, análisis, demanda, cuotas ni mensajes, y no hace llamadas LLM.

Para comparar corpus anotados:

```bash
php artisan commercial:evaluate --dataset=tests/Fixtures/commercial-v1.json --no-interaction
```

El JSON de entrada incluye `datasetVersion`, `reviewStatus` e `items`. Cada muestra declara `id`, `sessionGroup`, `authorGroup`, `split`, `text`, `intents`, `entities`, `productStatus` y `evidenceDecision`. Cada entidad esperada declara `type`, `normalizedValue` y `polarity`. Puede añadirse `capability` sintética para evaluar la política pura sin publicar heartbeats reales.

El corpus incluido es sintético y `synthetic_unreviewed`; conservar esa procedencia. Para evaluar un modelo futuro, construir un holdout humano independiente por sesión/autor/negocio. No convertir una predicción LLM en verdad de referencia ni usar el mismo ejemplo para entrenamiento y validación.

Para el circuito HTTP de evidencia se usan las pruebas `CommercialEvidenceTest` en SQLite temporal y `CommercialConcurrencyTest` en PostgreSQL dedicado. La integración real del frontend debe consumir el OpenAPI completo mediante descubrimiento/pins y contrastar resultados del circuito real, sin equiparar el replay sintético a una conexión TikTok o a captura efectiva del dispositivo.
