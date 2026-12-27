# Fondo WebGL de sectionParticles02

Esta sección dibuja un disco de acreción, estrellas y nebulosas en un único
lienzo decorativo. No depende de imágenes, paquetes gráficos, consultas ni
rutas HTTP propias. Para una narración por pasos asociada al desplazamiento
de la página se mantiene `sectionParticles01`.

## Uso

El ejemplo de `App/views/showroom/_particles.php` pertenece a la categoría
`particles` en `/showroom` y `/templates`. En una vista de proyecto, utiliza un
índice distinto para cada sección que necesite traducciones propias.

```php
echo controller('sectionParticles02', 2, [
    'hole_x' => 0.7,
    'hole_y' => 0.55,
    'nebula1_color' => '#153f77',
    'disk_rotation_speed' => -5,
    'mouse_influence' => 0.06,
]);
```

Hidrata el slug de la vista con `php App/tools/update-languages.php <slug>`.
En el ejemplo, la entrada `sectionParticles02_02_headerPrimary` es el título
obligatorio y `sectionParticles02_02_p` el párrafo opcional.
`sectionParticles02_02_pause` y `sectionParticles02_02_play` nombran la acción
del botón. Cada clave contiene un objeto con la propiedad `text`, se escapa
en el renderizado y conserva el vínculo del editor en línea. El título vacío
omite la sección. Si falta alguna etiqueta de reproducción se muestra una
imagen fija. Los textos del botón forman un grupo editable solo en desarrollo.

El encabezado natural es H2. Se admite `header_level` entre 2 y 6 y una clase
CSS adicional mediante `{classVar}`. El slot opcional `{content}` o `content`
añade una acción debajo del párrafo. Pasa únicamente HTML fiable de un enlace
o módulo neutro, sin encabezados ni secciones, nunca texto de origen externo.

Desde una entrada en `src/scss` carga `@use './resources/sectionParticles02';`.
En la entrada JS de esa página, con el DOM montado, usa el inicializador.

```js
import initSectionParticles02 from './resources/_sectionParticles02.js';

const dispose = initSectionParticles02();
if (import.meta.hot) import.meta.hot.dispose(dispose);
```

También se acepta una raíz de la sección o un contenedor. Antes de retirar
HTML dinámico, invoca `dispose()` para cancelar fotogramas, desconectar
observadores y liberar los objetos y contextos gráficos. La limpieza se puede
repetir. Remontar una instancia reemplaza solo a su propietario anterior.
Sin JS o sin WebGL siguen disponibles el texto y las acciones propias de la
vista sobre un fondo CSS. Al retirar la llamada PHP y los imports, la sección
queda desactivada.

## Controles visuales

Las opciones PHP usan guiones bajos. Se admiten los nombres originales de
LAB entre llaves y con guiones, como `{hole-x}`. Estos últimos tienen prioridad
si se envían ambas formas. Los valores numéricos finitos se limitan al rango
de cada control. Un valor vacío, mal formado o infinito recupera el valor
inicial. Los radios admiten intervalos separados para mantener el interior
siempre por debajo del exterior. Las coordenadas se miden desde el borde
izquierdo e inferior respectivamente. Cero en `mouse_influence` desactiva el
arrastre.

| Opción | Inicial | Valores |
| --- | --- | --- |
| `black_hole_mass` | `0.4` | 0.1 a 1.25 |
| `gravitational_lensing` | `2.4` | 0.5 a 3 |
| `doppler_strength` | `1` | 0 a 2 |
| `disk_inner_radius` | `4.1` | 2 a 5 |
| `disk_outer_radius` | `14.5` | 6 a 20 |
| `disk_brightness` | `5` | 0.5 a 5 |
| `disk_temperature` | `50` | 1 a 50 |
| `temperature_falloff` | `5.22` | 0.25 a 15 |
| `disk_edge_softness_inner` | `0.18` | 0 a 0.5 |
| `disk_edge_softness_outer` | `0.5` | 0 a 0.5 |
| `turbulence_scale` | `1.81` | 0.1 a 2 |
| `turbulence_stretch` | `0.75` | 0.1 a 10 |
| `turbulence_sharpness` | `7.4` | 0.1 a 10 |
| `disk_rotation_speed` | `-8.7` | -20 a 20 |
| `turbulence_cycle_time` | `5` | 5 a 30 |
| `turbulence_lacunarity` | `3` | 1.2 a 4 |
| `turbulence_persistence` | `0.8` | 0.1 a 0.98 |
| `stars_enabled` | `true` | `true` o `false` |
| `star_background_color` | `#020816` | `#RGB` o `#RRGGBB` |
| `star_density` | `0.1` | 0.004 a 0.18 |
| `star_size` | `1.2` | 0.6 a 2.5 |
| `star_brightness` | `0.1` | 0.05 a 3 |
| `star_drift` | `0.04` | -1.5 a 1.5 |
| `nebula_enabled` | `true` | `true` o `false` |
| `nebula1_scale` | `2` | 0.5 a 10 |
| `nebula1_density` | `0.5` | -1 a 1 |
| `nebula1_brightness` | `0.08` | 0 a 1 |
| `nebula1_color` | `#113844` | `#RGB` o `#RRGGBB` |
| `nebula2_scale` | `5.5` | 0.5 a 12 |
| `nebula2_density` | `0.05` | -1 a 1 |
| `nebula2_brightness` | `0.21` | 0 a 1 |
| `nebula2_color` | `#1b214a` | `#RGB` o `#RRGGBB` |
| `bloom_strength` | `0.68` | 0 a 3 |
| `bloom_radius` | `0.2` | 0 a 1 |
| `bloom_threshold` | `0.4` | 0 a 1 |
| `step_size` | `1` | 0.2 a 3 |
| `lens_chroma` | `0.16` | 0 a 1 |
| `hole_x` | `0.68` | 0.08 a 0.92 |
| `hole_y` | `0.52` | 0.08 a 0.92 |
| `mouse_influence` | `0.06` | 0 a 0.2 |

## Verificación y adopción desde LAB

- Compara la versión local con el plan de sincronización de CORE. Conserva los
  cambios propios en un modificador o en la vista y sustituye los cuatro
  ficheros experimentales homónimos con el grupo `resource:sectionParticles02`.
- Retira solo la antigua demostración de ese recurso en `_local.php` y sus
  imports e inicialización en `src/js/showroom/local/particles.js`. Si el hook
  local mantiene otros ejemplos, conserva el fichero. La entrada canónica
  carga el recurso únicamente en su categoría.
- Verifica la hidratación de `templates` y del slug de cada vista usuaria en
  todos los idiomas. Desde el editor modifica el título y las etiquetas,
  guarda, recarga y vuelve a comprobarlos tras cambiar de idioma.
- En móvil y escritorio comprueba el scroll nativo, el arrastre dentro del
  lienzo y el acceso al botón con Tab y Enter. La preferencia de movimiento
  reducido inicia la imagen en pausa. El botón permite reanudarla de forma
  expresa. Al salir del viewport o al ocultar el documento cesan los
  fotogramas. El lienzo se limita a 480 000 píxeles, 2048 por eje y unos
  30 dibujos por segundo.
- Las pruebas de `SectionParticles02ContractTest`, la simulación de fallos
  de `tests/Resources/fixtures/section-particles02.test.mjs` y la hidratación
  en `UpdateLanguagesTest` cubren el contrato de presentación y el ciclo de
  vida. Comprueba visualmente el resultado con una GPU real al adoptar.
