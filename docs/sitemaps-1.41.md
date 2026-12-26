# Publicación de mapas y rutas multilingües

## Actualizar sin sustituir el router

Revisar el plan de Composer en una copia limpia del proyecto. La única plantilla gestionada que cambia en esta versión es `App/tools/build-sitemap.php`. Si tiene personalizaciones, comparar las diferencias con la fuente distribuida antes de incorporarlas. Los cambios de configuración pertenecen al consumidor. La instalación no requiere cambios en el esquema de datos.

Las rutas de páginas en `App/config/routes/get.php` son literales. Con el idioma principal en castellano, `ES_SIMPLIFICADO=1` permite que la portada sea `/`. Si `LANG_DEFAULT_PREFIX=1` el interior será `/es/equipo`. Si es `0` será `/equipo`. `URL_TRAILING_SLASH=1` añade la barra final a las páginas públicas. Las rutas de fichero y endpoints mantienen sus contratos. Aplicar los mismos valores en los perfiles de desarrollo y producción, el registro de rutas, el selector y los enlaces internos. Las traducciones desiguales requieren `translation_key` compartida solo por variantes del mismo contenido.

El build comprueba la correspondencia cuando el proyecto opta por las políticas explícitas. Ante `sitemap.route_policy_mismatch`, revisar la clave literal indicada y su variante de idioma. No intentar solucionar la discrepancia sustituyendo texto en el XML generado.

## Índice opcional del proyecto

Los proyectos nuevos de BASE incluyen `App/config/sitemaps.php`. Para adoptar el mismo contrato en proyectos existentes sin un índice propio, crear el archivo con la siguiente configuración.

```php
<?php
return [
    'index_path' => '/sitemap_index.xml',
    'additional_paths' => [],
];
```

El mapa estático incluye solo rutas concretas aptas para publicación. El índice añade los mapas de Blog, Commerce público y Calendar según la configuración y los selectores de Composer. Añadir XML propios ya operativos a `additional_paths`, por ejemplo `/maps/services.xml`. Mantener `robots.txt` y la configuración del servidor coherentes tras retirar un módulo. El constructor no elimina declaraciones ajenas ni borra índices o mapas de idiomas previos.

Para conservar un índice histórico servido desde PHP, omitir `index_path` y usar `App\Core\Seo\SitemapIndex::render($origin, $path, $children)` en el controlador del proyecto. Todos los hijos deben devolver XML con HTTP 200 directamente en su URL del mismo sitio. El constructor rechaza sobrescribir índices sin su marca o tapar un controlador con otro archivo. Revisar la raíz pública al actualizar instalaciones que ya contienen artefactos de otra herramienta. Excluir el índice del caché prolongado del alojamiento.

## Calendar

En el archivo propio `App/config/modules/calendar.php` añadir `'sitemap_path' => '/calendar-sitemap.xml'` cuando la agenda ya esté habilitada con `public_enabled`. El proveedor utiliza las mismas rutas, idiomas, estado editorial y controles de esquema que las vistas. WebAdmin es suficiente. El mapa incluye las series canceladas que siguen visibles, las páginas históricas y las categorías con publicaciones. Excluye borradores, vistas filtradas, colecciones y variantes sustentadas solo en contenido de respaldo. En desarrollo queda vacío y no consulta la base. Dejar la clave sin declarar si la agenda solo sirve para gestión interna o el proyecto publica sus propias secciones dinámicas.

El adaptador del proyecto puede solicitar `CalendarSitemap::current($context)->render('events')` y `render('categories')` por separado. El proveedor PDO usa paginación por identificador, sin el límite de la interfaz de 2.000 eventos. Los directorios siguen el límite de Calendar. Al superar los límites del protocolo de 50.000 entradas o 50 MiB, el generador falla explícitamente. Dividir el inventario antes de alcanzar ese volumen.

## Comprobar antes de activar

1. Usar el perfil de producción en una copia de compilación. Comprobar que la raíz HTTPS es la prevista. Una raíz de desarrollo local se rechaza. Si se declara un host de producción explícito, se utiliza en todos los XML estáticos y en robots.
2. Ejecutar `php App/tools/build-sitemap.php` dos veces y comparar los artefactos. Cotejar cada pareja de idioma con las canónicas servidas por GET y el cambio reactivo.
3. Probar GET y HEAD de cada XML sin seguir redirecciones. En un dominio nuevo mantener la vista previa fuera del índice. Las URL con autenticación, las rutas de plantilla y las páginas sin permiso editorial deben quedar fuera del XML.
4. Si el proyecto cambia de estructura, conservar un inventario de las URL anteriores con los destinos de las redirecciones permanentes y repetir las pruebas tras publicar.
