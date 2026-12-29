# Calendar de WebAdmin

Consulta [Calendarios y documentos por página](webadmin-display.md) para ajustar la visibilidad y los filtros desde WebAdmin. En el modo general de Documentos, los archivos anteriores conservan sus permisos en **Área privada** y **Web pública**. Las instrucciones sobre cursos solo afectan a instalaciones anteriores con esa modalidad activa.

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

## Una agenda y varias vistas

Gestiona eventos, categorías, lugares y organizadores una sola vez. La agenda general consulta todas las categorías por defecto. Para una sección, registra su clave en `App/config/calendar-collections.php` con las rutas, los catálogos y las claves de texto de la página. El campo `category_slugs` admite entre 1 y 32 identificadores únicos. Por ejemplo, `['natacion']` o `['natacion', 'waterpolo']`. Basta con que el evento pertenezca a una de las categorías. Si falta una de ellas, revisa la configuración antes de publicar la sección.

Con el arranque de colecciones cargado y la petición disponible, la vista selecciona la colección por su clave. El filtro se aplica en el servidor antes de renderizar la cuadrícula, la navegación y los próximos eventos. La variable `$request` es la petición de la ruta.

```php
require_once __DIR__ . '/../app/_moduleCalendarPublicCollections.php';
$page = $calendarPublicCollectionRuntime?->collection('natacion', $lang, $request->queryParams());
if ($page && ($page->data['visible'] ?? true)) {
    $data = $page->data;
    $i = (int) $data['collection']['instance'];
    $grid = controller('moduleCalendarGrid01', $i, ['calendar' => $data]);
    echo controller('sectionCalendar01', $i, ['calendar' => $data, '{grid}' => $grid]);
}
```

Mantén el CSS, el JS y las etiquetas de color de la plantilla de calendario del consumidor. Cada cambio de mes conserva el filtro de la sección. El parámetro de la URL solo puede reducir la selección. Los periodos de jornadas se gestionan por separado.

### Visibilidad y categorías por ubicación

En `App/config/webadmin-resources.php` registra cada ubicación en la lista
`calendar`. Usa su ruta pública en el idioma correspondiente y el identificador
`agenda` tanto para la agenda general como para cada colección. Para una
colección usa la ruta de la página anfitriona de `calendar-collections.php`.
El servidor aplica el mismo ajuste al carrusel, las categorías y los cambios
de mes, aunque la petición llegue a otro endpoint.

```php
return ['calendar' => [
    ['path' => '/agenda/', 'id' => 'agenda', 'label' => 'Agenda', 'visible' => true, 'categories' => []],
    ['path' => '/natacion/', 'id' => 'agenda', 'label' => 'Natación', 'visible' => true, 'categories' => ['natacion']],
    ['path' => '/', 'id' => 'home', 'label' => 'Portada', 'visible' => true, 'categories' => ['natacion', 'waterpolo']],
]];
```

Con `categories => []` se conservan todas las categorías admitidas en esa
vista. Puedes elegir hasta 32 slugs canónicos. Solo se incluyen los que
pertenecen al ámbito original. Si ninguno coincide se oculta el bloque.
Con `visible => false` también desaparece el carrusel asociado. Las fichas
públicas de los eventos y su sitemap mantienen su estado de publicación.
Para retirar un evento de la web modifica su estado en el calendario.

Para un carrusel independiente pasa explícitamente la ruta y el identificador
registrados en el proyecto. El servidor distingue las ubicaciones aunque
compartan idioma. Evita leer estos dos valores de la petición del visitante.

```php
$items = $calendarPublicCollections?->upcomingFor('/', 'home', $lang, 4);
if ($items !== null) {
    echo controller('sectionCalendarSlider01', 7, ['items_data' => $items, 'labels' => $labels]);
}
```

## Trabajo editorial

Con JavaScript, «Todo el día» pide dos fechas civiles. El último día se incluye en el evento. Al enviarlo, el navegador calcula la medianoche siguiente como límite exclusivo y respeta los cambios de hora. Sin JavaScript se introducen ambas medianoches. Para un evento puntual se admite que el inicio y el fin coincidan. «No se conoce el final» omite la hora de cierre en eventos con hora.

