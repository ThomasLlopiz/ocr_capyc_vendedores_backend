# Circuito de OC y comprobación de TOTVS

## Etapas

1. **Procesar OCR**: Control o Administrador procesa el PDF y completa empresa, cliente, tienda, filial, vendedor y OC. Al pulsar **Avanzar OC**, el backend vuelve a consultar SB1010: si hay problemas pasa a Validar códigos; si todos los artículos son válidos pasa directamente a Verificar OC. Los datos obligatorios incompletos impiden avanzar.
2. **Validar códigos**: Operador, Control o Administrador abre la OC desde **Validar**, consulta su PDF, corrige códigos, guarda, verifica y elige entre coincidencias. **Enviar a Verificar OC** requiere todos los artículos válidos. Una OC con códigos resueltos permanece disponible para el envío explícito.
3. **Verificar OC**: Verificador, Control o Administrador revisa todas las OC válidas, independientemente del vendedor comercial. Puede corregir cantidades, revisar embalaje y crear el pedido. No muestra Historial, selección de tabla ni búsqueda de precios. Conserva la tabla guardada; si falta, la creación utiliza `SA1010.a1_tabela` del cliente y tienda correspondientes, con el valor de respaldo existente.
4. **OC procesadas**: conserva PDF, edición, selección de tabla, búsqueda de precios, división, TES y CSV. La creación mantiene su transacción y el bloqueo del documento para evitar duplicados. Pedidos e ítems se identifican por filial/número/ítem.

El rol vendedor anterior conserva compatibilidad con su cartera. Los roles nuevos no requieren códigos comerciales. Usuarios y Configuración OCR siguen reservados al administrador.

## Persistencia y publicación

No se necesita una migración nueva para este cambio. Las transiciones explícitas guardan `extracted._workflow_stage` (`ocr`, `codes`, `verification`) y reutilizan los estados `review`/`accepted`. Los documentos anteriores se clasifican a partir de sus datos sin actualizarlos por leer un listado. No se ejecuta una conversión masiva ni se cambian pedidos históricos.

Se requieren las tablas locales de seguimiento y embalaje de la versión anterior. Compilar el frontend con `npm run build` y publicar el backend junto con él; reiniciar los trabajadores OCR para que las extracciones nuevas identifiquen su etapa inicial.

## Comprobación en TOTVS

`TotvsOrderStatus` realiza únicamente SELECT sobre `SC5010` mediante la conexión `totvs`, configurada para `dadospro2310`. Busca filial y número, excluye ambas marcas de baja lógica y compara cliente, tienda y OC. Una coincidencia numérica con datos distintos se informa como diferencia; varias coincidencias activas no se confirman.

Estados por pedido: pendiente de CSV, CSV generado pendiente en TOTVS, incorporado, diferencia y no se pudo comprobar. Una falla de conexión no se presenta como pedido ausente ni como importación confirmada. No se modifica `estado_ocs` a partir de la consulta: ese campo continúa indicando generación del CSV.

Las consultas se agrupan y se conservan en caché durante 30 segundos. OC procesadas actualiza cada 30 segundos. **Comprobar TOTVS** llama a `GET /api/orders/{filial}/{number}/totvs?refresh=1` y omite la caché. La respuesta incluye la hora de comprobación.

## Dashboard y pruebas

El dashboard consulta cada 15 segundos, conserva las siete tarjetas y los gráficos, y muestra solo OC pendientes. Una OC dividida permanece pendiente mientras alguno de sus pedidos activos no esté confirmado. Las completamente incorporadas cuentan exclusivamente en su tarjeta. Se conservan los enlaces **Ver** y el detalle de artículos.

Las pruebas usan SQLite aislado para backend y API simuladas en Playwright. Cubren ambos recorridos, permisos, corrección y selección de códigos, bloqueos/bajas, cajas y pallets, división, TES, PDF, CSV, identificación por filial, diferencias, caída de TOTVS, actualización manual y agregación de pedidos divididos. Antes de publicar, validar la conexión y el esquema reales de PostgreSQL/TOTVS en integración; estas pruebas no conectan con datos productivos.
