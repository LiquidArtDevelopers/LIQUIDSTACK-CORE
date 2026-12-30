# Equipo del panel de WebAdmin

La migración 0010 añade el perfil de administrador delegado. Conserva los
usuarios y las asignaciones existentes. El acceso al panel se administra
por separado de las familias o los clientes de la zona privada.

| Perfil | Puede invitar | Puede traspasar la titularidad |
| --- | --- | --- |
| Mantenimiento | Administradores delegados y editores | Sí |
| Administrador titular | Administradores delegados y editores | No |
| Administrador delegado | Administradores delegados y editores | No |
| Editor | Nadie | No |

## Entrega al cliente

1. En «Equipo del panel» usa «Invitar al panel» y elige «Administrador delegado».
2. Espera a que el cliente tenga una cuenta activa. Confirma su identidad.
3. Desde mantenimiento abre «Gestionar acceso» de esa persona, despliega
   «Traspasar titularidad» y confirma el cambio.
4. Pide al cliente que vuelva a entrar. Comprueba que figura como único
   titular y que el titular anterior está suspendido.

El traspaso se completa en una sola transacción. Se retiran los roles y
concesiones del titular saliente, se elimina su credencial de acceso y se
invalidan las sesiones y enlaces de las dos cuentas afectadas. Se conserva
el historial y el acceso de mantenimiento. El titular saliente queda
suspendido sin rol y fuera del borrado de editores y delegados. Repetir
el alta inicial no deshace la entrega.

## Alcance

Desde la ruta configurada de WebAdmin —`/admin` por defecto— se puede:

- consultar editores mediante paginación opaca;
- invitar una identidad nueva;
- reenviar una invitación que ya no tenga entrega pendiente;
- suspender y reactivar editores y administradores delegados;
- eliminar definitivamente una cuenta suspendida tras confirmar su identidad;
- sustituir únicamente el subconjunto de capacidades que el actor puede
  delegar.

Las cuentas protegidas nacen en el [alta inicial](webadmin-bootstrap.md).
La invitación normal nunca concede mantenimiento ni titularidad. El traspaso
es una operación separada, con confirmación y sesión de mantenimiento.

## Capacidades

Las acciones requieren capacidades efectivas. Para invitar, traspasar o borrar se
comprueba además el rol, su procedencia y el alcance de la operación.

| Capacidad | Permite |
| --- | --- |
| `webadmin.users.view` | Listar y consultar editores. |
| `webadmin.users.invite` | Invitar y reenviar invitaciones. |
| `webadmin.users.suspend` | Suspender y reactivar editores. |
| `webadmin.users.capabilities.manage` | Sustituir capacidades delegables. |

El borrado exige a la vez `webadmin.users.view`, `webadmin.users.suspend`
y `webadmin.users.capabilities.manage`, además del rol protegido de
mantenimiento o administrador titular. El delegado y el editor carecen
de esta facultad, incluso si reciben esas capacidades por separado.

El esquema inicial marca como delegable únicamente
`webadmin.users.view`. Las capacidades administrativas de invitación,
suspensión y asignación no pueden propagarse desde esta UI. Un módulo futuro,
por ejemplo Blog, podrá sembrar capacidades `blog.*`; solo aparecerán si el
módulo está activo, la capacidad está marcada como delegable y el actor también
la posee.

Una sustitución no es un borrado total. WebAdmin solo añade o retira
capacidades del subconjunto administrable por ese actor y conserva:

- capacidades de módulos desactivados;
- capacidades no delegables;
- capacidades delegables que el actor no posee.

## Identidades administrables

Los administradores protegidos gestionan a los editores y delegados.
Los delegados pueden invitar, pero no administrar a otros delegados.
Nadie puede usar estas acciones sobre su propia cuenta o una protegida. El servicio revalida estos datos dentro de la misma transacción que la
mutación. Los identificadores internos de base de datos no salen en HTML, URL,
DTO ni cursor; las rutas y el cursor firmado usan exclusivamente el UUID
público de la identidad. La clave interna de ordenación se resuelve dentro de
la transacción después de autorizar el listado. La auditoría vincula al
actor mediante una clave interna mientras exista su cuenta. Al eliminarla
esa referencia queda vacía. El historial conserva el UUID público del objetivo.

