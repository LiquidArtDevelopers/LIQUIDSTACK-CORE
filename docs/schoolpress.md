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
4. Revisar textos y composición. Solo el docente ratifica el ejemplar y lo publica. Retirarlo revoca la lectura pública y elimina la URL del mapa. El historial conserva las decisiones de revisión.
