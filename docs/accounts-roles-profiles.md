# Accounts: roles y perfiles opcionales

La migración 0002_accounts_roles_and_profiles añade roles, permisos por rol, asignaciones
y perfiles con namespace. No altera el SQL ni el checksum de 0001.

## Autorización

AccountsRoleService recibe AccountsRoleRepository, un catálogo explícito
de permisos del proyecto y un Clock opcional. No instancia proveedores de
autenticación, API ni correo, y no depende de WebAdmin.

Puertos de lectura:

- knownPermissions(), roles(), role(code).
- account(id): metadatos de cuenta, sin hash.
- listAccounts(search, status, page, perPage): página limitada a 100 filas.
- accountRoles(id): versión de autenticación, roles, permisos directos
  y permisos efectivos.

Puertos de mutación:

- createRole(code, label, permissions).
- updateRole(code, expectedRevision, label, permissions).
- deleteRole(code, expectedRevision): rechaza roles todavía asignados.
- assignRoles(id, roles, expectedAuthVersion): conserva los permisos directos.
- setDirectPermissions(id, permissions, expectedAuthVersion).
- suspendAccount(id, expectedAuthVersion).
- resumeAccount(id, expectedAuthVersion): activa una contraseña local
  existente. Sin contraseña deja pendiente la identidad hasta su prueba.
- `deleteAccount(id, expectedAuthVersion, email, guard)` elimina una
  cuenta suspendida tras verificar la versión y la dirección de correo.

La eliminación exige una función de autorización (`guard`). Es opcional en
las demás mutaciones. El adaptador HTTP debe revalidar dentro de esa función
la sesión, CSRF y capacidades del operador, lanzando una excepción si
se deniega. El callback se ejecuta al principio de la misma transacción
PDO. Los comandos internos autorizados pueden usar estos puertos sin
adaptador HTTP.

Las revisiones evitan sobreescrituras por formularios obsoletos. Cambiar
permisos de un rol invalida sesiones y acciones de todas sus cuentas;
cambiar asignaciones, permisos directos o estado invalida los de la cuenta.
Las operaciones sin cambios conservan su versión. Un rol asignado no se
borra en cascada desde el puerto administrativo.

Los permisos deben estar declarados por el proyecto. Se rechaza el
namespace webadmin.* y no se transforma ningún rol de Accounts en rol o
capacidad administrativa. Tablas, identidades y sesiones son independientes.

AccountPrincipal expone roles()/hasRole() y permisos efectivos: la unión
sin duplicados de permisos directos y heredados de roles. Los guards de
URLs y contenidos deben consumir esta autorización en servidor. El código
de cada rol es estable; la etiqueta visible se puede editar con CAS.

Admission recibe permissions=[] y roles=[] por defecto. El proveedor del
proyecto debe declarar ambos explícitamente cuando corresponda. Una
identidad verificada no obtiene acceso por omisión. Si se declaran roles,
la incorporación copia la asignación dentro de la transacción de alta;
un esquema ausente o un rol desconocido hace fallar toda el alta.

## Categorías de distribución

Las categorías agrupan cuentas para comunicaciones y documentos privados.
Cada proyecto define sus nombres. Usar nombres de grupos sin datos personales.
Los roles y los permisos efectivos siguen determinando quién puede acceder
al área privada y a cada recurso. Cambiar una categoría mantiene intactos
roles, permisos, sesiones y datos de activación.

### Administrar desde Usuarios web

1. Abrir **Categorías** para consultar el catálogo, buscar o pasar de página.
   La ventana muestra ocho nombres por página. **Nueva categoría** permite
   guardar un nombre incluso sin cuentas asignadas. Usar nombres distintos
   de hasta 60 caracteres en una línea. Cada cuenta admite hasta 32 categorías.
2. Marcar las cuentas de la página actual y pulsar **Guardar**. Para incluir
   más cuentas, abrir otra página de usuarios y editar la misma categoría.
   El servidor conserva las asignaciones fuera de la página enviada. Se
   pueden combinar búsqueda de usuarios, estado y filtro por categoría.
3. Para editar una sola cuenta, abrir el enlace de categorías bajo su correo.
   La ficha completa también permite crear una categoría al asignarla.
   **Idioma de los comunicados** permite elegir entre los idiomas de las
   rutas públicas de Accounts, como Euskara y Castellano. **Predeterminado**
   deja la preferencia vacía. La lengua del panel se elige por separado.
4. Renombrar una categoría conserva sus miembros y su identificador.
   Desmarcar una cuenta la saca del grupo. **Eliminar categoría** requiere
   confirmación y afecta a todas las páginas. Se pierde el acceso que
   dependía de esa pertenencia. Comprobar antes qué entregas la utilizan.
   Al borrar la categoría filtrada, el listado mantiene la búsqueda y el
   estado y vuelve a la primera página sin ese filtro.

### Persistencia y compatibilidad

