# Circuito de verificación y seguimiento

## Migración y publicación

Antes de publicar el backend y reiniciar los trabajadores OCR, ejecutar desde `apiocr`:

```sh
php artisan migrate --database=ocr_capyc_vendedores --path=database/migrations/2026_12_04_120000_create_document_workflow_tracking.php
```

Esta migración crea únicamente `document_order_links` y `workflow_events` en la base local. No modifica SC5010, SC6010, tablas maestras ni pedidos históricos. No requiere alterar el esquema de usuarios: `role` admite el valor `verificador`. Asignarlo desde Usuarios con una cuenta administradora. La migración de embalaje existente no forma parte de este cambio.

Compilar el frontend con `npm run build` desde `page-reactocr`. Mantener la configuración actual de acceso a TOTVS y a la carpeta de entrada. Validar el circuito con datos de prueba en el entorno PostgreSQL de integración antes de publicar; las pruebas automatizadas del backend utilizan SQLite aislado y los navegadores interceptan las API.

## Accesos

- Administrador: procesamiento, códigos pendientes, verificación, pedidos y dashboard.
- Operador y Verificador: solamente Códigos pendientes y OC Verificación. Pueden revisar las OC aceptadas, sus PDF, corregir artículos y precios, y crear el pedido desde el documento. No acceden a procesamiento OCR, dashboard, pedidos procesados, usuarios ni configuración OCR.
- Control (`control`): todas las pantallas operativas, incluido procesamiento OCR, dashboard y pedidos procesados. No accede a Usuarios ni Configuración OCR. Se asigna desde Usuarios sin códigos de vendedor y no requiere migración.
- Vendedor existente: conserva su cartera y sus datos comerciales; `/vendedores` continúa como alias de `/verificacion`.

## Seguimiento

`GET /api/pending-codes` devuelve un registro por artículo pendiente. La pantalla es informativa; se corrige y verifica desde Procesamiento de documentos.

`GET /api/workflow-dashboard` combina documentos OCR, carpeta de entrada, cabeceras e ítems activos. Filtra antes de paginar y calcula indicadores sobre todos los resultados. Ambas pantallas consultan nuevamente cada cuatro segundos.

Los vínculos nuevos usan filial y número. Para registros anteriores se consultan las trazas guardadas, el PDF con coincidencia inequívoca y las relaciones de división, sin escribir datos históricos. Los pedidos ambiguos permanecen visibles sin atribuirse a otro documento. Una OC dividida finaliza cuando todos sus pedidos activos tienen `estado_ocs = 1` y artículos activos. Esto acredita generación de CSV, no importación en TOTVS.

Los eventos nuevos permiten mostrar responsable y última actualización. Cuando no existe evidencia histórica del responsable o fecha de procesamiento, no se inventan esos datos.
