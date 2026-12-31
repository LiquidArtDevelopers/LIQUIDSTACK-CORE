# Comunicaciones en WebAdmin

Comunicaciones es una función opcional de Accounts y WebAdmin. El menú y la ruta requieren la capacidad de gestionar usuarios web. Las categorías se leen de Accounts y admiten etiquetas nuevas. Una categoría no concede permisos.

## Activación

1. Habilitar Accounts y WebAdmin con acceso a la misma conexión. Comprobar el catálogo de permisos del proyecto y la configuración SMTP de WebAdmin. Publicar los recursos sincronizados de WebAdmin, incluidos `webadmin-communications.css`, `webadmin-communications.js` y el directorio `communications/`. El editor utiliza DOM, mbstring, fileinfo y GD con JPEG y PNG.
2. Comprobar que consola y web comparten la ruta de almacenamiento privado de Media, fuera de la raíz del proyecto. Se necesita PDO SQLite, bloqueo de ficheros local y permiso para crear un directorio hermano de Media. Mantener el directorio privado `communications` entre despliegues. Usar copias consistentes de SQLite.
3. Crear `App/config/communications.php` en el consumidor, con el permiso real que habilita las comunicaciones del proyecto y el tamaño de lote deseado.

```php
<?php
return ['permission' => 'portal', 'batch' => 3, 'default_language' => 'eu'];
```

4. Verificar el programador de correo de WebAdmin. El comando existente `composer liquidstack:webadmin:mail:dispatch --limit=20 --format=json --no-interaction` atiende primero las invitaciones y usa el cupo restante para campañas. Ejecutarlo puede mandar correos reales. Probar con datos sintéticos, transporte de captura y almacenamiento independiente.
5. Para pausar esta función retirar el archivo de configuración y conservar los datos privados. No se abren campañas ni se procesan nuevos lotes mientras esté desactivada. Un lote que ya está en ejecución puede finalizar. Al reactivar, los pendientes vuelven a ser elegibles.

## Canales y permisos

La ruta del panel termina en `/communications`. Cada tarjeta abre un diálogo con retorno al paso anterior. Los textos del panel obedecen a `panel_languages`. Las versiones del contenido son euskera y castellano, independientes de la navegación. La dirección del proyecto, el idioma y las categorías no se incluyen como datos de ejemplo.

- **Avisos** admite un título y hasta 1.000 caracteres de texto breve por idioma, un icono y una audiencia.
- **Noticias internas** admite portada común con texto alternativo por idioma, texto enriquecido e imágenes interiores. Cada publicación se guarda de forma explícita con revisión, audiencia general o una categoría existente. El botón de vista previa permite revisar el resultado antes de publicar.
- **Envío de correos** permite elegir destinatarios, redactar y revisar en tres pasos. Volver conserva la edición. El historial de lotes, el registro técnico y la cola se consultan dentro del diálogo. Los borradores privados se guardan automáticamente o a petición, con un máximo de 20 por autor. Un conflicto entre pestañas impide sobrescribir una edición más reciente. Al reutilizar un lote se parte de las direcciones externas y de las cuentas originales todavía disponibles, se vuelve a revisar la selección y se conserva el original. Un registro técnico sin el contenido del envío solo permite consulta.

Para la zona privada, una vez comprobada la sesión actual de Accounts, usar `PrivateReader::forAccount($context, $principal)`. Devuelve `null` si la función está desactivada o falta el permiso del proyecto. `sections($locale, true)` devuelve el resumen y `sections($locale)` la lista completa, en ambos casos con claves `avisos` y `noticias`. Insertar una de las dos representaciones en la vista. Los contenidos se leen en diálogo dentro de la página y, si falta la traducción, se muestra la versión existente con su idioma. La ruta privada `/publication-image` debe comprobar de nuevo la sesión, el permiso y la audiencia con un lector nuevo en cada petición. Una imagen ajena, retirada o sin audiencia válida no se entrega. Las publicaciones privadas no se registran como artículos públicos ni se incluyen en el mapa del sitio.

## Alcance del correo y archivos

El permiso configurado y el estado de cada cuenta se verifican antes de incluirla en el directorio. Se puede seleccionar a todas las cuentas, agruparlas por una o todas las categorías elegidas, seleccionarlas individualmente y añadir o excluir destinatarios. Las direcciones externas se pegan separadas por espacios, saltos de línea, comas o punto y coma. En cada caso se comprueba que la dirección externa no corresponda a una cuenta registrada, incluso suspendida. Los destinatarios externos no adquieren acceso al portal. Por lote se admiten hasta 250 direcciones únicas. La prueba controlada con uno o dos destinatarios requiere configuración y permisos de remitente y, en producción, puede enviar correo real.

