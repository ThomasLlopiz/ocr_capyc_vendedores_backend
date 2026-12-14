# Informe de pedidos ingresados

Vista `/informe-pedidos`; API `GET /api/reports/entered-orders` y exportación `GET /api/reports/entered-orders/export`. Acceso igual a PV procesados: administrador, Control y vendedor. Operador y verificador no tienen acceso, incluido el endpoint de descarga.

## Datos y filtros

Las cantidades se consultan exclusivamente en SC5010/SC6010 de `dadospro2310` mediante la conexión `totvs`, exclusivamente en lectura. No se utilizan los pedidos de `ocr_capyc_vendedores` ni como alternativa ante errores. Se relacionan por filial y número, se excluyen bajas (`r_e_c_d_e_l_ != 0` o `d_e_l_e_t_ = '*'`) en ambas tablas y cada pedido dividido conserva su propia cantidad. Ante cabeceras antiguas repetidas se toma la activa con mayor `r_e_c_n_o_`, sin modificar registros. Los artículos se agregan antes de unirlos con cabeceras.

Envases es filial 010103 y suma únicamente UM UN; Flexo es 010104 y suma únicamente KG. Se normalizan espacios y mayúsculas de UM. Las cantidades de otras UM, incluidas las vacías, quedan excluidas y generan observaciones. No se consulta SB1010 ni se recalculan embalajes.

Filtros: `desde` y `hasta` YYYY-MM-DD, inclusivos; `modalidad` todas/envases/flexo; `cliente` nombre o código. Se aplican antes de paginar; los totales incluyen todas las páginas. Las fechas de ingreso inválidas quedan vacías y se excluyen al filtrar por fecha. El Excel ignora la página y utiliza la misma consulta. Los nombres comerciales de vendedor se buscan por lote y en lectura en SA3010 mediante `totvs`; si no están disponibles se muestra c5_vend1. Cliente y OC proceden de c5_xnomcli, c5_cliente y c5_xoccli guardados.

## Origen de las fechas

- Fecha ingreso: `SC5010.c5_emissao` de TOTVS, como fecha de emisión del pedido. No representa un registro de cuándo fue importado a TOTVS ni la fecha del OCR. El filtro conserva este campo y no sustituye su valor por fechas locales.
- Fecha estimada entrega: mayor `SC6010.c6_entreg` válida de los artículos activos de TOTVS. Si hay fechas distintas o inválidas se informa; las inválidas se excluyen de la selección. No se aplican valores por defecto de AutoXtract al informe.

## Excel y despliegue

Archivo OOXML .xlsx con ocho columnas: OC INTERNA, tienda, Vendedor, Fecha ingreso, Cliente, OC Cliente, FECHA ESTIMADA ENTREGA y Cantidad Solicitada, fechas numéricas con formato DD/MM/YYYY, cantidades numéricas con dos decimales de presentación sin redondeo previo y números de pedido/OC como texto. Una segunda hoja contiene los totales, criterios de fechas y observaciones por filial/pedido, incluida la exclusión de cantidades con UM incorrecta. Excel tiene un límite nativo de aproximadamente 15 cifras significativas. Las sumas globales utilizan BCMath sobre los resultados numéricos originales de TOTVS; no cambian la precisión de las columnas existentes.

Se requieren las extensiones PHP `bcmath` y `zip`, declaradas en Composer. No se agregan paquetes externos, migraciones ni cambios de datos. Ejecutar el proceso habitual de instalación de Composer y compilación del frontend; si las rutas están cacheadas, regenerar la caché de rutas. No se escribe en TOTVS.

## Verificación

Pruebas PHPUnit: límites inclusivos, filtros de nombre/código/modalidad, bajas de cabecera e ítem, pedidos divididos, igual número en dos filiales, cabeceras repetidas, UM incorrectas, fechas inválidas/diferentes, cantidades pequeñas, permisos y Excel con todas las páginas y tipos de celda. Playwright: navegación, filtros aplicados, totales globales, paginación, descarga y roles restringidos. Las pruebas usan datos sintéticos y conexiones SQLite aisladas.

Se prueba expresamente que pedidos y cantidades presentes únicamente en la base local no aparezcan en la vista ni en el Excel.

## Codificación y vendedor

Se reutiliza `App\Helpers\Totvs` para convertir los textos WIN1252 a UTF-8 antes de construir el JSON y el Excel, conservando textos ya válidos. Los parámetros de búsqueda de cliente se adaptan a la codificación de la conexión. El filtro `vendedor` acepta nombre o código (c5_vend1), se aplica en el backend sobre todos los resultados antes de paginar y afecta a los totales y a la exportación. No depende de los códigos asignados al usuario.

El aviso general cuenta pedidos con cualquier observación, incluidas fechas diferentes o inválidas. Solo las observaciones de UM incorrecta excluyen cantidades. Las columnas Fecha entrega OC, DIAS DIF y Fecha Paso técnica fueron retiradas de la vista y del Excel.

## COMEX

COMEX es un filtro comercial por `SC5010.c5_lojacli = '21'`, sin forzar una filial. El frontend envía `modalidad=envases&c5_lojacli=21` tanto al consultar como al exportar; el backend también admite `modalidad=comex` por compatibilidad. Estos pedidos conservan naturaleza ENVASES y suman únicamente UN en los totales de Envases. No se generan totales COMEX separados ni se convierten sus unidades a KG. El filtro incluye la tienda 21 también en filial 010106 y otras filiales, excluyendo otras tiendas. Se mantienen los cruces de artículos por filial y número y la exclusión de bajas.
