# SchoolPress

## Activación

Con WebAdmin activo, el proveedor SchoolPressProvider registra el periódico solo cuando existe App/config/schoolpress.php. La configuración devuelve un array con identity (name, shortName, school, tagline, theme), latitude y longitude. Las rutas de imagen badge y title son opcionales. La cabecera, el logo y el tema pueden cambiarse desde el equipo docente. El diseño inicial incluye euskera y castellano y los temas baserri y espacio. El editor del alumnado empieza en euskera.

Para conservar el menú de la web, el proyecto puede añadir una clave `navigation` en la configuración. Es una función anónima sin parámetros que devuelve HTML de confianza en `head` (CSS y módulos JS del mismo origen) y `menu` (elementos al final de la cabecera). Se ejecuta en la hemeroteca, los números y la entrada del alumnado, al margen de la sesión de la web. No debe abrir sesiones ni cargar el editor. La redacción retira el menú al entrar y lo recupera al salir. Sin esta clave se mantiene la cabecera autónoma.

El servidor necesita PDO SQLite, GD con WebP para personalizar el logotipo y una carpeta privada escribible junto al almacén de Media. Incluir schoolpress/ en las copias privadas, con una instantánea consistente de schoolpress.sqlite. No compartir esa carpeta entre centros. No guardar PIN en ficheros ni usar bases de demostración. La previsión usa Open-Meteo con las coordenadas del colegio y caché del servidor.

Copiar los recursos estáticos de resources/schoolpress/ui a public/assets/egunkaria, excluyendo index.html. La plantilla se procesa en PHP. Aportar los dibujos de la escuela, tipografías y las distribuciones locales de GSAP, Draggable, InertiaPlugin y Flip. Aginaga lo hace con scripts/schoolpress-assets.mjs durante el build.

Registrar SchoolPress::sitemap como proveedor en App/config/sitemaps.php para /sitemap-egunkaria.xml. El índice contiene la hemeroteca /egunkaria/ y solo los números publicados. El lector funciona sin sesión. Las direcciones privadas quedan fuera del mapa.

## Selección docente de fotos

1. Subir las fotos a **Media** con permiso de subida. Cada activo guarda sus variantes AVIF y, cuando se aportan, un título y un texto alternativo privados. Conservar también los metadatos de los activos en las copias del almacén.
2. En **Egunkaria → Argazkiak** buscar las fotos, marcar las permitidas y pulsar **Gorde**. Se necesita acceso docente y permiso de lectura de Media. El lápiz permite adaptar los textos para el periódico. **Aukeratutakoak** reúne las marcadas, incluso las de otras páginas. La selección inicial está vacía y admite hasta 100 fotos activas.
3. En **Irudia**, el alumnado con sesión activa puede buscar y elegir entre las autorizadas. También puede seguir sin foto. Las referencias de los seis dibujos originales se conservan en trabajos anteriores y en la muestra docente.
4. Para retirar una foto del periódico, desmarcarla y guardar. La retirada hace desaparecer la imagen de trabajos y números publicados, conserva los textos y mantiene el activo en Media. Marcarla de nuevo permite elegirla en adelante. Las copias ya descargadas o impresas quedan fuera del alcance de esta operación.

La selección cuenta como uso en Media. El servidor comprueba cada referencia. La ruta privada de miniaturas del alumnado utiliza la sesión del aula y la ruta pública de imágenes requiere que la foto siga autorizada y aparezca en un número publicado. El catálogo completo se consulta con la sesión de WebAdmin. La biblioteca y el periódico siguen funcionando por separado si la selección está vacía.

## Copia privada al actualizar el aula desde v1 o v2 a v3

La primera petición a la API del aula que encuentre una base v1 o v2 prepara una
copia antes de cambiar el esquema. Una instalación nueva empieza en v3 sin
crear una copia. La hemeroteca, la consulta de imágenes y el contador del
panel pueden leer v1 y v2 sin iniciar la actualización.

1. Comprueba en el servidor que PDO SQLite admite `VACUUM INTO`, que PHP permite
   `fsync` y que hay espacio para una copia y el diario de la transacción.
   El directorio privado `schoolpress` está junto a Media y debe ser escribible.
2. `Classroom` reserva la escritura con `BEGIN IMMEDIATE`. Con una segunda
   conexión de solo lectura, `ClassroomMigrationBackup` obtiene una instantánea
   SQLite coherente y verifica la versión, las tablas, la integridad y las
   referencias antes de instalar las tablas nuevas.
3. La copia se conserva en `schoolpress/backups/v1-<huella>/schoolpress.sqlite` o en `v2-<huella>` según el esquema de origen.
   Las carpetas se crean con permisos 0700 y los ficheros con 0600 en sistemas
   POSIX. En Windows se heredan los permisos de la carpeta privada. La base
   incluye el logotipo. También se conserva `weather.json` cuando existe.
   Quedan fuera las sesiones, los temporales y los demás archivos del servidor.
   Los reintentos solo reutilizan una copia idéntica y verificada.