El nombre visible es opcional. El correo se canonicaliza y sigue siendo único.
Los formularios y errores no incluyen contraseñas, tokens, hashes, IDs internos
ni detalles de almacenamiento.

## Rutas HTTP

El prefijo mostrado es el predeterminado y cambia junto con la configuración de
WebAdmin:

| Método | Ruta | Contrato |
| --- | --- | --- |
| `GET` | `/admin/users` | Listado; admite solo `after`. |
| `GET` | `/admin/users/invite` | Formulario de invitación. |
| `POST` | `/admin/users/invite` | Invita a un editor o administrador delegado. |
| `POST` | `/admin/users/transfer` | Traspasa la titularidad a un delegado activo. |
| `GET` | `/admin/users/edit?user={uuid}` | Detalle y acciones autorizadas. |
| `POST` | `/admin/users/capabilities` | Sustitución acotada de capacidades. |
| `POST` | `/admin/users/suspend` | Suspensión. |
| `POST` | `/admin/users/resume` | Reactivación. |
| `POST` | `/admin/users/delete` | Eliminación definitiva de una cuenta suspendida. |
| `POST` | `/admin/users/invite/resend` | Reenvío de invitación. |
| `GET` | `/admin/users/updated` | Destino PRG genérico para una sesión WebAdmin válida. |

Los `POST` aceptan exclusivamente
`application/x-www-form-urlencoded`, un conjunto exacto de campos y el CSRF de
la sesión autenticada. `capabilities[]` es una lista canónica, sin duplicados ni
estructuras anidadas. Todos los éxitos e idempotencias terminan con `303` hacia
la pantalla genérica; no se transportan resultados o PII en la query. Ese
destino no vuelve a exigir `webadmin.users.view`: quien ejecutó una operación
con otro gate independiente puede leer la confirmación. El enlace de retorno
apunta al listado si puede consultarlo y al panel en caso contrario.

Las navegaciones `HEAD` producen cuerpo vacío y no deslizan sesiones, consultan
usuarios ni mutan la base de datos. Todas las respuestas mantienen `no-store`,
`noindex`, CSP restrictiva, denegación de framing y las cabeceras privadas del
resto de WebAdmin.

## Ciclo de vida

### Invitación

Solo se crea una identidad inexistente. La operación inserta de forma atómica
el usuario `invited`, su fila de credenciales vacía, el rol `editor`, las
capacidades permitidas, una entrega `invite` pendiente y la auditoría. El correo
real se genera y envía después mediante el outbox; la petición HTTP nunca habla
con SMTP.

### Reenvío

Si ya existe una entrega `pending` o `processing`, el reenvío es idempotente y
no crea otra. Cuando la entrega anterior está terminada, se revocan tokens de
acción y sesiones ligadas a ellos antes de encolar la nueva invitación. Solo es
válido para una cuenta que nunca fue activada.

### Suspensión

Una suspensión incrementa `auth_version`, revoca sesiones y tokens de acción,
termina entregas abiertas y cambia el estado a `suspended`. Así, una sesión que
estuviera activa antes de la operación deja de ser válida inmediatamente.

### Reactivación

Una cuenta previamente activada vuelve a `active`. Si nunca fue activada,
vuelve a `invited` y se encola una invitación nueva; en ese caso el actor también
necesita `webadmin.users.invite`. `auth_version` nunca disminuye. Una credencial
con política antigua no impide reactivar la cuenta: el acceso seguirá exigiendo
el flujo de recuperación para adoptar la política vigente.

### Eliminar una cuenta definitivamente

Para retirar el acceso de forma reversible basta con suspender. Los estados de
la cuenta son `invited`, `active` y `suspended`. La revocación afecta a sesiones
y enlaces. El borrado definitivo elimina la identidad del panel. Para recuperar
el acceso en el futuro hará falta una nueva invitación y una cuenta nueva.

1. En «Equipo del panel» abre «Gestionar editor» o, para un delegado,
   «Gestionar acceso». Comprueba la dirección.
2. Si la cuenta sigue activa o invitada, pulsa «Suspender editor» o
   «Suspender acceso» y vuelve a abrir la ficha.
3. Despliega «Eliminar cuenta definitivamente», revisa a quién afecta, marca
   la confirmación y pulsa «Eliminar cuenta».

