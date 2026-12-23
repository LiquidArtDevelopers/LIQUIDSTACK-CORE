# Calendar: fin desconocido e intervalo puntual

Disponible en WebAdmin desde Core 1.37.0.

`0008_webadmin_calendar_end` conserva las migraciones 0001–0007. Su contrato
añade extremos finales NULL emparejados para eventos cuyo fin no se conoce y
permite un fin conocido igual al inicio en eventos con hora. Los eventos de día
completo siguen necesitando un intervalo conocido positivo. Una excepción
movida tiene las mismas posibilidades; el dominio y el verificador comprueban
también su compatibilidad con el padre de día completo. No se persiste una fecha
ficticia ni un indicador que sustituya el NULL.

El contrato de migración optativo `MigrationDefinition::schemaWidening()` lleva
un checksum lógico estable: columnas VARCHAR existentes que pasan a admitir
NULL, reemplazos de CHECK por expresión, SQL SQLite, postcondición y prueba de
reanudación versionadas. No admite callbacks de escritura, SQL arbitrario,
cambios de tipo, columnas nuevas ni destinos elegidos por el request. Los
contratos SQL anteriores conservan sus esquemas canónicos y checksums.

En MySQL/MariaDB, el runner consulta los nombres de CHECK realmente existentes,
demuestra cada expresión esperada y construye un solo ALTER por tabla con los
cambios de nulabilidad y de restricciones. No presupone nombres automáticos.
Un paso ya actualizado se omite. Si se interrumpe entre las dos tablas, sólo una
prueba completa de las combinaciones exactas de tablas v1/v2 permite reanudar.
Esto no registra 0008 hasta completar su postcondición y no oculta columnas,
claves, relaciones, checks, triggers, semillas o permisos ajenos al contrato.

La sintaxis y la agrupación de cláusulas siguen la documentación de
[MySQL ALTER TABLE](https://dev.mysql.com/doc/refman/8.0/en/alter-table.html) y
[MariaDB ALTER TABLE](https://mariadb.com/docs/server/reference/sql-statements/data-definition/alter/alter-table).
La recuperación de DDL tras un fallo del servidor depende de la versión:
[MySQL atomic DDL](https://dev.mysql.com/doc/refman/8.0/en/atomic-ddl.html) y
[MariaDB atomic DDL](https://mariadb.com/docs/server/reference/sql-statements/data-definition/atomic-ddl).
Un esquema intermedio no reconocido falla cerrado y exige recuperación del
operador; no se transforma ni se adopta mediante un ledger inventado.

SQLite reconstruye las cuatro tablas afectadas dentro de la transacción
nativa. Conserva columnas, valores, IDs, relaciones, índices y las secuencias
AUTOINCREMENT, incluyendo IDs altos ya borrados. Rechaza previamente una FK
externa a esas tablas y revierte el conjunto ante fallo. No desactiva las FK.
Un preflight tipado y de sólo lectura del planner exige SQLite3.37 o posterior
(introspección `pragma_table_list`) y rechaza índices explícitos ajenos a los dos
nativos antes de cualquier DDL/ledger. Estos índices del consumidor permanecen
intactos para que el operador planifique su conservación, en lugar de borrarlos.
La guardia transaccional repite ese rechazo. El plan de catálogo no abre DB;
el plan de DB/`--dry-run` y el apply bajo lock sí comprueban estas capacidades.

La postcondición de Forms 0007 incluía Calendar v1. Por ello 0008 supersede
explícitamente las postcondiciones de 0006 y 0007 y verifica Forms v1 íntegro
junto a Calendar v2. Los helpers nuevos aceptan el esquema anterior de forma
predeterminada, sin alterar los contratos históricos.

La migración se declara destructiva por su DDL, aunque preserve los datos.
Necesita los gates nativos de confirmación y backup; plan y dry-run no escriben.
Composer no ejecuta la migración. El gate Calendar exige ahora su entrada 0008;
los gates de autenticación, Media y Forms mantienen sus límites anteriores.

## Pruebas de actualizaci?n

- SQLite en memoria: instalación nueva, upgrade de cinco migraciones a ocho,
  ledger previo, gates, datos/relaciones/IDs/secuencias, intervalos inválidos y
  rollback ante referencia externa.
- Contrato tipado: checksum determinista, scope, rechazo de SQL/expresiones
  ajenas al lenguaje acotado y conservación del contrato 0006.
- Integración optativa `CalendarEndMySqlIntegrationTest`: base TEST vacía,
  interrupción real antes del segundo ALTER, replanificación, reintento,
  ausencia de ledger ficticio, preservación de filas, gates y limpieza final.
  Nunca lee `.env`; sólo consume variables `LIQUIDSTACK_TEST_*` y exige una base
  cuyo nombre empiece por `liquidstack_core_test_`.

Consulta [la guía de integración](webadmin-mysql-integration-test.md) para probar la migración en una base desechable y vacía.
