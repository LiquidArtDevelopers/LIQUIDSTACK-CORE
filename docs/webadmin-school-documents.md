# Documentos en WebAdmin

**Documentos** tiene su propia entrada en el menú, al mismo nivel que **Calendario**. La ruta anterior permanece estable. Los proyectos pueden ofrecer una biblioteca privada sin tener calendario público ni niveles escolares.

## Biblioteca privada por cuentas y categorías

En un proyecto con WebAdmin y Accounts, configura `App/config/modules/documents.php`. Este ejemplo requiere el permiso del portal y el rol de socio. Usa los códigos reales del proyecto. Omite `role` si basta con el permiso.

```php
<?php
return [
    'enabled' => true,
    'private' => ['permission' => 'portal', 'role' => 'socio', 'audiences' => true],
];
```

El fichero genérico tiene prioridad sobre `school-documents.php` y deja los tipos públicos vacíos por defecto. Usa un solo fichero. Se mantienen los identificadores, las ubicaciones de almacenamiento y el contrato de descarga de Accounts. Integra el localizador y la vista descritos más abajo. En un club, comprueba los permisos y roles de la importación antes de activarlo. Instalar el módulo no asigna roles.

**Todas las cuentas con acceso** comparte el PDF con las cuentas que cumplan los requisitos vigentes del portal. **Por categorías** incluye a las cuentas activas que pertenecen en ese momento a cualquiera de las categorías elegidas en **Usuarios web y accesos**. Se exige al menos una cuenta elegible por categoría. Hay un máximo de 32 categorías y 20 000 asignaciones por publicación. Los PDF anteriores conservan su alcance común hasta cambiarlo explícitamente.

El servidor comprueba el permiso, el rol opcional y la pertenencia en la lista, la apertura y la descarga. Al salir de la categoría se pierde esa vía de acceso. Una nueva alta o una reincorporación requiere volver a guardar **Acceso**. **Sustituir PDF** conserva los destinatarios. Cambiar el acceso, sustituir el PDF o retirarlo invalida los enlaces anteriores.

El panel mantiene las capacidades de lectura, publicación y medios de la instalación anterior. Con `audiences` exige además `webadmin.users.capabilities.manage` para gestionar documentos privados. Antes de volver a una versión del servidor sin esta comprobación de categorías, desactiva la biblioteca privada y retira los PDF restringidos del almacén de esa versión.

## Calendario escolar opcional

En un colegio, **Web pública** permite publicar el calendario escolar en PDF. El centro puede habilitar también los horarios de Infantil (HH) y Primaria (LH) si ha confirmado que son públicos. El año identifica el comienzo del curso. Por ejemplo, 2026 corresponde a 2026/2027. Se puede preparar otro curso antes de septiembre sin alterar el anterior. El curso predeterminado cambia el 1 de septiembre en la zona Europe/Madrid.

### Activación del calendario público

Con WebAdmin activo, crea `App/config/modules/school-documents.php` en el consumidor.

```php
<?php
return ['enabled' => true, 'kinds' => ['calendar']];
```

Al omitir `kinds` se habilita únicamente `calendar`. Para añadir un horario autorizado incluye su clave en la lista. Solo si los tres tipos son públicos utiliza `['calendar', 'hh', 'lh']`. Una lista vacía deja sin publicaciones a la web pública.

Al retirar una clave se ocultan sus formularios, se rechazan los envíos anteriores y dejan de funcionar los enlaces del panel para abrir y descargar el PDF, incluidos los que ya se conocían. Los archivos privados se conservan. Si se vuelve a habilitar el tipo, su última publicación vuelve a estar accesible. Retira también las copias estáticas del consumidor si dejan de ser públicas.

El proveedor se registra en la navegación y en las rutas de WebAdmin, incluido el prefijo personalizado del panel. Si falta el fichero, se desactiva la opción o se desinstala WebAdmin, desaparecen la navegación y las rutas sin eliminar los documentos. Esta ampliación utiliza la sesión, la conexión y las capacidades existentes. No añade migraciones.

