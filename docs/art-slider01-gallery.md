# Galería de fotos con artSlider01

El parámetro `gallery` activa una galería que comparte la pista y el movimiento
GSAP de `artSlider01`. El slider editorial conserva su comportamiento
predeterminado. La muestra está en la categoría Media del showroom, junto al
slider editorial.

## Con un catálogo de idiomas

```php
echo controller('artSlider01', 1, [
    'gallery' => true,
    'items' => 4,
    'header_level' => 2,
]);
```

Para el índice 1 usa el prefijo `artSlider01_01_`. Cada idioma define
`headerPrimary`, `previous`, `next`, `pause`, `resume` y `close` con su
propiedad `text`. Se puede sustituir el encabezado con el slot de confianza
`{header-primary}`. Conserva `headerPrimary` como nombre accesible del visor.

Cada foto, desde `carda` hasta `cardz`, tiene un objeto `carda_img` con
`src`, `width`, `height`, `alt` y `title`. Las claves opcionales
`carda_img_srcset01` a `carda_img_srcset05` son cadenas como
`assets/img/dummy/responsive/dummy01-480.avif 480w`. El texto de
`carda_caption` es el pie. El editor en línea usa estas claves.

## Con fotos de un gestor

```php
echo controller('artSlider01', 2, [
    'gallery' => true,
    'items_data' => $photos,
    'header_level' => 2,
    '{classVar}' => 'detail-photos',
]);
```

Prepara `$photos` en la capa de presentación del módulo. Entrega una lista
ordenada de imágenes ya publicables en el idioma de la página. Cada fila
incluye `src` de la variante mayor, sus dimensiones enteras `width` y `height`
y el texto alternativo `alt`. Admite `title`, `caption` y `srcset` con un máximo
de cinco candidatos separados por comas. Usa rutas públicas o URL HTTP(S).
El visor enlaza la variante mayor y la pista usa las variantes responsive.

La lista prevalece sobre `items`, incluso vacía. Se procesan hasta 50 fotos de servidor. Las galerías del catálogo de idiomas mantienen las 26 claves de la a a la z.
Las fotos sin URL válida, dimensiones de 1 a 20000 o nombre accesible se
omiten. El pie sirve de nombre cuando falta el texto alternativo. Si falta
la colección, el módulo puede entregar `items_data => []` y el recurso no
genera HTML. El encabezado y los controles siguen en el catálogo, con el
índice correspondiente. Las fotos y los pies se editan en el gestor.

## Montaje y actualización

Importa los estilos de `resources/artSlider01` en la vista. Desde una entrada
en `src/js` monta todos los sliders del documento o de un elemento concreto.

```js
import initArtSlider01 from './resources/_artSlider01.js';

const dispose = initArtSlider01(document);
if (import.meta.hot) import.meta.hot.dispose(dispose);
```

Ejecuta `dispose()` antes de sustituir la vista. El inicializador admite
varias galerías y sliders editoriales. Cada instancia tiene sus propios
controles. Las dependencias siguen siendo GSAP, Draggable e InertiaPlugin.
Al actualizar por Composer revisa el grupo `resource:artSlider01` completo
si alguna pieza se ha personalizado. Retira el visor del laboratorio y sus
estilos duplicados una vez sincronizado el grupo. Conserva en el proyecto
los adaptadores de datos y la apariencia de la marca.

## Comprobaciones

- Prueba cero, una, dos, tres y cuatro o más fotos, con relaciones de aspecto
  distintas. Con una foto se conserva el visor y se ocultan los controles
  de desplazamiento. Sin JavaScript funcionan los enlaces a las fotos.
- Prueba arrastre, pausa, reproducción, navegación por teclado y movimiento
  reducido. En el visor recorre la foto con el puntero, el dedo y las
  flechas. Cierra con Escape y con la X. El foco vuelve al enlace de origen.
- En Media comprueba la edición en línea de foto, pie y controles, el cambio
  de idioma y la recarga. Verifica también el desmontaje y el nuevo montaje.
- Ejecuta `php vendor/bin/phpunit tests/Resources/ArtSlider01GalleryTest.php`
  y `node --test tests/Resources/fixtures/art-slider01.test.mjs`.