Para cambiar una única cita de una serie, indicar la fecha original y elegir cancelar o mover. Para deshacerlo, abrir «Editar excepción» en la fila existente y seleccionar «Restaurar la fecha original». El resumen identifica la fecha de destino o la restauración. Si hay cambios en otra pestaña, revisar la última versión antes de volver a guardar.

La prueba opcional `node tests/WebAdmin/Calendar/browser/editor.cjs` usa PHP con el autoload del paquete, `playwright-core` accesible desde Node y Chromium. Se pueden indicar las rutas en `PHP_BINARY` y `CHROME_BIN`. Genera el editor en memoria y simula las respuestas de guardado sin escribir en la base de datos.

Crear o recuperar categorías, organizadores y lugares desde sus selectores.
Los diálogos permiten añadirlos sin abandonar el borrador. La foto se elige
en Media: su miniatura usa una variante realmente disponible, sin suponer un
ancho. Las referencias siguen protegidas cuando se archiva un evento.
El listado usa como alternativa el logotipo configurado para el panel. El
detalle público usa `heroCalendar01` con `fallback => 'arc'` para dibujar un
semicírculo cuando falta una foto. El gráfico es decorativo y no se guarda
como medio del evento. Revisa las plantillas personalizadas tras sincronizar.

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

## Jornadas por calendario

En **Calendario → Jornadas**, abre la agenda general o una de las colecciones
de `App/config/calendar-collections.php`. Cada una conserva sus tipos y sus
fechas. Una misma fecha puede tener horarios distintos en dos secciones.
Filtrar eventos por categoría mantiene las jornadas de la agenda abierta.
Las secciones comparten los permisos de Calendar del sitio. El selector
distingue calendarios, no otorga permisos específicos por sección.

1. Pulsa **Añadir tipo**. Indica un nombre en al menos un idioma y elige
   color y símbolo. Puedes añadir una nota por idioma y hasta ocho franjas
   horarias ordenadas que no se solapen. Al editar el tipo cambian todas
   las fechas que lo usan.
2. Elige **Mes**, **2 meses**, **Año** o **2 años**. Pulsa una fecha o
   arrastra en cualquier sentido para seleccionar un intervalo. Al soltar,
   la selección queda marcada. Si todos los días comparten una jornada se
   resalta su botón. Con **Marcar intervalo**, pulsa el primer día, cambia
   de mes o año si hace falta y pulsa el último. En una pantalla táctil,
   activa también esta opción para arrastrar en vertical. Con teclado
   puedes extender la selección mediante Mayús y las flechas.
3. Pulsa un tipo de jornada para asignarlo o **Quitar jornada** para borrar
   la marca. Ambos extremos están incluidos. **Solo lunes a viernes** filtra
   las selecciones de varios días. **Añadir fechas** conserva la entrada
   manual y permite elegir otros días de la semana.
4. Comprueba los tramos en **Fechas**. Cada asignación reemplaza los días
   seleccionados, conserva el resto y agrupa los tramos compatibles en orden
   cronológico. Pulsa una fecha para localizarla en el calendario. Los
   controles **Deshacer** y **Rehacer** afectan al borrador y conservan
   hasta 50 cambios. Retira o reasigna las fechas de un tipo antes de borrarlo.
5. Pulsa **Guardar jornadas** para publicar el plan de esa agenda. Si otra
   persona lo ha cambiado, la pantalla permite abrir la versión guardada en
   otra pestaña sin perder el borrador.

Al abrir planes o plantillas anteriores se respeta el resultado de la última
regla coincidente por día. La tabla se construye a partir de ese resultado.
Abrir el editor o seleccionar fechas deja intacta la versión publicada.
Si una asignación supera los 512 tramos, se avisa y se conserva el borrador.

El selector de idioma cambia las etiquetas de la cuadrícula y las jornadas.
Cada tipo admite hasta veinte traducciones. Los controles del panel se
ofrecen en euskera y castellano. El símbolo usa el color elegido. El fondo
mezcla ese color con blanco al 10 % en las casillas y al 17 % en la leyenda.
La vista de lectura permite navegar por los periodos sin editar el plan.