Configura una ruta absoluta privada y persistente en `LIQUIDSTACK_WEBADMIN_SCHOOL_DOCUMENTS_ROOT`. Si se omite y existe `LIQUIDSTACK_WEBADMIN_MEDIA_STORAGE_ROOT`, se utiliza un directorio hermano llamado `school-documents`. En el perfil de desarrollo también se admite como alternativa `storage/webadmin/school-documents` del proyecto. Ninguna de estas carpetas debe estar publicada por el servidor ni formar parte de los directorios reemplazados por el despliegue. Evita enlaces simbólicos. Concede escritura únicamente al proceso del panel y conserva el directorio en los respaldos privados del sitio.

## Publicación y retirada

1. Abre `/admin/school-documents` y elige el año de inicio. El campo sugiere el curso actual, el siguiente y los cursos con publicaciones.
2. En la sección correspondiente, elige el PDF definitivo y pulsa **Publicar PDF** o **Sustituir PDF**. Revisa antes el contenido, la fecha, los datos personales y los permisos de difusión. La publicación es inmediata.
3. Comprueba los enlaces para abrir y descargar. Para volver a la edición original que incluya el consumidor, despliega **Retirar**, marca la confirmación y pulsa **Confirmar retirada**. Si no había original, la web debe ocultar el enlace.
4. Si necesitas modificar días de clase, vacaciones, horas o eventos en la agenda, actualiza esos datos por separado. El proveedor conserva el documento original sin extraer texto ni deducir fechas de los colores del PDF.

La consulta exige `webadmin.calendar.view`. Para modificar un curso se requieren además `webadmin.calendar.manage`, `webadmin.calendar.publish`, `webadmin.media.view` y `webadmin.media.upload`. Cada formulario comprueba sesión, origen, CSRF y revisión del documento. El panel indica un conflicto si otra persona lo ha cambiado en paralelo.

Se admite un PDF de impresión de hasta 5 MiB con `fileinfo` y las subidas PHP habilitadas. El filtro comprueba cabecera, MIME, estructura básica y terminación. Rechaza formularios, acciones, adjuntos convencionales, cifrado y flujos de objetos comprimidos. Admite el manifiesto C2PA de procedencia. Es un filtro para editores de confianza, con un conjunto limitado de formatos de exportación. No sustituye a un análisis antimalware. Si se rechaza una exportación legítima, prueba una edición para impresión con los objetos sin comprimir.

Cada combinación de curso y tipo se guarda en un único fichero privado con revisión, identificador del editor, fecha, tamaño, SHA-256 y bytes originales. Se publica mediante bloqueo y renombrado atómico. La retirada conserva la revisión y elimina los bytes de esa edición. Para recuperar una edición sustituida del mismo curso se necesita una copia de seguridad. Las URL de versiones anteriores dejan de servir el contenido sustituido.

## Lectura en una vista PHP

```php
use App\Core\WebAdmin\SchoolDocuments\PublishedSchoolDocuments;

$root = dirname(__DIR__, 2); // Vista en App/views
$kind = 'calendar';
$available = class_exists(PublishedSchoolDocuments::class);
$allowed = $available ? PublishedSchoolDocuments::kinds($root) : ['calendar' => true];
$links = null;
if (isset($allowed[$kind])) {
    $document = $available ? PublishedSchoolDocuments::find($root, 2026, $kind) : null;
    $links = $document ?? $original;
}
```

`kinds()` devuelve las claves habilitadas con sus etiquetas. Comprueba esa lista antes de mostrar también los originales del sitio. `find()` devuelve `open`, `download`, `bytes` y `sha256`, o `null` si falta la publicación o el tipo está deshabilitado. Escapa las URL en la vista, indica el tipo de archivo y añade `target="_blank" rel="noopener noreferrer"` al enlace de apertura. `PublishedSchoolDocuments::years($root)` devuelve una lista descendente de años con publicaciones habilitadas. Combínala con los años disponibles en los originales autorizados del sitio. Tanto `find()` como `years()` leen por defecto `$_ENV` y admiten el entorno como último argumento.

Los ficheros válidos se sirven solo por GET y HEAD desde `/_liquidstack/school-documents/{year}/{kind}/{sha256}/open.pdf` o `download.pdf` antes de iniciar la sesión pública. El servidor comprueba tamaño y huella de la versión activa. Evita el caché del navegador y la indexación de estas URL de sustitución.