4. Si la copia falla, la API responde 503 y conserva la versión anterior. Revisa permisos,
   espacio, disponibilidad de SQLite y posibles errores de integridad antes de
   reintentar. Las carpetas `.pending-*` no sirven para restaurar el aula.

Para volver a la versión anterior, detén las escrituras y conserva primero una copia coherente
del estado actual. Revisa qué cambios se perderían desde la actualización.
Comprueba en el servidor que la copia elegida devuelve `PRAGMA user_version`
igual al esquema de origen (1 o 2), `PRAGMA integrity_check` igual a `ok` y ninguna fila para
`PRAGMA foreign_key_check`. Con las conexiones cerradas, restaura esa copia
en la ruta privada de la base, sin reutilizar diarios anteriores ni sesiones.
Activa la versión compatible y comprueba la hemeroteca y el acceso docente
antes de reabrir el aula. La caché meteorológica es opcional.

Esta copia contiene datos privados. Conserva los permisos y aplica la política
de retención del centro. Mantén además las copias periódicas de la base del
periódico, Media y sus metadatos. Los recursos de Media referenciados por el
álbum permanecen en su almacén propio.

Para probar el cambio con datos ficticios ejecuta
`php vendor/bin/phpunit --do-not-cache-result tests/SchoolPress/SchoolPressMigrationBackupTest.php`.

## Uso

1. Entrar desde WebAdmin en Periódico escolar, con el permiso webadmin.access. Las cuentas de familias son independientes.
2. En Taldea, asignar un PIN a cada animal, habilitarlo y elegir quién puede maquetar. Abrir la redacción con el interruptor de acceso. Cerrar la redacción invalida las sesiones de los alumnos.
3. En /egunkaria/ikasleak/ el alumnado crea noticias, entrevistas, críticas culturales y capítulos, las envía para revisión y maqueta trabajos aprobados. Tres errores de acceso activan una espera. El docente puede consultar los fallos y desbloquear un animal.
4. Pulsar **Berrikusi** para actualizar la bandeja de textos y números. **Bidali irakasleari** coloca el trabajo en esa bandeja interna. No envía un correo. El alumnado puede consultar las correcciones en **Nire lanak**.
5. Revisar textos y composición. Solo el docente ratifica el ejemplar y lo publica. Retirarlo revoca la lectura pública y elimina la URL del mapa. El historial conserva las decisiones de revisión.

El animal identifica un perfil persistente. Cambiar el PIN cierra sus sesiones y conserva los trabajos y las notas. Si otra persona necesita un espacio independiente, asignarle otro animal.

Al cargar WebAdmin, el menú y el escritorio muestran los textos enviados y los números pendientes de revisión. Si no queda trabajo pendiente, el contador desaparece. Se consulta únicamente el recuento en modo lectura. La consulta no crea el periódico ni avisa por correo.

## Libros, álbum y turnos

- **Fotos → Categorías de las fotos** organiza la selección docente por temas bilingües. Se pueden crear hasta 24 y asignar varias a cada imagen. La selección de Media sigue siendo la única que autoriza fotos. Al desmarcarlas se retiran también del interior de críticas, capítulos y números publicados.
- Las críticas y los capítulos admiten una portada y tres imágenes junto a los párrafos. Se pueden arrastrar o mover mediante los botones ilustrados. El selector muestra ocho por página y permite buscar o filtrar por tema.
- Un libro se comparte a partir del primer capítulo aprobado. Los demás animales pueden continuarlo. Solo quien tenga permiso para maquetar o el profesorado puede ordenar los capítulos aprobados. Mientras se revisa el ejemplar se mantiene su orden. La hemeroteca reconstruye cada libro exclusivamente a partir de sus capítulos publicados.
- El primer participante que abre un número en edición toma el turno. Los demás ven los cambios y pueden tomarlo al liberarse. La reserva caduca a los 30 segundos sin renovación. La observación pasiva mantiene los plazos originales de caducidad de sesión.
- **Equipo** permite activar el corrector ortográfico por idioma habilitado. Funciona en la propia pestaña, sin enviar textos a proveedores. Es opcional y viene apagado. Requiere HTTPS o desarrollo en bucle local. La compilación de `buildSchoolPressEntries` instala el motor y sus diccionarios en `public/assets/egunkaria/spell`. Si el servidor adjunta CSP al worker, permite `'wasm-unsafe-eval'` solo para su respuesta. Véanse [paquetes y licencias](../resources/schoolpress/spell/README.md).
- Con el módulo opcional Podcast configurado, la redacción ofrece un acceso directo al estudio cuando está disponible para ese perfil. El podcast escolar usa los permisos y las imágenes activas del aula. Cada autorización de foto tiene un identificador nuevo al volver a marcarla.

## Incorporar trabajos anteriores a la revisión privada