La migración `0002_accounts_roles_and_profiles` aporta los perfiles.
`accounts.distribution` conserva por cuenta las pertenencias y el idioma
opcional. `App/config/accounts-access.php` admite `categories` junto a
`permissions` e `invitations` como lista opcional de hasta 100 nombres
iniciales distintos. Al volver a un paquete anterior sin esa opción, retirar
primero la clave porque el catálogo antiguo rechaza claves desconocidas.

Con WebAdmin y Accounts en la misma conexión, `AccountsAdminRuntimeFactory`
inyecta los nombres de tablas de WebAdmin en `AccountsProfileRepository`.
El catálogo y su revisión se guardan en la tabla `state` de WebAdmin bajo
la clave `accounts.distribution.v1`. Se reutiliza el esquema existente.
La primera lectura combina las sugerencias del proyecto y las pertenencias
previas. Las categorías renombradas mantienen su código y las retiradas
conservan una marca para evitar que reaparezcan. Al hacer una copia, incluir
el estado de WebAdmin y los perfiles de Accounts de forma coherente.

En instalaciones de Accounts sin WebAdmin, el repositorio sigue admitiendo
lectura de pertenencias y edición individual con `replace()`. En ese modo
`directory()` devuelve `catalog_revision` nula. El listado combina los
nombres iniciales y los perfiles actuales. Una categoría creada solo en una
ficha desaparece al quitar su última asignación. Omitir el editor global
del catálogo si el almacén de WebAdmin no está disponible.

### Comprobaciones al guardar

- Bajo la ruta de Accounts en WebAdmin, `POST /users/categories` actualiza
  una cuenta y `POST /users/catalog` gestiona la categoría y sus miembros.
  Comprobar el origen, el CSRF y las revisiones enviadas. La capacidad
  `webadmin.users.capabilities.manage` se revalida en la transacción.
  Si hay un conflicto, recargar la versión guardada antes de continuar.
- `AccountsCategories::memberships()` devuelve por cada código de categoría
  el identificador de pertenencia vigente. Usar el código devuelto por el
  catálogo en vez de calcularlo a partir del nombre visible. Tras una baja y
  una nueva alta cambia el identificador de pertenencia. Recrear una categoría
  eliminada también genera un código distinto. Así se evita reactivar entregas
  anteriores. Verificar siempre la sesión y los permisos en cada acceso.
- Para reproducir las comprobaciones de alta, renombrado, baja, reasignación
  y escrituras concurrentes, ejecutar
  `php vendor/bin/phpunit --do-not-cache-result tests/Accounts/AccountsAdminHttpTest.php`.

## Eliminación definitiva de una cuenta web

En **Usuarios web**, abre la ficha de la cuenta. **Suspender cuenta** cierra
las sesiones e invalida las invitaciones pendientes. Permite reactivar la
cuenta más adelante. Si la baja es definitiva, abre **Eliminar cuenta**,
escribe la dirección de la ficha y marca la confirmación. El borrado no se
puede deshacer. Nunca hace falta eliminar un rol compartido para dar de baja
a una persona.

El operador necesita las capacidades `webadmin.users.capabilities.manage`
y `webadmin.users.suspend`. La ruta relativa `POST /users/delete` del
panel de Accounts comprueba el origen y CSRF. La transacción vuelve a
validar al operador, el estado suspendido, la versión y el correo canónico.
Si el estado ha cambiado, recarga la ficha y comprueba la cuenta.

Se eliminan las credenciales de la web, los vínculos con identidades externas,
el perfil, el alias, las aceptaciones, las sesiones, los enlaces de activación
y recuperación, los permisos directos y las asignaciones de roles. Los roles
compartidos, otras cuentas, los usuarios de WebAdmin y los límites de
intentos se conservan. El borrado solo abarca datos de Accounts. Los correos
ya enviados, los registros del proveedor y las copias de seguridad quedan
fuera de su alcance.

Si un módulo adicional referencia estas tablas mediante claves foráneas,
se cancela la eliminación para evitar que se borren otros datos en cascada.
Revisa las dependencias con el responsable de ese módulo. Una invitación
posterior a la misma dirección crea una identidad nueva.

## Invitaciones manuales

La pestaña **Usuarios web** agrupa el alta, la búsqueda y el estado de cada
cuenta. Tras enviar la invitación se muestra una confirmación con el correo
de destino. **Invitar a otra persona** vuelve a un formulario vacío.
**Ver todas las cuentas** lleva al listado y **Gestionar esta cuenta** abre
la ficha de la persona invitada. Comprueba el destinatario antes de reenviar
una invitación, ya que el último enlace sustituye al anterior.

La ficha resume la activación y los accesos efectivos. El alias solo se
modifica al abrir su edición. El reenvío, la asignación de roles, los permisos
individuales y la suspensión están separados. Para modificar un rol
compartido, usa **Roles y accesos**. Los controles se pueden utilizar también
con teclado y sin JavaScript.

Para activar las invitaciones, instala Accounts y WebAdmin con las
migraciones de ambos módulos al día. En `App/config/accounts-access.php`
declara qué permisos directos reciben las cuentas nuevas. El ejemplo
habilita únicamente el acceso al portal.