## Área privada con niveles opcionales

El calendario puede seguir en la web pública y en la zona privada al mismo tiempo. Para los horarios y otros PDF por nivel utiliza la opción `private`. El centro debe tener activos WebAdmin y Accounts. Si se configura la sección `private`, los horarios de Infantil y Primaria quedan excluidos del proveedor público, incluso si se conservaron por error en `kinds` o si Accounts deja de funcionar. Los documentos privados se guardan por separado y nunca aparecen en `PublishedSchoolDocuments::find()` ni en su listado de cursos.

Declara las opciones en `App/config/modules/school-documents.php`.

```php
<?php
return [
    'enabled' => true,
    'kinds' => ['calendar'],
    'private' => [
        'levels' => ['hh', 'lh', 'hh2', 'hh3', 'hh4', 'hh5', 'lh1', 'lh2', 'lh3', 'lh4', 'lh5', 'lh6'],
        'permission' => 'portal',
        'audiences' => true,
    ],
];
```

Incluye el permiso elegido en el catálogo `App/config/accounts-access.php` y concédelo desde la gestión de cuentas solo a las familias admitidas. La configuración no asigna permisos. El permiso es común a toda la colección. Los niveles sirven para ordenar contenidos, sin datos ni fichas de menores. Al retirar un nivel se deshabilitan sus enlaces y formularios sin borrar los archivos.

Para integrar la descarga con el localizador de Accounts, crea `App/app/accounts-files.php` en el consumidor.

```php
<?php
use App\Core\WebAdmin\SchoolDocuments\FamilySchoolDocuments;

return new FamilySchoolDocuments(dirname(__DIR__, 2));
```

Si el proyecto ya dispone de un `AccountsFileLocator`, conserva su lógica y delega únicamente los identificadores que empiecen por `school-` en `FamilySchoolDocuments::locate()`. No conviertas los identificadores recibidos desde el cliente en rutas de disco.

En una vista autorizada de Accounts, con sesión vigente y una respuesta privada sin caché, consulta los ficheros mediante el principal de esa sesión.

```php
$files = FamilySchoolDocuments::all($root, $principal);
foreach ($files as $item) {
    $label = $item['title'][$lang] ?? $item['title']['eu'];
    // Escapa la etiqueta y las URL open y download al generar el enlace.
}
```

Cada entrada contiene `year`, `level`, `type`, `title` en euskera y castellano, `bytes`, `open` y `download`. Los enlaces usan la ruta de Accounts configurada, habitualmente `/_liquidstack/accounts/file?id=…`. En cada solicitud GET o HEAD, Accounts valida la sesión y el permiso y comprueba el contenido antes de entregarlo. La retirada o sustitución revoca los enlaces antiguos. Una descarga ya guardada por una familia no se puede recuperar desde el panel.

### Gestión de documentos privados

1. Abre **Documentos → Área privada** y elige el año o curso.
2. Pulsa **Subir documento**. Añade el título en al menos un idioma y selecciona el PDF. Si está habilitado el tipo **Horario**, elige el nivel y se generará su título. Se admite un horario por curso y nivel.
3. En **¿Quién puede verlo?**, elige el alcance y pulsa **Compartir en el área privada**. El nivel sirve para ordenar. Para restringir la lectura selecciona las categorías de las cuentas. En instalaciones antiguas sin `audiences`, la biblioteca sigue siendo común a las cuentas del portal.
4. En la fila del documento, usa **Acceso**, **Sustituir PDF** o **Retirar**. Los PDF publicados en **Web pública** se gestionan por separado.

El subdirectorio privado `families/` contiene las fichas del documento y los PDF bajo nombres aleatorios en `families/files/`. Incluye ambas partes en el mismo respaldo. No copies los documentos privados a la carpeta pública, los recursos de Vite ni el repositorio.

## Verificación

Ejecuta `php vendor/bin/phpunit tests/WebAdmin/SchoolDocuments tests/Accounts`. Revisa además la instalación y la actualización de un consumidor con sus personalizaciones, los permisos del directorio privado, la navegación con teclado y las dos presentaciones del PDF en equipos y móviles.
