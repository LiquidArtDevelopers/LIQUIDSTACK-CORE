# Scheduler de correo de WebAdmin en producción

> Estado: implantación y verificación necesarias por proyecto y entorno de
> producción. La pauta Unix siguiente no constituye un instalador portable ni
> cierra por sí sola los criterios de validación de este documento.
> CORE dispone del dispatcher one-shot y del outbox de invitaciones, pero no
> instala ni configura hoy ningún cron, tarea programada o daemon.

## Frontera actual

La recuperación de contraseña no depende de este pendiente. La petición
`POST` intenta entregar su correo de forma síncrona y dirigida al destinatario
de esa solicitud. No crea trabajo en el outbox, no queda esperando un proceso
posterior y no se recupera ejecutando el dispatcher. Si SMTP no confirma la
entrega, la interfaz muestra un fallo genérico y permite iniciar una nueva
solicitud, sin exponer diagnósticos del proveedor, host, destinatario ni causa.
La diferencia respecto al resultado ordinario puede revelar que una identidad
era elegible durante un fallo SMTP; es el compromiso aceptado por el feedback
inmediato y deberá reevaluarse si producción exige no enumeración estricta.

El outbox de WebAdmin queda reservado a entregas que nacen fuera de ese flujo
síncrono, principalmente:

- invitaciones iniciales creadas por el bootstrap;
- invitaciones y reenvíos explícitos de editores;
- futuras notificaciones administrativas que declaren expresamente este
  contrato.

Mientras no se implante el scheduler, esas entregas se procesan de forma
explícita desde la raíz del consumidor:

```console
composer liquidstack:webadmin:mail:dispatch --limit=20 --format=json
```

El comando procesa un lote finito y termina. No espera, no se convierte en
daemon y nunca debe invocarse desde `composer install` o `composer update`.

## Objetivo del pendiente

Cada producción que active WebAdmin deberá poder programar el mismo comando
one-shot con los ejecutables, directorio de trabajo y entorno reales de ese
despliegue. CORE documentará adaptadores de operación, pero no puede crear una
tarea portable porque cron, systemd timers, paneles de hosting y el
Programador de tareas de Windows tienen contratos distintos.

La implantación deberá:

1. ejecutarse por proyecto, sin una cola global compartida entre clientes;
2. cargar secretos desde el entorno seguro del proceso, nunca desde argumentos
   visibles ni desde el repositorio;
3. impedir solapes en la capa de scheduling, aunque leases y fencing sigan
   protegiendo la consistencia en DB;
4. usar un `--limit` entre 1 y 100 y terminar después de cada lote;
5. registrar solo código de salida y contadores seguros;
6. alertar ante errores consecutivos sin imprimir correos, tokens,
   credenciales, respuestas SMTP, DSN o SQL;
7. mantener `zend.exception_ignore_args=On` en el PHP utilizado por la tarea;
8. conservar la entrega `at-least-once`, el backoff y el límite de intentos
   del outbox, aceptando el duplicado excepcional tras un ACK perdido.

La frecuencia concreta pertenecerá al runbook del hosting. Un intervalo corto
puede reducir la espera de una invitación, pero no autoriza a ejecutar un bucle
permanente ni a ignorar límites del proveedor SMTP.

## Pauta Unix: cron y exclusión de solapes

Preparar y autorizar esta integración fuera de Composer. Descubrir primero el
usuario, los ejecutables y las rutas reales; las rutas siguientes son ejemplos,
no defaults de CORE. Mantener el wrapper, lock y estado en un directorio privado
persistente, fuera del document root y del árbol sustituido por el deploy.
Usar permisos restrictivos y no cargar `.env` como código shell: el comando
oficial lee la configuración project-owned.

El wrapper de cada proyecto debe fijar su directorio y ejecutar un único lote:

```console
cd /srv/site/current
/opt/php/bin/php -d zend.exception_ignore_args=1 /srv/private/tools/composer.phar liquidstack:webadmin:mail:dispatch --limit=20 --format=json --no-interaction
```

