# Podcast e Irratia

Podcast es un módulo opcional de LiquidStack. Necesita WebAdmin. Puede funcionar como estudio para personas adultas y conectarse a SchoolPress cuando el proyecto ofrece una redacción escolar.

## Activación

1. Añade `liquidstack/podcast` a `require` del consumidor con el mismo criterio de versión que sus otros módulos y sincroniza Composer. El módulo declara WebAdmin como dependencia.
2. Crea `App/config/podcast.php`. El siguiente ejemplo activa el estudio independiente.

```php
<?php

return [
    'title' => 'Podcast',
    'school' => false,
];
```

3. Comprueba el acceso desde el menú de WebAdmin y el catálogo en `/podcast/`. El estudio usa la ruta configurada del panel y el sufijo `/podcast`, por ejemplo `/panel/podcast`. El destino de inicio de sesión queda marcado durante cinco minutos. No hay cuentas ni contraseñas propias de Podcast.
4. Si el proyecto ya usa SchoolPress, configura `'school' => true`. La integración requiere además el fichero `App/config/schoolpress.php` y los recursos de la redacción en `/assets/egunkaria/`. El acceso del alumnado empieza cerrado. Un docente abre el estudio desde el botón de Podcast en la redacción y activa **Estudio del alumnado**. La apertura del estudio y la del aula son independientes. Ambas son necesarias para el alumnado.
5. Enlaza `/podcast/?lang=eu` o `/podcast/?lang=es` desde la web si procede. La interfaz del estudio y del catálogo admite euskera y castellano. El idioma de un episodio se elige entre los idiomas habilitados para el perfil. El catálogo es público, se sirve sin caché y se marca `noindex`. Decide qué grabaciones pueden difundirse antes de aprobarlas.

Si el sitio solo usa SchoolPress, el botón de Podcast permanece oculto. Un archivo de configuración sin el selector Composer tampoco habilita el puente. La instalación no añade datos de ejemplo, no abre el aula y no importa grabaciones de otros entornos.

## Edición y revisión

- Las personas con acceso a WebAdmin pueden grabar o importar un archivo de audio compatible con su navegador de hasta 64 MiB. El límite de un episodio adulto es de 15 minutos. Cada persona gestiona sus propias grabaciones. El perfil docente y su cuenta de WebAdmin comparten esas grabaciones.
- El alumnado entra con su perfil de SchoolPress, sin acceso al panel. Puede grabar hasta tres minutos por episodio y ve sus propios trabajos. Dispone de 20 borradores simultáneos. El estudio le permite grabar desde el micrófono. La importación de ficheros pertenece a la interfaz adulta.
- Cada pausa guarda una toma. Se puede escuchar, mover con el ratón o con los botones, eliminar y volver a grabar. Un episodio admite hasta 100 tomas. Las operaciones comprueban la versión antes de guardar. Si se edita en dos pestañas, la versión antigua tiene que recargarse.
- Los efectos y las músicas se mezclan durante la grabación. Conviene utilizar auriculares. El procesamiento se hace en el dispositivo y se detiene el micrófono al salir. Los archivos de la botonera y sus créditos están en `resources/podcast/sounds/` y `sources.json`.
- El alumnado envía un episodio a revisión. El profesorado puede devolverlo con una indicación, aprobarlo y publicarlo, retirarlo o eliminarlo. La bandeja docente excluye los borradores sin entregar. La aprobación publica el episodio completo. El catálogo no expone las tomas por separado, la identidad de la persona autora ni las observaciones docentes. Un archivo descargado previamente permanece en el dispositivo de quien lo descargó.
- Cerrar el estudio bloquea el acceso de alumnos. Para retirar una grabación pública, usa **Retirar** en el episodio. Las grabaciones retiradas desaparecen del catálogo y dejan de reproducirse desde su URL. El borrado elimina el episodio y sus tomas.

## Portadas

