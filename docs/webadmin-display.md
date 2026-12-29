# Calendarios y documentos por página

El proyecto define dónde se usan los recursos. WebAdmin permite cambiar su contenido sin editar las vistas. Cada dirección concreta recibe su propia entrada, aunque comparta plantilla. Los dos idiomas pueden tener selecciones diferentes. Un bloque puede ocultarse sin retirar sus documentos ni sus eventos.

## Instalación

En `App/config/webadmin-resources.php`, genera una entrada por ruta a partir del catálogo de páginas o del registro de colecciones. Usa la dirección canónica sin parámetros y una clave estable por bloque. Para documentos activa `generic` en la configuración existente de Documentos. Usa `public_library` para la biblioteca abierta y `private.audiences` para compartir PDF desde Accounts.

```php
return [
    'categories' => ['normas' => 'Normativa', 'actas' => 'Actas'],
    'documents' => [
        ['path' => '/club/', 'id' => 'consulta', 'source' => 'public',
         'placement' => 'fixed', 'categories' => ['normas'], 'label' => 'Club'],
        ['path' => '/socios/', 'id' => 'archivo', 'source' => 'private',
         'placement' => 'dated', 'categories' => ['actas'], 'label' => 'Socios'],
    ],
    'calendar' => [
        ['path' => '/eventos/', 'id' => 'agenda', 'label' => 'Agenda'],
        ['path' => '/natacion/', 'id' => 'agenda', 'label' => 'Natación', 'categories' => ['natacion']],
    ],
];
```

En Calendario usa `agenda` para el índice de la colección. Para un carrusel pasa la ruta y el identificador al constructor de la consulta. Los límites de una colección se aplican además del filtro del panel. Una intersección vacía oculta los resultados. El cambio de mes y los enlaces de categoría conservan el filtro. La publicación y el mapa de fichas de eventos se gestionan aparte.

En Documentos usa siempre la fuente fijada por el servidor. Ejemplo para una vista privada que ya ha validado la sesión y los permisos de la cuenta.

```php
$allowed = FamilySchoolDocuments::all($root, $principal);
$files = ResourceSettings::documents($root, '/socios/', 'archivo', 'private', $allowed);
$groups = DocumentLibrary::split($files);
```

Para la biblioteca abierta usa exclusivamente `PublishedSchoolDocuments::library($root)` con `source` igual a `public`. El paso anterior solo descarta elementos. El localizador de descargas vuelve a comprobar permisos. En la presentación se puede pasar la colección o cada grupo por separado a `DocumentLibrary::render`. Si un sitio conserva otro localizador, su adaptador debe proporcionar registros previamente autorizados con `id`, `source`, `categories` y `placement`.

## Uso y persistencia

Gestiona las etiquetas en **Categorías de documentos**. Su identificador estable permite cambiarles el nombre. Las categorías de cuentas gestionan destinatarios de forma independiente. En **Documentos en la web** elige la página, la visibilidad y si aparecen fijos, fechados o ambos. Filtra por inclusión, exclusión o un documento concreto. Al retirar ese archivo el bloque queda vacío. Para ocultar un PDF público también a quien conserva un enlace directo es necesario retirarlo de su biblioteca.

En **Calendarios en la web** se puede elegir cualquier combinación de hasta 32 categorías de eventos o todas. Para cada idioma se usan los identificadores de las categorías originales.

Las preferencias se guardan en la raíz privada compartida de Documentos, en `.webadmin-display.json`. Usa `LIQUIDSTACK_WEBADMIN_SCHOOL_DOCUMENTS_ROOT` o la carpeta hermana de Media que establece WebAdmin. La escritura requiere el permiso de gestión y publicación de Calendario, una sesión y un formulario vigente. En Documentos se exigen además los permisos de Media, y para las bibliotecas dirigidas los de gestión de cuentas. Dos ediciones simultáneas producen un aviso de conflicto.

En ausencia del manifiesto se conserva el comportamiento anterior de Calendario. Las bibliotecas nuevas requieren una instancia registrada.
