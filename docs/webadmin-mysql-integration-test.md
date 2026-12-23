# Integración de WebAdmin, Calendar, Forms y Blog con MySQL/MariaDB

CORE incluye cuatro pruebas de contrato que se ejecutan bajo demanda contra
un servidor MySQL/MariaDB real. La prueba de WebAdmin recorre el ciclo completo.

1. comprueba que la conexión apunta a una base aislada y vacía;
2. crea una colisión ajena dentro del namespace y demuestra que el runner no
   crea registro, tablas ni semillas y preserva definición y datos byte a byte;
3. retira solo esa fixture y aplica el catálogo mediante `MigrationRunner`;
4. verifica el registro y las postcondiciones hasta la migración `0008`.
   Comprueba las siete tablas de Calendar, las dos de Forms y sus seis
   capacidades de lectura, gestión y publicación. Valida su asignación a
   `system_superadmin` y `site_admin`;
5. comprueba que una segunda aplicación no modifica nada;
6. ejecuta dos veces el bootstrap y confirma su idempotencia;
7. reclama y confirma mediante ACK las dos invitaciones bootstrap, comprobando
   tokens y estados de outbox sobre InnoDB sin contactar un SMTP externo;
8. vincula una invitación, activa la cuenta de prueba y verifica su credencial;
9. comprueba login, sesión, autorización y gate HTTP de esquema reales;
10. solicita y confirma una recuperación, cambia la contraseña, demuestra que
    la sesión autenticada anterior queda revocada y accede con la nueva;
11. recorre la gestión real de un editor: invitación, catálogo delegable,
    reenvío idempotente, suspensión, nueva invitación, activación, sustitución
    de capacidades, sesión propia, revocación y reactivación;
12. enfrenta dos actores en workers separados al mismo correo y exige una sola
    identidad, una invitación ganadora y un conflicto controlado, nunca un
    error de almacenamiento;
13. retiene una fila del outbox mientras otro worker suspende al editor y
    demuestra que este espera antes de bloquear el usuario (`outbox → user`);
14. reencola la invitación bootstrap aún pendiente de activar y omite de forma
    idempotente la identidad ya activada;
15. ejecuta workers aislados contra locks InnoDB reales para demostrar que los
    órdenes `user → session` y `user → action → session` no abren el ciclo
    inverso que produciría un deadlock;
16. vuelve a comprobar postcondiciones y gate, y elimina exclusivamente las
    tablas conocidas que creó en esa base.

La prueba de Blog usa la misma base aislada para estas operaciones.

1. genera prefijos efímeros aleatorios y validados para WebAdmin y Blog;
2. aplica el catálogo de WebAdmin `0001`–`0008` y Blog `0001`–`0025`, verificando
   que `0002`, `0004` y `0025` registran sus capacidades Blog contra el scope
   WebAdmin;
3. comprueba postcondiciones, capacidades, idempotencia y gates HTTP reales,
   incluidas las tablas de etiquetas, su relación live, heads y workspaces;
4. autentica un actor WebAdmin y recorre alta, idioma adicional, guardado,
   etiquetas privadas, publicación atómica, resolución pública, sitemap y
   retirada;
5. enfrenta dos conexiones a una versión editorial obsoleta y exige un
   conflicto optimista sin pérdida de datos;
6. verifica que cada mutación genera auditoría WebAdmin mínima dentro de la
   misma transacción y que un fallo de auditoría revierte el alta completa;
7. enfrenta dos procesos y conexiones al alta de la misma identidad Unicode de
   etiqueta y exige un único término canónico; repite la carrera con dos nombres
   distintos que colisionan en slug y conserva ambas identidades con resolución
   determinista, sin error de almacenamiento;
8. vuelve a verificar la postcondición de esquema y las versiones de workspace
   resultantes después de las carreras;
9. elimina solo el registro, las tablas y los marcadores efímeros pertenecientes
   a sus dos prefijos y workers.

Una prueba de Calendar reproduce una actualización desde WebAdmin `0007` con datos
de eventos, traducciones y excepciones. Interrumpe `0008` después del primer
ALTER confirmado y comprueba que la reanudación conserva las filas y solo
ejecuta el ALTER pendiente. Comprueba las horas finales opcionales e iguales
al inicio, los rechazos ante fechas incoherentes y la detección de una
columna inesperada. Verifica los accesos a Calendar, Forms, WebAdmin y Media.

Otra instala WebAdmin con el prefijo más largo que admite la configuración.
Comprueba que las claves foráneas y las restricciones CHECK de Calendar
conservan el prefijo, son únicas y caben en el límite de 64 caracteres.
La segunda ejecución de las migraciones debe dejar el esquema intacto.

La suite portable incluye `WebAdminBootstrapServiceTest` para comprobar
también la actualización de instalaciones con administradores existentes.
Al aplicar `0006` y `0007`, cada rol protegido conserva sus usuarios, recibe
los permisos de la nueva función y mantiene las invitaciones anteriores.
El arranque rechaza por separado esquemas parciales, permisos ausentes,
etiquetas incompatibles y cambios de delegación o de módulo.

La suite normal omite las cuatro pruebas MySQL sin abrir conexiones. Se habilitan
juntas cuando `LIQUIDSTACK_TEST_MYSQL_INTEGRATION` vale exactamente `1`.