Solo aparece para otra persona con suspensión registrada y un único rol
manual de editor o delegado. Las cuentas protegidas, sin rol, con varios
roles o con asignación de sistema quedan excluidas. Esta operación es
independiente de «Usuarios web y accesos» y no modifica las cuentas de familias.

El formulario envía `csrf`, `target` (UUID), `delete_token` y `confirm=delete`.
La confirmación queda ligada a la sesión, la identidad, el rol y la suspensión
concretos. Si se reactiva y vuelve a suspender la cuenta, hay que abrir
la ficha de nuevo. El servidor comprueba todas las condiciones al recibir
la petición.

El borrado retira perfil, sesiones, credenciales, permisos, tokens y entregas
propias en una sola transacción. Conserva las publicaciones, la auditoría y
las cuentas invitadas por esa persona, incluidas sus invitaciones pendientes.
El historial registra `webadmin.editor.deleted` o
`webadmin.delegated_admin.deleted` sin guardar datos de acceso.

La ficha indica cuántos archivos de Media pasarán a cargo de la persona que
confirma la baja. La confirmación incluye la lista de identificadores. Si cambia
la lista, hay que revisar la cuenta de nuevo. Los archivos activos, sus variantes
y sus enlaces se conservan. Se registra un evento `webadmin.media.custody` por
archivo con el identificador original y el de la cuenta responsable. La baja no
cambia la autoría de entradas de Blog. Si se mostraba el nombre del perfil
eliminado, su firma dinámica ya no estará disponible.

Una cuarentena o la actualización de otro perfil puede impedir el borrado.
En ese caso se revierte también el cambio de custodia y la cuenta sigue
suspendida. Las invitaciones enviadas y el perfil propio no bloquean la operación.
Este cambio utiliza el esquema existente y no requiere migraciones.

## Transacciones, concurrencia y outbox

La autorización mostrada por la UI es solo una ayuda de presentación. Cada
mutación vuelve a bloquear y validar SID, CSRF, versión de autenticación,
estado del actor, capacidades, identidad objetivo, roles y estado de ciclo de
vida dentro de la transacción.

En MySQL/MariaDB se usan prepares nativos, `SELECT ... FOR UPDATE` y un reintento
acotado para deadlock, timeout o colisión de correo. En SQLite se usa
`BEGIN IMMEDIATE`. El orden canónico evita ciclos con el despachador:

1. outbox objetivo, cuando la operación lo afecta;
2. usuarios actor/objetivo por ID ascendente;
3. sesión autenticada del actor;
4. tokens de acción objetivo;
5. sesiones objetivo.

El lock de tokens carga únicamente los aún vivos. Las sesiones vinculadas a
todo el historial se localizan mediante una subconsulta con un número constante
de parámetros, por lo que la retención histórica no expande un `IN (...)` ni
alcanza límites de placeholders. El deslizamiento de sesión es idempotente:
MySQL puede informar cero filas modificadas si los timestamps ya coinciden sin
que ello signifique que la fila bloqueada haya desaparecido.

Solo se actualizan filas previamente bloqueadas. Una excepción revierte también
la auditoría y la entrega, de modo que no quedan invitaciones parciales.

## Auditoría y privacidad

Cada éxito, idempotencia y denegación autorizada genera un evento con UUID de
petición, actor, sesión, código, resultado y, cuando corresponde, UUID público
del objetivo. No se guardan correo, nombre, CSRF, SID, token de acción, hash,
IP, user-agent ni payload del formulario en `metadata_json`.

Los DTO de editores ocultan correo y nombre ante `var_dump`, `var_export` y
serialización accidental; los valores solo se revelan explícitamente para
renderizar la respuesta privada. Las excepciones públicas de almacenamiento no
incluyen SQL, parámetros ni PII.

## Validación antes de publicar

Además de la suite normal, este corte debe comprobarse con:

```powershell
composer test
composer test:mysql-integration
composer test:module-e2e
composer validate --strict
composer audit
```

La prueba MySQL/MariaDB es opt-in, usa exclusivamente una base aislada con el
prefijo exigido por su runbook y elimina las tablas de prueba al finalizar. No
debe apuntarse nunca a la base real de un consumidor.
