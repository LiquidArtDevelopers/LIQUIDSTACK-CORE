# Calendar de WebAdmin

Calendar se instala siempre con WebAdmin. No existe un selector
`liquidstack/calendar` y no requiere Blog o Commerce. Las rutas privadas,
capacidades, navegación, Media y migraciones pertenecen a `webadmin`.
La publicación del calendario en una web sí es opcional.

## Instalación y actualización

Usar los comandos nativos de módulos para planificar y aplicar la migración
aditiva `0006_webadmin_calendar`, con copia conjunta de DB y Media antes de
actualizar. Una migración Calendar pendiente no bloquea el acceso base a Admin.
No modificar checksums históricos ni crear tablas o contenido mediante SQL
manual. El runtime comparte PDO, prefijo y configuración de WebAdmin.

La administración aparece bajo el prefijo efectivo del panel: por ejemplo,
`/admin/calendar`. Requiere `webadmin.calendar.view`; crear y editar exige
`.manage`, y publicar o modificar contenido publicado exige `.publish`.
Se conservan sesión, transporte, CSRF, auditoría y versiones nativos.

La UI administrativa sigue el idioma del shell existente. El título, slug y
descripción del evento admiten los locales configurados; una variante vacía
no crea una traducción. La descripción es un textarea con párrafos escapados.
Guardar una proyección de texto sin modificarla conserva el HTML seguro
original, incluidos enlaces y listas.

## Trabajo editorial

Con JavaScript, «Todo el día» pide dos fechas civiles. El último día se incluye en el evento. Al enviarlo, el navegador calcula la medianoche siguiente como límite exclusivo y respeta los cambios de hora. Sin JavaScript se introducen ambas medianoches. Para un evento puntual se admite que el inicio y el fin coincidan. «No se conoce el final» omite la hora de cierre en eventos con hora.

Para cambiar una única cita de una serie, indicar la fecha original y elegir cancelar o mover. Para deshacerlo, abrir «Editar excepción» en la fila existente y seleccionar «Restaurar la fecha original». El resumen identifica la fecha de destino o la restauración. Si hay cambios en otra pestaña, revisar la última versión antes de volver a guardar.

La prueba opcional `node tests/WebAdmin/Calendar/browser/editor.cjs` usa PHP con el autoload del paquete, `playwright-core` accesible desde Node y Chromium. Se pueden indicar las rutas en `PHP_BINARY` y `CHROME_BIN`. Genera el editor en memoria y simula las respuestas de guardado sin escribir en la base de datos.

Crear o recuperar categorías, organizadores y lugares desde sus selectores.
Los diálogos permiten añadirlos sin abandonar el borrador. La foto se elige
en Media: su miniatura usa una variante realmente disponible, sin suponer un
ancho. Las referencias siguen protegidas cuando se archiva un evento.

Fechas guardadas en UTC y zona IANA explícita. El default genérico es UTC;
cada proyecto debe declarar su zona. El final es exclusivo: un día completo
termina a las 00:00 del siguiente. Las series conservan la hora local durante
los cambios de hora. Una hora inicial inexistente se rechaza; una repetición
inexistente se omite. Las fechas ambiguas eligen el primer instante y las
fechas mensuales o anuales imposibles no se desplazan a otro mes.

Las recurrencias admiten frecuencia diaria, semanal, mensual o anual,
intervalo, días semanales y límite por fecha o número. Cancelar, mover o
restaurar una ocurrencia utiliza su clave local original y su propia versión;
el resto de la serie se conserva. Archivar es reversible. Las direcciones
publicadas permanecen estables, también después del archivo.

## Exposición pública

La configuración del consumidor está en `App/config/modules/calendar.php`.
`public_enabled` vale `false` por defecto. Declarar `timezone`, `public_paths`
por locale, `media_path` y, si procede, wrappers en `views`. Las rutas de cada
idioma son explícitas; no se inventan equivalentes ni traducciones.

Los recursos distribuidos son `heroCalendar01`, `sectionCalendar01`,
`moduleCalendarGrid01`, `sectionCalendarSlider01` y `sectionCalendarEvent01`.
Los hooks gestionados preparan sus datos; las vistas no consultan PDO ni
emiten cabeceras. Branding, contenido, contacto y configuración de rutas
pertenecen al consumidor.

Índice y ficha conservan SSR y enlaces GET. La mejora reactiva del índice
mantiene URL e historial. El head debe soportar el contrato SSR reactivo de
idiomas. Un slider vacío conserva un placeholder `hidden` sin geometría para
permitir su reconciliación; una tarjeta es estática y varias admiten GSAP,
teclado y movimiento reducido. El grid mantiene scroll horizontal local.

La consulta pública está acotada a 378 días y 2.000 ocurrencias; el exceso
falla de forma explícita. Las fotos públicas requieren una referencia
publicada, variante AVIF disponible e integridad nativa de Media. HEAD no
ejecuta wrappers ni abre sesiones de formularios. Los orígenes externos de CSP
se declaran en la configuración pública, sin desactivar la política.

Antes de producción, acordar la indexación y la inclusión de eventos en el
sitemap por los puertos nativos, además de la captura editorial del histórico.
La gestión de aforo, inscripciones, pagos y comunicaciones corresponde al proyecto.

## Prefijos de WebAdmin en MySQL y MariaDB

Se admiten hasta 47 caracteres, incluido el guion bajo final. El nombre de la
tabla más larga, `role_capabilities`, ocupa los 17 restantes. MariaDB 10.4
rechaza una clave foránea autogenerada incluso cuando el nombre de la tabla
más `_ibfk_1` suma exactamente 64 caracteres.

Al resolver los identificadores de cada instalación, `MySqlConstraintNames`
asigna símbolos explícitos con el mismo prefijo cuando el nombre automático
alcanzaría el límite. Afecta a determinadas tablas de Calendar en 0006 desde
41 caracteres y a `forms_revs` en 0007 con 47. En 0005 acorta tres nombres
de restricciones de Media únicamente cuando superarían 64 caracteres.
Los nombres de las tablas, las expresiones, las relaciones y los checksums
originales se conservan. Una instalación ya migrada mantiene sus nombres.
No se requiere modificar el registro de migraciones ni repetir altas.

`CalendarPrefixContractTest` comprueba los límites de 40 a 47 caracteres y
los checksums históricos. Con una base desechable vacía y la configuración
de integración MySQL, `CalendarPrefixMySqlIntegrationTest` aplica WebAdmin
completo, comprueba los 18 símbolos del calendario y repite el proceso para
verificar que no queda trabajo pendiente. La tabla temporal SQLite de 0003
tiene un límite independiente.
