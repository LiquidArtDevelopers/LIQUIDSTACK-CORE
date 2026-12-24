# Tarifas en WebAdmin

Herramienta del módulo WebAdmin que permite editar importes en euros de tablas, textos y formularios existentes. Cada concepto se publica una vez para todos los lugares e idiomas vinculados. Sirve para comunicar precios. Las reservas, la facturación y el cobro quedan fuera de su alcance.

## Activación por proyecto

1. Instalar WebAdmin y sincronizar las rutas, los archivos gestionados y los activos de la versión de Core. Se reutilizan las capacidades y el esquema de Forms.
2. En instalaciones que suministren catálogos al cambiar de idioma mediante un endpoint propio, aplicar `PublishedRates::catalog($root, $catalog, $locale, $decoded)` al objeto JSON antes de entregarlo, como en `App/app/languages.php` de BASE. El SSR de Core y los formularios públicos ya incluyen su integración.
3. Proteger `storage/webadmin/rates/` en el despliegue. Debe estar fuera de la raíz pública, en almacenamiento privado persistente, escribible por PHP y excluido de Git, sincronización destructiva y limpieza de versiones. Incluirlo en las copias de seguridad. Las rutas de almacenamiento rechazan enlaces simbólicos. Mantener el directorio real entre versiones. El almacenamiento necesita bloqueo de archivo y renombrado atómico dentro del mismo sistema de archivos. No instalar en instancias con discos locales divergentes.
4. Declarar los grupos en `App/config/webadmin-rates.php`, propiedad del proyecto. Si falta este archivo, no se registran el menú ni las rutas. No publicar una configuración vacía.
5. Conceder `webadmin.forms.view` para ver Tarifas. También se requieren `webadmin.forms.manage` y `webadmin.forms.publish` para modificar. La ruta aparece en Herramientas, en `/admin/rates` con el prefijo predeterminado. El servidor de publicación vuelve a comprobar sesión, capacidades, CSRF, origen y versión antes de guardar.

## Ejemplo de configuración

Si una tabla pública y la descripción de un formulario muestran «40 € al mes, 400 € por el curso», se puede vincular el mensual y calcular un total de diez meses.

```php
<?php
$slots = ['month', ['month' => 10]];
$targets = [];
foreach (['es', 'eu'] as $lang) {
    $targets['catalog:home'][$lang]['moduleEditorialTable01_00_table.text'] = $slots;
    $targets['form:training'][$lang]['blocks.fees.rows.0.1'] = $slots;
}
return [
    'training' => [
        'category' => 'Cursos',
        'label' => 'Escuela',
        'items' => ['month' => 'Mensualidad'],
        'targets' => $targets,
    ],
];
```

- Usar claves estables para grupos y conceptos. Los destinos son una entrada `clave.text` de un catálogo o una ruta dentro de `copy[idioma]` de un formulario. El propietario del formulario es el archivo o la versión publicada si se adoptó en Admin. Un borrador no sustituye al contenido publicado.
- Cada lista debe coincidir con los importes del texto en el mismo orden. Las etiquetas HTML y sus atributos se ignoran al detectar importes. Se admiten importes de hasta seis enteros y dos decimales, coma o punto, sin separadores de miles. Una celda «Gratis» o «Doan» representa cero. «A consultar» o «Kontsultatu» se conserva sin precio hasta publicar una cantidad.
- Repetir un identificador en destinos distintos mantiene un único precio. Una cantidad calculada combina conceptos con multiplicadores enteros de 1 a 1000. El panel muestra los totales y el servidor los recalcula en céntimos. Cada destino completo solo puede pertenecer a un grupo.
- Cuando los textos originales contienen precios diferentes para un mismo concepto, Tarifas muestra la diferencia. Dejar el campo vacío conserva los importes de origen. Introducir y confirmar un valor para esa fila los unifica. La publicación de otra fila no corrige discrepancias automáticamente.
- Si se renombra una clave, cambia el orden de los importes o se reorganiza un recurso, revisar también el mapa y las publicaciones vigentes. Antes de retirar un concepto con un cambio publicado, usar «Usar origen» y confirmar. Las claves de destino son un contrato de contenido, no identificadores que se puedan reciclar.

## Publicación y recuperación

El índice permite buscar grupos por nombre o categoría. El detalle muestra el origen por idioma, el importe efectivo y la revisión. Para publicar, cambiar el importe, elegir «Revisar cambios» y confirmar. «Deshacer» y «Descartar» afectan a los cambios sin publicar. «Usar origen» retira una sustitución después de revisarla y publicarla. Las últimas diez versiones por grupo se pueden consultar para volver a introducir importes concretos.

Se guarda `storage/webadmin/rates/published.json` mediante un bloqueo exclusivo y sustitución atómica del archivo. Cada revisión incluye la identidad pública del editor, la fecha UTC, los importes, el mapa de cambios y la huella de las cantidades originales. No se almacenan datos de inscripciones. Para restaurar una copia íntegra, suspender escrituras y recuperar el archivo privado junto con la versión compatible de los catálogos y formularios.

Si alguien ya publicó cambios o cambió el contenido de origen, una versión anterior no puede sobrescribirlo. Volver a abrir el grupo para comparar. Un cambio en la secuencia de importes impide aplicar la sustitución a ese campo del catálogo. En un formulario, una fuente incompatible bloquea la proyección para evitar aceptar una inscripción con un precio obsoleto. Restaurar los destinos que falten y revisar los cambios anteriores desde Tarifas. Los formularios abiertos antes de una actualización deben recargarse y revisar los importes antes del envío.

En el editor en línea se puede modificar el texto que acompaña a un importe gestionado. Se conserva la cantidad de origen en el archivo o registro de Forms. El cambio del propio importe publicado se gestiona desde Tarifas. Las alteraciones incompatibles devuelven un conflicto.

## Pruebas

Ejecutar `php vendor/bin/phpunit --configuration phpunit.xml.dist tests/WebAdmin/Rates tests/WebAdmin/Http/WebAdminShellActiveSectionTest.php` con PDO SQLite habilitado. Las pruebas utilizan almacenamiento temporal, una sesión simulada y una acción local sin envío de correos.
