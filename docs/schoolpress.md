# SchoolPress

## Activación

Con WebAdmin activo, el proveedor SchoolPressProvider registra el periódico solo cuando existe App/config/schoolpress.php. La configuración devuelve un array con identity (name, shortName, school, tagline, theme), latitude y longitude. Las rutas de imagen badge y title son opcionales. La cabecera, el logo y el tema pueden cambiarse desde el equipo docente. El diseño inicial incluye euskera y castellano y los temas baserri y espacio. El editor del alumnado empieza en euskera.

Para conservar el menú de la web, el proyecto puede añadir una clave `navigation` en la configuración. Es una función anónima sin parámetros que devuelve HTML de confianza en `head` (CSS y módulos JS del mismo origen) y `menu` (elementos al final de la cabecera). Se ejecuta en la hemeroteca, los números y la entrada del alumnado, al margen de la sesión de la web. No debe abrir sesiones ni cargar el editor. La redacción retira el menú al entrar y lo recupera al salir. Sin esta clave se mantiene la cabecera autónoma.

El servidor necesita PDO SQLite, GD con WebP para personalizar el logotipo y una carpeta privada escribible junto al almacén de Media. Incluir schoolpress/ en las copias privadas, con una instantánea consistente de schoolpress.sqlite. No compartir esa carpeta entre centros. No guardar PIN en ficheros ni usar bases de demostración. La previsión usa Open-Meteo con las coordenadas del colegio y caché del servidor.

Copiar los recursos estáticos de resources/schoolpress/ui a public/assets/egunkaria, excluyendo index.html. La plantilla se procesa en PHP. Aportar los dibujos de la escuela, tipografías y las distribuciones locales de GSAP, Draggable, InertiaPlugin y Flip. Aginaga lo hace con scripts/schoolpress-assets.mjs durante el build.

Registrar SchoolPress::sitemap como proveedor en App/config/sitemaps.php para /sitemap-egunkaria.xml. El índice contiene la hemeroteca /egunkaria/ y solo los números publicados. El lector funciona sin sesión. Las direcciones privadas quedan fuera del mapa.

## Uso

1. Entrar desde WebAdmin en Periódico escolar, con el permiso webadmin.access. Las cuentas de familias son independientes.
2. En Taldea, asignar un PIN a cada animal, habilitarlo y elegir quién puede maquetar. Abrir la redacción con el interruptor de acceso. Cerrar la redacción invalida las sesiones de los alumnos.
3. En /egunkaria/ikasleak/ el alumnado crea noticias y entrevistas, las envía para revisión y maqueta trabajos aprobados. Tres errores de acceso activan una espera. El docente puede consultar los fallos y desbloquear un animal.
4. Pulsar **Berrikusi** para actualizar la bandeja de textos y números. **Bidali irakasleari** coloca el trabajo en esa bandeja interna. No envía un correo. El alumnado puede consultar las correcciones en **Nire lanak**.
5. Revisar textos y composición. Solo el docente ratifica el ejemplar y lo publica. Retirarlo revoca la lectura pública y elimina la URL del mapa. El historial conserva las decisiones de revisión.

El animal identifica un perfil persistente. Cambiar el PIN cierra sus sesiones y conserva los trabajos y las notas. Si otra persona necesita un espacio independiente, asignarle otro animal.

Al cargar WebAdmin, el menú y el escritorio muestran los textos enviados y los números pendientes de revisión. Si no queda trabajo pendiente, el contador desaparece. Se consulta únicamente el recuento en modo lectura. La consulta no crea el periódico ni avisa por correo.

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
