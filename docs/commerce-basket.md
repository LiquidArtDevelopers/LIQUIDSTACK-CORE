# Cesta reactiva y política de privacidad de Commerce

Ambas funciones son opcionales e independientes. Al sincronizar un proyecto con
Commerce activo se instala `src/js/resources/_commerceBasket.js`. El proyecto
elige si lo inicia. El controlador de la consulta ya puede renderizar el enlace
sin JavaScript. No se requieren migraciones, nuevas rutas ni variables de entorno.

## Activar la cesta

Añade los siguientes atributos al enlace de la consulta del idioma actual.
El ejemplo representa el HTML ya renderizado para una selección vacía. Genera
el contador inicial con la selección de Commerce y traduce los textos en el
catálogo del proyecto. Usa la URL canónica del mismo origen, sin parámetros
ni fragmentos, con el prefijo y la barra final que correspondan.

```html
<a href="/es/consulta" title="Mi selección" aria-label="Mi selección (0)"
   data-commerce-basket
   data-cart-added="Producto añadido"
   data-cart-removed="Producto retirado"
   data-cart-error="No se ha podido confirmar el cambio. Revisa tu selección.">
    Mi selección <span data-commerce-basket-count hidden>0</span>
</a>
```

Desde la entrada de `src/js`, después de cargar el DOM, registra el montaje y
su limpieza junto con los demás recursos del proyecto.

```js
import { initCommerceBasket } from './resources/_commerceBasket.js';

const dispose = initCommerceBasket(document);
if (import.meta.hot) import.meta.hot.dispose(dispose);
```

Si esa misma entrada debe compilar con Commerce desactivado, sustituye el
import directo por una carga opcional de Vite.

```js
const mount = import.meta.glob('./resources/_commerceBasket.js', {
  eager: true,
  import: 'initCommerceBasket',
})['./resources/_commerceBasket.js'];
const dispose = mount?.(document);
if (dispose && import.meta.hot) import.meta.hot.dispose(dispose);
```

El segundo argumento de `initCommerceBasket(document, opciones)` acepta
`cart` y `badge` como nodos si el proyecto necesita sus propios selectores.
`decorateButton(button)` permite preparar un sello en cada control de interés,
también al cambiar los filtros. `decorateAnnouncement(node, success)` permite
dar un tratamiento visual propio a la región de estado. Conserva los mensajes
accesibles y los errores visibles.

Usa los formularios y los atributos `data-commerce-*` de las vistas gestionadas.
El cliente envía una vez el POST de alta o baja y conserva sus campos de
protección. Ajusta `return_to` en la copia enviada para obtener, tras el 303,
la lista completa del idioma actual. Commerce conserva el control de su cookie
HttpOnly. Una respuesta inesperada mantiene el estado anterior y muestra un
aviso. La consulta conserva sus campos y su identificador de operación.

El montaje es único por documento. Al desmontar, ejecuta `dispose()` para
retirar eventos y cancelar peticiones pendientes. Sin montaje, con datos de
navegación incompletos o sin las API necesarias siguen funcionando los
formularios nativos. Las muestras del showroom permanecen fuera del flujo.

## Enlazar la política junto al consentimiento

Reutiliza una clave de enlace existente o crea un objeto traducido por idioma
en el catálogo que carga la página. Adapta el destino a la ruta de cada idioma.

```json
{
  "site_privacy": {
    "text": "Política de privacidad",
    "href": "/es/privacidad",
    "title": "Leer la política de privacidad"
  }
}
```

En la vista gestionada, asigna la clave desde un archivo PHP del proyecto
cargado en el ámbito de la vista, antes de renderizar la consulta.

```php
$commerceInquiryPrivacyLinkKey = 'site_privacy';
```

Si llamas al controlador `sectionCommerceInquiry01` directamente, añade
`'privacy_link_key' => 'site_privacy'` a sus parámetros. Se admiten rutas
locales desde la raíz y anclas simples como `#privacidad`. El título es
opcional. Si faltan el texto o un destino válido solo se conserva la ayuda
habitual. El enlace se renderiza con `data-lang` en la descripción accesible,
fuera de la etiqueta de la casilla. La muestra de Commerce permite probarlo
con un ancla local.

## Verificación

- Comprueba en móvil y escritorio los cambios de selección en catálogo,
  resultados filtrados y ficha, también al volver atrás.
- Retira la última fila de la consulta con teclado. Comprueba el foco, los
  campos ya rellenados y los avisos de error con la conexión interrumpida.
- Verifica la ruta de privacidad en cada idioma y que el enlace no modifica
  la casilla. Prueba la edición del texto en el editor de idiomas.
- Desactiva JavaScript y comprueba los POST nativos y el enlace de privacidad.
- En CORE ejecuta `node --test tests/Commerce/fixtures/commerce-basket.test.mjs`
  y `php vendor/bin/phpunit tests/Commerce`.

## Stock, productos relacionados y fotos

Con Commerce activo incluye `App/app/commerce/CommerceSelection.php`. La
clase `App\CommercePresentation\CommerceSelection` se carga al solicitarla.
Si desactivas el módulo omite también la integración de las vistas.

- `fromCatalog($catalog, $limit)` devuelve los primeros productos y todos
  los identificadores seleccionados. `load($root, $lang, $stock, $_COOKIE)`
  permite pedir esos datos desde otra página. Con `$stock = false` solo
  consulta la selección si existe una cookie de la cesta.
- `related($root, $item, $lang)` devuelve alternativas de la primera página
  del catálogo público que admiten consultas. Excluye la ficha, otras
  rutas e identificadores repetidos. Admite un adaptador y un predicado
  de inclusión opcionales. Un fallo en esta consulta deja la ficha operativa.
- `gallery($media)` selecciona las imágenes adicionales con sus variantes
  públicas, dimensiones, pies y textos alternativos. La salida se puede
  usar en la [galería de artSlider01](art-slider01-gallery.md).

Para mover el foco al primer producto solo al paginar importa
`initCommercePagination` de `_commerce.js`. Llama a la función con el
documento y, opcionalmente, `{ navigation, smoother, gap }`. El menú y la
instancia de ScrollSmoother pertenecen al sitio. Al desmontar la página
ejecuta la función de limpieza devuelta.
