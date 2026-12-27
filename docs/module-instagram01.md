# Galería pública de Instagram

`moduleInstagram01` presenta de uno a tres perfiles o publicaciones. Funciona con enlaces editoriales sin OAuth. La cuenta y la publicación deben permitir su inserción pública. El controlador no consulta Instagram, no acepta HTML de terceros y no conoce la cuenta del proyecto. Si se usa WebAdmin Social, su adaptador prepara la misma lista de enlaces para la vista.

## Vista

```php
echo controller('moduleInstagram01', 0, [
    'items' => 1,
    'items_data' => [
        ['permalink' => 'https://www.instagram.com/instagram/'],
    ],
]);
```

- Cada `permalink` debe ser HTTPS y apuntar al dominio de Instagram con o sin `www`. Se admiten perfiles, `/p/CODIGO/` y `/reel/CODIGO/` con 5 a 32 caracteres de código. Normalizar previamente los enlaces compartidos y quitar sus parámetros en el adaptador. No se admiten URLs de inserción ni rutas a historias.
- `items` limita la cuenta de entradas válidas, con valor predeterminado 3. Cero entradas válidas devuelven una cadena vacía. Se ignoran repeticiones de perfiles o de un mismo código de publicación.
- Las etiquetas de los enlaces son texto plano editable con las claves `moduleInstagram01_00_a_title`, `_b_title` y `_c_title`. Identifican posiciones visibles. En una galería que cambia de publicaciones, conviene usar títulos estables que describan la acción. El propio proveedor determina el idioma del contenido incrustado.
- El aviso usa las claves `moduleInstagram01_00_consent` y `moduleInstagram01_00_action`. `show_consent => false` permite reunir los avisos de varios medios en el contenedor. No desactiva la comprobación de permisos.
- Hidratar los textos del idioma de la vista. En el showroom hay un único ejemplo en Multimedia, también accesible desde el alias `templates`. El controlador se carga con el mismo helper que los demás recursos.

## Estilos y ciclo de vida

```scss
@use './resources/moduleInstagram01';
```

```js
import initModuleInstagram01 from './resources/_moduleInstagram01.js';
const dispose = initModuleInstagram01(document);
if (import.meta.hot) import.meta.hot.dispose(dispose);
```

El inicializador admite una galería o un contenedor. La función devuelta retira solo los marcos y escuchadores de esa inicialización. Volver a montar la misma galería reemplaza el montaje previo. La altura de cada publicación se ajusta únicamente ante mensajes de su propio marco desde el origen de Instagram y con una medida válida.

## Consentimiento del visitante

El HTML inicial conserva solo rutas relativas inertes. Los enlaces y marcos se activan al existir exactamente una cookie con valor `true` para cada nombre de la lista `cookie_LAD`, `cookie_social` y `cookie_marketing`. Si falta alguno de los permisos nunca se consulta al proveedor. Al retirar un permiso, se desmontan los marcos y se eliminan los destinos de los enlaces. Las cookies opcionales que pueda haber instalado el proveedor dependen del navegador y del proveedor.

Para compartir esa política con YouTube en una instancia concreta, pasar `'consent_policy' => 'social_and_marketing'` al controlador `moduleVideo01` y adecuar el texto de su clave `_consent`. La política se aplica tanto a la miniatura como a la reproducción. Se conserva la política social predeterminada de los demás vídeos y el comportamiento del vídeo local.

La autorización del administrador para consultar publicaciones con la API profesional se gestiona por separado. La galería nunca recibe credenciales ni datos de sesión de la cuenta.

## Pruebas

```sh
php vendor/bin/phpunit --do-not-cache-result --filter 'InstagramModuleTest|VideoResourceContractTest|ShowroomHeadingCopyTest|ShowroomSemanticCompositionTest'
node --test tests/Resources/fixtures/language-media.test.mjs
node tests/Resources/browser/instagram-consent.cjs
```

La última prueba usa `playwright-core` y Chromium, admite `CHROME_BIN` y `PHP_BINARY` e intercepta las solicitudes externas. En una instalación de desarrollo, probar ambas rutas de Multimedia con rechazo y aceptación de las categorías. Usar Control y doble clic para editar el título de la galería, el aviso, el botón de preferencias y el enlace. Guardar, recargar, cambiar de idioma y verificar la fuente de cada texto.

## Adopción por Composer

1. Cuando exista una etiqueta de CORE que incluya esta promoción, revisar la compatibilidad con el selector de versión del consumidor. Ejecutar `composer update liquidstack/core` en la copia de prueba del proyecto y comparar el lock, los destinos gestionados y los grupos preservados. La galería no instala SDK ni necesita paquetes nuevos de npm.
2. Si el proyecto ya tenía una prueba local con el mismo nombre, comprobar los cambios antes de aceptar los originales de CORE. Comparar el controlador, las plantillas, los estilos, `_moduleInstagram01.js` y `_mediaConsent.js`. Conservar los modificadores de marca, servicios de consulta, textos y datos del proyecto. Retirar solo la demo duplicada de `App/views/showroom/_local.php` y su inicializador de `src/js/showroom/local/media.js` una vez comprobada la demo gestionada.
3. Ejecutar `php App/tools/update-languages.php templates` y la hidratación del slug que usa la galería. Revisar los catálogos y los avisos, en particular las claves del ejemplo con índice 00 y el H2 de índice 11. Verificar que `composer liquidstack:sync --dry-run --format=json` no pida sobrescribir personalizaciones ni vuelva a modificar la galería. Probar las vistas antes de retirar un adaptador previo.
4. En una composición de medios que comparte aviso, inicializar cada recurso una sola vez. Si se adopta la política estricta en `moduleVideo01`, comprobar la carga de la miniatura, el clic en reproducir y la revocación antes de simplificar cualquier control de consentimiento adicional en la vista.

## Comprobación en laboratorio

En una copia aislada de BASE 1.8.1, actualizada desde CORE 1.41.2 al paquete de trabajo, se validaron 40 subrutas SSR de `showroom` y `templates` en castellano y euskera. Solo las cuatro rutas de Multimedia incluían la galería, una vez por ruta. La segunda planificación de Composer dejó los archivos del componente sin cambios. El bundle de producción se compiló con Vite.

Las pruebas en Chrome a 360, 375, 820 y 1366 píxeles comprobaron la anchura del marco, la retirada del consentimiento y la edición en línea. El gesto del editor permitió guardar, recargar y restaurar el aviso, la etiqueta del botón y el título del enlace en ambos idiomas. Se probó el perfil público de ejemplo y se aislaron las solicitudes externas mediante respuestas simuladas para las pruebas repetibles. Estas verificaciones no requieren una cuenta conectada a Meta ni acreditan la publicación de una nueva versión de CORE.