La lectura requiere `webadmin.calendar.view`. Guardar exige también
`webadmin.calendar.manage` y `webadmin.calendar.publish`. El servidor valida
sesión, origen, CSRF, colección, idiomas y revisión. El plan completo y el
registro de auditoría se guardan en la misma transacción. Las fechas son
civiles, sin conversión a UTC. Cada plan admite 48 tipos y 512 reglas, con
un máximo de 256 KiB en JSON. Las jornadas no crean ocurrencias, resultados
del carrusel, fichas ni entradas en el sitemap.

### Actualización y plantillas iniciales

Tras actualizar CORE por Composer, revisar `composer liquidstack:doctor`,
`composer liquidstack:migrate --plan` y `composer liquidstack:migrate --dry-run`.
Con la copia de seguridad comprobada, aplicar las migraciones aprobadas con
el flujo de módulos y repetir el diagnóstico. `0009_webadmin_calendar_days`
añade la tabla `calendar_days` con el prefijo de WebAdmin. La pestaña solo
se ofrece con la migración disponible y las colecciones válidas. Las agendas
sin plan conservan su funcionamiento anterior.

Para partir de datos existentes se puede dejar una plantilla del proyecto en
`App/config/calendar-days/agenda.json` o en
`App/config/calendar-days/collection-<clave>.json`. El campo `scope` debe
coincidir con la clave registrada y vale `""` en la agenda general.
La plantilla solo se ofrece al equipo con permiso de publicación cuando
todavía no hay fila guardada. No modifica la base al abrir la pantalla. Tras
el primer guardado se puede retirar el archivo. Incluso un plan que se haya
vaciado expresamente prevalece sobre la plantilla.

```json
{
  "scope": "",
  "lock_version": 0,
  "types": [{
    "id": "morning",
    "labels": {"es": "Mañana", "eu": "Goiza"},
    "color": "#246A93",
    "symbol": "triangle",
    "hours": [["09:00", "13:00"]],
    "notes": {"es": "Entrada principal", "eu": "Sarrera nagusia"}
  }],
  "ranges": [
    {"start": "2027-06-01", "end": "2027-06-30", "weekdays": [1,2,3,4,5], "type": "morning"},
    {"start": "2027-06-15", "end": "2027-06-15", "weekdays": [2], "type": ""}
  ]
}
```

Los días siguen ISO 8601, de lunes (1) a domingo (7). Usar solo los idiomas
configurados en el proyecto. El identificador de tipo empieza por una letra
minúscula ASCII y admite letras minúsculas, dígitos y guiones, hasta 64
caracteres. Los símbolos admitidos son `circle`, `triangle`, `diamond`, `star`,
`cross`, `bridge`, `bar` y `bow`.

### Vistas personalizadas

Sincronizar el grupo gestionado `resource-moduleCalendarGrid01` y recompilar
JS y SCSS. El controlador genera una leyenda con los tipos visibles y enlaza
cada marca con su descripción. Los estilos de jornadas y categorías viajan
juntos en `CalendarPublicPage::categoryCss()`, con el nonce y el propietario de
la colección existentes. Si la cabecera filtra la cadena, validar con
`CalendarPublicPage::isCategoryCss($css)`. En JS usar `isCalendarCategoryCss`
del recurso al navegar. Mantener el selector de colección de cada instancia.

Un proyecto con un decorador anterior debe omitirlo cuando exista
`$calendarData['day_plan']`, incluso si está vacío. El mapa solo contiene las
fechas visibles. La clave falta si aún no hay plan ni migración disponible.
Una lectura fallida muestra los eventos sin marcas. Si la vista estrecha usa
`display: contents` en las celdas, el elemento que presenta el número puede
usar `var(--calendar-day-surface)` dentro de `td[data-calendar-day-kind]`.
Comprobar el color del día actual, los enlaces de eventos y la navegación
entre periodos, en cada idioma y colección.

Para las pruebas del editor, `node tests/WebAdmin/Calendar/browser/days.cjs`
emplea el shell y los recursos del paquete, un navegador real y respuestas
HTTP simuladas. El conjunto PHP de Calendar prueba el guardado con sesión,
permisos, conflictos y persistencia.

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
