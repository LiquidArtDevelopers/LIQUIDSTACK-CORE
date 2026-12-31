# Documentos en WebAdmin

Consulta [Calendarios y documentos por página](webadmin-display.md) para ajustar la visibilidad y los filtros desde WebAdmin. En el modo general de Documentos, los archivos anteriores conservan sus permisos en **Área privada** y **Web pública**. Las instrucciones sobre cursos solo afectan a instalaciones anteriores con esa modalidad activa.

**Documentos** y **Calendario** tienen entradas independientes en el menú. El panel de documentos conserva la ruta `/admin/school-documents` y respeta el prefijo de WebAdmin configurado en el sitio.

## Publicar un documento

Elige primero quién podrá leer el PDF y después dónde aparecerá. Ambas bibliotecas admiten documentos fijos y por fecha.

| Sección del panel | Quién puede abrir y descargar el PDF | Dónde aparece |
| --- | --- | --- |
| **Web pública → Biblioteca pública** | Cualquier persona, incluso sin sesión | En las vistas que cargan la biblioteca pública |
| **Área privada** | Las cuentas autorizadas, con la opción de limitar el acceso por categorías | En las vistas privadas que cargan la biblioteca de esa cuenta |

1. Entra en **Área privada** o **Web pública** y pulsa **Subir documento**. Cada biblioteca reúne los PDF de todos los años en una lista de diez por página.
2. Escribe el título en euskera, castellano o ambos. Si solo completas un idioma, las dos vistas mostrarán el título disponible.
3. En **Ubicación**, elige **Fijo** para los documentos de consulta o **Por fecha** para el archivo. En **Web pública** aparece marcado **Fijo** al crear un documento. La fecha es opcional en los fijos. En el archivo determina el año, el mes y el orden del PDF. La publicación es inmediata, incluso con una fecha futura.
4. Selecciona el PDF. En el área privada, revisa **¿Quién puede verlo?** y pulsa **Compartir en el área privada**. En la biblioteca pública, revisa los permisos de difusión y pulsa **Publicar PDF**.

**Editar** permite cambiar el título, la ubicación y la fecha conservando el PDF y sus destinatarios. **Sustituir PDF** también conserva los destinatarios. Para modificarlos usa **Acceso**. Cada cambio genera nuevos enlaces e invalida los anteriores. **Retirar** desactiva los enlaces de la biblioteca. Las copias ya descargadas quedan en poder de quienes las guardaron.

Los documentos anteriores sin ubicación aparecen en el archivo con la fecha de guardado de su ficha en horario de Madrid. Puedes corregirla en **Editar**. Cambiar entre **Fijo** y **Por fecha** mantiene el documento en su biblioteca. Para publicar un PDF en abierto hay que subirlo expresamente en **Web pública**.

## Activar las bibliotecas en un proyecto

Con WebAdmin activo, configura `App/config/modules/documents.php`. Esta configuración habilita las dos colecciones y exige a las cuentas privadas el permiso `documents.read` y el rol `socio`.

```php
<?php
return [
    'enabled' => true,
    'public_library' => true,
    'private' => ['permission' => 'documents.read', 'role' => 'socio', 'audiences' => true],
];
```