El idioma de cada cuenta procede de Accounts. Si no está asignado o no es compatible, se usa `default_language` (`eu` o `es`) o el idioma de la marca de WebAdmin. En ausencia de ambos se usa castellano. Para cada idioma presente en la audiencia deben existir asunto y cuerpo. El editor produce HTML filtrado y texto alternativo para los clientes sin HTML. Se permiten hasta ocho archivos comunes (PDF, JPEG o PNG), seis imágenes por idioma y un logotipo de firma. Cada archivo admite 5 MiB. El conjunto de archivos de cada entrega admite 10 MiB, incluida la firma y antes de codificar el mensaje MIME. Comprobar los límites de PHP y del proveedor.

Los metadatos y archivos se guardan en la base privada `communications/campaigns.sqlite`. Las tablas adicionales se crean al usar el módulo. No se cargan rutas de ficheros proporcionadas por el navegador. Los archivos ya vinculados a un lote se conservan para supervisión y reenvío. Los borradores se restringen a su autor. Los archivos sin vínculo se recogen al realizar otra carga tras 24 horas desde su alta, con un límite temporal de 64 archivos o 64 MiB por autor. Se conserva la revisión de las entradas eliminadas sin su contenido para impedir que otra pestaña las restaure. Aplicar las políticas de retención del proyecto a las publicaciones, las campañas y las copias.

## Opciones del remitente y de la cola

La [guía de cuenta remitente](communications-sender.md) explica cómo habilitar la personalización. El historial puede mostrar el estado del planificador si se declara `worker_status` con el nombre del archivo JSON del proceso, por ejemplo `invitations.json`, en el directorio privado que contiene Media. El indicador utiliza `utc` en formato ISO 8601 UTC y los booleanos `ok` y `alert`. Si transcurren más de 130 segundos sin actividad, comprueba la tarea programada.

Desde el detalle se puede pausar y reanudar un lote, cancelar solo lo pendiente o reintentar los rechazos confirmados. Una entrega iniciada puede completarse. Los resultados inciertos se investigan con el proveedor antes de repetir un envío. La cola conserva su formato y añade el control de pausa al utilizarlo. Una versión anterior puede ignorar las pausas y omitir adjuntos, contenido enriquecido o destinatarios externos. Antes de revertir, termina o cancela los lotes nuevos, detén el planificador y conserva una copia coherente de la base privada.

## Supervisión

El operador selecciona la audiencia, revisa una lista única y confirma. La revisión está firmada, vinculada a la sesión y caduca a los 30 minutos. Al confirmar se valida de nuevo la selección. Los envíos se realizan por separado. Una baja o cambio de dirección posterior impide usar la dirección guardada. El servidor vuelve a validar los permisos y las pertenencias que justificaron cada selección por categoría.

Cada instalación conserva el estado de la cola y la reserva común de hasta 180 intentos en una hora, con diez segundos entre reservas. Los fallos temporales se reintentan al cabo de uno y cinco minutos. Un rechazo SMTP definitivo queda como fallo. Ante una interrupción tras iniciar la entrega o una respuesta incierta al final de DATA, comprobar el registro del proveedor antes de decidir si corresponde otro envío. Las omisiones por baja se muestran en el detalle del comunicado.

El histórico separa los lotes del registro técnico de invitaciones, recuperaciones e incidencias. Para otros correos del proyecto, `MailJournal::record` acepta los tipos `account_invitation`, `account_recovery`, `contact` y `receipt`. Registra hora, resultado y dirección parcialmente oculta. Muestra eventos de los últimos 90 días, con un máximo almacenado de 500 tras cada anotación. No incluir contenido privado ni enlaces de activación en el registro. Las campañas conservan el mensaje, sus destinatarios y el estado de cada entrega para su consulta y reutilización. Aplicar la política de conservación del proyecto al almacenamiento y a las copias de seguridad.


## Desarrollo y comprobación aislada

Los ficheros publicados incluyen el editor y la animación compilados, sin descargas externas en ejecución. Solo para regenerarlos, desde `resources/communications` ejecutar `npm ci --ignore-scripts` y `npm run build` con las versiones fijadas en el lock. Conservar ambos paquetes compilados de `modules/webadmin/published/assets/communications`. El consumidor no necesita Node para usarlos.

Desde la raíz de CORE ejecutar `php vendor/bin/phpunit tests/Communications`. Para probar los diálogos en Chrome se necesita Node con Playwright resoluble y PHP en PATH. Ejecutar `node tests/Communications/Fixtures/ui.cjs`. Esta prueba arranca su propio servidor local en un puerto libre y una base efímera. Tras revisar y encolar, la prueba entrega dos mensajes al receptor SMTP efímero ligado exclusivamente a `127.0.0.1`. Acepta dos cuentas sintéticas sin reenvío. Comprueba idioma, privacidad de las direcciones, imágenes CID, PDF y firma. Las pruebas PHP también montan el mensaje MIME en memoria. Ninguna contacta con el proveedor de producción.
