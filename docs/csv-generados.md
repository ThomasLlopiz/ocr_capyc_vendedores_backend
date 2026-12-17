# CSV generados pendientes en TOTVS

Vista `/csv-generados`, disponible para administrador, Control, vendedor y verificador. Muestra exclusivamente pedidos activos de la base local con `estado_ocs = 1` y estado `pending` de `TotvsOrderStatus`. Excluye incorporados, bajas TOTVS, comprobaciones fallidas y pedidos sin CSV. Se comprueba TOTVS en lotes, se filtra antes de paginar y se respeta la identidad filial + número, incluidas las divisiones. La pantalla vuelve a consultar cada minuto; utiliza la caché existente de comprobación de 30 segundos.

Endpoints GET protegidos por rol: `/generated-csv`, `/generated-csv/{filial}/{number}/export` y `/generated-csv/{filial}/{number}/pdf`. La descarga y el PDF vuelven a comprobar que el pedido siga pendiente y tenga CSV. La descarga reutiliza `exportOrder` y los helpers existentes `csvSc5`, `csvSc6`, `csvLatin1` y `validateBeforeCsv`: cantidades, TES y entregas guardadas, once campos SC6, terminación `;;` e ISO-8859-1. No cambia estado_ocs, no vuelve a archivar el PDF ni escribe en TOTVS. Se excluyen ítems dados de baja. No se guardan copias de CSV adicionales en la base.

El verificador accede a Validar códigos, Verificar PV y CSV generados. Puede corregir, guardar, validar y enviar códigos resueltos a verificación. Conserva las validaciones actuales y no obtiene acceso a Procesar OCR, dashboard, edición de PV procesados ni administración. El PDF de pedidos procesados se autoriza mediante el endpoint específico de esta vista, sin ampliar el acceso general a documentos de otras etapas.

Dashboard: Sin procesar y Pendiente de generar CSV llevan debajo «Oficina de venta»; Pendiente de validar códigos y Pendiente de verificar llevan «Oficina técnica». Se conservan sus nombres, conteos y navegación.

No se requieren migraciones ni cambios de configuración. Desplegar backend y frontend; regenerar caché de rutas si está habilitada.

Pruebas con datos sintéticos: filtrado antes de paginar, estados excluidos y fallo TOTVS, pedidos con igual número en distintas filiales, descarga sin mutaciones, permisos, avance de códigos y descarga real con Ñ y fechas guardadas.