- **Solo privada**. Omite `public_library`. Activa Accounts, usa el permiso declarado en `App/config/accounts-access.php` e integra el [localizador de archivos](#localizador-de-accounts). Omite `role` si basta con el permiso. Mantén `audiences` activo para una biblioteca privada genérica sin niveles.
- **Solo pública**. Omite `private`. La colección pública funciona sin Accounts y requiere `public_library` a `true`. Al desactivarla deja de responder también la ruta de descarga.
- **Proyecto con calendario escolar**. Usa un único fichero de configuración. `documents.php` tiene prioridad sobre `school-documents.php` y deja `kinds` vacío por defecto. Un proyecto que ya usa `school-documents.php` puede añadir `public_library` en ese mismo fichero.

Configurar una biblioteca habilita el panel y sus rutas. Cada vista del sitio debe incorporar el recurso para presentar sus PDF. El módulo conserva los identificadores existentes y las rutas de descarga de Accounts.

En las altas de biblioteca, el servidor asigna el año civil de gestión en la zona Europe/Madrid y guarda `type=document` y `level=general`. La fecha del archivo es independiente de este identificador. Los documentos antiguos de niveles habilitados siguen en la lista. Editarlos conserva su año interno, su nivel y los permisos vigentes.

Si el sitio ofrece también documentos por curso, el panel los reúne en **Calendario y horarios** (`view=school`). Esta pestaña se activa con tipos escolares públicos en `kinds` o niveles privados en `private.levels` con `private.audiences`. Los proyectos que solo usan las funciones anteriores conservan la gestión por curso en sus secciones originales. Activar la biblioteca pública por sí sola mantiene el formulario privado anterior si este ya gestionaba documentos por nivel sin `audiences`.

### Cuentas y categorías

**Todas las cuentas con acceso** incluye a quienes cumplan los requisitos vigentes del portal. **Por categorías** incluye a las cuentas activas que pertenecen en el momento de compartir a cualquiera de las categorías elegidas en **Usuarios web y accesos**. Se exige al menos una cuenta elegible por categoría. Hay un máximo de 32 categorías y 20 000 asignaciones por publicación. Los PDF que ya tenían acceso común conservan ese alcance hasta cambiarlo explícitamente.

El servidor comprueba el permiso, el rol opcional y la pertenencia al listar, abrir y descargar. Al salir de una categoría se pierde esa vía de acceso. Para incorporar nuevas altas o reincorporaciones, vuelve a guardar la selección en **Acceso**.

En una instalación con `private.audiences`, la gestión de PDF privados exige además `webadmin.users.capabilities.manage`. Antes de volver a una versión del servidor sin esta comprobación de categorías, desactiva la biblioteca privada y retira los PDF restringidos del almacén de esa versión.

### Localizador de Accounts

Para servir los PDF privados, crea `App/app/accounts-files.php` en el consumidor.

```php
<?php
use App\Core\WebAdmin\SchoolDocuments\FamilySchoolDocuments;

return new FamilySchoolDocuments(dirname(__DIR__, 2));
```

Si el proyecto ya dispone de un `AccountsFileLocator`, conserva su lógica y delega únicamente los identificadores de esta colección con prefijo `school-` en `FamilySchoolDocuments::locate()`. No conviertas los identificadores recibidos desde el cliente en rutas de disco.

En un club con catálogo propio, la normativa corresponde a **Fijo** y las actas fechadas a **Por fecha**. Mantén el catálogo, sus enlaces y el control de socios vigente para los documentos ya publicados. Activar la biblioteca de WebAdmin no importa el histórico ni asigna roles. Comprueba los códigos de permiso y rol del club antes de integrar los documentos nuevos.

## Mostrar la biblioteca en la web

`DocumentLibrary::render()` presenta los documentos que le entrega el servidor mediante `sectionDocumentLibrary01`. Elige el origen en cada vista y asigna un identificador distinto a cada instancia. Solo se muestran las columnas que contienen documentos. Si la biblioteca está vacía, el recurso devuelve una cadena vacía. El recurso admite `es` y `eu`.

En una vista pública de `App/views`, con `$lang` establecido por la web, carga únicamente publicaciones públicas.

```php
use App\Core\WebAdmin\Documents\DocumentLibrary;
use App\Core\WebAdmin\SchoolDocuments\PublishedSchoolDocuments;

$root = dirname(__DIR__, 2);
$files = PublishedSchoolDocuments::library($root);
echo DocumentLibrary::render($files, $lang, 'documentos-publicos');
```

En una vista protegida de Accounts, usa una respuesta privada sin caché y el `AccountPrincipal` de la sesión vigente. La selección de documentos se hace en servidor antes de generar el HTML.

```php
use App\Core\WebAdmin\Documents\DocumentLibrary;
use App\Core\WebAdmin\SchoolDocuments\FamilySchoolDocuments;

$root = dirname(__DIR__, 2);
$files = FamilySchoolDocuments::all($root, $principal);
echo DocumentLibrary::render($files, $lang, 'documentos-privados');
```

### Elegir una presentación por ubicación

La vista puede mostrar las dos columnas con una sola llamada a `render()` o elegir una presentación diferente para cada conjunto. `DocumentLibrary::split()` recibe los PDF que el proveedor ya ha autorizado para esa vista. Conserva los enlaces y omite los horarios. Las dos listas se pueden entregar a recursos distintos, colocar en zonas diferentes de la página o utilizar por separado.

```php
$parts = DocumentLibrary::split($files);
echo DocumentLibrary::render($parts['fixed'], $lang, 'consulta');
echo DocumentLibrary::render($parts['dated'], $lang, 'archivo');
```

Cuando solo hay fijos, la página muestra la lista de consulta sin pestañas. Cada nuevo fijo se añade al final y conserva su posición tras cambiar el título o reemplazar el PDF. Las fichas anteriores sin fecha de alta conservan como referencia su última fecha de guardado disponible. La lista por fecha va de más reciente a más antigua. Para mostrar solo fijos en una sección usa la primera llamada y deja la segunda donde corresponda el archivo. Ni la ubicación ni el recurso de presentación conceden acceso.

Cada entrada incluye `year`, `level`, `type`, `title`, `bytes`, `open` y `download`. Los documentos generales tienen también `placement` (`fixed` o `dated`) y `date` en formato `AAAA-MM-DD` o vacío en fijos sin fecha. El recurso presenta solo el tipo `document`. Los horarios privados de tipo `timetable` se muestran aparte por curso y nivel.

La colección pública utiliza `/_liquidstack/school-documents/library/{year}/{id}/{version}/open.pdf` o `download.pdf`. La privada usa la ruta de Accounts configurada, habitualmente `/_liquidstack/accounts/file?id=…`. Accounts valida cada petición de apertura y descarga. Conserva los enlaces que devuelve cada proveedor.

### Estilos, pestañas y paginación

Tras sincronizar los recursos con Composer, incluye el estilo en la hoja de entrada de `src/scss`.

```scss
@use 'resources/sectionDocumentLibrary01';
```

En el punto de entrada de `src/js`, inicializa el recurso cuando el HTML esté disponible. La función devuelta desmonta todas las instancias de ese ámbito.

```js
import initDocumentLibrary from './resources/_sectionDocumentLibrary01.js';

export function initDocuments() {
    return initDocumentLibrary(document);
}
```

Llama a `initDocuments()` al montar la vista y ejecuta la función devuelta antes de reemplazarla o cambiar de idioma. Vuelve a inicializar tras insertar el nuevo HTML. Sin JavaScript se puede acceder a todos los años mediante desplegables nativos.

En contenedores de al menos 48 rem, los fijos aparecen a la izquierda y el archivo a la derecha. En espacios más estrechos las secciones se apilan. El archivo abre el año actual si contiene documentos o, en su defecto, el más reciente. Dentro de cada año, los meses y las fechas se ordenan de más reciente a más antiguo. Con más de cinco PDF en una lista se pagina de cinco en cinco. Si el año paginado abarca varios meses, se añade un filtro de mes.

**Abrir** lleva el PDF a otra pestaña y **Descargar** conserva su enlace propio. Si el proyecto ya dispone de un visor que interpreta `data-family-pdf`, pasa `true` como cuarto argumento de `render()`. Antes de ocultar una fila o un año, el recurso emite `documentlibrary:hide` desde el elemento que sale de la vista. Cierra el visor si ese elemento contiene el PDF abierto.

## Almacenamiento y permisos del panel

El proveedor se registra en la navegación y en las rutas de WebAdmin, incluido el prefijo personalizado del panel. Si falta el fichero, se desactiva la opción o se desinstala WebAdmin, desaparecen la navegación y las rutas sin eliminar los documentos. Esta ampliación utiliza la sesión, la conexión y las capacidades existentes. No añade migraciones.

Configura una ruta absoluta privada y persistente en `LIQUIDSTACK_WEBADMIN_SCHOOL_DOCUMENTS_ROOT`. Si se omite y existe `LIQUIDSTACK_WEBADMIN_MEDIA_STORAGE_ROOT`, se utiliza un directorio hermano llamado `school-documents`. En el perfil de desarrollo también se admite como alternativa `storage/webadmin/school-documents` del proyecto. Ninguna de estas carpetas debe estar publicada por el servidor ni formar parte de los directorios reemplazados por el despliegue. Evita enlaces simbólicos. Concede escritura únicamente al proceso del panel y conserva el directorio en los respaldos privados del sitio.

La biblioteca pública usa el subdirectorio `library/` y la privada `families/`. Guarda en el mismo respaldo las fichas y los PDF de la carpeta `files/` de cada colección. Mantén ambas colecciones fuera de la raíz pública, los recursos de Vite y el repositorio.

La consulta exige `webadmin.calendar.view`. Para publicar, editar o retirar documentos se requieren además `webadmin.calendar.manage`, `webadmin.calendar.publish`, `webadmin.media.view` y `webadmin.media.upload`. Cada formulario comprueba sesión, origen, CSRF y revisión del documento. El panel indica un conflicto si otra persona lo ha cambiado en paralelo.

Se admite un PDF de impresión de hasta 5 MiB con `fileinfo` y las subidas PHP habilitadas. El filtro comprueba cabecera, MIME, estructura básica y terminación. Rechaza formularios, acciones, adjuntos convencionales, cifrado y flujos de objetos comprimidos. Admite el manifiesto C2PA de procedencia. Es un filtro para editores de confianza, con un conjunto limitado de formatos de exportación. No sustituye a un análisis antimalware. Si se rechaza una exportación legítima, prueba una edición para impresión con los objetos sin comprimir.

## Calendario escolar opcional

En un colegio, **Calendario y horarios** permite publicar el calendario escolar en PDF. En el panel anterior esta función sigue en **Web pública**. En instalaciones sin área privada, el centro puede habilitar también los horarios de Infantil (HH) y Primaria (LH) si ha confirmado que son públicos. El año identifica el comienzo del curso. Por ejemplo, 2026 corresponde a 2026/2027. Se puede preparar otro curso antes de septiembre sin alterar el anterior. El curso predeterminado cambia el 1 de septiembre en la zona Europe/Madrid.

### Activación del calendario público

Con WebAdmin activo, crea `App/config/modules/school-documents.php` en el consumidor.

```php
<?php
return ['enabled' => true, 'kinds' => ['calendar']];
```

En este fichero, al omitir `kinds` se habilita únicamente `calendar`. Para añadir un horario autorizado incluye su clave en la lista. Solo si los tres tipos son públicos utiliza `['calendar', 'hh', 'lh']`. Una lista vacía desactiva los tipos escolares públicos. La biblioteca general depende de `public_library` por separado.

Al retirar una clave se ocultan sus formularios, se rechazan los envíos anteriores y dejan de funcionar los enlaces del panel para abrir y descargar el PDF, incluidos los que ya se conocían. Los archivos privados se conservan. Si se vuelve a habilitar el tipo, su última publicación vuelve a estar accesible. Retira también las copias estáticas del consumidor si dejan de ser públicas.

### Publicación y retirada del calendario

1. Abre **Documentos → Calendario y horarios** y elige el año de inicio. El campo sugiere el curso actual, el siguiente y los cursos con publicaciones.
2. En **Documentos públicos**, localiza el calendario del curso, elige el PDF definitivo y pulsa **Publicar PDF** o **Sustituir PDF**. Revisa antes el contenido, la fecha, los datos personales y los permisos de difusión. La publicación es inmediata.
3. Comprueba los enlaces para abrir y descargar. Para volver a la edición original que incluya el consumidor, despliega **Retirar**, marca la confirmación y pulsa **Confirmar retirada**. Si no había original, la web debe ocultar el enlace.
4. Si necesitas modificar días de clase, vacaciones, horas o eventos en la agenda, actualiza esos datos por separado. El proveedor conserva el documento original sin extraer texto ni deducir fechas de los colores del PDF.

Cada combinación de curso y tipo se guarda en un único fichero privado con revisión, identificador del editor, fecha, tamaño, SHA-256 y bytes originales. Se publica mediante bloqueo y renombrado atómico. La retirada conserva la revisión y elimina los bytes de esa edición. Para recuperar una edición sustituida del mismo curso se necesita una copia de seguridad. Las URL de versiones anteriores dejan de servir el contenido sustituido.

### Lectura del calendario en una vista PHP

```php
use App\Core\WebAdmin\SchoolDocuments\PublishedSchoolDocuments;

$root = dirname(__DIR__, 2); // Vista en App/views
$kind = 'calendar';
$available = class_exists(PublishedSchoolDocuments::class);
$allowed = $available ? PublishedSchoolDocuments::kinds($root) : ['calendar' => true];
$links = null;
if (isset($allowed[$kind])) {
    $document = $available ? PublishedSchoolDocuments::find($root, 2026, $kind) : null;
    $links = $document ?? $original ?? null;
}
```

`kinds()` devuelve las claves habilitadas con sus etiquetas. Comprueba esa lista antes de mostrar también los originales del sitio. `find()` devuelve `open`, `download`, `bytes` y `sha256`, o `null` si falta la publicación o el tipo está deshabilitado. Escapa las URL en la vista, indica el tipo de archivo y añade `target="_blank" rel="noopener noreferrer"` al enlace de apertura. `PublishedSchoolDocuments::years($root)` devuelve una lista descendente de años con publicaciones habilitadas. Combínala con los años disponibles en los originales autorizados del sitio. Tanto `find()` como `years()` leen por defecto `$_ENV` y admiten el entorno como último argumento.

Los ficheros válidos se sirven solo por GET y HEAD desde `/_liquidstack/school-documents/{year}/{kind}/{sha256}/open.pdf` o `download.pdf` antes de iniciar la sesión pública. El servidor comprueba tamaño y huella de la versión activa. Evita el caché del navegador y la indexación de estas URL de sustitución.

### Horarios privados por nivel

El calendario puede seguir en la web pública y en la zona privada al mismo tiempo. Para los horarios por nivel utiliza la opción `private`. El centro debe tener activos WebAdmin y Accounts. Si se configura la sección `private`, los horarios de Infantil y Primaria quedan excluidos del proveedor público, incluso si se conservaron por error en `kinds` o si Accounts deja de funcionar. Los documentos privados se guardan por separado y nunca aparecen en `PublishedSchoolDocuments::find()` ni en su listado de cursos.

Declara las opciones en `App/config/modules/school-documents.php`.

```php
<?php
return [
    'enabled' => true,
    'kinds' => ['calendar'],
    'public_library' => true,
    'private' => [
        'levels' => ['hh', 'lh', 'hh2', 'hh3', 'hh4', 'hh5', 'lh1', 'lh2', 'lh3', 'lh4', 'lh5', 'lh6'],
        'timetable_levels' => ['hh', 'lh'],
        'permission' => 'portal',
        'audiences' => true,
    ],
];
```

Incluye el permiso elegido en el catálogo `App/config/accounts-access.php` y concédelo desde la gestión de cuentas solo a las familias admitidas. La configuración no asigna permisos. El permiso es común a toda la colección. Los niveles identifican los horarios, sin datos ni fichas de menores. Al retirar un nivel de `levels` se deshabilitan sus enlaces y formularios sin borrar los archivos.

Para ofrecer solo HH y LH al crear horarios y conservar el histórico por aula, mantén todos los niveles existentes en `levels` y limita las altas mediante `timetable_levels`. Esta opción corresponde al formulario independiente de **Horarios privados** con `audiences` activo. Si se omite, se ofrecen todos los niveles habilitados. Indica una lista de valores de `levels` sin repeticiones. Si está vacía o es incorrecta, el panel bloquea las altas de horarios hasta que se corrija. Los horarios de otros niveles siguen disponibles para las cuentas autorizadas. Se pueden sustituir, retirar y cambiar sus destinatarios.

En **Documentos → Calendario y horarios**, selecciona el curso y busca **Horarios privados**. Pulsa **Subir horario**, elige el nivel y selecciona el PDF. El panel genera el título y admite un horario por curso y nivel. Para actualizarlo usa **Sustituir PDF** en su fila. El calendario público se conserva. En **¿Quién puede verlo?**, elige todas las cuentas autorizadas o las categorías correspondientes. El nivel organiza el contenido y las categorías delimitan el acceso. En instalaciones antiguas sin `audiences`, los horarios se comparten con todas las cuentas autorizadas del portal.

En un colegio, una misma vista pública puede incluir el calendario del curso y, debajo, la biblioteca pública. En el área privada se puede enlazar ese mismo calendario público, colocar los horarios en una sección propia y mostrar la biblioteca privada en la sección de documentos. Cada bloque consulta su origen por separado.

## Verificación

Ejecuta en CORE las pruebas de almacenamiento, presentación y permisos.

```sh
php vendor/bin/phpunit --configuration phpunit.xml.dist tests/WebAdmin/SchoolDocuments tests/WebAdmin/Documents tests/Accounts
node tests/WebAdmin/Documents/browser/library.cjs
```

La prueba de navegador necesita `playwright-core` y Chrome. Admite `CHROME_BIN` para indicar la ruta del ejecutable. En una instalación nueva y en otra con catálogo propio, comprueba los permisos del directorio privado, la navegación con teclado y móvil, la apertura y la descarga de PDF. Cambia la ubicación de un documento restringido y verifica que una cuenta sin acceso sigue sin poder abrirlo, incluso por enlace directo.

## Destinatarios de un PDF privado

Con Accounts y la opción `audiences`, el permiso de portal y el rol configurado siguen siendo obligatorios. Las categorías de contenido filtran la presentación en cada URL. Las categorías de cuenta y las entregas individuales deciden quién puede leer el archivo.

- **Todas las cuentas** incluye las futuras altas autorizadas.
- **Categorías y cuentas concretas** fija la lista de personas y sus pertenencias al confirmar. Se puede exigir una o todas las categorías y sumar cuentas concretas. El acceso directo es independiente. Salir y volver a entrar en una categoría no recupera una entrega antigua.
- **Ver accesos** permite consultar el motivo y retirar el acceso individual. Una revocación prevalece sobre todas las vías, incluso tras sustituir el PDF o cambiar su alcance. Los enlaces anteriores dejan de funcionar al cambiar de versión.
- **Ver biblioteca como…** agrupa los títulos visibles para cada persona sin iniciar sesión en su nombre. Cada descarga vuelve a comprobar al usuario conectado y la versión del PDF.

La vista privada puede activar la separación de envíos personales, documentos de consulta y archivo anual con `DocumentLibrary::render($files, $locale, 'documents', viewer: true, personal: true)`. Pásale exclusivamente los registros ya autorizados y filtrados. El visor se integra desde el consumidor y los enlaces mantienen la apertura independiente y la descarga.
