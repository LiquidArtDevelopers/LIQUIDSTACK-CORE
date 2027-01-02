# Changelog

Todas las versiones de `liquidstack/core` siguen [Semantic Versioning](https://semver.org/lang/es/) a partir de la 1.0.0. Documenta cada release en esta cronología y añade instrucciones de actualización visibles para los proyectos cliente.

## [Unreleased]

## [1.62.3] - 2027-01-02

- Commerce deja las rutas de producto con formato inválido al enrutador del sitio. El error 503 queda reservado para fallos reales de disponibilidad.
- La skill seo-content incorpora un procedimiento de auditoría técnica y editorial, una comprobación de red para Playwright y criterios de seguimiento por mercado. El verificador de sitemaps admite revisar el HTML de las páginas con `--pages`.
- Actualizar con Composer y verificar el 404 del proyecto, el catálogo y las fichas. Sin migraciones de datos.

## [1.62.2] - 2027-01-01

- SchoolPress permite al profesorado volver a WebAdmin conservando la sesión y el idioma del panel. El alumnado mantiene su propia salida. El cierre de sesión de los docentes sigue en WebAdmin.
- Podcast permite regresar al panel y, con el aula conectada, al periódico. El estudio protege las tomas pendientes y guarda los cambios antes de volver. La cabecera escolar incorpora accesos ilustrados y la apertura del estudio muestra un indicador centrado con reintento.
- Para actualizar, instalar con Composer y recompilar los recursos de SchoolPress si está habilitado. No se necesitan migraciones.

## [1.62.1] - 2026-12-31

- Las pruebas de correo de Comunicaciones empiezan sin destinatarios en Otras direcciones. La recarga sin selección vuelve al primer paso. La prueba mantiene su audiencia separada de la campaña y el historial indica cuántas entregas ha aceptado el servidor.
- La vista previa de avisos y noticias internas valida la navegación al abrir, recargar y retroceder.
- Calendar distingue la consulta inicial de disponibilidad de edición de las peticiones de edición. Una visita anónima recibe una respuesta mínima sin datos privados. El acceso directo sigue requiriendo sesión.
- El CSS independiente del índice del Blog conserva el área táctil del recurso compilado.
- Actualizar con `composer update liquidstack/core`, sincronizar los recursos y recompilar los activos. No se requieren migraciones, cambios de credenciales ni activación de módulos.

## [1.62.0] - 2026-12-31

- Cursos incorpora un catálogo opcional para ensayar Stripe Connect en modo de prueba con inventario independiente, perfiles ficticios, reservas y avisos en directo. El simulador sin tarjeta sigue disponible por separado.
- Solo el superadministrador del sistema puede administrarlo. Puede abrir las reservas antes de completar la configuración y habilitar pagos de prueba cuando la plataforma confirme la cuenta. El cierre conserva la conciliación de operaciones pendientes.
- Para actualizar, ejecutar `composer update liquidstack/core`, sincronizar los recursos de Commerce y compilar los activos. Las instalaciones existentes mantienen su comportamiento. Para habilitar el ensayo seguir la guía `liquidstack-scheduled-courses` y provisionar un directorio privado nuevo. No se migran datos comerciales.

## [1.61.5] - 2026-12-31

- En móvil, el índice del Blog ofrece una zona táctil mayor y las acciones de Redacción dejan visible el final del texto. Se ajustan los filtros del Blog, los márgenes de Calendar y los controles de WebAdmin.
- Se mejora la legibilidad de los campos de acceso y la posición de la casilla de aceptación. Los enlaces de contacto y los botones son más fáciles de pulsar en pantallas táctiles.
- En Cursos se puede desplazar el formulario de planificación desde los huecos entre campos, manteniendo el bloqueo de los controles durante el guardado.
- Para actualizar, ejecutar `composer update liquidstack/core`, revisar la sincronización de los módulos instalados y compilar juntos los estilos y el JavaScript. No se requieren migraciones de datos.

## [1.61.4] - 2026-12-31

- Cursos evita consultar las referencias de una opción antes de asignarle un identificador. Se elimina el aviso de PHP 8.5 al crear categorías, ubicaciones, salas y tipos de curso. Se mantienen los controles sobre las opciones ya utilizadas. La actualización por Composer no requiere migraciones ni cambios en los recursos públicos.

## [1.61.3] - 2026-12-31

- Blog reconoce títulos con numeración de autor en el índice para evitar dos números seguidos. Mantiene los textos, los identificadores y los enlaces existentes.
- Redacción abre como texto editable los bloques HTML sencillos de archivos antiguos, incluidas las citas de un solo párrafo. Conserva el original al abrir y guardar sin editar. Los formatos avanzados y los bloques con CSS propio permanecen protegidos.
- Actualización mediante Composer y compilación habitual del proyecto. No se requieren cambios en las tablas ni volver a publicar los artículos.

## [1.61.2] - 2026-12-31

- Blog recupera la columna de lectura en artículos con fotos o vídeos de otro ancho y en artículos anteriores de una sola columna. Respeta las composiciones explícitas, el ancho de párrafos mezclados y las preferencias de índice. El editor conserva las fotos y los enlaces con atributos avanzados al abrir un borrador anterior.
- El índice se actualiza en el mismo fotograma que ScrollSmoother. La URL del script público incluye una huella de su contenido para renovar la caché al cambiar de versión. Se mejora el contraste del índice, de la cabecera Hero00 y de la firma sobre fotografías, así como la resolución de portada en vertical.
- Cursos actualiza la ocupación mientras se modifica el aforo y muestra la propuesta de traslado al alumno que ya tiene una plaza reservada en el destino.
- Para actualizar, ejecutar `composer update liquidstack/core`, comprobar la sincronización de los módulos instalados y recompilar los recursos. Se conservan las URL y los documentos publicados. No requiere regrabar artículos ni migrar datos.

## [1.61.1] - 2026-12-31

- Los documentos privados y los comunicados comparten el criterio de activación de Accounts. El directorio admite las cuentas activadas bajo una versión previa de las condiciones. Se mantienen los requisitos de permiso, rol, aceptación registrada y revocación individual. No se modifican las cuentas ni el esquema.


## [1.61.0] - 2026-12-31

- WebAdmin incorpora avisos y noticias privadas, redacción bilingüe de correo, adjuntos, firma gráfica, borradores y reutilización de envíos. Véase [Comunicaciones](docs/communications.md).
- Accounts guarda el catálogo en el estado de WebAdmin y admite edición por lotes e idioma de comunicación por cuenta. Los [documentos privados](docs/webadmin-school-documents.md) admiten entregas y revocaciones individuales, con separación de categorías de acceso y presentación. Sin migración SQL adicional.
- [SchoolPress](docs/schoolpress.md) incorpora críticas y libros ilustrados, álbum, corrección ortográfica local y turnos de maquetación. La actualización del aula respalda el fichero anterior antes de migrar.
- [Podcast](docs/podcast.md) es opcional, con estudio para WebAdmin, grabación por fragmentos, revisión docente, catálogo y fuente de episodios. Activa `liquidstack/podcast` y configura su integración escolar por separado.


## [1.60.0] - 2026-12-31

- Commerce incorpora Cursos con planificación, catálogos de ubicaciones y tipologías, grupos, bloqueos de aforo, inscripciones, bajas, traslados, comunicaciones y simulación de pagos. La activación es opcional, con Commerce, Accounts, WebAdmin y configuración específica.
- WebAdmin filtra la navegación por sesión y conserva las capacidades y roles protegidos del gestor. El perfil de laboratorio reserva Cursos al superadministrador de arranque. Los demás módulos conservan su navegación.
- El catálogo semanal o en fichas se distribuye con las fuentes gestionadas y una muestra en el showroom. Reutilizar los ejemplos de instalación y la guía liquidstack-scheduled-courses. Las instalaciones sin configuración de Cursos no precisan base adicional, proxy ni Stripe.
- Los ensayos anteriores deben respaldar SQLite y ejecutar simulation-upgrade antes de atender tráfico nuevo. El esquema ordinario de Cursos se prepara por consola. Los cambios de esta versión no ejecutan migraciones al visitar una página.

## [1.59.1] - 2026-12-30

- WebAdmin conserva los archivos de Media al eliminar una cuenta suspendida. Muestra el número de archivos, verifica el conjunto al confirmar y registra el cambio de custodia en el historial sin modificar publicaciones. Si otro vínculo impide la baja, revierte la operación completa.
- Actualizar el paquete con Composer. No requiere migraciones. Volver a abrir la ficha de la cuenta antes de confirmar la baja.

## [1.59.0] - 2026-12-30

- WebAdmin permite a los responsables autorizados eliminar cuentas suspendidas desde la ficha de equipo. La confirmación comprueba el estado actual y protege las cuentas titulares, los accesos propios y las referencias que deben conservarse.
- Comunicados permite revisar la cuenta remitente, responder a otra dirección, configurar una firma y utilizar credenciales SMTP propias. La cola admite pausa, reanudación, cancelación de pendientes y reintento de fallos confirmados. El historial puede mostrar la última actividad del proceso de envío.
- SchoolPress permite al profesorado eliminar trabajos del alumnado y avisa si los utiliza un ejemplar. Protege las publicaciones y permite a los responsables importar trabajos anteriores para revisión privada.
- Actualizar CORE con Composer, sincronizar WebAdmin y recompilar SchoolPress en los proyectos que lo usen. La configuración de remitente es opcional, ver [la guía](docs/communications-sender.md). No se requieren migraciones manuales. Detener el envío antes de volver a una versión anterior con campañas pausadas.

## [1.58.1] - 2026-12-30

- Redacción abre entradas antiguas con introducción sin H2, secciones espaciadas, texto centrado, artículos anidados y columnas desiguales. Conserva los títulos H2–H6, las citas y los destacados. Los botones, separadores y otros elementos especiales se pueden recolocar como fichas protegidas. Mantiene el editor clásico si no existe una conversión segura.
- Actualizar el paquete y sincronizar los recursos de Blog con Composer. No requiere migraciones ni volver a guardar noticias.

## [1.58.0] - 2026-12-30

### Redacción de artículos en WebAdmin

- Blog abre la nueva superficie de escritura y composición desde la edición habitual. Permite pegar y dar formato a fragmentos, usar Media y YouTube, arrastrar piezas, ajustar hasta tres columnas, el índice y los espacios y simular tamaños de lectura en castellano y euskera.
- El guardado, las revisiones, la vista previa y la publicación comparten el documento estructurado de Blog. La composición se conserva en el campo opcional `redaction` de la versión 2. El botón Ampliar oculta los menús y conserva las acciones de guardado y la vista previa. Los artículos con diseños avanzados incompatibles mantienen el editor clásico. Abrir un artículo no modifica su contenido.
- Actualizar el paquete y sincronizar los recursos de Blog con Composer. No se requieren cambios de base de datos. Para rehacer la aplicación empaquetada consultar [Redacción](modules/blog/lab/redaction/README.md). Antes de volver a una versión anterior, restaurar también los documentos creados con la nueva composición.

### Comercio en WebAdmin

- Solicitudes permite buscar por contacto, producto o referencia. El equipo con permiso de respuesta puede filtrar por el último envío. Las fechas respetan la zona del perfil, con UTC como valor de reserva.
- El editor de productos conserva la búsqueda y la página al cambiar de idioma y al guardar con JavaScript. Al avanzar, ofrece primero la categoría si está disponible y evita abrir el teclado en pantallas táctiles.
- Comercio utiliza el idioma configurado en WebAdmin para la interfaz en castellano y euskera. El idioma de la ficha y el del mensaje al cliente siguen siendo independientes.
- Actualizar el paquete y sincronizar los recursos gestionados de los módulos activos. No hay migraciones nuevas. Ver los [recorridos de comprobación](docs/commerce-webadmin-qa.md).

## [1.57.0] - 2026-12-30

### Actualización de páginas abiertas

- Core detecta una nueva revisión activa del propio sitio. Ofrece recarga con cuenta atrás en páginas de lectura, protege la edición y usa el idioma visible o el principal de la web. El panel requiere confirmación.
- Actualizar el bloqueo de Composer y desplegar el paquete completo. Comprobar la revisión y las rutas de aviso según la [guía de despliegue](.codex/skills/liquidstack-deployment/SKILL.md#actualización-de-páginas-abiertas).

## [1.56.1] - 2026-12-29

### SchoolPress

- El estudio y la hemeroteca identifican sus hojas de estilo y scripts por el contenido publicado. Las entradas incluyen todas las dependencias de cada revisión para evitar una pantalla en blanco al volver con una caché anterior.
- En los proyectos que usan SchoolPress, añadir la compilación compartida de las dos entradas tras copiar los recursos, según [la guía de SchoolPress](docs/schoolpress.md#caché-del-lector-y-del-estudio). Volver a compilar y desplegar el proyecto con el nuevo bloqueo de Composer.

## [1.56.0] - 2026-12-29

### Publicación y gestión de contenidos

- WebAdmin reúne el nuevo listado de Blog, edición rápida, asignación de categorías y controles de portada y vídeo. Las traducciones disponibles pueden cubrir noticias sin versión en la lengua solicitada. El laboratorio de redacción visual conserva su instalación y sus borradores separados.
- Media conserva la descripción y el texto alternativo. SchoolPress incorpora un álbum que el profesorado puede autorizar y revocar. La primera actualización del aula desde SQLite v1 verifica una copia privada antes de aplicar v2. Revisar [la guía de SchoolPress](docs/schoolpress.md) y regenerar los recursos del periódico.
- El manifiesto de [ubicaciones](docs/webadmin-display.md) identifica cada bloque por ruta e instancia. El panel gestiona visibilidad, categorías y documentos por separado. La biblioteca y las condiciones de acceso siguen bajo control del servidor.

### Calendario y Documentos de WebAdmin

- Calendario y Documentos tienen entradas independientes en el menú, con las rutas actuales. El listado de eventos muestra la imagen o el logotipo configurado. El detalle público ofrece una cabecera con semicírculo si falta la foto. La edición conserva la foto cuando se omite el selector y verifica el permiso de medios para cambiarla.
- Se conserva el filtro de categoría incluso cuando su identificador es `0`. La [guía del calendario](docs/webadmin-calendar.md) explica cómo presentar una o varias categorías por sección y cómo iniciar las jornadas desde una plantilla.
- [Documentos](docs/webadmin-school-documents.md) permite activar una biblioteca privada con Accounts sin niveles ni calendario público. Admite limitar los PDF a un rol y compartirlos con todas las cuentas autorizadas o con miembros actuales de las categorías seleccionadas. Al sustituir un PDF se conservan los destinatarios.
- Jornadas admite vistas de uno o dos meses y uno o dos años. Separa la selección de la asignación, permite deshacer y rehacer y calcula tramos cronológicos sin solapamientos. Se conserva la entrada manual y el guardado explícito.
- Documentos reúne todas las anualidades en cada biblioteca general. En el modo general los antiguos PDF se integran en su biblioteca de origen y conservan sus enlaces y destinatarios. `DocumentLibrary::split()` permite elegir el recurso de presentación para cada ubicación después de comprobar el acceso.
- La biblioteca de Documentos incorpora ubicación fija o por fecha, con pestañas por año, filtro de mes y paginación. Cada vista obtiene sus propios PDF autorizados. La biblioteca abierta se activa expresamente con `public_library`. El calendario y los horarios conservan sus rutas.
- Actualizar el paquete y sincronizar los recursos del módulo con Composer. Integrar `sectionDocumentLibrary01` solo en las vistas previstas y compilar JavaScript y estilos. Revisar las plantillas de calendario personalizadas. La distribución por categorías requiere activar `private.audiences` y comprobar los permisos de gestión. El cambio no requiere dependencias de interfaz ni migraciones nuevas.

### Direcciones de WebAdmin

- En productos, artículos, eventos y sus taxonomías con dirección editable,
  WebAdmin propone el slug a partir del título o nombre. La edición manual
  normaliza el texto y desvincula la dirección del título. Para volver a
  vincularlos, vaciar el campo y salir de él. Se conservan las URL guardadas.
- Sincronizar los recursos gestionados de WebAdmin y de los módulos activos
  al actualizar CORE. Las rutas públicas y los datos existentes se conservan.

### Commerce en WebAdmin

- El menú de Comercio agrupa Catálogo, Categorías, Etiquetas y Atributos en
  Productos. El personal puede crear y seleccionar una categoría durante el
  alta o la edición. Se mantienen los accesos según los permisos de cada perfil.
- Solicitudes permite llamar, abrir WhatsApp para móviles españoles y redactar
  respuestas individuales sin crear cuentas de clientes. El despachador de
  Commerce procesa los mensajes con el transporte de WebAdmin.
- El alta guiada guarda un borrador en dos pasos. El editor distingue ficha,
  venta, clasificación e imágenes. Ofrece ayuda contextual, valida precios
  y duplicados y pide confirmación al descartar cambios o retirar productos.
- La publicación y la clasificación en PDO son atómicas. La portada y las
  fotos conservan las traducciones al cambiar de posición o función.
  Los listados y las fichas públicas revalidan su estado con el servidor.
- Para actualizar un consumidor con Commerce, ejecutar `composer update liquidstack/core`
  y comprobar la sincronización de los assets administrados de WebAdmin y
  Commerce. Se mantienen los selectores. Para responder desde el panel,
  aplicar la migración aditiva `0004_commerce_inquiry_replies` y comprobar el
  correo y la tarea periódica de Commerce. Para interpretar teléfonos nacionales
  españoles, añadir `'phone_region' => 'ES'` a la configuración del módulo.
  Consultar la [guía de actualización](docs/liquid-commerce.md#responder-a-una-solicitud-desde-webadmin).
  Si se sustituye el repositorio PDO de Commerce, revisar el
  [contrato de edición](docs/liquid-commerce.md#superficies).
  Véanse los [recorridos de prueba](docs/commerce-webadmin-qa.md).

## [1.55.1] - 2026-12-29

### Comunicados

- Las cuentas activas que aceptaron una versión anterior de las condiciones
  conservan su acceso a los comunicados. Se siguen comprobando la activación,
  el permiso actual y las categorías en la revisión y antes de enviar.
  No se modifica la aceptación registrada.

## [1.55.0] - 2026-12-29

### WebAdmin y Accounts

- Nuevo panel opcional de [Comunicados](docs/communications.md) para seleccionar
  cuentas activas por categoría o individualmente, revisar la audiencia y
  consultar envíos e incidencias. Requiere el permiso de gestión de Usuarios web.
  La tarea de correo de WebAdmin da prioridad a las invitaciones.
- Las instalaciones con SchoolPress ven el total de textos y números pendientes
  en el menú y en el escritorio. No se envían avisos de revisión.
- Resincronizar los recursos de WebAdmin y publicar sus estilos y scripts.
  La función de comunicados requiere activación por sitio, almacenamiento privado
  persistente y PDO SQLite. No hay migraciones en la base de Accounts.

## [1.54.2] - 2026-12-29

### SchoolPress

- Los reintentos tras perder la respuesta de guardado o envío conservan
  un único texto. La revisión y la publicación consultan el resultado si
  se corta la conexión. Con varios números, la maqueta exige identificar
  el ejemplar. La pestaña anterior deja de cerrar la nueva sesión del alumno.
- Volver a publicar los recursos de la redacción, incluido `confirmation.js`.
  No requiere migraciones.

### WebAdmin

- La invitación, el reenvío y la reactivación de perfiles desde el panel
  usan el idioma configurado para el acceso al proyecto.

## [1.54.1] - 2026-12-29

### SchoolPress

- El escritorio docente conserva la fecha de caducidad de WebAdmin incluso
  cuando la sesión supera el máximo de un temporizador del navegador.
  Los proyectos con SchoolPress deben volver a publicar los recursos de
  la redacción, incluido `expiry.js`. No requiere migraciones.

## [1.54.0] - 2026-12-29

### WebAdmin

- El alta de WebAdmin reserva las dos cuentas protegidas sin contraseñas,
  enlaces ni invitaciones. Cada titular establece su primera contraseña desde
  «Crear o recuperar contraseña». En instalaciones que requieren el flujo
  anterior, utilizar `webadmin:onboard --send-invitations`.
- «Mi perfil» permite cambiar la contraseña de la propia cuenta. El cambio
  exige la contraseña actual y revoca las sesiones y enlaces anteriores.
- «Equipo del panel» permite invitar administradores delegados y editores.
  Solo mantenimiento puede traspasar la titularidad a un delegado activo.
- Aplicar la migración aditiva `0010` de WebAdmin previa comprobación de la
  copia de seguridad. No asigna permisos a cuentas existentes. Revisar la
  [guía de alta](docs/webadmin-bootstrap.md) y la
  [entrega al cliente](docs/webadmin-editor-management.md).

### Blog

- Los artículos estructurados de lectura sencilla comparten una composición de
  revista en la web y la vista previa privada. Con `hero07` y `moduleH1Type04`
  el título tiene color propio, la foto se separa del texto y se indica el
  tiempo de lectura. El índice se genera a partir de los apartados existentes.
- Corregidos el ancho de línea y los huecos de los subtítulos causados por los
  estilos globales de sección. El editor ajusta el lienzo y los diálogos de
  texto y conserva los anchos de las composiciones avanzadas.
- En móvil, la barra compacta deja más espacio para escribir y muestra los
  menús de formato completos. Convertir un párrafo en cita o destacado
  conserva la selección y da acceso a sus ajustes.
- El recurso incluye ahora la paleta editorial de Blog. Las citas y los
  avisos tienen variantes diferenciadas y aplicar color a un fragmento ya
  no reduce su tamaño. Se respetan los colores definidos por el proyecto.
- Al actualizar, sincronizar los recursos gestionados de Blog, comprobar las
  personalizaciones y recompilar Vite. El cambio conserva las URL, el contenido
  guardado y las revisiones. Véase [Lectura de artículos](docs/liquid-blog.md#lectura-de-artículos).

### SEO editorial

- La skill `seo-content` incorpora la progresión de H3 en portada a H2 en
  categoría y H1 en ficha. Incluye una comprobación de rutas e idiomas
  contra el HTML servido, con un ejemplo de mapa en la guía. Permite
  comprobar los H2 de cada idioma, la sección a la que pertenece cada H3
  y los destinos de las páginas del catálogo. Se distribuye
  mediante la sincronización habitual de Composer. La comprobación se
  ejecuta con PHP CLI y ext-dom, sin cambios de base de datos.

## [1.53.0] - 2026-12-29

### Corregido

- WebAdmin enfoca el botón de cierre cuando el navegador deja el foco fuera
  de un diálogo recién abierto. En pantallas táctiles se evita activar el
  teclado virtual. Al cerrar se recupera el foco en el control de origen.

### SchoolPress

- El centro puede mantener la navegación de su web en la hemeroteca, los ejemplares y el acceso del alumnado mediante la opción `navigation` de `App/config/schoolpress.php`. Para activarla, actualizar los recursos del periódico y seguir `docs/schoolpress.md`. Los centros sin menú propio conservan la cabecera anterior. Sin migraciones.

- La opción `teacherExample` abre una copia privada de lectura en la revisión docente. Los datos se guardan fuera del directorio público. El ejemplo queda separado de la redacción y no ocupa un número del periódico.

### WebAdmin

- El acceso muestra el centro y el dominio del proyecto. La animación de partículas responde al puntero, admite pausa y respeta la preferencia de movimiento reducido. Los formularios de activación y cambio de contraseña muestran la cuenta vinculada al enlace validado.
- Los proyectos que quieran los formularios de acceso en euskera pueden fijar `'locale' => 'eu'` en `App/config/webadmin-brand.php`. Se mantiene el castellano por defecto.
- Editores incluye ayudas contextuales para invitar, elegir permisos y consultar el estado de una cuenta. Se conservan los permisos actuales y las cuentas protegidas.
- Actualizar el paquete con Composer y sincronizar los recursos de WebAdmin. No se requieren cambios de esquema.

## [1.52.0] - 2026-12-28

### SchoolPress y Accounts

- [SchoolPress](docs/schoolpress.md) incorpora el periódico escolar opcional con revisión docente, maquetación compartida, hemeroteca, impresión y proveedor de sitemap. El acceso del alumnado empieza cerrado y sin PIN configurados.
- Usuarios web permite asignar y filtrar categorías internas en Accounts. Las categorías no conceden permisos. Se pueden sugerir etiquetas con la clave opcional `categories` en `App/config/accounts-access.php`. Sincronizar los recursos de administración.

### Calendar

- WebAdmin permite definir tipos de jornada con color, símbolo, horario y notas
  por idioma. La agenda general y cada colección registrada tienen reglas
  independientes por fecha y día de la semana. La cuadrícula las presenta
  en las vistas de semana, mes y año junto a los eventos existentes.
- Aplicar la migración aditiva `0009_webadmin_calendar_days` y recompilar los
  recursos públicos. Hasta entonces siguen disponibles los eventos. Las
  cabeceras personalizadas que filtran estilos pueden usar
  `CalendarPublicPage::isCategoryCss()`. La [guía de Calendar](docs/webadmin-calendar.md#jornadas-por-calendario)
  describe las plantillas de inicio, los permisos y la adopción en proyectos personalizados.

### Correo transaccional

- WebAdmin, Accounts, contacto y avisos que usan `TransactionalEmail` comparten
  una cabecera oscura con el imagotipo L17s, una columna de hasta 600 píxeles
  y un botón redondeado y centrado. Outlook clásico recibe la forma en VML
  con el mismo enlace de acción.
- Los consumidores pueden incorporar un segundo logo mediante
  `App/config/transactional-email.php` y un PNG propio en `public/assets/mail/`.
  La marca de texto sigue disponible sin configuración. Consulta la
  [instalación y verificación](docs/transactional-email.md).

### Añadido

- `moduleImageGrid01` abre las imágenes en un visor nativo, con encuadre completo, navegación táctil y por teclado, cierre y recuperación del foco. El enlace original sigue disponible sin JavaScript. Los modos de destino y las tarjetas de navegación mantienen sus enlaces. Para conservar la navegación directa en una galería se admite `'viewer' => false`. Importar el SCSS e inicializar el JS del módulo y trasladar las tres claves compartidas `moduleImageGrid01_viewer_*` del showroom al catálogo global del cliente. El título y el contenido de las tarjetas se desplazan juntos.
- `moduleButtonType02` permite solicitar la descarga de archivos del mismo origen con `'download' => true`. El valor predeterminado conserva la navegación habitual.
- `moduleWaveDivider01` separa dos superficies con tres ondas SVG. La capa
  frontal cubre la unión incluso con desplazamiento fraccionario. Admite
  varias instancias, invierte el sentido de los colores con `reverse` y
  respeta el movimiento reducido. El ejemplo de `/showroom/common` incluye
  el snippet. Solo requiere el [parcial SCSS](docs/moduleWaveDivider01.md).

## [1.51.0] - 2026-12-28

### WebAdmin

- El acceso, la recuperación y las invitaciones muestran la identidad del sitio
  junto a la de Liquid Art Developers. Al sincronizar WebAdmin se incluyen
  el imagotipo L17s y el fondo. Se conservan las rutas y los formularios Auth02.
- El menú admite la marca del sitio a través de la configuración opcional
  `App/config/webadmin-brand.php`. El resumen muestra accesos según los
  permisos y los módulos activos. Los recursos de administración se renuevan
  al cambiar su contenido.
- Blog muestra las banderas con nombres accesibles, edición directa y
  estadísticas desplegables. Comercio permite buscar por título o SKU
  con hasta 240 caracteres, también cuando hay tildes.
  Los listados se adaptan al móvil y Media permite filtrar por etiqueta.
- Botones y diálogos compartidos para altas breves y edición. Commerce
  presenta portadas según permisos, organiza la ficha por secciones y
  separa las categorías, etiquetas y atributos. Forms explica cuándo faltan
  acciones y conserva su editor completo. El logo admite raíz pública separada.
- La skill de operaciones de módulos incluye la verificación de WebAdmin
  con distintas combinaciones de módulos, permisos y marca del consumidor.
- Actualizar el paquete y sincronizar los archivos gestionados. Sin cambios
  de esquema ni de permisos. Véase [WebAdmin](docs/webadmin-identidad.md).

### Añadido

- `heroSports01` admite `'media' => 'video', 'video_curtain' => true`. La
  salida al hacer scroll divide una única reproducción en franjas y deja
  entrar el contenido siguiente en su posición natural. Admite
  `curtain_columns` (7), `curtain_columns_mobile` (5) y `curtain_stagger`
  (0.31). Se mantiene el vídeo sin efecto con movimiento reducido y las
  llamadas existentes conservan el diseño y el comportamiento anteriores.
- Actualizar con Composer y recompilar. Se distribuye el auxiliar
  `_heroVideoCurtain.mjs` junto a `_heroSports01.js`. El ejemplo de vídeo de
  la categoría de cabeceras usa la opción con las fuentes editables de la
  biblioteca. No requiere dependencias, medios ni claves nuevas.

### Corregido

- Abrir `navMegamenu01` desde la hamburguesa ya no lleva al principio de la
  página con ScrollSmoother. La casilla oculta conserva el foco dentro del
  área visible.
- Si fallan todas las fuentes de vídeo de `heroSports01`, se oculta el
  control de reproducción hasta cargar una fuente válida. La pausa manual
  se conserva al volver a habilitar el movimiento.
- Al cambiar la preferencia de movimiento con una página abierta,
  ScrollSmoother actualiza el contenedor y conserva la posición del
  documento. Así evita duplicar el desplazamiento o dejarlo bloqueado.

## [1.50.2] - 2026-12-28

### Corregido

- El visor de `sectionSkewGallery01` comparte con `artSlider01Gallery` el
  cálculo de la imagen ampliada en modo `cover`. Se alcanzan las cuatro
  esquinas con el ratón, las flechas o el arrastre táctil, incluso al cambiar
  de orientación. El recurso libera sus eventos y animaciones al desmontarse.
- Actualizar Core y sincronizar los recursos con Composer antes de compilar.
  Incluir `_photoFrame.mjs` junto a los dos visores. Se conserva el zoom de
  cada galería y el diseño del marco queda en el proyecto.

## [1.50.1] - 2026-12-28

### Corregido

- En modo automático, el build detiene las claves de traducción repetidas en
  un mismo idioma antes de sobrescribir una URL. Permite publicar colecciones
  dinámicas aunque no haya páginas estáticas indexables.
- Se rechaza una configuración nula. La desactivación de publicación prevalece
  también para los módulos excluidos del índice que tengan URL propia.
- El verificador de despliegue acepta índices sin páginas estáticas. Usar
  `--require /sitemap.xml` si esa sección debe estar presente y `--baseline`
  para detectar pérdidas. Actualizar el paquete y sincronizar las herramientas
  gestionadas de Composer antes de compilar el proyecto.

## [1.50.0] - 2026-12-28

### Añadido

- Índice automático de páginas, Blog, Calendar, Commerce y catálogos mediante
  proveedores locales. Exclusiones, compatibilidad de rutas y validación de
  XML con comprobador de entrega para GitHub Actions.
- Activación explícita en `App/config/sitemaps.php`. Revisar reglas y receptores
  con [la guía de actualización](docs/sitemaps-1.50.md). Las configuraciones
  anteriores conservan su comportamiento.

## [1.49.0] - 2026-12-28

### Añadido

- `App\Core\Http\PublicHeadTags` genera los scripts de GTM y CookieLAD con
  la configuración del proyecto y el nonce de cada respuesta. Las políticas
  públicas predeterminadas de Blog y Calendar reconocen esas integraciones.
- `SharedProductionHttp` incorpora las rutas de cuentas web para abrir el
  acceso desde desarrollo en el dominio de producción. Admite rutas propias
  de registro y mantiene en el destino las sesiones, formularios y enlaces
  privados de activación o recuperación.
- Las guías de instalación, operación y despliegue coordinan el desarrollo
  local sin hosting, la primera migración y el trabajo con datos de producción.

### Actualización

- Actualiza CORE con Composer. Revisa `liquidstack-cookielad-gtm` antes de
  sustituir etiquetas propias por los helpers. Configura `GTM_ID`,
  `COOKIE_LAD_KEY` y `COOKIE_LAD_COLOR` en los entornos correspondientes.
  El instalador conserva el head y el entorno de cada proyecto.
- Consulta `docs/shared-production-http.md` para activar el acceso al servidor
  cuando esté operativo y verificar las rutas públicas de cuentas.

## [1.48.1] - 2026-12-28

### Documentación

- Las guías de desarrollo y operación indican cómo configurar y comprobar
  el acceso a la base de producción y al WebAdmin del servidor por HTTPS
  en proyectos con Blog, Calendar o Commerce. Detallan qué medios públicos
  sirve `SharedProductionHttp` y cómo verificar Calendar por separado.

### Actualización

- Actualiza `liquidstack/core` con el plugin de Composer activo y revisa
  `.codex/skills/liquidstack-module-operations/references/shared-production.md`.
  La actualización conserva la configuración y los datos del proyecto.

## [1.48.0] - 2026-12-28

### Añadido

- La skill `liquidstack-cookielad-gtm` reúne las comprobaciones del origen
  y color de CookieLAD, el fragmento literal de Tag Manager en el head público
  y el nonce de las páginas del Blog. Distingue la carga del contenedor de
  la recepción de mediciones.

### Actualización

- Actualiza `liquidstack/core` con el plugin de Composer activo para recibir
  la guía en `.codex/skills`. Se conservan el head, los identificadores y las
  preferencias de cada proyecto. Esta versión no introduce migraciones.

## [1.47.0] - 2026-12-28

### Añadido

- WebAdmin permite eliminar definitivamente una cuenta web suspendida.
  La confirmación exige escribir el correo y marcar una casilla. Se eliminan
  los datos de esa cuenta y sus asignaciones. Los roles compartidos y las
  demás cuentas se conservan.

### Actualización

- Actualiza `liquidstack/core` por Composer. Accounts usa las claves foráneas
  existentes. No se requieren migraciones ni recursos nuevos. Revisa quién
  dispone a la vez de `webadmin.users.capabilities.manage` y
  `webadmin.users.suspend` antes de activar la nueva versión. Consulta
  [el alcance del borrado](docs/accounts-roles-profiles.md#eliminación-definitiva-de-una-cuenta-web).

## [1.46.0] - 2026-12-27

### Añadido

- Membrete de Liquid Art Developers y LiquidStack para WebAdmin, Commerce,
  Accounts y formularios de contacto. Incluye logotipo integrado, botón de
  acción, versión de texto y traducciones en castellano, euskera e inglés.
- Los dos PHP de contacto y sus dos fragmentos HTML se actualizan juntos
  si siguen intactos. Se conservan las personalizaciones locales.
  [Guía de adopción y pruebas](docs/transactional-email.md).

## [1.45.0] - 2026-12-27

### Añadido

- Commerce incorpora la [cesta reactiva, la paginación y el enlace de privacidad](docs/commerce-basket.md).
  `CommerceSelection` prepara el stock, los productos relacionados y la
  galería a partir de las vistas públicas del módulo.
- [artSlider01](docs/art-slider01-gallery.md) permite ampliar fotos, recorrerlas
  sin hacer clic y volver al carrusel. Cada instancia tiene su propio estado.
- [moduleContactMessage01](docs/module-contact-message-01.md) incluye soporte
  PHP opcional, validación, consentimiento y teléfono configurable por instancia.
- [sectionParticles02](docs/section-particles02.md) se incorpora al showroom con controles de pausa,
  movimiento reducido y alternativa estática.
- [SharedProductionHttp](docs/shared-production-http.md) permite consultar
  las variantes públicas de Blog y Commerce desde el servidor local de PHP
  y abrir el WebAdmin del alojamiento. La activación es explícita.

### Actualización de consumidores

Conserva los selectores de módulos, revisa el plan de sincronización y compara
las copias de LAB antes de sustituirlas. Retira también sus inicializadores
y demos duplicadas. Las rutas, los destinos de correo y el diseño de cada
sitio siguen bajo su control. Las funciones nuevas son optativas. Esta
versión no añade migraciones SQL ni exige cambios en el despliegue.

## [1.44.2] - 2026-12-27

### Corregido

- Form01 mantiene los grupos, horarios y opciones filtrados al corregir un
  envío inválido. Permite revisar la respuesta rechazada y dirige el foco al
  primer campo con error una vez habilitado el formulario. Los conflictos de
  definición siguen permitiendo revisar los datos.
- Adopción: actualizar `liquidstack/core`, sincronizar el JS gestionado de
  Form01 y recompilar los recursos. Sin cambios de esquema ni de configuración.

## [1.44.1] - 2026-12-27

### Corregido

- En WebAdmin, Usuarios web separa la invitación, la búsqueda y la gestión
  de cuentas. Tras el envío presenta el destinatario y las opciones de
  invitar a otra persona, volver al listado o gestionar la cuenta.
  La edición de alias, el reenvío, los permisos y la suspensión se abren
  a petición. La navegación distingue el apartado activo.
- Accounts publica sus estilos y su JavaScript con una revisión de caché
  para actualizar ambos recursos en los navegadores. Se conservan las
  rutas, los permisos y el flujo de formularios sin JavaScript. No hay
  migraciones ni cambios en el correo o las invitaciones existentes.
  Instala con Composer y publica el par de recursos junto con el código PHP.

## [1.44.0] - 2026-12-27

### Añadido

- WebAdmin incorpora «Redes sociales» con activación por proyecto. Permite
  ordenar enlaces públicos de Instagram sin credenciales y, con autorización
  de una cuenta profesional, sincronizar novedades o combinarlas con enlaces
  fijos. El almacenamiento privado es independiente de las migraciones SQL.
- Nuevo `moduleInstagram01` y demo en Multimedia. La galería necesita la
  decisión guardada de CookieLAD y los permisos de redes sociales y marketing.
  `moduleVideo01` permite exigir ambos por instancia con
  `consent_policy => social_and_marketing` y conserva su política predeterminada.
  Consulta la [guía de adopción](docs/webadmin-social.md) antes de retirar una
  variante de laboratorio.
- Accounts permite invitar manualmente a un usuario web y reenviarle el
  enlace mientras su cuenta siga pendiente. La función es opcional, usa
  el restablecimiento de contraseña y puede registrar la activación con
  la migración `0003_accounts_activation`.
  Consulta la [configuración de invitaciones](docs/accounts-roles-profiles.md#invitaciones-manuales).
- WebAdmin admite un alias interno y el seguimiento de la aceptación de
  condiciones, contraseña y último acceso. El cierre de sesión desde páginas
  públicas obtiene el formulario bajo demanda. La biblioteca escolar permite
  separar calendarios públicos y documentación privada por nivel.

### Diagnóstico de scripts del head público

- Blog y Calendar reconocen scripts sin el nonce de la respuesta y usos del
  atributo antes de su asignación. El diagnóstico indica la línea y el tipo
  de etiqueta sin copiar el código ni sus URL. La adopción del head de Blog
  comprueba también el orden antes de escribir en la configuración.
- Calendar puede advertir sobre el head compartido aunque Blog esté ausente.
  El aviso deja operativo el panel privado. Las guías de desarrollo, módulos y
  entrega describen cómo compartir orígenes entre vistas públicas del mismo
  proyecto sin introducir proveedores predeterminados ni modificar el
  consentimiento. No se requieren migraciones para este cambio.

## [1.43.2] - 2026-12-27

### Corregido

- WebAdmin admite AVIF en instalaciones donde ImageMagick informa del
  decodificador HEIC al leer un AVIF. En ese caso comprueba también el tipo
  y las dimensiones con PHP 8.2 o posterior, tanto en el diagnóstico como en
  la subida y las variantes. Se mantienen los controles de MIME, contenedor
  y metadatos. La ruta nativa AVIF no cambia.
  Actualizar con `composer update liquidstack/core` y comprobar
  Medios en el PHP que sirve WebAdmin. No requiere migraciones.

## [1.43.1] - 2026-12-27

### Corregido

- La sesión y los verificadores de restricciones consultan `SELECT VERSION()`
  para identificar el motor detrás de un router. MariaDB vuelve a validar sus
  restricciones cuando el intermediario anuncia MySQL. No requiere migraciones.

### Documentación

- Las guías de desarrollo, módulos y GitHub Actions comparten la base y Media
  de producción para la edición en cuanto el hosting está disponible. Incluyen
  la transición desde un proyecto sin hosting y el aislamiento de las pruebas.

## [1.43.0] - 2026-12-27

### Añadido

- `moduleBubbleCloud01` convierte una lista de términos en burbujas que se
  pueden arrastrar, lanzar y mover con el teclado. Los textos se renderizan
  en el servidor y conservan la edición en línea. El lienzo solo dibuja las
  conexiones. La simulación se detiene al salir de la vista, al ocultar la
  pestaña o al activar la preferencia de movimiento reducido.
- `moduleBubbleCloud02` une las burbujas cercanas con hilos elásticos que
  se estiran, se afinan y se rompen. Una nueva aproximación vuelve a unirlas.
  `magnetism` ajusta la fuerza entre 0 y 1 y `reach` la distancia de rotura
  entre bordes, de 80 a 400 px. Con movimiento reducido el arrastre y las
  flechas permiten manipular las uniones sin animación automática.
- Los ejemplos de `/es/showroom/particles` muestran cómo configurar entre 0 y 26
  términos, la atracción al centro, el rebote y las conexiones desde el snippet.
  Los proyectos pueden personalizar `--bubble-primary`, `--bubble-secondary`
  y `--bubble-surface` en la instancia.
- Las dos variantes reaccionan al paso del ratón y al desplazamiento real del
  campo, incluido el recorrido de ScrollSmoother. Los parámetros del snippet
  `scroll_push` y `pointer_push` ajustan cada impulso de 0 a 1. Con valor cero
  o movimiento reducido se conserva la interacción directa y el teclado.
- Si una etiqueta no cabe, las dos nubes ofrecen una lista editable que
  recupera la presentación en burbujas al disponer de espacio suficiente.

### Corregido

- Commerce sirve las imágenes publicadas en GET y HEAD sin que las rutas
  de cesta o consultas las absorban. Admin, catálogo y ficha comparten
  una portada opcional y hasta 50 fotos adicionales, con hasta nueve
  variantes por imagen.
- Media respeta los límites de `open_basedir` al revisar ancestros del
  almacenamiento privado. Mantiene el rechazo de enlaces dentro del ámbito
  permitido.
- El diagnóstico de WebAdmin señala `templates.missing_or_invalid` si falta
  alguna plantilla de acceso, está vacía o resulta ilegible. Informa de los
  nombres sin revelar rutas privadas. El estado de alta inicial es independiente.
- Accounts admite rutas públicas con y sin barra final en la configuración
  del módulo y en el catálogo de permisos. Se conserva la escritura elegida
  para redirecciones y correos. Dos páginas no pueden compartir una misma
  ruta por diferir solo en la barra. El acceso sigue exigiendo coincidencia
  exacta y los endpoints internos conservan sus URL.

### Actualización

- No hay migraciones nuevas. Mantener el paquete completo en el artefacto,
  incluidas las plantillas en `stubs/App/templates`. Revisar las guías de
  despliegue y de operaciones antes de inicializar WebAdmin o cambiar de host.
  Las cuentas existentes se mantienen. Probar los medios publicados antes
  de retirar adaptaciones locales del servidor.
- Actualizar `liquidstack/core` con Composer y recompilar los recursos. Para
  usarlo en una vista, importar `moduleBubbleCloud01` en SCSS y ejecutar
  `initModuleBubbleCloud01()` desde `_moduleBubbleCloud01.js`. La función
  devuelve la limpieza para vistas dinámicas. No requiere dependencias nuevas.
- Para las uniones magnéticas importar el SCSS de `moduleBubbleCloud02` y
  ejecutar `initModuleBubbleCloud02()` desde `_moduleBubbleCloud02.js`. Las
  dos variantes comparten las utilidades de la familia `_bubbleCloud`. La
  primera conserva su parámetro `links` para dibujos sin fuerza física.
- Los proyectos con rutas de cuenta terminadas en barra pueden conservarlas.
  Para cambiar de formato, alinear las rutas GET, `public_paths`, los permisos
  y los enlaces del proyecto. Redirigir los enlaces anteriores conservando
  los parámetros de recuperación de cuenta.

## [1.42.1] - 2026-12-26

### Corregido

- `aniBackground01` conserva el contexto WebGL al cambiar el tamaño de la
  ventana o repetir la inicialización de los relojes. El desmontaje definitivo
  libera el contexto y retira el lienzo para permitir un arranque posterior.

### Actualización

- Actualizar `liquidstack/core` con Composer y recompilar los recursos. Si el
  proyecto conserva una variante propia de `_aniBackground01.js`, integrar el
  cambio de limpieza antes de reutilizar el lienzo.

## [1.42.0] - 2026-12-26

### Añadido

- [navSide01](docs/nav-side.md) presenta los enlaces en un panel lateral
  accesible desde teclado y táctil. Incluye dos espacios opcionales, edición
  en línea, movimiento reducido y restauración del scroll.
- La categoría common incorpora la muestra en castellano, euskera e inglés.
  Los dos menús anteriores conservan su comportamiento.

### Actualización

- Actualizar `liquidstack/core` con Composer y recompilar. Los proyectos que
  hayan ensayado el menú en LAB deben comparar sus cuatro ficheros, conservar
  sus personalizaciones y retirar solo la muestra local y su inicializador
  equivalentes cuando esté activa la versión gestionada.

## [1.41.2] - 2026-12-26

### Corregido

- Commerce sirve la ficha de un producto publicado aunque sus tres textos
  descriptivos opcionales estén vacíos. Conserva la descripción SEO, el
  resumen o la descripción del producto por orden de preferencia. En ausencia
  de esos tres campos, emplea el título localizado como metadescripción.
- La regresión crea una categoría y un producto en memoria, activa la ficha y
  comprueba las cuatro variantes de metadatos con el soporte público real.

### Actualización

- Actualizar `liquidstack/core` mediante Composer. Los consumidores de
  Commerce reciben `App/app/_moduleCommercePublic.php`. Revisar el plan si
  está personalizado. Se conservan las rutas y los textos editoriales.
  No se requieren migraciones.

## [1.41.1] - 2026-12-26

### Corregido

- La página 404 selecciona sus archivos JS y CSS desde el manifiesto activo
  de Vite, también cuando el alojamiento conserva versiones anteriores.
  Si falta la entrada, se aplica la resolución compatible de las demás vistas.
- Se conserva la huella de `build-sitemap.php` con saltos de línea de
  Windows publicada en 1.41.0 al regenerar el historial desde un checkout LF.

### Documentación

- Las guías de desarrollo, migración y entrega coordinan los cambios de
  laboratorios paralelos, la edición en línea, las variantes SCSS y el
  traspaso de ejemplos locales al showroom compartido. Se documentan los
  índices propios, los mapas de Calendar y la comprobación de idiomas.
- El cierre de despliegue con invitaciones WebAdmin exige comprobar el
  scheduler de outbox, el PHP CLI protegido y una entrega controlada. El
  runbook distingue encolado, aceptación SMTP y recepción, e incluye una
  pauta Unix con exclusión de solapes sin provisionar cron desde Composer.

### Actualización

- Actualizar `liquidstack/core` con Composer. Conservar las extensiones del
  consumidor y revisar los grupos protegidos. Comprobar la página 404 con
  el manifiesto del artefacto. No se requieren cambios de esquema.

## [1.41.0] - 2026-12-26

### Añadido

- Índice de sitemaps configurable para proyectos nuevos y para migraciones con un índice propio. Los proyectos existentes conservan sus rutas, archivos de idiomas y controladores. El generador reconoce los mapas de Blog, Commerce público y Calendar.
- Calendar de WebAdmin ofrece un XML opcional, con páginas de agenda, series publicadas y categorías con actividad. La consulta recorre lotes de 500, sin duplicar recurrencias ni generar traducciones inexistentes. Funciona sin Blog o Commerce.

### Corregido

- Se comprueba el origen de producción antes de tocar los artefactos. El mapa estático verifica que la grafía de las rutas coincida con la del router, conserva el índice propio y evita repetir URL.
- Calendar respeta `LANG_DEFAULT` al elegir qué idioma omitir, también cuando el catálogo empieza por otro idioma.

### Actualización

- [Guía de adopción y pruebas](docs/sitemaps-1.41.md). Revisar las rutas literales si el build indica `sitemap.route_policy_mismatch`. Mantener los modificadores de cliente y comprobar el plan de Composer antes de aplicar cambios. No se requieren migraciones SQL.

## [1.40.0] - 2026-12-24

### Añadido

- `navInline01` ofrece navegación horizontal, enlaces localizados, un menú móvil accesible y un espacio opcional para acciones del proyecto.
- `moduleGlassCards01` presenta colecciones en cuadrícula o carrusel con teclado, desplazamiento táctil y arrastre con inercia. Admite datos del catálogo o filas del servidor.
- `moduleReleaseNotice01` compara la versión visible con un marcador del mismo origen. Ofrece recarga automática en vistas de lectura y permite aplazarla mientras se edita. El ejemplo del showroom funciona sin sondeos.
- La guía de GitHub Actions cubre la comprobación de dos publicaciones consecutivas, la recuperación de la versión anterior y la coordinación con tareas que dependen de la versión activa.

### Actualización

Actualizar `liquidstack/core` con Composer, sincronizar los recursos gestionados y recompilar el frontend. El showroom incorpora los ejemplos en Comunes, Formularios interactivos y Especiales GSAP con traducciones en castellano, euskera e inglés. Los proyectos que activen el aviso proporcionan su propio identificador de versión y un marcador HTTP revalidable. Esta versión no añade tablas, tareas programadas ni dependencias de frontend.

## [1.39.0] - 2026-12-24

### Añadido

- Commerce incorpora `sectionCommerceStock01` para presentar de uno a tres productos, mostrar el estado vacío y añadir o retirar artículos de la lista de interés. La sección admite los modelos de producto existentes y el modelo opcional `CommerceStockCard`. El ejemplo del showroom usa datos editables y no envía formularios.
- Las guías de desarrollo y migración detallan la composición de vistas, los efectos compartidos, la separación del soporte PHP y las pruebas de compatibilidad en BASE y en proyectos personalizados.

### Corregido

- Los catálogos y fichas públicos conservan la selección de la cesta del servidor aunque la URL contenga parámetros de simulación del showroom.
- Al cambiar de idioma antes del envío, Commerce usa el idioma del formulario en la consulta y sus notificaciones. Se conserva el comportamiento de los consumidores anteriores y la idempotencia de los reintentos.
- La lista de interés distingue el título de la lista de los títulos de sus productos. El nivel de cada producto se calcula a partir del de la sección.
- Blog prepara los textos de navegación en el soporte del artículo y mantiene las traducciones del proyecto y los selectores de la vista.
- Al guardar un parcial PHP, Vite actualiza los catálogos de las vistas que lo incluyen. Los parciales sin vista asociada no generan errores ni catálogos nuevos. Se mantienen los alias del showroom y el uso manual del actualizador.

### Actualización

- Actualizar `liquidstack/core` conservando los selectores instalados. La nueva sección está disponible para consumidores con `liquidstack/commerce` y requiere su propia llamada al controlador y su `@use` en la vista. El comportamiento de demostración se limita al showroom. No se necesitan migraciones de datos ni nuevas dependencias de frontend.
- Revisar el plan de sincronización si existen copias locales de LAB. Conservar los adaptadores del proyecto y retirar los registros locales sustituidos solo tras verificar que se carga la versión gestionada.

## [1.38.1] - 2026-12-24

### Corregido

- En el editor de vídeos de fondo, los controles de reproducción y edición disponen de filas propias que crecen con el texto. Se evita que se solapen al ampliar la fuente o al usar columnas estrechas. La presentación pública sin controles de edición mantiene sus dimensiones.

## [1.38.0] - 2026-12-24

### Añadido

- WebAdmin admite [grupos de tarifas](src/Core/WebAdmin/Rates/README.md) definidos por el proyecto. Incluye búsqueda, revisión de cambios y totales, protección ante ediciones simultáneas, historial y restitución del valor original. Se activa al declarar `App/config/webadmin-rates.php`.
- Prueba reproducible del editor de Calendar en Chromium con cinco anchos, respuestas fallidas, validación y doble envío.

### Corregido

- En vídeos de fondo, el control de edición en línea y el de reproducción se sitúan en esquinas opuestas para poder usar ambos en pantallas estrechas.
- El buscador del listado de eventos mantiene el botón de búsqueda junto al campo. En móvil se agrupan las cuatro pestañas en dos filas y la acción para crear un evento ocupa una fila propia.
- La cuadrícula del calendario indica cuándo hay más días fuera del área visible en mes y semana. La barra del editor reconoce los cambios deshechos.
- El historial del instalador se genera con los mismos saltos de línea en Windows y Linux, también al verificar una copia limpia de Git.
- Calendar permite elegir el último día incluido sin escribir horas, recupera los horarios al cambiar de modalidad y descarta controles de repetición inactivos. Identifica el destino de los traslados y las fechas restauradas. Las descripciones sencillas vuelven a abrirse en texto cuando se pueden convertir sin pérdida.
- Los recursos de Calendar exponen al editor sus textos de demostración. La edición de contenido conserva los importes vinculados y orienta al gestor hacia Tarifas cuando corresponde. El apartado activo de WebAdmin y los avisos de procesamiento de imágenes dan más contexto.
- El sincronizador respeta los recursos personalizados que comparten dependencias y reconoce el mismo recurso compartido de Windows aunque varíe la capitalización del servidor.

### Actualización

Actualizar `liquidstack/core` con Composer, sincronizar los archivos gestionados y recompilar el frontend. Esta versión no añade tablas ni exige Blog o Commerce. Los proyectos que activen tarifas deben integrar la lectura del catálogo en `/languages` como en BASE 1.6.0, y conservar `storage/webadmin/rates/` privado, persistente y respaldado en cada despliegue. Los precios publicados no viajan dentro del paquete.

## [1.37.0] - 2026-12-23

### Añadido

- WebAdmin incorpora Calendar y Forms. Incluye la gestión de eventos, repeticiones y excepciones, categorías, formularios condicionales con revisión y vista previa, y la edición en línea de sus fuentes.
- Accounts añade acceso privado opcional, recuperación, roles y perfiles con permisos y proveedores de identidad del proyecto. Mantiene sus sesiones separadas del panel de administración.
- Dieciocho recursos con ejemplos en el showroom, incluidos cinco de Calendar, el formulario universal y doce recursos visuales y editoriales.

### Cambiado

- Panel de control, navegación, editor de Blog y biblioteca Media. El Blog admite enlaces permanentes externos y enlaces a taxonomías configuradas.
- Idiomas reactivos con equivalencias por ruta, control de respuestas tardías y política de URL configurable. El editor identifica la fuente de texto, imagen, enlace, vídeo y atributos.
- Megamenú con pictogramas, acciones y visibilidad según contexto. Ajustes de tablas, galerías, vídeo, GSAP y desplazamiento táctil.

### Corregido

- La resincronización de recursos comprueba las personalizaciones del resto del componente antes de cambiar JS y estilos. El arranque de Admin reconoce los permisos de los módulos integrados.
- Compatibilidad de migraciones con prefijos largos y revisión de consultas de esquema de Accounts. Composer admite PHPMailer 7.5 y mantiene la compatibilidad con los consumidores de la rama 6.

### Actualización

Consulta la [guía de adopción](docs/adopcion-1.37.md). Las migraciones de WebAdmin requieren aplicación explícita. Los archivos de proyecto tienen pasos propios de adopción.

## [1.36.2] - 2026-11-17

### Corregido

- El bloque Apache gestionado desactiva `mod_expires` para PHP y HTML,
  evitando que una caché general semanal añada `Expires` y `max-age` a las
  respuestas del Blog, sitemap dinámico o WebAdmin. Conserva el `Cache-Control`
  de la aplicación y las duraciones de caché de los assets estáticos.

## [1.36.1] - 2026-11-17

### Corregido

- WebAdmin conserva en el log interno el código específico de protección de
  argumentos de excepciones; el visitante sigue recibiendo un 503 genérico.
- `doctor` puede inspeccionar assets modulares y el manifest de Blog bajo
  `www` cuando el despliegue no contiene `public`, sin ocultar un `public`
  existente pero inválido ni aceptar raíces enlazadas.
- El icono de pausa de `sectionBlogSlider02` hereda el color del botón y
  mantiene el contraste al hacer hover.

### Añadido

- WebAdmin instala `public/.php.ini` para Dinahosting únicamente si no existe,
  con `zend.exception_ignore_args=On`; Blog y Commerce lo reciben por su
  dependencia. La skill de despliegue recuerda incluir el dotfile en el
  document root y verificar el PHP web efectivo, además del CLI.

### Actualización

- Ejecutar `composer update liquidstack/core` y desplegar también el fichero
  público `.php.ini` si el hosting utiliza este mecanismo. Una configuración
  existente se conserva; otros proveedores pueden requerir soporte o su
  configuración PHP propia. No se ejecutan migraciones ni cambios de datos.

## [1.36.0] - 2026-09-30

### Añadido

- Las páginas estáticas pueden declarar `social_image.src` en el catálogo
  localizado global o de la ruta para alimentar `og:image` y `twitter:image`;
  el detalle Blog mantiene prioridad con la portada de la publicación.
- `update-languages.php --prune-unused` preserva la configuración localizada
  de imagen social y el README consumidor documenta su uso.

### Corregido

- `art18` deja de ejecutar la función global obsoleta `str-slice()` de Sass;
  la variable que la utilizaba no intervenía en el renderizado.
- Los submenús de `navMegamenu01` nacen junto al enlace que los abre, crecen
  hasta el ancho mínimo necesario para mostrar sus textos y cambian de lado
  cuando alcanzarían el borde de la ventana, también en árboles anidados.

## [1.35.13] - 2026-09-29

### Corregido

- La poda del megamenú no considera autoritativo un sniper con colecciones
  runtime salvo que declare un contrato estático completo, evitando retirar
  enlaces modulares o legales que el analizador no puede demostrar ausentes.

## [1.35.12] - 2026-09-29

### Corregido

- La poda explícita del megamenú normaliza también las propiedades de cada
  clave gestionada, retirando atributos inline obsoletos sin alterar valores.

## [1.35.11] - 2026-09-29

### Corregido

- `update-languages.php global --prune-unused` sincroniza las claves del
  megamenú estructurado al añadir o retirar items, sin mezclar el adaptador
  legacy ni podar otras claves globales.
- Los enlaces cuyo `href` está fijado en el sniper ya no ofrecen ese atributo
  como editable, evitando cambios que se perderían al recargar.
- El editor inline aplica en vivo los valores escalares `*_href` de redes y
  correo, además de persistirlos.

## [1.35.10] - 2026-09-28

### Corregido

- El SCSS gestionado de `navMegamenu01` elimina espacios finales heredados,
  evitando falsos fallos de `git diff --check` al actualizar un consumidor.

## [1.35.9] - 2026-09-28

### Corregido

- `update-languages.php global` distingue el registro interno de rutas
  `arrayRutasGet` de una clave traducible al analizar el nuevo sniper del
  megamenú, evitando contaminar los catálogos del consumidor.

## [1.35.8] - 2026-09-28

### Añadido

- `navMegamenu01` incorpora un sniper `install_if_missing` donde cada proyecto
  puede definir árboles de hasta tres niveles, CTA, redes, logotipo, correo,
  sedes y visibilidad según la sesión pública sin personalizar el controlador.

### Cambiado

- Las tres columnas del megamenú se renderizan desde una configuración
  estructurada; el adaptador legacy mantiene operativos los consumidores que
  todavía usan `public_link_keys`, `show_private_access` y `offices`.
- `update-languages.php global` descubre de forma estática las claves anidadas
  del nuevo sniper sin ejecutar su PHP.

### Corregido

- La sincronización frontend declara Dart Sass compatible con
  `color.channel(..., $space: hsl)` y migra los pins legacy `1.70.0` y
  `^1.70.0`, evitando fallos de build tras actualizar los recursos de Blog.
- Cualquier enlace del megamenú, incluidos los destinos ancla, cierra el panel
  de navegación después del clic.
- Los submenús de las columnas uno y dos admiten tres niveles sin perder las
  tres columnas ni los separadores estables desde tablet.

## [1.35.7] - 2026-09-24

### Cambiado

- `navMegamenu01` usa en su segunda columna el mismo contrato de enlaces
  simples y grupos que la primera, mantiene redes y logotipo como bloques
  independientes y enlaza las tres páginas legales mediante el `content` de
  las rutas del idioma activo.

### Corregido

- Los dos separadores de escritorio del megamenú comparten una altura visual
  estable y ya no crecen con las redes sociales ni con el logotipo de la
  segunda columna.
- El megamenú conserva sus tres columnas desde tablet, reduce de forma fluida
  encabezados, enlaces, iconos y redes, y evita saltos de línea o desbordes en
  sus etiquetas.

## [1.35.6] - 2026-09-24

### Cambiado

- CORE usa el paquete público `gsap:^3.13.0` sin token; la sincronización
  migra solo el alias canónico legacy `npm:@gsap/shockingly@3.12.5` en
  `dependencies` o `devDependencies` y preserva cualquier versión personalizada.

### Corregido

- La sincronización reconoce el controlador equivalente de BASE y los cuatro
  iconos sociales legacy del megamenú, evitando preservaciones falsas en
  proyectos nuevos sin relajar la protección de personalizaciones reales.

### Documentación

- El manual gestionado de los consumidores separa los recorridos DB local a
  producción, desarrollo contra una DB productiva vacía y activación de nuevos
  módulos sobre una DB existente, incluyendo el traslado coordinado de Media.
- El mismo manual aclara que un storage Media explícito debe ser absoluto y
  que reinstalar código o migraciones no renueva los datos demo de una DB
  anterior; el instalador demo de BASE solo aporta los ficheros AVIF.
- El manual resume la decisión de storage para DB local, DB remota usada desde
  desarrollo, producción y snapshots heredados, y elimina la configuración
  privada obsoleta de GSAP.

## [1.35.5] - 2026-09-23

### Añadido

- El listado de Blog permite seleccionar hasta 50 variantes y aplicar acciones
  masivas de publicación, retirada, papelera, duplicado, nuevo idioma e
  Index/Follow, con permisos, CSRF, locks y resultado independiente por ítem.
- Los contenedores `section`, `article` y `div` del editor incorporan cuatro
  niveles de padding y color de texto automático o manual sobre sus fondos.
- El login y la navegación lateral de WebAdmin incorporan acceso directo a la
  web pública.

### Cambiado

- Una variante `noindex` muestra una puntuación SEO del 0 % en rojo; `nofollow`
  por sí solo conserva el análisis editorial.
- El contraste de los contenedores se propaga a su contenido sin sobrescribir
  colores explícitos, CTA ni controles de vídeo.

### Corregido

- Las acciones masivas de robots no publican contenido ni taxonomías privadas
  pendientes y mantienen un fallback funcional cuando JavaScript no carga.

## [1.35.4] - 2026-09-23

### Corregido

- `moduleFormContact` separa visualmente el indicador de carga de su texto de
  envío.
- `art15` incorpora la separación lateral responsive que evita desbordamientos
  en móvil y tablet, conservando su composición 25/75 en escritorio.

### Documentación

- La skill de migración exige cerrar cada promoción con los cambios
  reutilizables, sus huellas gestionadas y la entrada correspondiente en el
  changelog, sin ejecutar ni esperar una release que vaya a realizar el
  responsable del repositorio.

## [1.35.3] - 2026-09-23

### Corregido

- El manual gestionado de consumidores normaliza CORE a `^1.35`, evitando que
  una restricción exacta bloquee las siguientes releases estables `1.x`.

## [1.35.2] - 2026-09-23

### Cambiado

- Mejora del megamenu01

## [1.35.1] - 2026-09-23

### Cambiado

- CORE separa su guía de desarrollo/release del nuevo
  `README.LIQUIDSTACK.md` gestionado que Composer instala y actualiza en cada
  consumidor. Este último incorpora recetas copiables para actualizar CORE,
  añadir WebAdmin/Blog/Commerce, revisar y aplicar migraciones, crear un
  proyecto desde BASE, configurar el entorno y regenerar idiomas.
- La documentación y la skill operativa de Commerce reflejan el contrato real
  del scaffold: la superficie pública nace activa y cada consumidor puede
  desactivarla mientras prepara su catálogo.
- La arquitectura de módulos internos incluye Commerce y sus selectores junto
  a WebAdmin y Blog.

### Corregido

- La ayuda de `App/tools/update-languages.php` muestra su ruta gestionada real
  dentro de los proyectos consumidores.


## [1.35.0] - 2026-09-23

### Añadido

- Nuevos recursos `sectionBlogCatalog02`, `sectionCommerceCatalog02` y
  `sectionCommerceSlider01`, distribuidos con sus controladores, templates,
  estilos, runtime y ejemplos de showroom.
- Commerce incorpora paginación pública de seis elementos con enlaces
  anterior/siguiente y conserva filtros y página en su contrato tipado.

### Cambiado

- Los filtros de Blog y de los dos catálogos Commerce reaccionan con debounce
  a texto, categorías, etiquetas y ordenación, sustituyen resultados y
  paginación sin recargar la página y mantienen el formulario GET como
  fallback sin JavaScript.
- Las familias visuales Blog y Commerce unifican la tipografía de texto y
  controles, mejoran contraste y aire, y eliminan los bordes decorativos de
  las fichas Commerce.
- Los fixtures Matrix de Commerce pueden vestir un catálogo público vacío
  solo con el doble opt-in de desarrollo.

### Corregido

- La navegación suave resuelve correctamente anchors recibidos desde otra URL
  y mejora la coordinación del desplazamiento con hashes.
- `navMegamenu01` hidrata la flecha con su clave prefijada y deja de generar
  claves falsas para los wrappers legales al ejecutar `update-languages.php`.

### Instrucciones de actualización

- Si Commerce ya está seleccionado, ejecuta `composer update liquidstack/core`.
- En un consumidor antiguo sin Commerce, actualiza primero CORE y ejecuta
  después `composer require liquidstack/commerce`; esto no aplica migraciones.
- Revisa `composer liquidstack:sync --plan`, genera el bundle frontend y valida
  Blog/Commerce antes de desplegar.

## [1.34.1] - 2026-09-22

### Corregido

- Commerce deja activa por defecto su superficie pública en proyectos nuevos;
  cada consumidor puede desactivarla expresamente cuando no vaya a utilizarla.

## [1.34.0] - 2026-09-21

### Añadido

- El showroom reconoce `commerce` y distribuye sus hooks PHP, JavaScript y
  SCSS para previsualizar los tres recursos públicos.
- Veinte prendas Matrix localizadas ejercitan catálogo, ficha, taxonomías,
  filtros y solicitud como fixtures visuales, sin DB, WebAdmin ni correo.

### Cambiado

- El catálogo admite hasta veinte elementos por render y el megamenú acepta
  una ruta project-owned exacta para enlaces públicos opcionales.

## [1.33.3] - 2026-09-21

### Corregido

- Commerce vuelve a identificar el idioma de categorías y etiquetas en
  WebAdmin, por lo que los selectores de jerarquía y familia muestran las
  categorías disponibles y la tabla indica correctamente cada locale.
- La lista de interés muestra la confirmación accesible tras registrar una
  solicitud, sin lanzar un error JavaScript al procesar el hash del redirect.

## [1.33.2] - 2026-09-21

### Documentación

- La skill operativa canónica incorpora Commerce: selector y dependencias,
  configuración segura, migraciones, Media, lista de interés, inquiry/outbox
  y el inventario mínimo de QA que recibirán los stacks consumidores.

## [1.33.1] - 2026-09-21

### Corregido

- La migración inicial de Commerce ya es compatible con MariaDB 10.4: la
  prevención de ciclos permanece en el repositorio de dominio sin declarar un
  `CHECK` que MariaDB rechaza por referenciar la clave `AUTO_INCREMENT`.

## [1.33.0] - 2026-09-21

### Añadido

- Nuevo selector lógico `liquidstack/commerce`, dependiente de WebAdmin y
  desacoplado de Blog. Incluye catálogo localizado, productos con estados y
  precio opcional, categorías jerárquicas, etiquetas, atributos tipados,
  portada/galería sobre Media, slugs canónicos con historial y sitemap.
- WebAdmin incorpora gestión de productos, taxonomías, atributos, medios,
  solicitudes y ajustes mediante capacidades, CSRF, optimistic locking y
  archivado seguro. La venta permanece visible como evolución deshabilitada;
  el único modo operativo es la solicitud de información.
- La superficie pública distribuye shells personalizables de catálogo, ficha y
  lista de interés, búsqueda y filtros, fallback localizado y recursos
  responsive. CORE sirve los shells exactos tras un miss del router estático,
  sin exigir duplicar rutas project-owned.
- Lista de interés persistida en servidor mediante cookie opaca necesaria y
  dos correos idempotentes por solicitud —visitante y administración— a través
  de un outbox propio y el comando acotado
  `liquidstack:commerce-mail-dispatch`.

### Seguridad

- El envío revalida productos y consentimiento dentro de la transacción,
  aplica honeypot, comprobación same-origin, idempotencia y límites persistentes
  por HMAC de IP y correo. Los contadores públicos representan solicitudes
  aceptadas y no identidades de usuarios.
- Las imágenes públicas sólo exponen derivados AVIF de Media referenciados por
  productos activos; nunca publican `storage_key`. La cesta no contiene PII,
  no usa storage del navegador y queda aislada por proyecto en localhost.

### Operación y documentación

- Tres migraciones iniciales crean catálogo, interacción/outbox y capacidades
  sin escribir en DB durante Composer. Se documentan configuración, backup,
  migración explícita, Media compartido, worker de correo y activación pública.
- Commerce distribuye 26 ficheros project-owned y tres recursos visuales con
  catálogos ES/EU/EN; las rutas se derivan de los idiomas activos y los fixtures
  requieren doble opt-in de desarrollo.

## [1.32.4] - 2026-09-21

### fixed

- Recurso Megamenu01 corregido lo de RRSS.

## [1.32.3] - 2026-09-21

### fixed

- Recurso ModuleButtonType03 corregido el padding.

## [1.32.2] - 2026-09-21

### fixed

- Comienzo de corrección del bug del smoother

## [1.32.1] - 2026-09-21

### fixed

- Se mejora el readme.

## [1.32.0] - 2026-09-21

### Seguridad
- El parser canónico de la clave WebAdmin rechaza ahora el sentinel público
  `EXAMPLE_ONLY_CHANGE_ME_BEFORE_REAL_USE_0000`, aunque tenga formato base64url
  válido; `doctor` lo declara inválido y el runtime falla antes de abrir PDO.

### Corregido
- Las suites largas de CORE, E2E y MySQL ya no heredan el timeout general de
  300 segundos de Composer. El gate de release comprueba además el historial
  gestionado y el E2E modular. El flujo interactivo detecta la única versión
  pendiente del changelog, falla claramente si falta o es ambigua y solicita
  la descripción del tag; el bloque copiable queda reducido a
  `composer release`.

### Documentación
- Se aclara el contrato de conexión modular: `shared` permanece como fallback
  técnico compatible, mientras BASE y los proyectos nuevos seleccionan
  explícitamente `liquidstack` con un único bloque `LIQUIDSTACK_DB_*`.
- Se documenta que el host es el endpoint visto desde cada runtime, sin esquema
  ni puerto, que CORE solo consume el entorno ya resuelto y que una DB remota
  requiere una red confiable o un túnel mientras PDO no tenga contrato TLS/CA.

## [1.31.3] - 2026-09-15

### Añadido
- Nueva skill distribuida `liquidstack-github-actions` para crear y auditar
  pipelines de build/deploy sin mezclar el artefacto con secretos, DB o storage
  runtime, con patrones separados para releases, in-place y sync con borrado.
- Runbook operativo distribuido para promocionar DB y Media a producción como
  una unidad verificable, con inventario, copia inicial, QA y rollback.

### Corregido
- El storage privado de Media y de la caché LKG del sitemap admite ahora su
  ruta canónica bajo `project/storage/liquidstack/...` en producción cuando se
  declara explícitamente, queda fuera del document root efectivo y el deploy la
  preserva. El solapamiento directo o inverso con la raíz pública sigue fallando
  cerrado.

### Seguridad
- La guía deja explícito que `.gitignore` no protege Media frente a Actions y
  exige una raíz productiva absoluta y persistente fuera del deploy. El deploy
  ordinario no puede ejecutar migraciones, onboarding ni copiar o borrar datos.

## [1.31.2] - 2026-09-15

### Añadido
- Nueva skill distribuida `liquidstack-deployment` para crear y auditar
  workflows de consumidores sin omitir el build que genera sitemap/robots,
  y para diferenciar esos artefactos estáticos del sitemap dinámico del Blog.

## [1.31.1] - 2026-09-15

### Corregido
- El sitemap dinámico del Blog excluye ahora las variantes publicadas con
  `noindex`, mantiene las variantes `index,nofollow` y conserva el valor por
  defecto compatible cuando una localización aún no tiene una fila explícita
  de preferencias de robots. Las filas incoherentes se omiten de forma segura
  y la nueva identidad de caché impide reutilizar snapshots anteriores al
  cambio de elegibilidad.
- El instalador reconcilia de forma aditiva un bloque delimitado en
  `public/.htaccess` para que `sitemap.xml` y `robots.txt` no hereden una caché
  prolongada. Las reglas propias del proyecto se preservan y ambos documentos
  pasan a exigir revalidación HTTP.

## [1.31.0] - 2026-09-14

### Añadido
- Nueva skill distribuida `liquidstack-content-localization`, con circuitos
  separados para catálogos estáticos y variantes por locale del Blog, además
  de validación SSR, SEO, enlaces, medios, taxonomías y publicación.

### Corregido
- Las listas públicas del Blog recuperan viñeta o numeración nativas, marcador
  corporativo, tipografía del cuerpo y un ritmo vertical responsive uniforme,
  tanto en contenido estructurado como en Texto avanzado o HTML seguro.
- El editor de Texto avanzado permite retirar por completo el CSS personalizado
  —también si solo quedan espacios o saltos de línea—, canoniza el valor vacío
  en cliente y servidor y devuelve el bloque al flujo estructurado cuando su
  HTML es compatible, sin relajar el rechazo del CSS no permitido.

## [1.30.0] - 2026-09-14

### Añadido
- `hero01` admite una capa de imagen editable mediante el opt-in
  `with_image`; conserva por defecto su composición histórica y documenta un
  objeto dummy completo en los catálogos ES, EN y EU.

### Corregido
- El editor inline prioriza el contrato de fondo cuando el gesto se realiza
  sobre su target visual, aunque el `<img>` tenga `data-lang`. Así `hero00`
  vuelve a editar conjuntamente mobile, tablet, desktop y fallback sin
  interceptar el H1 o el copy del mismo recurso.

### Cambiado
- El entrypoint del showroom de héroes vuelve a separar y comentar el bloque
  copiable de parallax de `hero00`, incluida su limpieza HMR, y elimina el
  intercambio CSS de fondos que ya sustituye el `<picture>` nativo.
## [1.29.0] - 2026-09-10

### Añadido
- Nuevo comando `composer liquidstack:sync` con catálogo `--plan`, preview
  `--dry-run` estrictamente de solo lectura y aplicación confirmada mediante
  `--apply --plan-hash=... --yes`. La salida usa exclusivamente IDs relativos
  y códigos estables.

### Cambiado
- La skill canónica de migración descubre CORE, consumidor y `vendor-dir`
  desde Git y Composer; ya no presupone una ubicación local o XAMPP.

### Seguridad
- La aplicación recupera primero transacciones interrumpidas, vuelve a
  calcular el plan bajo el lock del proyecto y rechaza hashes obsoletos antes
  de aplicar nuevas mutaciones. La nueva superficie conserva las políticas y
  grupos atómicos existentes y no introduce borrados, renames, migraciones,
  cambios de entorno ni otras mutaciones de lifecycle.
- El preflight bloquea estado, historial, catálogos JSON, roots autorizados o
  scaffolds transaccionales inválidos; liga el hash al proyecto, destinos y
  contrato SCSS, y evita renames atómicos externos entre filesystems.
- La limpieza de journals valida su layout, conserva el marcador ante carreras
  de cierre y retira únicamente slots regulares mediante `unlink`, sin recorrer
  symlinks, junctions ni directorios. Los bindings se congelan durante el apply
  y se revalidan antes de cada mutación; un `committed` terminal nunca revierte
  estado ni condiciona el cleanup al contenido posterior del consumidor.
- Las mutaciones independientes usan el mismo journal transaccional que los
  grupos, sustituyen ficheros mediante promoción en vez de escritura in-place y
  no propagan cambios a hard links externos. Los paths físicos se congelan en
  memoria preservando el casing operativo, las colisiones que aparecen tras
  retargetear un alias bloquean el plan y los cambios concurrentes de junction
  se restauran sobre el destino originalmente autorizado.

## [1.28.2] - 2026-09-10

### Corregido
- El sincronizador consulta también el historial canónico cuando el estado de
  instalación está desfasado. Una copia histórica exacta puede así actualizar
  todo su grupo y añadir dependencias nuevas, mientras un cambio local
  desconocido continúa preservándose.
- `navMegamenu01` ya no contiene una sede real como fallback: conserva el
  parámetro `offices`, pero sin datos explícitos parte de una colección vacía.
  Admite además enlaces públicos project-owned mediante `public_link_keys` y
  permite ocultar el acceso privado heredado con `show_private_access=false`.
  Las redes sociales incompletas y la imagen opcional de `footerInfo01` se
  omiten en vez de generar enlaces o imágenes que apunten a la raíz. Los
  ejemplos de dominio de los helpers usan ahora `example.com`.
- El integrador del head reconoce también el contrato moderno que escapa los
  dos orígenes dinámicos de Vite y mantiene el atributo de nonce CSP en ambos
  scripts. Las apariciones parciales, adicionales o sin el escaper canónico
  continúan difiriendo la migración de `lad`.
- Los textos legales aceptan `VITE_BUSINESS_ADDRESS` como nombre canónico de
  la dirección y conservan `VITE_BUSINESS_ADRESS` únicamente como alias
  retrocompatible.
- El runtime legal y la pareja controlador/template de `footerInfo01` pasan de
  semillas a gestión por huella. Las copias canónicas actuales o históricas se
  actualizan, las personalizadas se preservan y el footer se aplica como un
  único grupo atómico para no mezclar contratos incompatibles.
- El catálogo inicial del showroom identifica sus ejemplos como LiquidStack,
  elimina copy heredado de clientes o clubes y referencias sectoriales
  heredadas, y usa el dominio reservado `example.com` para enlaces y correos
  ficticios propios del proyecto; los embeds de proveedores conservan sus
  dominios técnicos.

## [1.28.1] - 2026-09-09

### Corregido
- El shell público de Blog carga ahora los módulos H1 usados por `hero00`,
  `hero06` y `hero07`, y presenta autor, rol y fecha como una firma legible que
  no compite por espacio con el contenido del hero. El fallback standalone
  aplica el mismo contrato visual.
- Se elimina whitespace residual de `art11` para que las actualizaciones de
  consumidores mantengan limpio `git diff --check`.

## [1.28.0] - 2026-09-09

### Añadido
- `art02v1` independiza la variante de perfiles fotográficos de `art02` con
  avatares circulares, tarjetas adaptables, CTA opcional y prefijo de idiomas
  propio.
- Blog distribuye un shell público neutral y personalizable para el detalle de
  artículo mediante `App/views/blog-article.php`, `src/js/blogArticle.js` y
  `src/scss/blogArticle.scss`. Las tres piezas se sincronizan como un grupo
  atómico: avanzan mientras conservan una huella conocida y se preservan juntas
  cuando el proyecto personaliza cualquiera de ellas.
- El nuevo comando `composer liquidstack:blog:adopt-public-shell` comprueba en
  solo lectura que el scaffold y sus dependencias project-owned están completos.
  El flujo productivo mantiene el fallback standalone durante ese preflight y
  `npm run build`, exige que el manifest contenga `src/js/blogArticle.js` y solo
  después permite la variante confirmada `--apply --yes`, que crea una
  configuración Blog mínima cuando no existe o añade
  exclusivamente `public_article_view` a un `return` literal reconocido; una
  configuración dinámica o incompatible se conserva intacta y recibe la entrada
  manual necesaria.

### Cambiado
- `art05v1` muestra la imagen completa mediante `contain`, adopta un borde
  neutral y aplica el color de encabezado también cuando se inyecta un
  encabezado externo.
- `artAccordion02` adopta como diseño canónico una superficie más contenida,
  imagen sin recorte, acordeones sin sombra y encabezados con mayor peso, sin
  depender de modificadores de instancia ni de colores privados del proyecto.
- `liquidstack:doctor` distingue ahora un Blog `standalone` de un shell
  `project` completo. El fallback sigue siendo compatible y operativo, pero
  produce un aviso accionable; una vista configurada sin hook, dependencias
  globales, catálogos activos, head compatible con metadata/nonce, entrypoint o
  bundle Vite requerido falla de forma visible. Si detecta el loader de
  CookieLad, valida también sus autorizaciones CSP exactas sin exponerlas.

## [1.27.0] - 2026-09-09

### Añadido
- `art05v1` convierte la variante fotográfica de tarjetas probada en ARRO en
  un recurso autónomo, multiinstancia y personalizable, con una, dos y tres
  columnas según viewport y últimas filas centradas.

### Cambiado
- `art05` acota el tamaño fluido de los encabezados de ficha para mantener su
  jerarquía visual con copys largos.
- `sectionBlogSlider02` reduce el tamaño de los títulos de tarjeta y añade
  respiración vertical responsive al viewport del carrusel.

## [1.26.2] - 2026-09-06

### Cambiado
- Mejora de los estilos del art11

## [1.26.1] - 2026-08-26

### Cambiado
- La skill canónica `liquidstack-module-operations` incorpora un preflight
  Windows para identificar el PHP efectivo antes de Composer, `doctor` o
  `npm run lad`. Separa los requisitos base de WebAdmin de los de Media,
  documenta el override de proceso `LIQUIDSTACK_DEV_PHP_BINARY` y evita tratar
  fallos de extensiones o `php.ini` como migraciones pendientes.

## [1.26.0] - 2026-08-20

### Cambiado
- `npm run lad` aísla ahora las cookies WebAdmin autenticada, preautenticada y
  de acción con una identidad opaca estable por directorio de proyecto. Varios
  stacks `localhost` pueden conservar sesiones simultáneas aunque sus puertos
  PHP/Vite cambien entre arranques; producción mantiene los nombres de cookie
  configurados existentes.
- Gestión Blog incorpora una columna SEO calculada sobre la última instantánea
  editorial guardada de cada variante. Resume en porcentaje las once
  comprobaciones on-page del medidor, sin persistir resultados ni incluir la
  canibalización, y presenta de forma accesible los niveles rojo 0–49, naranja
  50–79 y verde 80–100 como una cifra porcentual plana. Index y Follow usan
  checks centrados con el mismo verde, y las acciones de cada fila reservan
  espacio para sus cinco controles posibles sin partirse. La proyección se
  resuelve en lote y un fallo del diagnóstico deja la celda como no disponible
  sin romper el listado.

## [1.25.0] - 2026-08-20
### Cambiado
- `npm run lad` adopta un supervisor de desarrollo gestionado que inicia PHP
  desde 1309 y Vite desde 5173, eligiendo de forma incremental el siguiente
  puerto libre para cada servicio. Los overrides
  `LIQUIDSTACK_DEV_APP_PORT` y `LIQUIDSTACK_DEV_VITE_PORT` son exactos y
  fallan si no pueden utilizarse. El proceso inyecta `RAIZ` y los orígenes
  efectivos de aplicación/Vite sin persistir los puertos elegidos en los
  perfiles `.env*`; el `swap-env` previo conserva su activación habitual del
  perfil de desarrollo. Mantiene el router PHP canónico y, al cerrarse,
  detiene únicamente los dos servicios que ha creado.
- `composer release` exige que la versión propuesta tenga una sección fechada
  propia en `CHANGELOG.md` antes de ejecutar validaciones, crear la etiqueta o
  publicar el push atómico. Una entrada olvidada en `Unreleased` bloquea ahora
  el release con una instrucción explícita y sin modificar Git.

## [1.24.0] - 2026-08-18
### Cambiado
- Blog incorpora etiquetas localizadas por variante, independientes de las
  categorías post-wide. El editor admite de cero a treinta nombres mediante un
  campo CSV funcional sin JavaScript y una mejora progresiva de pastillas con
  coma, Intro, pegado, IME, guardado single-flight y CAS propio; los cambios de
  categorías y etiquetas que llegan durante una petición se reencolan sin
  pérdida y `Publicar` espera y promociona atómicamente documento, categorías y
  etiquetas. Las migraciones aditivas `0020`–`0025` separan vocabulario,
  asignación live, heads, workspace privado y capacidades `blog.tags.view` /
  `blog.tags.edit`; mientras estén pendientes el Blog anterior sigue operativo,
  y una frontera aplicada pero corrupta falla cerrada en runtime y doctor.
  Nombres y respuestas se canonizan en NFC mediante un polyfill portable,
  rechazan controles invisibles peligrosos y conservan ZWJ para emoji.
- La búsqueda pública `q` encuentra también el nombre o slug de etiquetas live
  sin añadir parámetros, filtros, archivos ni URLs nuevas. Cards y artículo
  reciben una proyección tipada sin IDs y en una consulta batch, pero las APIs
  legacy conservan su shape; el detalle presenta categorías y etiquetas como
  grupos informativos separados y no interactivos. Duplicar una variante copia
  las etiquetas efectivas del mismo locale, añadir un locale comienza vacío y
  borrador, papelera y retirada nunca filtran un workspace privado al público.
- El prefijo de tablas Blog queda limitado a 29 bytes para que
  `category_assignment_workspace_items` respete el máximo de 64 bytes de
  MySQL/MariaDB. Los proyectos configurados con versiones hasta v1.23.0 que
  adoptaron prefijos de 30–46 bytes necesitan una migración explícita del
  namespace antes de actualizar; CORE falla temprano y no trunca ni renombra
  tablas.
- `art11` expone cada cifra animada y su sufijo como dos claves `data-lang`
  agrupadas solo en desarrollo, de modo que el editor inline permite modificar
  conjuntamente `target.value` y `suffix.text`. El contador anima únicamente
  el nodo numérico, relee el objetivo vigente, refleja los guardados sin
  destruir el sufijo y limpia tweens, `ScrollTrigger` y observadores al
  reinicializarse o durante HMR.
- El editor visual de Blog muestra al final de su barra inferior el estado
  oficial `Borrador` o `Publicado`, con texto, indicador y color accesibles. El
  estado se deriva de la variante persistida, permanece `Publicado` al guardar
  un workspace privado y solo cambia en cliente después de validar una
  publicación asíncrona correcta; el inspector se sincroniza en la misma
  operación.

## Historial acumulado hasta 1.23.0 (sin segmentar)

Las entradas siguientes ya estaban presentes en `v1.23.0`, pero el changelog
histórico no conserva su asignación exacta por release. Se mantienen sin
atribuirlas a una versión concreta.

### Cambiado
- WebAdmin incorpora el cierre explícito `liquidstack:webadmin:onboard`: valida
  la configuración local de correo y las migraciones antes de crear las dos
  identidades protegidas, entrega
  únicamente sus invitaciones y solo finaliza correctamente cuando ambas
  cuentas están activas o disponen de un enlace entregado y vigente. El flujo
  es idempotente, no se ejecuta como efecto lateral de Composer, no publica
  identidades privadas en CORE y mantiene el reenvío de enlaces caducados o
  fallidos como una operación separada y confirmada.
- `moduleBlogGrid02` omite la limpieza GSAP cuando la rejilla no contiene
  tarjetas. Los estados vacíos, los reemplazos reactivos, reduced motion y el
  cleanup/HMR dejan de invocar `gsap.set([])` y ya no generan el aviso
  `GSAP target not found`; una regresión cubre tanto el vacío inicial como la
  sustitución de una rejilla vacía desconectada.
- El índice público del Blog dispone ahora de una fachada tipada y reutilizable
  en `src/Core/Blog/PublicIndex`: valida request y rutas, reutiliza una sola
  fachada/feed por request para filtros, archivo, resultados y paginación, y proyecta
  estados HTTP/SEO sin generar HTML. El soporte gestionado de un solo require
  `App/app/_moduleBlogPublicIndex.php` resuelve también CSP, redirects, HEAD y
  extensiones project-owned antes del `DOCTYPE`; las vistas consumidoras quedan
  reducidas a HTML neutro y snipers incondicionales, mientras cada recurso
  decide su estado vacío y posee sus estilos. El H1 del índice se compone en
  un recurso hero con raíz `<header>` antes de `<main>`, y
  `sectionBlogCatalog01` agrupa bajo su H2 la búsqueda, las categorías y la
  región de resultados como slots hermanos. `moduleBlogResults01` compone
  colección, paginador y archivo mediante slots opcionales y es propietario
  del target reactivo singleton, que ya no se escribe como `div` crudo en la
  vista. `moduleBlogGrid02`, Pagination01 y Archive01 conservan sus hooks y
  estilos sobre raíces siempre neutras; las cards continúan como
  `<article>`/H3 y Grid02 añade un CTA localizado, visible y sin sombra junto
  a un título que conserva el tamaño del heading. La rejilla regular mantiene
  tres cards iguales por fila en desktop —también con 3, 9 o 15 resultados— y
  centra únicamente los restos reales de una o dos cards. Archive01 recupera
  un ancho de contenido autocontenido y centra sus filas 1/2/N sin depender de
  la vista. Search01 y CategoryBar01 incorporan un padding responsive más
  generoso; CategoryBar01 amplía también la separación entre grupos, chips y
  acciones sin estrechar los controles en móvil. El compositor rechaza
  landmarks anidados. GET, HEAD y la
  variante parcial conservan paridad de status, cache,
  robots y canonical; los fallos de
  runtime/PDO degradan a 503 recuperable. `public_index` configura el tamaño de
  lote y las rutas limpias por locale, mientras la paginación mantiene enlaces
  SSR y mejora progresiva sin recarga. El adaptador usa el grupo independiente
  `public-index-support`, de modo que una personalización visual no bloquea su
  distribución.
- `sectionBlogSlider01` y `sectionBlogSlider02` eliminan la opción pública
  `wrap`: todo conjunto no vacío forma un carril visual continuo cuando la
  mejora JavaScript es elegible, incluido un único artículo. El SSR conserva
  una sola copia semántica de cada card y el runtime replica conjuntos a ambos
  lados hasta cubrir el viewport; esas copias son `inert`, `aria-hidden`, no
  retienen IDs, IDREF, claves de card ni elementos enfocables y se desmontan al
  limpiar. Un propietario por raíz compartido mediante `Symbol.for` evita que
  dos identidades ESM/HMR se destruyan entre sí y provoquen parpadeos. Se
  distingue además el foco nacido de un `pointerdown` del foco de teclado: el
  primer clic limpio sobre el título o CTA ya no recentra el carril ni se
  cancela como si fuese un arrastre, mientras un drag real sigue suprimiendo
  la navegación accidental. `sectionBlogRelated01` usa una caja acotada
  (`border-box` y `min-width: 0`) para que su padding y contenido flexible no
  ensanchen el grid del artículo en tablet; su miniatura queda contenida en una
  caja `16:9`, sin margen intrínseco y con `object-fit: cover`, incluso cuando
  el medio de origen es vertical, panorámico o cuadrado. Se conservan Draggable, Inertia,
  snap, autoplay, controles, teclado,
  multiinstancia y cleanup; cero resultados sigue siendo vacío y los fallbacks
  sin mejora conservan los originales SSR. La regresión de recursos queda en
  `212` pruebas y `6.455` aserciones; la comprobación Chrome posterior a cada
  reinstalación en un consumidor de referencia forma parte del gate previo a
  publicar el corte.
- Se incorpora la skill genérica `$test-functional-ui` para cerrar cualquier
  interfaz funcional con dos capas inseparables: pruebas técnicas y exploración
  adversarial de todos los recorridos de usuario en navegador real. La guía se
  distribuye automáticamente a los stacks consumidores y exige tantear usos
  habituales, alternativos, incorrectos e inesperados sin confundir cobertura
  de recorridos con una promesa de ausencia absoluta de defectos desconocidos.
- CORE amplía la familia pública Blog con `moduleBlogGrid02` regular/bento,
  `sectionBlogSlider02` multiinstancia, `sectionBlogStack01` y los controles
  combinables `moduleBlogSearch01`, `moduleBlogCategoryBar01` y
  `moduleBlogPagination01`. Search01 y CategoryBar01 conservan mutuamente
  búsqueda, orden y categorías sobre el mismo runtime GET/SSR; Pagination01
  conserva enlaces SSR y añade sustitución parcial progresiva con history,
  popstate, timeout y fallback nativo. `sectionBlogList01` centra su columna editorial
  y `sectionBlogSlider01` incorpora miniaturas explícitas y la experiencia GSAP
  de `artSlider01`: Draggable, Inertia, snap, bucle visual continuo, autoplay
  pausable, teclado,
  varias instancias, fallbacks accesibles y cleanup completo. Slider02 mantiene
  esa interacción —6 s de espera y 2 s de transición por defecto— y limita cada
  media a `16:9` con `object-fit: cover`, priorizando `thumbnail` cuando llega
  proyectada. Stack01 usa ScrollTrigger solo con 3–8 cards y un viewport apto;
  Grid02 limita también su media a `16:9`/`16rem`, prefiere `thumbnail` y revela
  de forma incremental los nuevos lotes. El showroom incluye una
  composición paginada que muestra 4 de 10 fixtures Matrix por página.
  `BlogPublicResourceQuery` incorpora el orden cerrado
  `newest|oldest|updated`, proyecta categorías en una consulta batch sin IDs ni
  N+1 y `BlogPublicResourceBatch` transporta items y continuación. Un loader
  module-owned mejora el enlace SSR con HTML same-origin, modos manual/near-end,
  deduplicación, estados y aborto seguro. El helper acepta categorías y media
  explícitas y valida estrictamente `src`, `srcset` y `sizes`, aplicando el
  `sizes` específico de cada recurso. La media automática del feed usa ya un
  adaptador batch opcional Blog+WebAdmin con un máximo de dos `SELECT` constantes
  por lote: el primero inspecciona documentos y referencias y el segundo solo
  carga variantes cuando se ha elegido algún medio. Selecciona la portada o
  primera imagen del documento `CURRENT` publicado y proyecta AVIF sin IDs ni
  N+1. Usa como `src` la mayor variante de hasta 900 px y
  un `srcset` ascendente, dejando `sizes` fuera del backend; un esquema o storage
  no preparado y cualquier dato corrupto degradan solo a la card textual. Los
  16 derivados Dummy del showroom —480, 899/900, 1800 y 2560 px— tienen fuente
  gestionada por Composer en `resources/img/dummy/responsive`, se sincronizan al
  consumidor y respetan cualquier miniatura que ya entregue el feed. La QA
  funcional-visual en Chrome real queda cerrada a 390, 768 y 1280 px; corrigió
  además la altura intrínseca de Grid02 y aisló Pagination01 del `nav` global.
  RESOURCE-001 quedó versionado en CORE desde `v1.22.0`.
- Duplicar un artículo o añadir un locale crea un borrador privado con lock
  inicial, documento actual y revisión propia número `1` cuando la fuente es
  estructurada, sin clonar publicación ni historial. El duplicado independiente
  toma las categorías del workspace post-wide privado o, si no existe, de la
  relación live; el nuevo locale comparte la asignación de su agregado. Un
  workspace editorial stale, incompatible o corrupto falla cerrado. La nueva
  migración aditiva `0019_blog_copy_operation_idempotency` registra la intención
  completa y hace seguro el replay o doble submit: el mismo `operation_id` y
  payload devuelve el destino original, mientras una reutilización incompatible
  responde con conflicto contextual sin crear un segundo borrador. Cada opción
  de idioma dispone de su propio UUID y se resincroniza en `pageshow` para
  BFCache; si el destino de un replay ya está en Papelera, la operación responde
  `409` contextual sin duplicar ni degradar a indisponibilidad.
- El catálogo editorial retira el módulo independiente `Enlace`; su lectura
  histórica se proyecta sin pérdida a un `Botón` primario y los enlaces inline
  continúan dentro de `Texto`. `Botón` incorpora alineación izquierda, centrada
  o derecha. El módulo `HTML` comparte el editor de fuente y expone únicamente
  HTML/CSS. HTML y Texto avanzado admiten iframes saneados de YouTube, Vimeo y
  Google Maps: el SSR los mantiene inertes y el runtime solo los materializa
  con consentimiento social CookieLad, retirándolos al revocarlo.
- Hero00 usa media responsive `<picture>/<img>` sin estilo inline, conserva un
  único parallax sobre `.hero00-media` con movimiento reducido y permite
  encuadrar la portada arriba, al centro o abajo desde el selector multimedia.
  Imagen añade altura automática o 5–100dvh, cover/contain, posición vertical,
  radio 0–50% y overlay seguro con modo, color corporativo o libre y opacidad.
- `Texto` representa cada Intro sobre una línea vacía como un nodo
  `{"type":"break"}` y un `<br>` raíz persistente. Escribir en la línea activa
  sustituye solo ese salto por un `<p>`; `Ctrl+Intro` conserva el `<br>` inline.
  Visual, HTML tipado y avanzado, SSR y la proyección V1 preservan posición y
  multiplicidad sin crear `<p></p>`.
- Las nuevas altas editoriales unifican Párrafo, Título H2-H6, Lista, Cita y
  Destacado dentro de un único módulo `Texto`. Los nodos independientes legacy
  se proyectan uno a uno en memoria al abrir; cancelar no escribe, mientras que
  guardar, restaurar, duplicar o copiar un locale persiste ya la forma unificada
  sin modificar revisiones históricas. Visual incorpora selector de bloque e
  iconos accesibles de cita/destacado. Intro crea la siguiente unidad semántica;
  dos pulsaciones al final de una lista salen al flujo raíz y escribir convierte
  únicamente la línea activa en párrafo, mientras `Ctrl+Intro` inserta un `<br>`
  en la unidad actual. HTML y
  CSS ofrecen sugerencias contextuales navegables con teclado a partir de las
  allowlists del saneador. Un `Texto`
  tipado o su HTML avanzado admiten hasta 200.000 bytes, frente al máximo global
  de 300.000 bytes del documento; CSS conserva su límite independiente de
  30.000 bytes. Las listas quedan acotadas a cuatro niveles y usan una sangría
  moderada; las citas se presentan con línea izquierda y cursiva, y los
  destacados con fondo sutil, sin borde y con padding.
- Artículo y Contenedor permiten cambiar visiblemente entre presets de una a
  cinco columnas, con proporciones controladas, guías punteadas traslúcidas y
  acciones `+` en columnas vacías. Aumentar columnas conserva el contenido en
  la primera; reducirlas reúne los hijos por orden visual sin perder UUID ni
  configuración. Los módulos pueden moverse entre columnas mediante arrastre o
  destinos de teclado, manteniendo Subir/Bajar como fallback y el apilado
  responsive sin overflow.
- El editor de `Texto` unifica una experiencia Visual/HTML/CSS sin pérdida:
  controles SVG y paletas de muestras, fuente Dark Modern con ajuste de líneas,
  gutter medido, pares automáticos, sangría de cuatro espacios e historial
  propio para escritura, IME y operaciones estructurales. El HTML avanzado que
  puede proyectarse al flujo de párrafos, H2-H6, listas, citas y destacados, y
  el CSS meramente presentacional, siguen editables en Visual. Los atributos
  seguros de esos contenedores, incluida una clase propia, se preservan al
  aplicar formato inline, dividir con Intro o transformar entre P, H2-H6, Cita
  y Destacado. El CSS presentacional seguro se aplica directamente al único
  canvas editable, con nonce CSP y scope exclusivo; ya no existe una segunda
  vista ni un segundo scroll. Las listas con estructura o atributos complejos y
  el CSS sensible al layout permanecen cerrados a cambios estructurales desde
  Visual y se editan en preview sandbox y fuente. El canvas ya representa el
  contenido avanzado, color y negrita se componen sin crear párrafos vacíos y cancelar o
  deshacer hasta el origen conserva exactamente la fuente y el JSON. Los
  selectores seguros pueden declararse antes de existir en el HTML y el iframe
  inline usa un nonce nuevo por respuesta, coordinado con las CSP del padre y
  del `srcdoc`, sin conceder permisos al sandbox.
- La toolbar de Texto respeta `hidden` aunque su layout base sea flex y mantiene
  invisible el `select` nativo de tamaño también cuando está deshabilitado, por
  lo que no vuelve a superponer su etiqueta o flecha sobre el icono SVG.
- La proyección V2→V1 de un `Texto` avanzado conserva cada LF como `break`,
  divide líneas largas solo en límites UTF-8 válidos y falla cerrada al superar
  el máximo de nodos. El texto visible de compatibilidad ya no puede divergir
  del que valida el borrador estructurado.
- La preview visual privada vive en `/admin/blog/editor/preview`; la ruta legacy
  `/admin/blog/posts/preview` se identifica como lectura textual sin medios ni
  estilos. La preview moderna abre de inmediato su estado de guardado, mantiene
  el iframe sin `src` hasta confirmar el snapshot y valida URL same-origin,
  marcador SSR, presencia de hojas públicas y carga completa de todas ellas
  antes de declarar éxito. Sus stylesheets son bloqueantes antes de
  `customCss()` y el CSS avanzado recibe un nonce coordinado con la CSP. Login,
  error HTTP, marcador/hoja ausente o timeout de `12 s` fallan cerrados, ocultan
  el iframe y deshabilitan los dispositivos; cerrar o reabrir cancela timers y
  callbacks obsoletos.
- Los gates HTTP de Blog y WebAdmin sustituyen las cadenas de postcondiciones
  exhaustivas por registros de migración/checksum, probes de tablas y columnas
  mediante consultas de cero filas e invariantes operativas acotadas. Las
  auditorías completas de DDL, índices, claves, triggers, semillas y filas se
  conservan sin cambios en migraciones, `--dry-run` y `doctor`.
- Los encabezados estructurados proponen H2 en sección y H3 en artículo o
  contenedor, pero permiten elegir H2-H6 —nunca H1— y conservan el nivel real en
  validación, preview y SSR. Las guías de sección añaden una sangría responsive
  exclusiva del constructor para que sus hijos no queden a sangre.
- La columna Estado de Gestión Blog combina texto oscuro con un LED editorial:
  verde con un pulso de tres segundos para `Publicado`, ámbar fijo para
  `Borrador` y rojo fijo con
  `Eliminado` en la nueva columna de la papelera. El icono es decorativo, el
  texto evita depender del color y `prefers-reduced-motion` detiene el pulso.
- Gestión Blog y su papelera muestran `Actualizado` con fecha corta
  `dd/mm/aaaa`, manteniendo la hora localizada y la zona IANA del perfil. La
  firma pública del artículo conserva deliberadamente la fecha larga según su
  locale.
- El editor Blog intercepta el guardado progresivo antes de cualquier
  sincronización o validación, conserva el fallback SSR sin JavaScript y elimina
  por completo `beforeunload`, `window.confirm` y los avisos nativos. Los enlaces
  internos y el logout con cambios pendientes usan ahora un diálogo LiquidStack
  accesible para guardar, descartar o continuar; los fallos y excepciones
  mantienen el formulario, el foco y la URL.
- Blog añade `0018_blog_dummy_category_normalization`: conserva categorías y
  relaciones históricas, pero incorpora idempotentemente el UUID Dummy canónico
  a toda asignación viva o workspace ligada a un slug legacy exacto `dummy`.
  Gestión Blog excluye esa identidad antes de filtros, orden y paginación, sin
  opt-out, y los gates privados y públicos fallan cerrados hasta completar la
  normalización.
- El planner de migraciones puede reanudar de forma auditable un superseder
  `retrySafe` cuyo DDL MySQL/MariaDB quedó confirmado antes de fallar un
  verificador: exige el superset exacto, registros anteriores íntegros y drift
  de un verificador ya supersedido; la migración sigue pendiente hasta
  reejecutar su SQL idempotente y verificar antes de registrarla. El verificador
  Blog 0015 acepta además los tipos con display width de MariaDB y cualifica sus
  metadatos de claves foráneas.
- La sincronización gestionada tolera los handles temporales que Vite, PHP u
  otros watchers pueden mantener sobre backups ya confirmados en Windows. El
  cleanup hace reintentos acotados y, si el bloqueo persiste, queda marcado
  como `cleanup_pending` para retomarlo sin abortar Composer ni impedir que el
  mismo recurso avance a una versión posterior; los rollbacks pendientes
  mantienen su validación estricta.
- Blog añade acciones editoriales atómicas: duplicación completa como borrador
  y papelera recuperable mediante las migraciones append-only `0007`/`0008` y
  `blog.articles.delete`. Documento actual, referencias y categorías se copian
  con medios revalidados; trash/restore usan CSRF, capacidades, auditoría y
  bloqueo optimista. Las variantes publicadas deben retirarse antes y no se
  incorpora purge ni borrado permanente. La duplicación conserva compatibilidad
  antes de `0007`, mientras la superficie de papelera queda feature-gated.
- Blog incorpora analítica first-party opcional, desactivada por defecto y
  condicionada a CookieLAD. Las migraciones append-only `0009`/`0010` añaden
  sesiones y vistas pseudónimas y la capacidad `blog.analytics.view`, sin
  persistir IP, User-Agent, referrer ni la sesión WebAdmin. El tracker se carga
  desde un asset separado solo con marcador SSR y `cookie_analytics=true`,
  mide tiempo visible/en foco, limpia identidad al revocar y usa endpoints
  POST exactos pre-bootstrap sin `PHPSESSID`. Cada vista requiere un grant HMAC
  SSR efímero que ata origen, ruta, localización y UUID de vista; las firmas
  inválidas se rechazan antes de PDO y el HTML portador nunca se comparte en
  caché. El listado privado consume un
  reporte batch tipado. `retention_days` se aplica mediante el comando
  explícito `liquidstack:blog:analytics:purge --yes`; CORE no activa la
  colección, no aplica migraciones y no instala el cron de producción.
- WebAdmin exige para toda contraseña nueva un mínimo de ocho caracteres
  Unicode y al menos una minúscula, una mayúscula, un número y un signo,
  conservando UTF-8 válido y un máximo de 1024 bytes. El login separa esa
  política de creación de la comprobación acotada de credenciales existentes,
  de modo que los hashes Argon2id vigentes creados con la política anterior
  continúan autenticando hasta que el usuario cambie su contraseña.
  Las pantallas de acceso, recuperación, activación y reset pasan a la familia
  reutilizable `artAuth02`/`moduleFormAuth*02`: fondo oscuro basado en la
  paleta estándar `color01..03`, formulario claro y un checklist accesible que
  confirma en directo longitud, minúscula, mayúscula, número, signo y
  coincidencia. El JavaScript no añade campos ni sustituye la validación del
  servidor, y el submit permanece disponible como fallback sin JavaScript.
- WebAdmin y Blog unifican sus pantallas administrativas de gestión en un shell
  responsive de ancho completo, con navegación lateral filtrada por capacidades, un único
  `main` e inspector contextual opcional. La mejora progresiva solo convierte
  navegación e inspector en drawers después de enlazar el JavaScript y mantiene
  sincronizados `aria-expanded`, foco e `inert`; sin JavaScript todo permanece
  accesible en el flujo normal. La UI administrativa pasa a una composición
  plana basada en espacio, tipografía, grid y fondos, sin franjas,
  pseudoelementos o bordes laterales de acento decorativos. La preview privada
  conserva su documento aislado para representar el `header` y el `main`.
- El editor Blog pasa a un lienzo visual que proyecta `header`, H1 y el futuro
  `main` sin anidar landmarks ni duplicar el H1 en la página administrativa.
  Los encabezados admiten H2-H6 sin H1: una sección exige un primer encabezado
  y propone H2, mientras artículo y contenedor proponen H3, pero la persona
  puede cambiar cualquiera de ellos a H2-H6 y dejar los saltos para la
  auditoría SEO. Mover o retirar un contenedor conserva todo su subárbol
  semántico. La creación exige elegir expresamente un locale activo todavía
  libre y muestra su `public_paths`; ese locale queda estable y nunca se
  sustituye por un prefijo inferido. El inspector integra asignación de
  categorías del mismo idioma y un catálogo de medios que conserva todos los
  assets ya referenciados aunque no estén entre los recientes.
  El guardado progresivo conserva campos y documento ante `409`, `422`, pérdida
  de autorización o red, solo acepta la redirección esperada al mismo editor y
  avisa antes de abandonar cambios pendientes. Para la salida SSR,
  `bodyHtml()` permanece como compatibilidad histórica, mientras las vistas
  nuevas separan `headerMediaHtml()` y `mainHtml()` sin duplicar la portada.
  La traducción asistida por IA continúa diferida y no crea variantes de forma
  implícita.
- Blog incorpora un medidor SEO editorial advisory en el editor estructurado:
  renderiza el estado guardado por SSR y reanaliza el payload actual mediante
  `POST /admin/blog/editor/seo-analysis`, con CSRF, capacidades, `no-store`,
  debounce y `AbortController`. Sus checks Unicode cubren metadatos, coherencia
  title/H1, primeras 100 palabras, H2-H6, ALT, repetición, concentración y
  canibalización same-locale contra publicaciones e inventario project-owned.
  No crea score, migración ni llamadas IA, y cualquier fallo degrada el panel
  sin bloquear editor, guardado o publicación.
- Blog completa su primera composición pública basada en recursos:
  `artBlogArticle01` presenta `article-basic-01` y `article-cover-01` con
  semántica `article`, cuerpo saneado por CORE, intro y retorno inyectables y
  estilos responsive; el fallback SSR anterior permanece disponible para
  consumidores sin shell visual adoptado. El feed público suma consultas
  tipadas y acotadas de relacionados por categorías compartidas, archivo
  anual/mensual y periodos con recuento, reutilizando el mismo PDO y excluyendo
  borradores. Los nuevos `sectionBlogRelated01` y `moduleBlogArchive01`, junto
  con `artBlogArticle01`, se distribuyen selectivamente con Blog, se registran
  en showroom y conservan grupos `managed_hash` independientes.
  `artBlogArticle01` protege sus placeholders internos y desplaza también los
  H2-H6 del cuerpo cuando el encabezado externo cambia de rango; las filas
  incompletas de relacionados se centran y el archivo identifica el periodo
  vigente mediante `aria-current="date"`.
- Blog incorpora una caché privada last-known-good del sitemap, opcional y
  desactivada por defecto. La migración append-only
  `0006_blog_sitemap_publication_state` mantiene una revisión pública monótona
  y la generación del storage; `publish`/`unpublish` escriben un fence durable
  antes de cambiar visibilidad y actualizan la revisión en la misma
  transacción. El comando explícito
  `liquidstack:blog:sitemap-cache:init` inicializa la raíz privada y exige en
  producción la confirmación del storage compartido. Solo una conexión DB
  clasificada como indisponible puede servir un snapshot vigente e íntegro,
  identificado por las cabeceras `X-LiquidStack-Sitemap-Source: stale-cache`
  y `Warning: 110`; errores de esquema, configuración, consulta no clasificada,
  render, overflow o storage continúan fallando cerrados. Composer no activa
  la capacidad, no ejecuta la migración y no crea su storage. La identidad
  incluye el prefijo de tablas, `doctor` contrasta generación DB y marker, los
  write runtimes comparten una única factoría de coordinator y el staging de
  una caída se limpia únicamente mediante una rutina privada y acotada.
- Se fija la frontera operativa del correo modular: la recuperación de
  contraseña entrega de forma síncrona, no crea trabajo en el outbox y muestra
  un fallo genérico si SMTP no confirma el mensaje; las invitaciones conservan
  el dispatcher one-shot. La automatización de ese dispatcher mediante un
  scheduler queda registrada como adopción futura por proyecto, nunca como un
  efecto de Composer.
- Se documenta como trabajo expresamente posterior al MVP la notificación de
  publicaciones Blog a suscriptores, con consentimiento, campañas, outbox
  separado, lotes y límites acotados, reintentos y cron propio por consumidor.
- El perfil `smtp` de WebAdmin comparte ahora el contrato general
  `MAIL_HOST`, `MAIL_PORT`, `MAIL_ENCRYPTION`, `MAIL_USERNAME`,
  `MAIL_PASSWORD` y `MAIL_FROM_NAME`. `MAIL_USERNAME` autentica y es también
  la dirección `From` y `RAIZ` + `DEV_MODE` determinan el origen tipado de los
  enlaces. Para no romper bloques generales anteriores, la ausencia de las
  claves nuevas conserva únicamente `465 => smtps`, `587 => starttls` y
  `EMISOR_NAME` como nombre visible si `MAIL_FROM_NAME` está ausente o vacío;
  las instalaciones nuevas deben declarar ambas claves.
  Los destinatarios `MAIL_ADMIN`, `MAIL_LAD` y `MAIL_LAD_BIS` continúan
  limitados a formularios y nunca reciben por copia invitaciones o
  recuperaciones. WebAdmin conserva su outbox, transporte endurecido y entrega
  sin CC/BCC. `LIQUIDSTACK_WEBADMIN_PUBLIC_ORIGIN` y el namespace dedicado
  `LIQUIDSTACK_WEBADMIN_SMTP_*`/`LIQUIDSTACK_WEBADMIN_MAIL_FROM_*` quedan como
  compatibilidad de bloque completo, sin mezcla por campos; el origen aislado
  puede seguir como alias de Blog sin seleccionar por sí solo ese transporte.
  `local_capture_smtp` mantiene intacto su contrato loopback sin auth ni TLS.
- Los backends distribuidos `formContact.php` y `_phpmailer.php` pasan de
  semilla inmutable a sincronización atómica por huella: CORE actualiza las
  versiones históricas intactas y preserva como grupo cualquier
  personalización local.
- Las skills de desarrollo y migración exigen regenerar y validar
  `manifests/managed-file-history.json` después del último cambio de un
  recurso gestionado y antes de publicar CORE. La rutina distingue ese
  historial canónico del estado local `.liquidstack/core/managed-files.json`
  de cada consumidor.

### Corregido
- El guardado estructurado ya no convierte un nodo semántico `break` en un LF
  para rechazarlo después como carácter de control. Backend y editor comparten
  ahora el cómputo de bytes y los límites agregados/escalares para saltos raíz,
  saltos inline, listas y contenido avanzado, evitando el falso `422`.
- El detalle de revisión incorpora restauración accesible con CSRF y lock
  optimista. Restaurar añade una revisión canónica inmutable; una revisión
  ausente, un lock stale o contenido inválido devuelve un error contextual en
  el shell sin alterar documento, referencias ni historial.
- El selector de idioma conserva un fallback `details` compuesto y usable sin
  JavaScript. La preview alinea CSS y runtime con `loading|ready|error`, devuelve
  foco a una acción operable, conserva anuncios vivos, admite zoom/viewport
  corto, falla cerrada a los `12 s` e ignora cargas obsoletas tras cerrar,
  reabrir o iniciar una generación nueva.
- El editor Visual de `Texto` permite salir de la última entrada de una lista
  con doble Intro y escribir inmediatamente en el párrafo hermano. El filler de
  caret y el `list-style-type` que usa la preview existen solo en el DOM visual:
  no entran en el flujo ni en el HTML serializado, no dejan un párrafo residual
  al cambiar de pestaña sin escribir y siguen rechazados por la fuente HTML
  estricta. Se preservan `ul`/`ol`, clase, ARIA, marcador, `start`, CSS, marcas e
  IDs de los elementos anteriores sin duplicarlos.
- `hero03` conserva un único H1 semántico en el bloque de marca y convierte
  su texto frontal animado en contenido decorativo oculto a tecnologías de
  asistencia; el historial gestionado reconoce tanto esta versión como las
  huellas anteriores del controlador y el template.
- Las subvistas segmentadas de `/showroom` y `/templates` vuelven a respetar
  la composición semántica y visual del stack: agrupan recursos `article` y
  módulos autónomos dentro de `section`, mantienen fuera los recursos cuya
  raíz ya es `section` y usan una `section` para el índice de categorías.
- La imagen de portada de `article-cover-01` deja de cargarse de forma tardía:
  el renderer conserva `lazy` para imágenes de contenido y anchas, pero marca
  el único bloque `cover` inicial como `eager` y `fetchpriority="high"` para no
  penalizar el LCP de los shells públicos que lo usan como hero.
- `doctor` ya no trata controladores, templates, SCSS, JS ni hooks de showroom
  opcionales como assets operativos obligatorios de un módulo. El diagnóstico
  limita `webadmin.assets` y `blog.assets` a los namespaces runtime gestionados
  por el módulo y expande cada directorio declarado a sus ficheros fuente
  exactos; así detecta la ausencia de un bundle concreto sin bloquear un
  proyecto que haya retenido legítimamente la familia visual estándar. Un
  directorio runtime vacío o cuyo source atraviese un enlace falla cerrado.
  En destino, cada ruta exigida debe resolver además a un fichero regular; un
  directorio con nombre `.js` o `.css` ya no produce un falso positivo.
- Los ficheros `managed_hash` de un mismo grupo se publican ahora mediante
  lock por proyecto, staging, journal y backup en el volumen del consumidor.
  Si falla una promoción, CORE revierte conjuntamente altas y actualizaciones,
  conserva intacto el manifiesto de estado y permite reintentar sin mezclar
  versiones; una interrupción se recupera antes del siguiente plan y un
  rollback incierto detiene Composer conservando sus backups. La restauración
  solo retira huellas exactas del staging, contempla `rename` en Windows y sus
  temporales quedan excluidos de Git.
- La búsqueda pública Blog mide ahora el texto normalizado en caracteres
  Unicode —2 a 120 tras un techo defensivo de 480 bytes—, limita el offset a
  10.000 y compara correctamente mayúsculas acentuadas en SQLite mediante un
  casefold determinista registrado una vez por conexión. Los filtros públicos
  de categorías consultan una fila adicional y fallan cerrados al superar 100,
  sin truncar silenciosamente el catálogo. `moduleBlogFilters01` ordena primero
  cualquier selección válida y muestra como máximo diez categorías, el mismo
  techo que acepta la consulta GET incluso sin JavaScript.
- El sitemap estático deja de asignar la hora de cada build como `lastmod` a
  todas las rutas. Como el stack no conoce una fecha de modificación real para
  ese contenido project-owned, omite el elemento opcional y produce XML
  idempotente; el sitemap dinámico del Blog mantiene las fechas reales de DB.
- Las respuestas `GET`/`HEAD` de namespaces públicos modulares ya no abren la
  sesión PHP legacy ni heredan `PHPSESSID`/cabeceras de caché de sesión. El
  dispatcher realiza primero un claim de prefijo barato, sin construir el
  provider ni abrir PDO; una ruta estática con prioridad conserva la sesión,
  salvo opt-out literal `session => false`, y un miss modular la inicia antes
  del 404 legacy. Los medios públicos Blog se declaran además como prefijo
  pre-bootstrap para no caer en redirecciones multidioma; el sitemap exacto,
  POST, showroom, ficheros públicos y rutas ajenas conservan sus prioridades.
- El selector público de idioma ya no depende de que CookieLAD esté cargado o
  responda correctamente para traducir o navegar. La preferencia
  `cookie_custom_lang` solo se persiste cuando `cookie_custom` vale exactamente
  `true`; si el runtime de traducción falla, el enlace conserva una navegación
  segura al `href` localizado del mismo origen. Los catálogos global y de vista
  se cargan de forma conjunta antes de mutar DOM o URL, y el runtime viaja en
  un grupo Composer independiente de cualquier personalización del showroom.
  Si se solicitan varios idiomas antes de completar la red, solo la selección
  más reciente puede aplicar contenido, cambiar URL o ejecutar el fallback.
  El helper gestionado expone además `bindLanguageNavigation()` para shells
  públicos DB-backed: captura los enlaces localizados antes del traductor
  legacy, conserva pestaña nueva/descarga y navega por su `href` sin hacer POST
  a `/languages`; así el cambio de idioma no crea `PHPSESSID` por accidente.
- En producción, las vistas resuelven JS y CSS por la entrada exacta
  `src/js/{resources}.js` del manifest de Vite. Ya no eligen el primer fichero
  de un glob por prefijo, que podía confundir `blog` con `blogArticle` o con el
  chunk homónimo del showroom. El fallback para builds legacy solo se usa
  cuando existe un único candidato inequívoco y mantiene `$css` como URL.
- `update-languages.php` conserva el contenido existente sin inferir claves de
  variables locales como `$entry->text` ni confundir ids HTML con claves
  traducibles; los recursos alimentados mediante `items_data` siguen sin
  rehidratar fixtures de items que pertenecen a la DB.
- WebAdmin muestra etiquetas legibles para todas las capacidades delegables y
  Blog ajusta enlaces y acciones al estado real, acceso a Media y permiso de
  publicación. Las categorías ofrecen solo idiomas activos aún no asociados,
  ocultan el alta cuando están completas y conservan compatibilidad con
  adaptadores anteriores. Crear una variante revalida además edición y acceso
  a Media dentro de la misma transacción antes de escribir el borrador.
- El editor estructurado usa encabezados reales para nombrar cada bloque,
  restaura el foco tras reordenar, añadir o eliminar contenido, reanuncia
  mensajes idénticos en su región viva y corrige el copy de YouTube. El recurso
  `sectionBlogGrid01` usa foco y hover con contraste suficiente y permite
  cortar títulos o extractos largos sin desbordar el viewport. Las cuatro
  secciones Blog conservan además un `{header-primary}` externo, escalan sus
  cards relativamente y mantienen `aria-labelledby` unido al ID real. Los
  enlaces internos y la acción del filtro rechazan barras invertidas para que
  el navegador no pueda normalizarlas como un origen externo.
- Los artículos Blog publicados generan robots, canonical, Open Graph y Twitter
  Card, y comparten con el sitemap un conjunto `hreflang`/`x-default` formado
  solo por variantes publicadas. La imagen social se limita a la portada formal
  de `article-cover-01`; documentos legacy o sin portada no infieren una imagen
  arbitraria ni exponen medios de borrador.
- El helper histórico `schemaWebPageAccessibility()` deja de publicar
  afirmaciones WCAG, contraste, descripciones largas o control total por
  teclado que el runtime no puede auditar; conserva una firma compatible y el
  esquema `WebPage` para no romper consumidores. Su JSON-LD neutraliza cierres
  de `script`, caracteres HTML y bytes UTF-8 inválidos antes de insertarse en
  el documento, y acepta un nonce CSP opcional estrictamente validado.
- Los verificadores compuestos de WebAdmin y Blog reconocen ahora las formas
  equivalentes con las que MySQL 8 y MariaDB publican `CHECK`, `LCASE`,
  `REGEXP_LIKE`, `IS NULL`, índices y defaults en `INFORMATION_SCHEMA`, sin
  producir falsos `migration.postcondition_failed`. A la vez exigen checks
  activos, claves primarias, índices completos/visibles, FKs en el mismo
  schema y ausencia de huérfanos. El SQL, los checksums y las versiones de
  contrato de las migraciones publicadas permanecen congelados.
  En SQLite, la validación preserva el contenido literal de defaults y
  `CHECK`, descarta comentarios y rechaza índices de expresión inesperados.
- El router de desarrollo cambia al directorio `public` antes de cargar el
  front controller, preservando las rutas relativas de las vistas legacy sin
  dejar de enrutar endpoints dinámicos con extensión como el sitemap de Blog.
- El sitemap dinámico de Blog se declara ahora como endpoint público exacto
  pre-bootstrap: llega al módulo antes de la redirección multidioma y no crea
  `PHPSESSID`. Las rutas GET, los ficheros y las subrutas de showroom propiedad
  del proyecto conservan prioridad; catálogos incompletos caen al flujo legacy
  y los artículos continúan usando la resolución pública tardía.

### Añadido
- Comando seguro `composer liquidstack:blog:adopt-unified-text` para planificar
  en dry-run la normalización del contenido activo y, con `--apply --yes`,
  adoptar exactamente un `--post` y un `--locale` bajo la identidad de
  `--actor`. Excluye siempre Dummy y papelera, vuelve a comprobar lock, estado y
  huella dentro del guardado ordinario, crea current+revisión en borradores y
  solo un workspace privado en publicaciones; nunca republica ni reescribe el
  historial.
- Proyección pública Blog unificada: una instancia de
  `BlogPublicFeedFactory` comparte runtime y conexión PDO para cards generales,
  filtros y cards por categoría. El factory específico anterior permanece
  compatible. El sitemap dinámico suma un `ETag` fuerte, revalidación
  `If-None-Match` correcta para `GET`/`HEAD`, respuestas `304` sin cuerpo,
  `Content-Length` verificable y un límite estricto de 50 MiB.
- Familia visual Blog con ownership selectivo: `moduleBlogFilters01`,
  `sectionBlogGrid01`, `sectionBlogList01`, `sectionBlogFeatured01` y
  `sectionBlogSlider01` publican controlador, template, SCSS y JS únicamente
  al activar `liquidstack/blog`. Sus grupos gestionados preservan
  personalizaciones locales de forma coherente, el showroom usa fixtures
  Matrix sin fallback de DB y las copias base anteriores migran solo cuando
  coinciden con una huella histórica verificada.
- Runtime público Lite YouTube gestionado por el módulo Blog. Conserva el
  enlace externo SSR sin JavaScript o consentimiento, no crea el iframe
  `youtube-nocookie.com` hasta un clic primario con `cookie_social=true`, no
  precarga miniaturas de terceros y desmonta la reproducción si CookieLAD
  revoca el permiso. El fallback standalone y los shells project-owned usan
  CSP acotadas y el asset se distribuye solo al activar `liquidstack/blog`.
- La hoja de ruta Blog conserva como requisitos explícitos los fixtures de las
  cuatro películas Matrix, la semántica de filtros de categorías `any/all`, la
  futura caché condicional del sitemap y los límites de elegibilidad de Google
  Indexing API; Search Console e indexación nunca sustituyen al sitemap ni
  garantizan que una URL sea indexada.
- El runtime de traducción reconoce el atributo de catálogo `ariaLabel` y lo
  aplica como `aria-label` sin reemplazar el contenido interior del elemento;
  permite localizar controles iconográficos conservando su estructura.
- Punto de extensión opcional `public_article_view` para integrar el detalle
  público Blog con un shell project-owned confinado a `App/views`. La vista
  recibe un `BlogPublicArticleViewModel` tipado con SEO, alternates publicados,
  navegación localizada con fallback al índice, contenido saneado, portada,
  plantilla y fechas, sin PDO ni IDs internos. El fallback
  standalone compatible incorpora el CSS neutral y responsive gestionado
  `blog-public.css`; conserva una CSP cerrada con `style-src 'self'`, mientras
  el shell del proyecto es propietario de su CSP y mantiene el resto de
  cabeceras defensivas.
- Comando explícito e idempotente `composer liquidstack:media:init` para
  preparar el storage privado de WebAdmin después de sus migraciones. Valida
  el perfil local o la ruta persistente de producción, rechaza symlinks,
  junctions, raíces peligrosas y la adopción implícita de directorios no vacíos
  sin ownership; crea el marcador `.liquidstack-webadmin-media`, el lock,
  staging y un `.gitignore` interno. Admite confirmación interactiva o `--yes`,
  exige `--yes` en JSON y, en modo normal, no abre DB, procesa imágenes ni
  configura correo. Una vía excepcional
  `--adopt-existing --backup-confirmed --yes` permite marcar un
  storage legacy únicamente tras verificar bajo lock una correspondencia
  bidireccional completa DB↔FS; cualquier mismatch falla sin mutar el layout.
  Los eventos automáticos de Composer continúan sin mutar DB o storage.
- Vista previa privada y no cacheable de la última versión guardada de cada
  variante Blog. Usa `blog.articles.view`, admite borradores incompletos y no
  crea canonical, URL pública, entrada de sitemap, auditoría ni mutaciones.
- Laboratorio HTTP local tipado para WebAdmin y Blog: solo acepta loopback
  cuando `DEV_MODE=1`, `RAIZ`, `Host` y puerto coinciden y `REMOTE_ADDR`
  representa el peer loopback;
  producción conserva HTTPS obligatorio y las cabeceras `Forwarded` no amplían
  confianza. Blog usa `RAIZ` como origen canónico, con el origen WebAdmin
  anterior como alias compatible. CORE distribuye además un router seguro para
  `php -S`, incluso si un contrato SCSS independiente bloquea los recursos.
  Migra únicamente el script `lad` canónico cuando el router gestionado está
  disponible, sin pisar variantes personalizadas, y permite que
  `/blog-sitemap.xml` llegue al front controller. Si `RAIZ` y el alias legacy
  difieren en producción, conserva temporalmente la URL anterior y `doctor`
  avisa en vez de romper el frontend público.
- Perfil de correo `local_capture_smtp` para recorrer en el laboratorio el
  outbox y las acciones de credencial reales con un capturador SMTP loopback.
  Usa `RAIZ` solo bajo `DEV_MODE=1`, no imprime tokens, no admite credenciales,
  TLS, relay ni hosts remotos y queda bloqueado antes de PDO fuera del perfil;
  el transporte productivo conserva autenticación y STARTTLS/SMTPS estrictos.
- Perfil de DB modular dedicado y opt-in `liquidstack`, coexistente con el
  default compatible `shared`. WebAdmin y Blog pueden usar las variables
  `LIQUIDSTACK_DB_HOST`, `LIQUIDSTACK_DB_PORT`, `LIQUIDSTACK_DB_NAME`,
  `LIQUIDSTACK_DB_USER`, `LIQUIDSTACK_DB_PASSWORD` y
  `LIQUIDSTACK_DB_CHARSET=utf8mb4`, con validación cerrada, DSN construido
  internamente y sin fallback a `BBDD_*`. Ambos módulos deben seleccionar el
  mismo perfil; `.env`, configuración y datos siguen siendo project-owned y
  ningún update o cambio de perfil migra contenido automáticamente.
- Infraestructura de módulos internos para WebAdmin y Blog dentro del único
  paquete físico `liquidstack/core`: manifiestos validados, cierre de la
  dependencia Blog → WebAdmin, selección exclusiva desde `require` directo y
  publicación aditiva de ficheros declarados sin ejecutar migraciones.
- Selectores Composer lógicos `liquidstack/webadmin` y `liquidstack/blog`
  mediante `replace: self.version`, con normalización automática a `:*` al
  ejecutar `composer require` sin constraint y fallback documentado para
  ejecuciones sin plugins.
- Capability CLI del plugin con `liquidstack:doctor` (texto o JSON) y
  `liquidstack:migrate` en modos exclusivos `--plan`, `--dry-run` y `--apply`.
  El plan permanece offline, el dry-run consulta la DB en solo lectura y apply
  es la única mutación, con confirmación, hash esperado, lock y doble puerta
  para cambios destructivos. Ningún modo expone secretos, SQL o mensajes PDO.
- Dispatcher neutral de módulos antes del bootstrap y la sesión legacy.
  WebAdmin reserva `/admin` solo cuando su selector está activo, responde en
  fallo cerrado sin crear `PHPSESSID`, conserva GET/POST públicos y detecta
  estáticamente colisiones con rutas project-owned sin ejecutar sus PHP.
- Configuración WebAdmin opcional en `App/config/modules/webadmin.php`, con
  defaults seguros y diagnóstico operativo de configuración, ruta, assets,
  DB modular seleccionada, esquema, clave de seguridad y protección de argumentos en
  trazas. El informe no revela valores y distingue `runtime_ready` de
  `bootstrap_ready`.
- Esquema inicial versionado de identidad, roles, capacidades, tokens,
  sesiones, límites, auditoría, outbox y estado; bootstrap explícito e
  idempotente de `system_superadmin`/`site_admin`; y primer flujo HTTP aislado
  de login, autorización, panel mínimo y logout. Las migraciones y el bootstrap
  nunca se ejecutan durante `composer update`.
- Contrato PDO estricto para MySQL/MariaDB y SQLite, registro de
  migraciones con checksum/scope, postcondiciones auditables de esquema,
  constraints, semillas y datos, precondición versionada de namespace vacío
  antes de cualquier escritura y gate HTTP acotado que evita repetir la
  inspección completa de `INFORMATION_SCHEMA` en cada petición.
- Autenticación WebAdmin con política productiva fija `argon2id-v1`, sesiones
  revocables, CSRF HMAC estable por sesión, autorización revalidada contra DB,
  rate limit, auditoría sin secretos y preflight HTTPS/morfología antes de PDO.
  HTTP y CLI comparten además el cargador y la precedencia del entorno, por lo
  que los secretos de proceso funcionan aunque `variables_order` omita `E` y
  un `.env` inválido bloquea el runtime sin usar una configuración parcial.
- Flujos HTTP no enumerables de activación inicial y recuperación de
  contraseña. El token de correo se vincula a una sesión de acción, responde
  con `303` hacia una URL limpia, exige CSRF y nunca inicia login automático.
  Las cookies autenticada, preautenticada y de acción quedan separadas por
  propósito; la contraseña conserva el contrato UTF-8 de 15–1024 bytes.
- Outbox asíncrono de WebAdmin y transporte SMTP desacoplado, con origen
  público HTTPS explícito, tokens brutos solo en memoria, leases de cinco
  minutos, fencing, cinco intentos y backoff acotado. El nuevo comando
  `liquidstack:webadmin:mail:dispatch` procesa lotes one-shot de 1–100,
  devuelve contadores seguros en texto/JSON y falla con código no cero ante
  retry, fallo terminal o resultado cercado.
- `liquidstack:webadmin:bootstrap --resend-invites` recupera de forma
  confirmada invitaciones iniciales ya enviadas o fallidas: omite entregas
  abiertas y cuentas activadas, revoca enlaces anteriores y reencola sin
  enviar directamente. `doctor` informa `mail_ready`/`mail_blockers` por
  separado de `runtime_ready` y `bootstrap_ready`.
- Gestión privada de editores en WebAdmin: listado paginado por cursor firmado,
  invitación y reenvío mediante outbox, suspensión/reactivación, capacidades
  estrictamente delegables y UI accesible bajo `/admin/users`. Las mutaciones
  revalidan SID, CSRF, versión, lifecycle, roles y permisos dentro de la
  transacción; excluyen self/roles protegidos, preservan asignaciones fuera del
  alcance del actor y auditan sin PII ni secretos. El cursor transporta solo el
  UUID público; los locks de sesión usan parámetros constantes aunque crezca el
  historial de tokens, y los touches idempotentes son compatibles con el
  recuento de filas modificadas de MySQL/MariaDB.
- MVP `Liquid Blog 0001`: esquema versionado MySQL/SQLite, capacidades
  delegables registradas sobre el scope efectivo de WebAdmin, artículos con
  variantes localizadas independientes, borrador/publicación, concurrencia
  optimista, UI privada accesible en `/admin/blog` y auditoría atómica. Las
  rutas públicas DB-backed se resuelven después de las rutas estáticas del
  proyecto y el sitemap dinámico refleja publicar/retirar sin modificar el
  repositorio ni desplegar; detecta de forma acotada el límite de 50.000 URLs.
- Biblioteca privada WebAdmin `0002`: subida validada de JPEG, PNG y WebP,
  variantes responsive AVIF sin metadatos, cuota y rate limit, storage fuera
  de `public`, entrega autenticada y assets administrativos distribuidos por
  el manifiesto modular. `composer install` y `composer update` nunca crean ni
  modifican la DB o el storage.
- Liquid Blog `0003` a `0005`: categorías localizadas y asignables, capacidades
  independientes, documentos JSON canónicos con ocho bloques controlados,
  adopción compatible del contenido legacy, revisiones inmutables y
  restauración transaccional. El editor integra idiomas, categorías,
  publicación y biblioteca Media; la salida pública conserva fallback legacy
  y solo entrega un AVIF si el documento actual publicado lo referencia.
- Gates de funciones y diagnóstico aditivos: una migración futura pendiente no
  inutiliza las fronteras anteriores ya verificadas, mientras que schemas
  parciales o assets modulares ausentes fallan cerrados y se explican en
  `liquidstack:doctor`. Los checksums publicados quedan congelados para impedir
  la reescritura accidental de migraciones ya aplicadas.
- El prefijo neutral ya no puede sombrear silenciosamente rutas legacy con
  claves dinámicas: una clave calculada, concatenada o añadida mediante índice
  bloquea el registro y aparece como `route_file.dynamic_key`. La autorización
  exige además el token secreto de sesión y no confía en DTOs construibles.
- Arnés opt-in `composer test:mysql-integration` para probar en una DB aislada
  colisiones sin mutación, runner real, postcondiciones, idempotencia,
  bootstrap, outbox/ACK, activación, login, reset, revocación de sesión y los
  órdenes concurrentes `user → session`, `user → action → session` y
  `outbox → user`. También prueba una carrera real de invitación duplicada con
  dos actores y exige un único ganador sobre InnoDB, además del gate y la
  limpieza exacta. El corte se ha validado localmente sobre MariaDB 10.4.32;
  MySQL 8 queda incorporado como matriz obligatoria de CI o entorno compatible.
- Skill base `liquidstack-module-operations`, distribuida a los consumidores
  para guiar la activación, diagnóstico, adopción y evolución segura de
  WebAdmin y Blog.
- Resolución de dependencias de desarrollo fijada al mínimo soportado PHP 8.1,
  evitando que un entorno local PHP 8.2 genere un lock de pruebas incompatible
  con el contrato declarado del paquete.
- Showroom segmentado en ocho categorías con índice ligero, menú accesible,
  parciales PHP y chunks JS/SCSS cargados bajo demanda. Las subrutas se
  resuelven solo desde un padre `/showroom` o `/templates` ya registrado y
  nunca reescriben los ficheros de rutas del consumidor. El submenú permanece
  visible bajo la navegación global tanto con ScrollSmoother como con scroll
  táctil nativo.
- Copy del shell y de las categorías integrado en el catálogo `templates`
  ES/EN/EU, incluida la conservación de la subruta al cambiar de idioma sin
  recargar la página, la reescritura de enlaces del índice y la resolución
  SSR del selector de idioma.
- Hooks locales preservados `App/views/showroom/_local.php` y
  `src/js/showroom/local/<categoria>.js` para ampliar el catálogo sin
  personalizar el grupo gestionado por CORE.
- Sincronización segura y aditiva para proyectos consumidores. CORE instala
  ficheros nuevos, actualiza copias intactas reconocidas por su estado o por
  huellas históricas normalizadas y registra el resultado versionable en
  `.liquidstack/core/managed-files.json`. Las personalizaciones desconocidas se
  conservan por grupo de recurso y no se elimina ningún fichero del proyecto.
- Fusión recursiva de catálogos JSON que añade claves y propiedades ausentes
  sin sustituir valores existentes, incluidos valores vacíos intencionales.
  La inserción conserva el formato y los finales de línea del catálogo. Las
  semillas de backend, email, runtime legal, footer y logos se instalan
  únicamente cuando faltan.
- Contrato SCSS v2 con la estructura común de blancos (`color00`), negros y
  grises (`color01`), colores corporativos (`color02`, `color03` y el
  terciario opcional `color04`), sus variantes y filtros `colorNNSVG`.
  Composer añade solo las declaraciones que falten, con `!default` y dentro
  de un bloque acotado, sin reemplazar valores ni variables extra del
  consumidor. Los recursos estándar quedan limitados a `color00..color03`.
  Si el contrato no puede garantizarse, la sincronización gestionada se omite
  antes de modificar recursos. Los antiguos acentos `color04` conservan un
  fallback visible a `color02`; el config v2 los activa como `color03`
  mediante custom properties sobrescribibles.
- Historial de huellas gestionadas y comando
  `php tools/build-managed-file-history.php` para regenerarlo antes de
  publicar una versión. La huella canónica de texto tolera LF/CRLF y
  diferencias exclusivamente al final del fichero (sin salto final o con
  líneas vacías), conservando las huellas anteriores por compatibilidad.
- Compatibilidad con rutas legacy de showroom: cuando una ruta usa el bundle
  `templates` y el contenido `showroom`, se carga `templates` como catálogo
  base y `showroom` como override local.
- Eliminado el BOM UTF-8 de `artHeroScroll01.php`, que podía emitir salida
  invisible antes de las cabeceras HTTP al incluir el controlador.
- Recursos `art33` y `art34`, con raíz `article`, fichas `div`, encabezados
  relativos, cantidad variable de ítems, contenido inyectable y CTA por ficha
  o general.
- Familia `moduleFormContact01/02/03`, con tres presentaciones del mismo
  formulario atómico, envío asíncrono same-origin, IDs accesibles por
  instancia y catálogo completo ES/EN/EU.
- Backend genérico compatible con `POST /form`, plantillas de correo y
  catálogos ES/EN/EU. Composer instala las semillas solo cuando faltan y
  conserva las personalizaciones locales del endpoint, transporte y correo.
- Dieciocho recursos reutilizables promovidos desde el laboratorio: los
  escenarios `hero06` y `hero07`, los módulos `moduleH1Type03`,
  `moduleH1Type04` y `moduleH2Type02`, los artículos `art20` a `art31` y
  `artAccordion02`, con semántica, encabezados relativos, ítems escalables y
  variantes alternas.
- `art32`, variante autónoma de `art02` con cards en caja, iconos filtrados,
  CTA opcional, encabezados relativos y cantidad variable de ítems. El
  showroom incluye ocho cards dummy para comprobar su distribución.
- Familia de CTA ampliada con `moduleButtonType03`, inspirado en una transición
  expansiva, y `moduleButtonType04`, con estados hover, focus y active
  convencionales. `moduleButtonType02` incorpora ahora una imagen de icono
  editable con fallback de sistema.
- Módulo `moduleTable01`, con `caption`, encabezados y celdas editables,
  semántica tabular accesible, entre 1 y 26 filas, entre 1 y 8 columnas y
  desplazamiento horizontal responsive.
- Acordeón accesible `artAccordion02` animado con GSAP, compatible con
  movimiento reducido y protegido frente a interacciones rápidas.
- Recursos `artVideo01` y `artVideo02`, compuestos con `moduleVideo01` para
  alternar YouTube ligero o vídeo local. Incluyen encabezados relativos,
  contenido y CTA inyectables, composición horizontal o vertical, edición
  inline de proveedor, fuentes, poster y pistas VTT, y bloqueo de cualquier
  petición social hasta recibir `cookie_social=true`.
- Edición inline de colecciones para `moduleList01`, selector de marcador,
  edición de fondos responsive o de imagen única y guardado por lotes mediante
  el nuevo stub gestionado `App/app/updateLanguage.php`. El endpoint bloquea
  conjuntamente lectura y escritura y rechaza catálogos JSON corruptos sin
  sobrescribirlos; el instalador avisa antes de sustituir una copia local
  distinta. Los recursos compuestos pueden agrupar campos hermanos mediante
  `data-inline-group`, y la inicialización sustituye el listener anterior
  durante HMR para evitar modales duplicados.
- Once iconos SVG de sistema requeridos por los nuevos recursos, sincronizados
  a `public/assets/img/system` en los stacks consumidores.
- Distribución de vídeo local reutilizable desde `resources/video` hacia
  `public/assets/video`, con dummies MP4/WebM, pistas VTT ES/EN/EU, destino
  configurable y conservación de vídeos propios del proyecto consumidor.
- Recursos `art02little`, `moduleParrafo01` y `moduleList01`, con composición
  variable de uno a tres ítems, variantes de imagen o icono, contenido
  inyectable y jerarquía de encabezados relativa.
- Vista canónica `_showroom.php`, compartida con el acceso histórico
  `_templates.php`, y registro de las nuevas composiciones en los idiomas
  base ES, EN y EU.
- Encabezados de catálogo identificados por el nombre exacto de cada recurso,
  con índices independientes para las composiciones que comparten módulos, de
  modo que `/showroom` y `/templates` puedan recorrerse con la búsqueda del
  navegador sin sustituir el lorem ni las imágenes dummy.
- Assets SVG usados por las variantes del nuevo recurso en
  `resources/img/system`, sincronizados a los proyectos consumidores.
- `src/Core/Composer/Installer.php` sincroniza la guía base para agentes desde `.codex` durante `composer install`/`composer update`: conserva cualquier `.codex/config.toml` local, actualiza las skills base en `.codex/skills`, mantiene intactas las skills locales no gestionadas por CORE y rechaza destinos redirigidos mediante symlinks o junctions.
- Watcher Vite compartido para hidratar idiomas al editar vistas e includes,
  distribuido a `tools/liquidstack/vite`. El instalador migra de forma
  idempotente el bloque legacy conocido y conserva intacta cualquier
  configuración Vite personalizada.
- Suite reproducible con `composer test` para validar la sincronización, los eventos del plugin, la convivencia con skills locales, la retirada de copias gestionadas antiguas y la protección frente a junctions.
- Comando interactivo `composer release` para sugerir la siguiente versión SemVer estable, ejecutar las validaciones y publicar `main` junto con un tag anotado mediante un push atómico. El webhook existente de Packagist recibe la nueva etiqueta sin almacenar tokens adicionales.
- `src/Core/Composer/Installer.php` sincroniza tambien `resources/img` hacia `public/assets/img` durante `composer install`/`composer update`; puedes sobrescribir el destino con `STACK_CORE_RESOURCES_IMG_TARGET` (alias legado: `STACK_LIQUID_CORE_RESOURCES_IMG_TARGET`).
- `src/Core/Composer/Installer.php` ahora fusiona dependencias frontend desde `package.core.json` al `package.json` del proyecto consumidor durante `composer install`/`composer update`, añadiendo solo paquetes faltantes sin sobrescribir versiones existentes.
- `App/tools/build-sitemap.php` ahora crea/actualiza `public/robots.txt` y garantiza que la entrada del sitemap apunte al host de producción definido en las variables de entorno.

- La demostración de `art02` en el showroom usa ocho cards con iconos de
  sistema y copy Matrix suficientemente extenso en ES, EN y EU para comprobar
  alturas, saltos de línea y distribución responsive.

### Corregido
- `composer liquidstack:migrate --plan` usa ahora un diagnóstico realmente
  `catalog-only`: valida solo Composer, selección modular, providers de
  migración y sus metadatos, sin quedar bloqueado por el origen público, SMTP,
  credenciales o cualquier otro requisito operativo ajeno al plan offline.
- `build-sitemap.php` normaliza CRLF sin duplicar líneas vacías en Windows y
  respeta `sitemap => false` para excluir rutas privadas declaradas por cada
  proyecto.
- Las plantillas legacy de recuperación de contraseña dejan de incluir marca,
  enlaces y dominio de un cliente concreto. `navMegamenu01` admite ahora el
  parámetro `offices`; un starter puede pasar un array vacío sin alterar el
  fallback de compatibilidad de los stacks existentes.
- El selector cromático del editor inline ya no interpreta las variables
  `colorNNSVG` como colores CSS editables y elimina el sufijo Sass `!default`
  de las variables añadidas por Composer antes de mostrarlas.
- La traducción de atributos `href` conserva rutas de raíz, anclas, query
  strings, URLs relativas al protocolo y esquemas externos; los enlaces
  relativos ordinarios mantienen su prefijo de idioma. `moduleButtonType04`
  aplica el mismo criterio a sus rutas de raíz.
- Las rutas, el fichero Vite completo, `_global.scss`, los SCSS de página y
  las configuraciones locales quedan fuera de la sincronización gestionada
  por ser propiedad de cada proyecto. `_config.scss` tampoco se sustituye:
  solo recibe las variables ausentes del contrato cromático.
- El instalador conserva el runtime legal y `footerInfo01` cuando un proyecto
  los ha personalizado, evitando que una actualización de CORE sustituya copy
  regulatorio o branding del consumidor.
- `moduleH1Type02` admite `header_level`; `art15` recupera su anchura completa
  y `artVideo01` limita su anchura al 80 % en tablet y al 60 % en escritorio.
- El editor inline prioriza las colecciones editoriales en fase de captura y
  neutraliza listeners antiguos que hayan quedado vivos durante HMR, de modo
  que `Ctrl + doble clic` sobre el texto de un `li` abre siempre el listado
  completo. El selector de icono pasa a ser opcional y el mismo contrato se
  aplica a las listas nativas de `art17`, `art18`, `artPricingGlass01`,
  `sectionParallax01`, `artHeroScroll01` y `artZipper`, sin interceptar las
  imágenes editables ni las listas estructurales de navegación.
- La sincronización de imágenes instala los logos genéricos que falten, pero
  conserva los logos homónimos existentes en cada consumidor para no sustituir
  su branding durante `composer install` o `composer update`.
- La hidratación de idiomas es ahora aditiva por defecto, conserva claves,
  tipos y propiedades existentes —también las vacías— y reserva la poda para
  `--prune-unused`. El detector reconoce llamadas anidadas y los ejes
  `list_items`, `subitems`, `benefits`, `items_row1` e `items_row2`, evitando
  pérdidas de copy en recursos con listas o colecciones variables. Además,
  valida los JSON antes de escribir, muestra `Creado`, `Actualizado` o
  `Sin cambios` por catálogo y resuelve el destino desde la vista y las rutas
  reales del consumidor.
- `art15` mejora la legibilidad responsive del texto destacado mediante un
  interlineado fluido.
- `art16`, `hero00`, `hero06` y `hero07` exponen correctamente sus imágenes al
  editor inline sin alterar su estructura semántica ni su composición;
  `art16` y `hero00` preservan URLs absolutas y escapan sus atributos y estilos.
  El encabezado de `art16` admite además `header_level` y conserva sus estilos
  entre H1 y H6.
- `art30` conserva `div` como raíz de cada card, sitúa el enlace dentro y
  mantiene accesible el texto de las cards no interactivas; también desaparecen
  correctamente sus beneficios vacíos y el medio vacío de `artAccordion02`.
  Su galería queda acotada a cuatro fichas y su banner a seis beneficios
  hidratados; fotos, fichas, iconos y el banner completo son editables inline.
  Los beneficios se alinean por su borde superior aunque su copy tenga alturas
  diferentes.
- `art28` hidrata sus variantes responsive con las claves relacionadas
  `_img_srcset01` y `_img_srcset02`, de modo que el editor inline pueda
  modificar la imagen y su `srcset` sin mantener un dummy distinto en pantalla.
- El entrypoint del showroom importa GSAP antes de usar `delayedCall`, evitando
  un error al redimensionar y manteniendo la actualización de fondos responsive.
- `art26` ya no reserva una celda de grid para una CTA ausente y `art31`
  aplica su layout de encabezado también cuando se escala a H1.
- Las skills base dejan de depender de guías `AGENTS_*.md` legacy y absorben
  las reglas comunes de desarrollo y SEO, permitiendo que cada consumidor
  mantenga su contexto privado en skills locales no gestionadas por CORE.
- `art02little` expone el número de tarjetas como modificador de clase y usa
  tres columnas en escritorio cuando recibe tres ítems, sin alterar las
  proporciones existentes de las composiciones de uno o dos.
- `composer release` distingue una rama simplemente atrasada de un historial
  local y remoto divergente, evitando recomendar `git pull --ff-only` cuando
  ese comando no puede resolver el estado.
- `art02` usa `gap` en ambos ejes y reduce de cuatro a tres líneas la
  altura reservada para sus encabezados de tarjeta, corrigiendo la falta de
  separación vertical y el exceso de espacio.
- `art32` calcula sus cuatro columnas descontando los gaps y evita el desborde
  horizontal que producía el `min-width` heredado de `art02` en portátiles. Su
  filtro de icono usa una custom property con fallback del contrato SCSS v2.
- `art10` resuelve siempre su clase, `art05` normaliza las rutas de imagen y
  `hero02` ya no deja un placeholder de edición sin resolver. `hero04` genera
  su textura de dithering en memoria y deja de solicitar el asset inexistente
  `LDR_LLL1_0.png`. El catálogo EN elimina además tres claves duplicadas.
- El editor inline retira durante HMR los listeners anteriores de doble clic,
  `Ctrl` + clic sobre enlaces y cambio de idioma, evitando manejadores
  duplicados.
- El idioma EN recupera todas las claves de referencia de los recursos
  interactivos registrados en el showroom, sin eliminar las entradas
  adicionales propias de CORE.
- `composer release` gestiona sus preguntas mediante la entrada interactiva
  nativa de Composer, evitando que PowerShell pierda `STDIN` en procesos PHP hijos.
- Se fijan finales de línea LF para los ficheros de texto y se evitan los avisos
  de conversión LF/CRLF al preparar commits desde Windows.
- `src/Core/Application.php` vuelve a adjuntar los assets compilados cuando una ruta define `resources` aunque no tenga fichero de contenidos asociado y mejora la lectura del flag `DEV_MODE`.
- `src/Core/Support/Paths.php` permite sobreescribir la ruta pública mediante variables de entorno y amplía las heurísticas para localizar automáticamente docroots habituales (`public_html`, `www`, `web`, `htdocs`, `httpdocs`) cuando el proyecto no usa la carpeta `public`, además de detectar el `DOCUMENT_ROOT` proporcionado por el servidor como origen principal de los assets.

### Instrucciones de actualización
- Detén temporalmente el watcher de Vite antes de actualizar para evitar que
  regenere idiomas mientras Composer sincroniza el showroom y sus catálogos.
- Ejecuta `composer update liquidstack/core` para recibir los nuevos recursos,
  el showroom, la configuración y las skills base. Las skills locales deben
  usar nombres de carpeta distintos a los gestionados por CORE.
- Si el proyecto usa el `vite.config.js` legacy estándar, Composer activará el
  watcher compartido automáticamente. En configuraciones Vite personalizadas,
  añade el import indicado por el instalador y
  `createUpdateLanguagesPlugin(env)` dentro de `plugins`.
- Si el proyecto expone `/showroom`, configura esa ruta con
  `resources => templates` y `content => templates`; CORE no sobrescribe los
  ficheros de rutas propios de cada consumidor.
- Las personalizaciones desconocidas de `App/app/updateLanguage.php` y
  `_inlineEditor.js` se conservan juntas. Revisa el aviso de Composer y migra
  ese grupo manualmente si quieres adoptar el contrato nuevo. Conserva además
  la ruta POST `/languages/update` y la inicialización de `_inlineEditor.js` en
  el `_global.js` local.
- Vuelve a ejecutar `php App/tools/build-sitemap.php` tras definir la variable de entorno `RAIZ` (o su alias de host de producción) para regenerar el sitemap y sincronizar el `robots.txt` del proyecto.

## [1.0.0] - 2024-04-07
### Añadido
- Punto de partida para versionado semántico del núcleo y publicación de notas de versión en el README.
- Guía de actualización para clientes que consumen el paquete vía Composer.
- Registro de pruebas mínimas (helpers, controladores y smoke test de `public/index.php`).

### Instrucciones de actualización
- Actualiza la dependencia en el proyecto cliente a `^1.0` y ejecuta `composer update liquidstack/core`.
- Revisa las notas de la sección "Avisos por release" del README antes de desplegar una nueva versión.
- Ejecuta la batería de validaciones documentada en el README del proyecto cliente tras actualizar.