## Barreras de seguridad

- La prueba no carga ni inspecciona `.env`.
- Solo lee variables con el prefijo `LIQUIDSTACK_TEST_MYSQL_`.
- Las cuatro pruebas comparten la configuración y las protecciones de
  `tests/Integration/MySqlTestDatabase.php`. La conexión de control se
  obtiene con `SharedPdoConnectionFactory`. Calendar usa una segunda
  conexión con `MySqlSessionContract` para simular la interrupción del DDL.
- El nombre de la base debe cumplir
  `liquidstack_core_test_[a-z0-9_]{1,32}`; cualquier otro se rechaza antes de
  construir PDO.
- La base debe existir previamente y no puede contener tablas, vistas,
  rutinas, triggers ni eventos.
- Se toma un lock exclusivo por base para impedir dos ejecuciones simultáneas.
- PHPUnit no crea ni elimina la propia base de datos.
- La limpieza solo elimina `ls_module_migrations` y las tablas enumeradas en
  los contratos. WebAdmin usa `ls_webadmin_`, Calendar usa `wa_` o el
  prefijo máximo generado para esa prueba, y Blog usa
  prefijos efímeros `lsit_web_<token>_` y `lsit_blog_<token>_`. Si quedan
  tablas desconocidas, la prueba falla y las conserva.
- Los workers de la carrera de etiquetas validan tanto el nombre de la base y
  el prefijo como cada ruta de barrera temporal; no aceptan paths libres ni
  pueden apuntar a un stack consumidor.
- Si la comprobación inicial detecta contenido, la prueba falla sin borrar
  nada.

Debe usarse una base descartable y un usuario dedicado, nunca una conexión de
desarrollo o producción. El operador puede preparar fuera de PHPUnit algo
equivalente a:

```sql
CREATE DATABASE liquidstack_core_test_webadmin
    CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;

CREATE USER 'liquidstack_test'@'localhost'
    IDENTIFIED BY '<contraseña-exclusiva-de-pruebas>';

GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, DROP, INDEX, REFERENCES
    ON liquidstack_core_test_webadmin.*
    TO 'liquidstack_test'@'localhost';
```

La creación del usuario y de la base es deliberadamente responsabilidad del
operador. Una vez terminada la prueba, la base continúa existiendo y vuelve a
quedar vacía.

## Ejecución en PowerShell

Definir las seis variables solo en la consola desde la que se lanza PHPUnit:

```powershell
$env:LIQUIDSTACK_TEST_MYSQL_INTEGRATION = '1'
$env:LIQUIDSTACK_TEST_MYSQL_HOST = '127.0.0.1'
$env:LIQUIDSTACK_TEST_MYSQL_PORT = '3306'
$env:LIQUIDSTACK_TEST_MYSQL_DATABASE = 'liquidstack_core_test_webadmin'
$env:LIQUIDSTACK_TEST_MYSQL_USERNAME = 'liquidstack_test'
$env:LIQUIDSTACK_TEST_MYSQL_PASSWORD = '<contraseña-exclusiva-de-pruebas>'

composer test:mysql-integration
```

La variable de contraseña debe estar declarada. El arnés admite una cadena
vacía de forma intencional cuando el entorno de ejecución puede representarla,
aunque para el uso habitual se recomienda la cuenta dedicada con contraseña
del ejemplo.

Después pueden retirarse de la sesión:

```powershell
Remove-Item Env:LIQUIDSTACK_TEST_MYSQL_INTEGRATION
Remove-Item Env:LIQUIDSTACK_TEST_MYSQL_HOST
Remove-Item Env:LIQUIDSTACK_TEST_MYSQL_PORT
Remove-Item Env:LIQUIDSTACK_TEST_MYSQL_DATABASE
Remove-Item Env:LIQUIDSTACK_TEST_MYSQL_USERNAME
Remove-Item Env:LIQUIDSTACK_TEST_MYSQL_PASSWORD
```

## Ejecución en una shell POSIX o CI

```bash
LIQUIDSTACK_TEST_MYSQL_INTEGRATION=1 \
LIQUIDSTACK_TEST_MYSQL_HOST=127.0.0.1 \
LIQUIDSTACK_TEST_MYSQL_PORT=3306 \
LIQUIDSTACK_TEST_MYSQL_DATABASE=liquidstack_core_test_webadmin \
LIQUIDSTACK_TEST_MYSQL_USERNAME=liquidstack_test \
LIQUIDSTACK_TEST_MYSQL_PASSWORD='<contraseña-exclusiva-de-pruebas>' \
composer test:mysql-integration
```

En CI, la base debe aprovisionarse como servicio efímero antes del comando.
No debe persistirse ninguna de estas credenciales en el repositorio.

## Validación habitual

La red de seguridad no sustituye la suite portable basada en SQLite. Tampoco
es una prueba del proveedor SMTP: el ciclo de integración valida persistencia,
claim y ACK sin enviar correo fuera del proceso:

```bash
composer test
composer test:module-e2e
```

Sin el opt-in, `composer test` termina correctamente e informa de las pruebas
MySQL/MariaDB omitidas. Antes de una release con cambios de DDL, debe ejecutarse
además `composer test:mysql-integration` al menos sobre una versión soportada
de MySQL y otra de MariaDB.
