# Actualización del circuito de PV

Las rutas API se registran en `bootstrap/app.php`, una sola vez. `AppServiceProvider` ya no vuelve a cargar las rutas.

Después de publicar **backend y frontend de la misma versión**, ejecutar desde `apiocr/`:

```powershell
php artisan route:clear
php artisan route:cache
php artisan route:list --path=api/documents
php artisan route:list --path=api/orders
```

Deben aparecer `POST api/documents/{document}/advance` y `GET api/orders/{filial}/{number}/totvs`. Si el servidor sigue respondiendo “route could not be found”, comprobar que el sitio apunte al `public/` de esta versión y que la URL API del frontend corresponda a ese servidor. Reiniciar el proceso PHP/OPcache según el despliegue si conserva código anterior.

No se requieren migraciones. No se escriben datos en TOTVS. Las comprobaciones usan la conexión `totvs` configurada para `dadospro2310`, agrupan hasta 100 identidades por consulta y buscan únicamente por filial y número, incluyendo bajas lógicas. Un registro es activo cuando `r_e_c_d_e_l_ = 0` y `d_e_l_e_t_` no es `*`; si hay activos e históricos, se prioriza el activo. No comparan cliente, tienda ni OC del cliente. Las bajas se muestran en gris en PV procesados y se consideran resueltas en el dashboard. En pedidos divididos, cada parte se comprueba por separado y el grupo solo se resuelve cuando todas sus partes existen en TOTVS, activas o dadas de baja. El listado de PV procesados actualiza cada 30 segundos sin solicitudes simultáneas; el dashboard conserva su actualización periódica. La comprobación manual invalida la caché compartida de estados.

OCR exige empresa, cliente, tienda, filial y vendedor para avanzar. Los productos pendientes pasan a Validar códigos, donde el envío se rechaza mientras existan artículos sin resolver. La creación del pedido conserva sus validaciones completas.

Las pruebas usan datos sintéticos, SQLite en memoria y respuestas de API interceptadas. No confirman la conectividad del servidor de producción con TOTVS ni ejecutan una importación real.
