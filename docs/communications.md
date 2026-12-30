# Comunicados en WebAdmin

Comunicados es una función opcional de Accounts y WebAdmin. El menú y la ruta requieren la capacidad de gestionar usuarios web. Las categorías se leen de Accounts y admiten etiquetas nuevas. Una categoría no concede permisos.

## Activación

1. Habilitar Accounts y WebAdmin con acceso a la misma conexión. Comprobar el catálogo de permisos del proyecto y la configuración SMTP de WebAdmin. Publicar los recursos sincronizados de WebAdmin, incluidos `webadmin-communications.css` y `webadmin-communications.js`.
2. Comprobar que consola y web comparten la ruta de almacenamiento privado de Media, fuera de la raíz del proyecto. Se necesita PDO SQLite, bloqueo de ficheros local y permiso para crear un directorio hermano de Media. Mantener el directorio privado `communications` entre despliegues. Usar copias consistentes de SQLite.
3. Crear `App/config/communications.php` en el consumidor, con el permiso real que habilita las comunicaciones del proyecto y el tamaño de lote deseado.

```php
<?php
return ['permission' => 'portal', 'batch' => 3];
```

4. Verificar el programador de correo de WebAdmin. El comando existente `composer liquidstack:webadmin:mail:dispatch --limit=20 --format=json --no-interaction` atiende primero las invitaciones y usa el cupo restante para campañas. Ejecutarlo puede mandar correos reales. Probar con datos sintéticos, transporte de captura y almacenamiento independiente.
5. Para pausar esta función retirar el archivo de configuración y conservar los datos privados. No se abren campañas ni se procesan nuevos lotes mientras esté desactivada. Un lote que ya está en ejecución puede finalizar. Al reactivar, los pendientes vuelven a ser elegibles.

## Opciones del remitente y de la cola

La [guía de cuenta remitente](communications-sender.md) explica cómo habilitar la personalización. El historial puede mostrar el estado del planificador si se declara `worker_status` con el nombre del archivo JSON del proceso, por ejemplo `invitations.json`, en el directorio privado que contiene Media. El indicador utiliza `utc` en formato ISO 8601 UTC y los booleanos `ok` y `alert`. Si transcurren más de 130 segundos sin actividad, comprueba la tarea programada.

Desde el detalle se puede pausar y reanudar un lote, cancelar solo lo pendiente o reintentar los rechazos confirmados. Una entrega iniciada puede completarse. Los resultados inciertos se investigan con el proveedor antes de repetir un envío. La cola conserva su formato y añade el control de pausa al utilizarlo. Una versión anterior ignora las pausas. Detén el planificador antes de revertir y resuelve primero los lotes que no deban enviarse.

## Supervisión

La vista se abre en el prefijo del panel seguido de `/communications`. Cada comunicado contiene un asunto y un mensaje de texto. El operador selecciona la audiencia, revisa una lista única y confirma. La revisión está firmada, vinculada a la sesión y caduca a los 30 minutos. Al confirmar se valida de nuevo la selección. Los envíos se realizan por separado. Una baja o cambio de dirección posterior impide usar la dirección guardada. El servidor vuelve a validar los permisos y las pertenencias que justificaron cada selección por categoría.

Cada instalación conserva el estado de la cola y la reserva común de hasta 180 intentos en una hora, con diez segundos entre reservas. Los fallos temporales se reintentan al cabo de uno y cinco minutos. Un rechazo SMTP definitivo queda como fallo. Ante una interrupción tras iniciar la entrega o una respuesta incierta al final de DATA, comprobar el registro del proveedor antes de decidir si corresponde otro envío. Las omisiones por baja se muestran en el detalle del comunicado.

La lista reciente combina campañas, invitaciones y recuperaciones del panel. Para otros correos del proyecto, `MailJournal::record` acepta los tipos `account_invitation`, `account_recovery`, `contact` y `receipt`. Registra hora, resultado y dirección parcialmente oculta. Muestra eventos de los últimos 90 días, con un máximo almacenado de 500 tras cada anotación. No incluir contenido privado ni enlaces de activación en el registro. Las campañas conservan el mensaje, sus destinatarios y el estado de cada entrega para su consulta y reutilización. Aplicar la política de conservación del proyecto al almacenamiento y a las copias de seguridad.