La API docente acepta `POST /admin/schoolpress/api` con `Content-Type: application/json`,
el origen de la web, la sesión autenticada de WebAdmin y la cabecera `X-CSRF`
obtenida de la misma sesión. Si el panel tiene otro prefijo, úsalo en lugar de
`/admin`. Solo los roles protegidos `site_admin` y `system_superadmin` pueden
importar. El servidor comprueba el rol actual en cada petición. Esta acción
no abre el aula, no modifica perfiles ni claves, no envía correos y no añade
los trabajos a ninguna maqueta o publicación.

Envía un objeto JSON por trabajo. Se admiten únicamente los campos siguientes.

| Campo | Contrato |
|---|---|
| `action` | `importStory` |
| `owner` | Alias de un animal existente, incluso si está deshabilitado. |
| `story` | Objeto descrito a continuación, sin `id`, `version` ni estado. |
| `note` | Opcional. De 1 a 1000 caracteres con contenido. Devuelve el trabajo para corregir (`returned`). Si se omite, el trabajo queda pendiente de revisión (`sent`). |

En `story` son obligatorios `createId`, `kind`, `title` (1–140 caracteres),
`lead` (hasta 500, admite cadena vacía), `fastener` (`tape`, `peg`, `pin` o
`stitch`) e `image`. Usa `image` vacío o uno de los identificadores históricos
`bridge`, `garden`, `river`, `book`, `school`, `kite`. No se admiten rutas, URLs
ni referencias a Media. La selección de fotos del aula sigue siendo independiente.

- Para `kind=news`, incluye `body` con el texto (1–6000 caracteres).
- Para `kind=interview`, incluye `pairs` con 1–50 objetos ordenados de dos campos,
  `question` y `answer`, ambos con contenido. `guest` y `farewell` son opcionales.
  Por defecto se usa `donkey` y no hay despedida. Las preguntas, respuestas y
  despedida suman como máximo 6000 caracteres. El servidor compone `body`.
  Si se aporta también, debe coincidir exactamente con esa composición.

Genera `createId` una sola vez por trabajo y autor con 16 bytes aleatorios en
hexadecimal minúsculo. Conserva la clave de forma privada junto a su origen
para poder repetir la misma petición si se pierde la respuesta. Una clave
nueva identifica otro trabajo aunque los textos coincidan.

La respuesta incluye el estado docente, `savedId` e `imported`. El valor
`true` indica una creación y `false` un reintento idéntico. La importación y
su entrada de historial se guardan en la misma transacción. Si el texto ya
se revisó, cambió o fue eliminado, o si se reutiliza la clave para otro
contenido del mismo autor, se responde con `409` sin guardar. Revisa el
estado antes de continuar. Un contrato incorrecto devuelve `422`, una sesión
caducada `401` y un rol o CSRF no autorizado `403`.

## Eliminar un texto

El docente abre la ficha de revisión y confirma **Eliminar texto**. Si aparece
en un número publicado, debe retirar primero ese número. La eliminación quita
el texto de las maquetas editables, incluidas las retiradas, y devuelve a
borrador las que estuvieran en revisión. Las páginas vacías se conservan hasta
que se completen o se quiten. El historial conserva el título y la decisión
docente. El archivo de Media permanece en su biblioteca.

## Ejemplo privado para docentes

En **Berrikusi → Adibidea ikusi** (Revisar → Ver ejemplo) el profesorado puede hojear e imprimir una muestra independiente, leer los artículos y probar los juegos. **Berrikuspenera itzuli** vuelve a la revisión. El ejemplo utiliza la cabecera del centro, conserva los juegos y consulta el tiempo actual si aparece ese módulo. Se puede consultar con el acceso del alumnado cerrado.

La opción se activa en `App/config/schoolpress.php` mediante una función que devuelve un ejemplo editorial revisado. Guardar el fichero fuera de `public` y de los recursos de distribución.

```php
'teacherExample' => static fn(): array => json_decode(
    file_get_contents(__DIR__ . '/../private/teacher-example.json'),
    true, 16, JSON_THROW_ON_ERROR
),
```

Incluir únicamente `issue` (número y fecha del ejemplar), `pages` (páginas con identificadores de piezas y juegos) y `stories` (textos, imágenes del catálogo, intervenciones y avatares de lectura). Revisar nombres y datos personales, usar identificadores de ejemplo y excluir credenciales, notas, historiales y enlaces. El fichero no debe contener un volcado de la base de la redacción.

Solo la respuesta HTML de WebAdmin tras validar sesión y acceso carga el ejemplo. No se guarda en la base de datos ni se incorpora a la API, al aula, a la hemeroteca o al mapa del sitio. El botón de impresión permite generar una copia local que debe mantenerse privada.

## Caché del lector y del estudio

Tras copiar los recursos, compilar las entradas de JavaScript con el Vite del proyecto.
Importar `buildSchoolPressEntries` de `vendor/liquidstack/core/resources/schoolpress/build-entries.mjs` y ejecutar
`await buildSchoolPressEntries(build, output)` con el directorio absoluto de salida de Egunkaria.
Cada entrada incluye sus dependencias. El HTML identifica los scripts y estilos por el contenido real publicado.
Conservar el resto de los recursos y validar el lector y el panel con la caché de la versión anterior.