El PHP de consola puede usar otro `php.ini` que la web. Verificar en ese mismo
binario el driver PDO y la protección de trazas; `public/.php.ini` no asegura
esta última para cron. `-d` activa la directiva para ese proceso sin relajar el
guard ni reescribir la configuración global del proveedor.

Antes de programarlo, el wrapper debe validar la respuesta JSON y conservar
solo código de salida, fecha y contadores permitidos del dispatcher. No anexar
stdout/stderr arbitrarios de Composer ni respuestas SMTP al registro. Añadir
un estado o alerta verificable ante fallos, y rotar o acotar el registro.

Una definición cron posible, tras verificar que `/usr/bin/flock` está disponible:

```cron
* * * * * /usr/bin/flock -n /srv/private/site-ops/mail.lock /srv/private/site-ops/mail-dispatch.sh
```

El wrapper no contiene secretos ni destinatarios. El lock y la exclusión deben
cubrir toda la ejecución, incluso el seguimiento de estado. Un solape puede
saltarse esa ejecución, pero los errores reales deben quedar observables. No
instalar esta línea sin revisar el crontab previo y guardar una copia privada;
preservar las tareas ajenas al proyecto.

Para pausar, desactivar únicamente la entrada identificada de este proyecto;
para reanudar, restaurarla sin duplicarla. Para retirarla, quitar esa entrada
tras confirmar que no queda una ejecución viva y conservar el estado/backup
según la política del operador. Ninguna de estas acciones modifica filas de DB.

## Comprobación de cierre por producción

- `pending` con `attempts=0` y sin `sent_at` significa que no se ha intentado
  entregar. Comprobar scheduler y runtime antes de atribuirlo al proveedor.
- `mail_ready` valida configuración, no autenticación o entrega SMTP. Probar
  únicamente un destinatario controlado y autorizado, sin alterar estados,
  intentos o backoff de la cola a mano.
- Contrastar la invitación encolada, el resultado del dispatcher y su `sent_at`,
  y la recepción real —incluido spam— cuando haya acceso al buzón. `sent` no
  garantiza por sí solo la recepción final ni equivale a cuenta activada.
- Verificar al menos una ejecución realizada por cron, no solo por consola,
  y observar el heartbeat/estado seguro incluso con un lote vacío. Una prueba
  manual satisfactoria no deja automatizadas las invitaciones siguientes.
- Documentar el mecanismo de alerta y quién lo atiende. No provocar una caída
  SMTP ni un fallo terminal en la cola real para probarlo; usar un entorno o
  arnés controlado para esos casos.

## Fuera de alcance

- Volver a encolar recuperaciones de contraseña.
- Enviar filas antiguas o ajenas desde el `POST` de recuperación.
- Provisionar tareas del servidor durante Composer o una migración.
- Compartir workers, credenciales o colas entre proyectos consumidores.
- Usar el scheduler como sustituto de la notificación de fallo en la UI.
- Manipular manualmente estados, locks, hashes o tokens del outbox.

Las futuras campañas para suscriptores de Blog tendrán su propio dominio,
outbox y límites para que un envío masivo no retrase las invitaciones de
WebAdmin. Su alcance está separado en
[Notificaciones de Blog a suscriptores](blog-notificaciones-suscriptores.md).

## Criterios para cerrar el pendiente

- Runbook probado al menos en un cron Unix y en un hosting administrado o tarea
  equivalente, sin secretos en la definición visible.
- Exclusión de solapes y alerta verificadas con códigos de salida reales.
- Prueba de caída SMTP, backoff, recuperación posterior y fallo terminal.
- Prueba de actualización y despliegue que demuestre que Composer no crea,
  habilita ni borra la tarea.
- Procedimiento documentado para pausar, reanudar y retirar el scheduler sin
  modificar filas a mano.
- Confirmación expresa de que el formulario de recuperación continúa siendo
  síncrono y no consulta ni alimenta el outbox.
