# Índice de publicación común · CORE 1.50

BASE adopta el modo automático. Los consumidores que aún no hayan migrado conservan el comportamiento anterior. En cada proyecto la configuración vive en `App/config/sitemaps.php`.

```php
<?php
use App\Core\Modules\ModuleRuntimeContext;

return [
    'mode' => 'auto',
    'index_path' => '/sitemap_index.xml',
    'providers' => [
        '/catalog-sitemap.xml' => static function (ModuleRuntimeContext $ctx): iterable {
            foreach (Catalog::published($ctx) as $page) {
                yield ['path' => $page->path, 'lastmod' => $page->date, 'alternates' => $page->translations];
            }
        },
    ],
    'aliases' => ['/old-pages.xml' => '/sitemap.xml'],
];
```

Omitir los proveedores y alias que no se usen. Cada fuente devuelve rutas públicas concretas de su dominio. Las traducciones son pares de idioma y ruta relativa a la raíz. La fecha opcional es una modificación real en formato YYYY-MM-DD. Una fuente con caché XML puede devolver directamente el documento urlset. Una fuente sin contenido devuelve una colección vacía. Ante un error debe lanzar una excepción. El índice consulta cada fuente al solicitarlo, sin bucles HTTP ni credenciales de producción en el build. Se aplican las políticas de caché de cada módulo. Si no queda una lectura válida, responde 503 con Retry-After y no-store en vez de anunciar bajas ficticias.

- El build genera el mapa de páginas e idiomas. Definir explícitamente `robots` en la ruta si el HTML de un CMS reemplaza el JSON genérico. Se excluyen rutas privadas, `sitemap => false`, `noindex` y los elementos técnicos. Los proveedores aplican la política editorial de cada elemento.
- Blog, Commerce público y Calendar público con `sitemap_path` se descubren por los selectores de Composer y la configuración del módulo. `exclude` omite módulos del índice conservando sus rutas. `disabled` deshabilita su XML. Los identificadores son blog, commerce y calendar. `omit_paths` excluye rutas redirigidas de las listas y sus alternativos.
- `additional_paths` admite ficheros XML estáticos en public. Para datos que puedan cambiar sin despliegue usar providers. Respetar los límites de 50.000 URLs y 50 MiB por documento. No anidar índices ni combinar orígenes diferentes.
- `publish => false` produce un mapa de páginas vacío y robots sin anuncios. Mantener también noindex HTTP/HTML en las vistas previas y cerrar cualquier otro origen de datos. Proteger siempre el acceso privado en el servidor.
- El índice es físico si solo hay fuentes de fichero. En los demás casos se sirve mediante Application antes de las sesiones. `snapshot => true` permite conservar una copia de compilación para receptores antiguos que la exigen. En ese caso redirigir internamente el índice al controlador **antes** de servir ficheros físicos y comprobar en HTTP que se obtiene el XML actualizado. Un índice gestionado antiguo en el servidor puede tapar el nuevo controlador incluso si no está en el paquete.
- La migración de índices particulares requiere retirar rutas y controladores redundantes, reglas de redirección y validaciones obsoletas de CI. No borrar archivos ajenos. Los alias de transición sirven el cuerpo XML de destino y nunca se anuncian. Los subsitios con otro origen mantienen su índice separado.
- Ejecutar dos veces el build en una copia limpia, revisar robots e inventario, y tras la entrega ejecutar `python vendor/liquidstack/core/tools/check-sitemaps.py https://example.com --baseline urls.txt`. El origen debe ser literal y de confianza. El fichero opcional contiene una URL por línea. Verificar aparte canónicas, idiomas y directivas HTML. Recuperar la versión anterior si faltan páginas públicas sin justificación.