```php
return [
    'permissions' => ['portal' => ['label' => 'Acceso al portal']],
    'invitations' => ['permissions' => ['portal']],
];
```

Si omites `invitations`, el formulario y el envío quedan deshabilitados.
La lista debe ser no vacía, sin duplicados y con permisos del catálogo.
Los idiomas disponibles son los de `public_paths` en la configuración de
Accounts. El formulario solo envía al servidor el correo, el idioma y el CSRF.

En **Usuarios web**, el operador con `webadmin.users.capabilities.manage`
puede enviar un enlace para elegir contraseña. El servidor revalida al
operador dentro de la misma transacción que crea la cuenta pendiente y
emite el enlace. El correo se envía al confirmar la transacción.

- El método `MailDelivery::deliver(ResetMessage $message)` se mantiene.
  Para adaptar el texto del correo, consulta `$message->isInvitation()`
  y `$message->locale()`. Usa la ruta `reset` de ese idioma con el parámetro
  `token` y la caducidad indicada por `expiresAt()`.
- El reenvío desde la ficha de una cuenta pendiente conserva sus accesos
  y anula el enlace anterior. Accounts admite cinco envíos por dirección y
  hora. Si falla el transporte, anula el enlace y la cuenta sigue pendiente.
- Las cuentas activas o suspendidas rechazan nuevas invitaciones. Para
  cancelar una invitación pendiente, suspende la cuenta. Esta operación
  requiere también `webadmin.users.suspend`, cierra sesiones y anula enlaces.
- La admisión pública sigue dependiendo de `AdmissionProvider`. Si el
  portal es solo por invitación, devuelve `null` en `admit()` para que una
  solicitud de recuperación de un correo desconocido no cree una cuenta.

## Perfiles

AccountsProfileStore recibe AccountsProfileRepository y un Clock opcional.

~~~php
get(string $accountId, string $namespace): ?AccountProfile
put(string $accountId, string $namespace, array $data,
    int $expectedRevision, ?callable $guard = null): AccountProfile
~~~

La revisión 0 solicita creación. Las posteriores exigen la revisión
guardada; un payload idéntico conserva la revisión. Un namespace tiene
hasta 64 caracteres ASCII de identificador. JSON exige UTF-8 válido,
profundidad máxima 64 y como máximo 65.536 bytes. No se permiten perfiles
huérfanos. La representación opaca en memoria evita exportar sus datos
mediante debug/casts/serialización.

Core no declara campos de socio, teléfono, cursos o proveedores. El
proyecto valida su propio esquema dentro del namespace. Actualizar un
perfil no concede permisos ni modifica la versión de autenticación:
los perfiles no son una fuente de autorización genérica. No se registra
un endpoint público para escribir perfiles.

## Esquema y compatibilidad

RoleSchemaInspector verifica las cuatro tablas nuevas, columnas, claves,
relaciones, constraints JSON/tamaño/revisión y el índice de asignaciones.
El postverificador 0002 exige también la base 0001 correcta. El framework
deriva su checksum del contrato DDL y del verificador.

El dominio puede seguir leyendo permisos directos de un esquema 0001
cuando ninguna tabla opcional existe. Una extensión parcial falla cerrada.
Roles y perfiles exigen 0002. El runtime HTTP actual requiere el gate
completo; doctor informa roles_schema_ready y no ejecuta la factory del
proyecto ni sus proveedores para diagnosticarlo.

## Coste y alcance de la verificación

El runtime HTTP crea un repositorio con `AccountsRepository::withRoles()`
por petición. Valida 0001 y 0002 antes de cargar proveedores. Solo conserva
en esa instancia el resultado positivo de la comprobación del esquema.
Cada consulta de permisos o roles vuelve a leer los datos vigentes. Una
nueva petición o conexión requiere validar otra vez el esquema.

La inspección agrupa las once tablas del prefijo en seis consultas MySQL
o siete MariaDB, incluida la comprobación de la sesión SQL. Rechaza tablas
ausentes, motores incorrectos, referencias fuera del esquema, índices
obligatorios incompletos, controles desactivados y disparadores. El modo
de diagnóstico vuelve a inspeccionar 0001 por separado si la comprobación
conjunta falla, para distinguir un fallo de base de una extensión incompleta.

## Pruebas

Las pruebas aisladas cubren CRUD, CAS, revocación, guard en la transacción,
rollback, ausencia de grants implícitos, perfiles/UTF-8/límites, compatibilidad
0001, adopción nativa inicial y actualización 0001→0002. Dos procesos y
dos PDO de SQLite prueban un único ganador ante escrituras concurrentes
de revisión de rol y perfil. AccountsSchemaBatchTest valida el coste por
inspección, las denegaciones ante cambios y la lectura de permisos actuales.
Su proyección de metadatos en memoria se complementa con la comprobación
de las migraciones en una base aislada del motor de destino.
