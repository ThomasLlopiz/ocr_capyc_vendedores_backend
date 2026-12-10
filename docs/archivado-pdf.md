# Archivado de PDF después del CSV

Configurar en el `.env` de la API (ejemplo también en `.env.ocr.example`):

```dotenv
OCR_PDFS_DIR=/media/ventas_publico/2-PDFS/
OCR_PDFS_PROCESADOS_DIR=/media/ventas_publico/3-PDFS_PROCESADOS/
```

Ambas rutas se leen desde `config/ocr.php`. Deben ser carpetas diferentes, sin contenerse entre sí. El usuario del proceso PHP necesita lectura y permiso para retirar archivos de la entrada, y escritura en procesados. Verificar que el recurso compartido esté montado y disponible antes de habilitar exportaciones.

Durante el despliegue, antes de utilizar esta versión:

```powershell
php artisan migrate --database=ocr_capyc_vendedores --path=database/migrations/2026_12_10_150000_create_document_pdf_archives.php
php artisan config:cache
php artisan route:clear
php artisan route:cache
```

La migración `2026_12_10_150000_create_document_pdf_archives` crea únicamente la tabla local de intentos y errores. No recorre ni archiva pedidos históricos. La comprobación de incorporación en TOTVS permanece independiente y de solo lectura.

El frontend primero genera el archivo CSV y después confirma `estado_ocs = 1` mediante el endpoint existente. Solo después de esa confirmación se intenta archivar. El navegador no permite comprobar que el usuario haya terminado de guardar físicamente la descarga.

Para un PDF compartido, deben tener `estado_ocs = 1` todos sus pedidos activos, identificados por filial y número. Se reutilizan los vínculos explícitos, trazas y relaciones de división existentes; las bajas lógicas quedan excluidas.

El destino lleva el nombre base original, el ID del documento y un UUID. Se crea de forma exclusiva, se comprueba su SHA-256 y se retira el origen. `original_name`, el resultado OCR y la referencia `c5_xpdf` se conservan. `storage_path` se actualiza en una transacción local. Ante error se conserva/restaura el origen, se registra el error en `document_pdf_archives.last_error` y en el log de Laravel, y el CSV continúa confirmado.

PV procesados muestra el resultado y permite **Reintentar archivado** sin generar otro CSV. El endpoint es `POST /api/orders/{filial}/{number}/archive-pdf`, con los mismos roles que la edición de pedidos. El botón **Archivar PDF** permite una solicitud manual explícita para pedidos exportados sin registro de archivado. La consulta del listado no mueve archivos.

El intento conserva el destino previsto para recuperar interrupciones. Si el origen desapareció antes de confirmar la nueva ruta, el visor puede recuperar la copia cuyo hash coincide; el reintento termina la actualización. Una copia incompleta no se sobrescribe: el siguiente intento utiliza un destino nuevo.

La carpeta de procesados no se recorre desde el inventario de entrada. Las pruebas usan archivos sintéticos en directorios temporales aislados y bases SQLite en memoria; no mueven documentos comerciales ni acceden a TOTVS real.
