# Activación de cuentas por invitación

## Alcance

El proyecto elige los permisos iniciales de la invitación en su catálogo de
acceso. Solo una operación autorizada de WebAdmin puede emitirla. Con
`registration_mode` en `invitation`, una recuperación para un correo desconocido
termina sin consultar al proveedor de admisión, crear cuenta ni enviar correo.
Si se omite esta opción, sigue vigente el proveedor configurado por el proyecto.

La [configuración de autenticación](accounts-authentication.md) permite exigir
una versión concreta de las condiciones y mostrar los textos y enlaces en cada
idioma del proyecto. El responsable del contenido debe cambiar
`acceptance_version` cuando actualice los textos y conservar las versiones
publicadas. Accounts registra la versión aceptada y su fecha, sin archivar el
contenido de las páginas.

## Migración y compatibilidad

El catálogo de Accounts añade `0003_accounts_activation` después de las dos
migraciones ya publicadas. El procedimiento normal de migración del consumidor
crea una única tabla `activation` con el prefijo del módulo, enlazada por
`account_id` y con borrado en cascada. El arranque HTTP comprueba el esquema
cuando el proyecto activa el modo invitación o exige aceptación. La aplicación
no crea tablas durante las solicitudes.

El despliegue conserva los permisos, contraseñas y cuentas anteriores. Las
cuentas existentes carecen de historial de aceptación o acceso hasta que se
registre el hecho correspondiente. Una instalación con la migración anterior
puede seguir utilizando su autenticación habitual y consultar las cuentas sin
activar las nuevas opciones.

## Flujo y garantías

1. La primera invitación crea una cuenta pendiente. El alias interno es
   opcional, de hasta 120 caracteres. Se consulta, busca y edita en WebAdmin.
   Conviene usar referencias breves sin información sensible. El alias queda
   fuera del perfil público, la sesión del usuario y los correos.
2. Reenviar o recuperar sustituye el enlace anterior y conserva tanto el alias
   como los permisos. Una suspensión revoca enlaces y sesiones. Al rehabilitar
   una cuenta todavía sin contraseña, vuelve a quedar pendiente.
3. Mientras la cuenta esté pendiente, el servidor exige la casilla expresa y
   la versión vigente si el proyecto ha configurado aceptación. También se
   aplica a la recuperación. Una versión antigua deja el enlace disponible
   para revisar el texto vigente mientras siga siendo válido.
4. El servicio vuelve a comprobar estado, enlace y versión con bloqueo de
   cuenta. Aceptación, contraseña, activación e invalidación de enlaces y
   sesiones se confirman juntos. Un fallo revierte la operación completa.
5. Una recuperación posterior de una cuenta ya activa o un cambio de
   contraseña conserva la aceptación original. Una nueva versión no exige
   otra aceptación a cuentas ya activas.

## Lectura en administración

Las fechas se devuelven como segundos desde la época Unix en UTC. Un valor
nulo significa que el sistema no tiene constancia del hecho.

| Dato | Momento registrado |
| --- | --- |
| `created_at` | Creación de la cuenta |
| `accepted_at` y `accepted_version` | Primera activación con aceptación explícita |
| `password_set_at` | Último establecimiento o cambio de contraseña, sin contar actualizaciones automáticas del hash |
| `last_login_at` | Último inicio de sesión correcto desde que se habilitó el modo invitación o la aceptación |

Abrir el enlace, guardar la contraseña o consultar una sesión existente no
cuenta como iniciar sesión. La última conexión es un dato histórico y puede
seguir visible después de suspender el acceso.