El estudio ofrece seis portadas ilustradas además de las fotos autorizadas. En modo independiente, el permiso `webadmin.media.view` permite elegir portadas del catálogo Media, con páginas de 24 imágenes. Las portadas guardadas cuentan como referencias para impedir la eliminación accidental del archivo en Media.

En modo escolar, el catálogo se limita a las fotos que el profesorado ha aprobado en SchoolPress. Una autorización tiene un identificador propio. Al desvincular una foto se ocultan del catálogo los episodios que usaban esa autorización y queda bloqueado su audio público. Volver a seleccionar la misma foto genera una autorización nueva y no vuelve a publicar las grabaciones. Sustituye la portada y revisa el episodio antes de publicar de nuevo. El álbum completo solo viaja a un perfil autorizado.

## Transporte y almacenamiento

- Para grabar hace falta HTTPS, salvo desarrollo en la dirección local declarada por el proyecto. El servidor debe conservar las cabeceras de seguridad del módulo y permitir el micrófono en el mismo origen. El navegador necesita Web Audio y AudioWorklet. La interfaz admite teclado y las dos presentaciones usan el mismo motor.
- El estudio adulto valida cada petición en WebAdmin. La redacción usa `<panel>/schoolpress/api?podcast=1` y `/egunkaria/ikasleak/api?podcast=1`. El parámetro de la vista no decide los permisos. Cada escritura valida el origen y el token CSRF de la sesión correspondiente. La cookie escolar conserva su ruta restringida a la API de alumnado.
- Se necesita PDO SQLite, mbstring y un directorio privado persistente con permisos de escritura. Si `LIQUIDSTACK_WEBADMIN_MEDIA_STORAGE_ROOT` es `/datos/proyecto/media`, Podcast utiliza `/datos/proyecto/podcast/podcast.sqlite`. Se crea en la primera apertura autenticada. El directorio debe estar fuera del proyecto y ser exclusivo de la instalación. Reserva ese directorio en las copias de seguridad y usa una copia coherente de SQLite antes de cambiar de versión.
- El formato es PCM mono de 16 bits a 24 kHz. Una grabación de tres minutos ocupa unos 8,64 MB y una de quince minutos unos 43,2 MB. El navegador envía partes de hasta 1 MiB. Configura `upload_max_filesize` de al menos 1 MiB y `post_max_size` de al menos 2 MiB. Cada perfil puede tener una sola subida pendiente. La siguiente toma sustituye la carga incompleta de ese perfil. Al recibir una parte se purgan las que llevan más de 30 minutos pendientes. Una toma solo aparece al completar y validar todo el archivo.
- La reproducción admite HTTP Range. La autorización se vuelve a comprobar al servir la grabación. Las peticiones parciales leen los fragmentos de audio necesarios. No uses una caché pública delante de `/podcast/feed`, de las API del panel ni de las del alumnado.

## Verificación

Ejecuta `php vendor/bin/phpunit tests/Podcast tests/SchoolPress`. Las pruebas crean proyectos temporales y usan sesiones de prueba, sin acceso a las cuentas de los consumidores. Cubren la activación opcional, el panel con ruta personalizada, la revocación de sesión, la división de tomas, la reproducción parcial, los permisos de Media, las autorizaciones escolares y la revisión docente.

Con Chrome y Playwright disponibles, ejecuta `node tests/Podcast/audio.cjs`. Esta prueba emplea un micrófono sintético y comprueba la importación, la mezcla, la pausa, el límite de duración y el cierre. En un consumidor comprueba además la entrada desde el panel, la vuelta a la redacción, la aplicación de la política de micrófono y el catálogo vacío antes de grabar.

## Procedencia del audio

Los quince efectos se distribuyen con su procedencia y licencia CC0 en `resources/podcast/sounds/sources.json`. Las tres bases musicales son piezas originales generadas con Sound para el estudio. La mención CC0 corresponde a los efectos.
