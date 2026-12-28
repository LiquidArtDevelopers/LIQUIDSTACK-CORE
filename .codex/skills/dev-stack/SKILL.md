---
name: dev-stack
description: "Desarrollo y mantenimiento de proyectos LiquidStack PHP/Vite: arranque con npm run lad, HMR, integración de backend propio, aislamiento de tablas, creación o mejora de recursos, templates, vistas/snipers, controladores PHP, placeholders, data-lang, JSON de idiomas, SCSS, JS, items variables, jerarquía semántica, hidratación y promoción posterior a liquidstack/core. Usar cuando Codex deba crear, refactorizar, revisar o registrar recursos y lógica de renderizado de un stack consumidor."
---

# Dev Stack

## Fragmentos entregados para el head público

Para instalar o verificar CookieLAD y Google Tag Manager, aplicar
`liquidstack-cookielad-gtm`. Usar `PublicHeadTags` con `GTM_ID`,
`COOKIE_LAD_KEY` y `COOKIE_LAD_COLOR` en el entorno privado. Los proyectos
nuevos empiezan con las integraciones desactivadas. El responsable del
contenedor gestiona las condiciones de Analytics en GTM.

Cuando el cliente entregue un fragmento literal, conservar los atributos,
identificadores y llamadas. Comprobar duplicados y localizar el head común
antes de editar. En BASE, `App/includes/_globalHead.php` prepara
`$headScriptNonceAttribute` para las respuestas con CSP. Colocar los scripts
que necesiten ese atributo después de calcularlo. Si el encargo exige copia
literal, informar del bloqueo y obtener autorización antes de adaptar las
etiquetas. Con autorización, usar `<script<?= $headScriptNonceAttribute ?>>`
también para el bloque inline. El atributo se omite si la vista carece de
nonce. Conservar el resto del código. No reescribir HTML recibido del editor.

Separar el código de carga, las preferencias del gestor de consentimiento y la
configuración de etiquetas del cliente. Mantener el panel y las pantallas de
acceso privadas independientes del head de marketing. Consultar la sección
«CSP de las páginas públicas» de `liquidstack-module-operations`.

### CookieLAD y Google Tag Manager

En proyectos con CookieLAD, incluir su loader oficial una sola vez en el head
público, sin condicionar la carga a entorno, ruta, cookies, consentimiento o
GTM. Al pasar de previo a dominio final, validar la clave pública para el
origen efectivo: comprobar `valid` y `domain`, no solo el HTTP 200. Reutilizar
la clave del dominio si existe. Comprobar el banner en estáticas, listado y
ficha del Blog con el nonce de cada respuesta, sin rebajar la CSP.

Cuando el cliente delegue Analytics en GTM, mantener independiente el fragmento
de su contenedor. CookieLAD comunica las preferencias y GTM decide qué etiquetas
disparar. No añadir Analytics directo, listeners de bloqueo, eventos duplicados
ni una segunda política de consentimiento. Si falta el identificador de GTM,
pedirlo. Diferenciar la descarga del contenedor de las peticiones de medición;
si estas se anticipan al permiso, informar sin editar GTM por cuenta propia.

## Preparación

Al instalar BASE, deja que Composer publique las skills de CORE. Antes del
primer cambio de la aplicación, revisa el `AGENTS.md` del consumidor y lee
la versión instalada de esta skill y las específicas de los módulos usados.
Si aún faltan, revisa la instalación y la sincronización de Composer antes
de empezar a maquetar. Repite esta lectura al cambiar de versión de CORE.

1. Antes de crear o modificar componentes, leer las instrucciones del
   repositorio y aplicar las skills globales y del stack que correspondan.
   Usar las guías vigentes sin depender de documentos antiguos en la raíz.
2. Ejecutar `git status --short` antes de editar y preservar cambios ajenos.
3. Verificar la firma vigente de `controller()` y `resolve_header_levels()` en `src/Core/Support/helpers.php` o en el paquete instalado. Si una guía antigua contradice el helper real, seguir el código vigente y corregir la guía del proyecto.

## Arranque y extensiones en cualquier consumidor

1. Conservar los scripts de BASE y el ciclo de desarrollo de CORE, también
   al migrar una SPA o al añadir un backend propio. `npm run lad` ejecuta
   `node scripts/swap-env.mjs development && node App/tools/liquidstack-dev.mjs`.
   El supervisor inicia PHP y Vite juntos, reserva puertos y publica los
   orígenes efectivos. Usar la URL de PHP que imprime. Conservar el router
   de desarrollo, `public/index.php`, los perfiles y el ciclo de
   `prebuild` y `build`. Añadir pasos de proyecto mediante hooks separados.
2. En desarrollo usar la integración de assets del stack. Si la vista tiene
   una cabecera propia, resolver `liquidstack_dev_vite_origin()` para
   `/@vite/client` y la entrada de la vista. Reservar el manifiesto compilado
   para producción. Evitar puertos fijos, servidores paralelos y dependencias
   de una compilación previa. Probar los dos procesos con puertos ocupados,
   una edición Sass por HMR, la carga de fuentes y un build de producción.
3. Mantener el dominio propio bajo `App/<Proyecto>/<Área>`, con adaptadores
   pequeños en los puntos de extensión del consumidor y comandos CLI fuera
   de la raíz pública. Documentar sus responsabilidades y pruebas. Mantener
   libres de reglas del cliente los archivos gestionados y los módulos CORE.
4. Usar el perfil de conexión del stack y las migraciones oficiales de los
   módulos activos. Reservar sus prefijos y registro de migraciones para CORE.
   Aislar las extensiones con prefijo, esquema, plan y comprobación propios.
   Si dependen de claves foráneas del stack, compartir la base del proyecto.
   Si requieren otros permisos o un ciclo de vida independiente, considerar
   otra base. Validar destino, copia y plan antes de modificar producción.

## Desarrollo antes y después del primer despliegue

1. **Proyecto sin hosting.** Trabajar íntegramente en local. Usar la base,
   Media, WebAdmin y las rutas de cuentas del proyecto local según los módulos
   activos. Mantener el correo de prueba aislado y el acceso compartido
   desactivado. Se puede maquetar y preparar contenido sin un dominio activo.
2. **Primer despliegue solicitado.** Si el encargo incluye el traslado de
   contenido, seguir [la promoción coordinada de la base y Media](../liquidstack-module-operations/references/production-db-media-promotion.md).
   Coordinar el código con las guías de despliegue y GitHub Actions.
3. **Producción operativa.** Mantener código, Vite y HMR locales. Configurar
   [la consulta de producción y el acceso al dominio real](../liquidstack-module-operations/references/shared-production.md).
   Reservar las pruebas con escrituras para datos y almacenamiento aislados.
   Los cambios editoriales respetan el estado de publicación y no requieren push.

## Orden de decisión obligatorio para cada componente

1. **Recurso existente.** Revisar el showroom y el código de su familia.
   Probar primero el recurso de CORE con sus parámetros y slots disponibles.
2. **Recurso existente con modificador SCSS.** Si solo cambia la presentación,
   mantener el HTML, el controlador y el comportamiento del recurso. Aplicar
   el modificador en la hoja de la vista si es exclusivo de ella. Si la misma
   adaptación se repite en varias vistas, extraer un parcial acotado a la
   raíz del recurso e importarlo con `@use` desde las vistas afectadas.
   Para variantes comunes a casi todo el sitio, cargar ese parcial una sola
   vez desde `src/scss/_global.scss`. Conservar la clase de variante y
   comprobar una vista que deba seguir usando el estilo original.
3. **Recurso nuevo en LAB.** Solo si falta una capacidad estructural o funcional,
   explicar qué recurso se evaluó y qué no cubre. Seguir el contrato de
   LiquidStack desde el primer cambio para poder promoverlo después a CORE.

## Construir sobre BASE

- Antes de personalizar, comprobar la vista de referencia, el showroom y
  las entradas globales de JS y SCSS. Conservar su forma de composición, el
  editor, los idiomas, la navegación y los efectos que trae la instalación.
  No sustituir el arranque por una implementación paralela al cambiar de diseño.
- Verificar ScrollSmoother (`_gsapScroll.js`, `#smooth-wrapper` y
  `#smooth-content`), el círculo y las ondas de clic
  (`_createCursorTraking.js`, `_createCursorRippleEffect.js`, `cursorTracking`
  y `rippleCursor`). Mantenerlos en las entradas compartidas, una vez, también
  en las páginas públicas. Respetar dispositivos táctiles y movimiento reducido.
  Al retirar o sustituir un comportamiento por petición del proyecto,
  documentar el motivo y comprobar las demás vistas.
- Por cada recurso, tomar el snippet configurable del showroom, identificarlo
  con un comentario corto en la vista y llamar a `controller()`. El
  controlador prepara los placeholders del template. Usar sus parámetros y
  slots, sin reproducir el HTML en la vista ni inventar argumentos.
- Seguir el enlace de la ruta a `src/js/<vista>.js` y a su SCSS. En esa hoja
  importar `global` y los recursos propios con `@use './resources/<nombre>'`.
  Registrar el JS y su inicialización cuando haya comportamiento. Comprobar
  también los hijos inyectados. Si ya se cargan globalmente, evitar duplicados.
  Mantener los originales gestionados y el ciclo de Vite de BASE.

## Ciclo de recursos en proyectos derivados de BASE

1. **Reutilizar CORE primero.** Aplicar el orden anterior. Si basta un recurso
   existente, validar la integración según la sección «Validación».
2. **Desarrollar en el consumidor como LAB.** Si falta una capacidad, distinguir
   lo específico del proyecto de una mejora reutilizable. Aplicar en ambos casos
   el contrato completo de esta skill desde la primera versión. Seguir las
   convenciones de nombres, firma, placeholders e imports de la familia. Separar
   la marca, el contenido y las integraciones del cliente. Mantener intactos
   los originales gestionados y `vendor/liquidstack/core`.
3. **Registrar y validar en el showroom local.** Para recursos nuevos o
   ampliados, usar `App/views/showroom/_local.php` por categoría y, cuando
   proceda, `src/js/showroom/local/<categoria>.js` para estilos e inicialización.
   Probar la categoría en `/showroom` y su alias `/templates`, y el recurso
   en la vista real. Verificar hidratación y edición inline en los idiomas activos y
   el resultado en móvil, tableta y escritorio.
4. **Promover a CORE lo reutilizable.** Una vez validado y con autorización,
   seguir `liquidstack-resource-migration` para trasladar el recurso completo,
   su ejemplo genérico y sus pruebas. Verificar su instalación en un consumidor
   limpio y la actualización de uno ya personalizado. Lo exclusivo del cliente
   permanece en su proyecto. Verificar los dos casos de compatibilidad de abajo.
5. **Actualizar los consumidores y verificar la integración.** Cuando se
   autorice la actualización a la versión publicada, comprobar también el
   proyecto donde nació el recurso. Revisar el plan de sincronización y las
   copias locales preservadas. Resolver las diferencias antes de sustituir
   una copia local. Confirmar que se usa la versión gestionada por
   CORE y retirar solo las piezas de LAB ya sustituidas. Repetir las pruebas
   del paso 3 sin duplicar ejemplos, imports ni inicializaciones y comprobar
   que se conservan el contenido, el diseño y la funcionalidad del proyecto.

### Cuando varios proyectos comparten CORE

Antes de crear una variante, comprobar qué versión usa el proyecto en
`composer.lock`, cuál tiene instalada y qué incluye la última etiqueta. El
proyecto donde nació una mejora puede seguir usando una versión anterior.
Identificar el propietario de cada pieza antes de actualizar.

| Pieza | Dónde mantenerla |
| --- | --- |
| Componente, ciclo JS, editor, proveedor común y demostración neutra | CORE y sus pruebas de instalación |
| Arranque de un proyecto nuevo, configuración de ejemplo y composición de referencia | BASE |
| Marca, modificadores, rutas públicas, adaptadores, permisos y datos reales | Consumidor |

Si una mejora alcanza a varios proyectos, seguir «Laboratorios en paralelo»
de `liquidstack-resource-migration`. Probar tanto la primera instalación como
una actualización que ya tenga variantes locales. Conservar las extensiones
del proyecto en los puntos de carga de Vite y en el servidor.

## Backend modular y compatibilidad

- Cada recurso con lógica de servidor debe identificar un fichero de soporte
  independiente, su entrada y el modelo de datos que recibe la vista. Un
  servicio genérico puede atender varias variantes de la misma familia.
  Mantener separados los adaptadores de cada dominio. La cabecera, el pie,
  el bootstrap y los helpers globales no son contenedores de lógica de negocio.
- Un módulo opcional declara sus dependencias, rutas, permisos, configuración,
  migraciones y recursos en los puntos de extensión del stack. Cargar su
  soporte solo cuando se use. Al desactivarlo, el resto del sitio debe poder
  arrancar sin sus clases, consultas, enlaces, acciones ni inicializadores.
  Comprobarlo en un entorno de prueba sin tocar los datos del cliente.
- Preparar LAB para su promoción desde el primer cambio. Mantener compatibles
  los snippets, parámetros, claves de idioma, valores por defecto y contratos
  anteriores. Hacer optativas las nuevas capacidades. Una ruptura requiere
  plan de migración, versión adecuada y pruebas antes de publicar.
- En la promoción, ensayar en BASE limpia y en un consumidor de prueba con
  personalizaciones y módulos opcionales activados y desactivados. Probar
  instalación, actualización, segunda sincronización sin cambios, vistas
  anteriores, estilos, efectos, editor y showroom. Comprobar que se preservan
  configuración, rutas, contenidos y secretos locales. Registrar los resultados
  y lo pendiente según `liquidstack-resource-migration`.

## Modelo del stack

El contenido se resuelve por URL e idioma. La aplicación carga los JSON de la ruta como variables-objeto globales y la vista invoca recursos con `controller()`. Cada controlador carga un template HTML, reemplaza placeholders y devuelve el HTML renderizado.

En desarrollo, Vite puede ejecutar automáticamente la sincronización de
idiomas al cambiar PHP. La hidratación normal es aditiva: añade claves y
propiedades ausentes, pero no elimina entradas ni sustituye valores existentes,
incluidos los vacíos intencionales. La poda requiere ejecutar expresamente el
actualizador con `--prune-unused` y revisar su diff. Esa automatización no
registra los `@use` SCSS ni sustituye la revisión humana del diff.

Un recurso reutilizable completo suele incluir:

- `App/templates/_<recurso>.html`
- `App/controllers/<recurso>.php`
- una llamada `controller('<recurso>', $index, $params)` en la vista
- `src/scss/resources/_<recurso>.scss`
- `src/js/resources/_<recurso>.js` solo si necesita comportamiento
- soporte backend propio solo si necesita datos o acciones; debe vivir en un
  fichero dedicado y exponer un view model o contrato tipado, nunca quedar
  incrustado en la vista
- imports SCSS/JS en la entrada de la vista
- ejemplo e hidratación en `App/views/showroom/_local.php` durante LAB y en
  `App/views/showroom/_<categoria>.php` al promoverlo a CORE. `_showroom.php`
  es el shell canónico y `_templates.php` carga el mismo catálogo
- valores de referencia en `App/config/languages/templates/{es,eu,en}.json`, según los idiomas presentes

Seguir siempre el patrón real del repositorio si una ruta difiere. El recurso
debe funcionar sin depender de código oculto en la vista consumidora.

## Contrato del recurso

### Semántica estructural obligatoria

Determinar la familia semántica antes de escribir el template. Las etiquetas no son contenedores de layout intercambiables:

| Raíz del recurso | Encabezado natural | Unidades interiores | Encabezado interior natural |
| --- | --- | --- | --- |
| `section` | `h2` | `article` | `h3` |
| `article` | `h3` | `div` | `h4` |

- En un recurso raíz `section`, usar `article` para segregar unidades de contenido autónomas.
- En un recurso raíz `article`, usar `div` para cards, items y wrappers internos. No introducir `section` ni `header` como simples cajas visuales.
- Usar otra región semántica únicamente cuando el contenido cumpla realmente su función HTML y el patrón de la familia lo contemple.
- Inspeccionar un recurso hermano y fijar antes de implementar: raíz, nivel base, etiqueta de item y nivel hijo.
- Inyectar otro nivel de encabezado no cambia la raíz ni las etiquetas de los items; solo escala los encabezados interiores de forma relativa.
- En una vista pública, componer el H1 dentro de un recurso `hero*` cuya raíz
  sea `<header>` y situarlo antes de `<main>`. No envolver un módulo H1
  autónomo en una `<section>` anónima para simular la cabecera de página.
- Dentro de `<main>`, agrupar cada contexto editorial en un recurso raíz
  `section` con H2. Si buscadores, filtros y resultados forman un único
  contexto, usar un compositor `section*` exterior con esos recursos en slots
  hermanos; mantener cualquier target sustituible como hijo independiente y
  construir sus hijos como recursos `module*` de raíz neutra. La semántica
  `section` y su H2 pertenecen al compositor; las unidades de contenido del
  módulo pueden ser `article` con H3. No resolver esta composición mediante un
  modo standalone/embedded, ni crear secciones meramente visuales, landmarks
  anidados o encabezados duplicados.

### Template HTML

- Mantener la naturaleza semántica definida en la tabla anterior.
- Usar placeholders para todo contenido y atributo dinámico.
- Evitar encabezados rígidos cuando el recurso deba adaptarse a distintas posiciones de la jerarquía.
- Permitir un número variable de items cuando corresponda; no duplicar manualmente bloques que el controlador puede generar.
- Seguir el patrón de `art01` y `art02`. Una clase raíz identifica el recurso.
  Seleccionar sus hijos semánticos con nesting local y combinadores directos.
  Añadir una clase interior solo para distinguir una parte ambigua, una
  variante o un estado necesario. Conservar los hooks funcionales y de
  accesibilidad, edición e interacción. Evitar cadenas frágiles por posición.
  Respetar los selectores públicos ya usados por otros proyectos.

### Vista o sniper

Usar la firma real de `controller()`:

```php
controller('nombre', $index, [
    '{placeholder}' => $value,
    'items' => 3,
    'header_level' => 2,
])
```

- `$index` distingue instancias del mismo recurso en una vista y genera `$pad` (`00`, `01`, etc.).
- `$params` reúne reemplazos de placeholders y opciones del controlador.
- `items` controla los elementos repetibles y debe viajar dentro de `$params`, no como cuarto argumento.
- `header_level` fija el nivel principal cuando no puede inferirse del placeholder inyectado.
- Tratar la vista como una composición limpia. Antes del `DOCTYPE` solo puede
  requerir el soporte backend que prepare un view model; parsing del request,
  HTTP/SEO, PDO, queries, buffering y HTML precompuesto pertenecen a ese
  backend, no a la vista. Anotar junto al primer sniper funcional qué soporte
  debe requerir la vista para poder copiar la composición sin conocimiento
  implícito.
- En superficies públicas Blog, usar un único hook gestionado por vista:
  `_moduleBlogPublicIndex.php` para el índice,
  `_moduleBlogPublicArticle.php` para el detalle o
  `_moduleBlogPublicCollections.php` para una colección reutilizable. No
  instanciar feeds, factories ni queries en la vista. La seguridad común se
  configura en `App/config/modules/blog-public.php` y la aplica la respuesta
  HTTP del módulo; nunca crear un include local que emita cabeceras o nonce.
- Invocar cada controlador de forma incondicional. El propio recurso debe
  validar sus datos y devolver `''` cuando su estado `0` o vacío no tenga una
  representación útil; no envolver el sniper en un `if` project-owned para
  decidir si existe paginación, archivo, filtros, cards u otro estado del
  componente.
- Mantener `body`, `main`, `section` y los contenedores de composición
  semánticamente neutros. Usar la estructura y el espaciado globales, y dejar
  que la raíz de cada recurso traiga sus clases y estilos. Se permiten IDs y
  `data-*` estrictamente funcionales, pero no clases de página para corregir
  desde fuera el ancho, margen, color, contraste o estado de un recurso.
- Si varios recursos necesitan una raíz común para su layout o para un target
  reactivo, convertir esa raíz en un recurso compositor de showroom. La vista
  prepara los controladores hijos en variables y los inyecta en slots
  explícitos del compositor; su controlador, template y SCSS poseen la raíz,
  la clase y los hooks funcionales. Añadir JS a esa mochila solo cuando el
  compositor tenga comportamiento propio. No dejar un `div` project-owned
  como sustituto informal de ese recurso.
- En el índice Blog, `moduleBlogResults01` es el propietario singleton de
  `#blog-results[data-blog-results]` y recibe por slots opcionales colección,
  paginación y archivo ya renderizados. Cambiar ese ID o admitir varias
  instancias exige coordinar formularios, runtime, historial, URLs SSR y
  pruebas; no exponer parámetros que finjan esa capacidad. Sus hijos canónicos
  `moduleBlogGrid02`, `moduleBlogPagination01` y `moduleBlogArchive01` usan
  siempre raíces neutras: no publican parámetros de tag o modo semántico. El
  compositor de resultados exige una raíz `div` sin `role`, y tanto él como el
  catálogo fallan cerrados si un slot reintroduce un `section` o `nav`.
- Incluir nav, footer y demás piezas globales sin condiciones propias de un
  recurso. Las variantes parciales, HEAD, redirects o respuestas tempranas se
  resuelven antes de maquetar, en el soporte backend correspondiente.
- En CORE, registrar una instancia completa y funcional en el partial adecuado de
  `App/views/showroom/`: `heroes`, `particles`, `gsap-specials`, `common`,
  `cards-grids`, `media`, `forms-interactive` o `modules-sections`. Comprobar
  que `/showroom/<categoria>` y `/templates/<categoria>` cargan el mismo
  catálogo.
- En los partials del showroom, todo recurso cuya raíz renderizada sea
  `article` y todo módulo emitido de forma autónoma deben pertenecer a una
  `section`. Agrupar en una sola `section` los recursos consecutivos siempre
  que sea posible; no crear una por cada recurso. Los recursos cuya raíz real
  sea `section` deben quedar fuera de estas envolturas y nunca anidarse dentro
  de otra `section`. Decidirlo por el HTML renderizado, no por el prefijo del
  nombre, porque existen recursos legacy cuyo nombre y raíz no coinciden.
- No añadir recursos directamente al shell `_showroom.php`. Un experimento
  local que aún no viaja a CORE debe usar `App/views/showroom/_local.php` y
  limitarse por `$showroomCategory`, sin modificar los ficheros gestionados.
- Hacer que el copy del encabezado principal del ejemplo contenga el
  identificador exacto del recurso (`art02`, `sectionHScroll01`, etc.) para
  localizarlo con la búsqueda del navegador. Si se inyecta un encabezado
  externo, usar una instancia propia y mencionar también los módulos
  relevantes cuando identifiquen la composición.
- Mantener el lorem/Matrix en el cuerpo y en los encabezados interiores, y
  conservar las imágenes dummy existentes. Un recurso visual o atómico sin
  encabezado por contrato no debe recibir un encabezado semánticamente falso
  dentro de su template solo para rotular el catálogo.

### Controlador PHP

- Iniciar todo controlador de contenido con el docblock de rangos mínimos y máximos de copy.
- Mantener el prefijo de las claves exactamente igual al nombre del controlador.
- Combinar `$pad` (instancia `00`, `01`, etc.) y `$letter` para items variables.
- Generar claves únicas y estables; por ejemplo, `recurso_00_a_img`.
- Sustituir todos los placeholders y devolver el HTML renderizado.
- Resolver dentro del controlador los estados vacíos o no aplicables y
  devolver `''` antes de cargar el template. Probar al menos `0`, `1` y `N`
  cuando la visibilidad dependa de una colección; la vista consumidora no debe
  replicar esa condición.
- Separar los placeholders controlados por el recurso de los reemplazos
  públicos. No permitir que un `array_replace()` genérico reintroduzca desde
  `$params` HTML confiable, IDs, template, modificadores o clases ya saneados;
  usar una allowlist o construir el mapa final después de filtrar esas claves.
- Cuando un recurso admita otro rango de encabezado y renderice contenido HTML
  confiable con encabezados interiores, escalar también esos `h2`-`h6` de
  forma relacional. Probar al menos el rango natural y un rango desplazado.
- No redactar ni alterar copy de cliente salvo petición expresa.
- Para enlaces configurables, usar el helper de URL localizada del stack cuando exista.

### Idiomas e hidratación

- Conservar en los JSON de `templates` valores dummy para todos los items
  mostrados en los partials del showroom; ambas familias de rutas deben usar el contenido
  `templates`.
- No borrar ni inventar valores dummy acordados con un cliente.
- Mantener cada `data-lang` como objeto con las propiedades necesarias (`text`, `alt`, `title`, `href`, etc.); evitar entradas planas si el recurso necesita atributos.
- Para el showroom canónico, ejecutar
  `php App/tools/update-languages.php templates` o la ruta equivalente: tanto
  `/showroom` como `/templates` usan el slug de contenido `templates`.
- Para cualquier otra vista, hidratar el slug real configurado en `content`.
- Al renombrar una clave, trasladar primero su valor. La hidratación ordinaria
  conserva la clave antigua; retirarla manualmente o usar `--prune-unused`
  únicamente después de verificar que ya no tiene consumidores.
- En el sniper estructurado de `navMegamenu01`, las altas se hidratan con
  `php App/tools/update-languages.php global`; tras retirar nodos, ejecutar
  `php App/tools/update-languages.php global --prune-unused`. Esa poda debe
  limitarse al prefijo exacto de la instancia del megamenú y preservar el resto
  de `global`.
- Si el sniper inyecta colecciones runtime, no considerarlo autoritativo salvo
  que declare `catalog_dynamic_complete => true` y un `catalog_contract`
  estático que enumere todas las claves posibles de esas colecciones.
- El actualizador completa claves y propiedades ausentes desde los templates,
  pero conserva cualquier clave o propiedad ya declarada, aunque su valor sea
  `""`, `null` o tenga una forma legacy. Revisar igualmente la forma final de
  cada objeto.
- Los recursos con varios ejes variables (`items`, `list_items`, `subitems`,
  `benefits`, filas, etc.) deben declarar esos contadores de forma estática en
  el sniper y disponer de una prueba de hidratación que confirme todos los
  ejes.
- Revisar el diff de los JSON: el script no sustituye la validación humana.

### Editor inline

Todo recurso nuevo o ampliado debe incluir edición en línea desde el
laboratorio. Es un requisito de cierre: abrir, guardar, recargar, cambiar de
idioma y reinicializar con el gesto nativo, persistiendo en su fuente real.
Aplicar también el contrato obligatorio de la skill
`liquidstack-resource-migration`; no dejar esta capacidad para la promoción.

- Colocar `data-lang` en el elemento editable o en su unidad interactiva
  inmediata, y comprobar que overlays o pseudoelementos no bloquean el gesto
  del editor.
- En imágenes, conservar la entrada base como objeto con `src`, `alt` y
  `title`. Si el recurso renderiza `srcset`, nombrar e hidratar sus entradas
  relacionadas como `<clave-base>_srcset01`, `<clave-base>_srcset02`, etc. en
  todos los idiomas; no usar sufijos alternativos que el editor no pueda
  asociar a la imagen.
- Usar `data-inline-group` solo en `DEV_MODE` y únicamente cuando varios
  campos de una misma unidad deban editarse juntos.
- En una lista editorial editable, emitir solo en `DEV_MODE`
  `data-inline-collection="lines"` y una
  `data-inline-collection-key` única en su `ul`/`ol`; marcar cada unidad de
  texto inmediata con `data-inline-collection-item` además de `data-lang`.
  Mantener el selector de icono como contrato opcional y no aplicar esta
  agrupación a menús, formularios ni listas estructurales o compuestas.
- Hacer idempotente cualquier listener del editor que se reinstale mediante
  HMR, retirando el handler anterior antes de registrar el nuevo.
- En fondos de vídeo, comprobar póster, variantes, MP4, WebM y textos de
  reproducción. Tras guardar y recargar, validar el valor mostrado y la
  persistencia en su fuente. Ejercitar las acciones con anchura reducida
  y texto ampliado, también después de cambiar de idioma.

### Formularios con backend

- Fijar el contrato completo antes de replicar variantes visuales: nombres de
  campo, endpoint, método, validaciones, esquema JSON, códigos de error y
  estados de carga, éxito y reinicio.
- Mantener IDs únicos por instancia, asociaciones `label`/`for`,
  `aria-describedby`, errores locales y envío asíncrono acotado a la raíz.
- Si existen condiciones, recalcularlas en el servidor antes de aceptar
  datos. Verificar los campos aplicables, el consentimiento y la protección
  de envío. Conservar la introducción válida tras un error. Probar el POST
  sin JavaScript cuando el contrato lo permita, con transporte de prueba.
- Si se promueve a CORE, incluir en el mismo lote el runtime, una semilla
  backend genérica, traducciones de correo y pruebas de instalación. El
  instalador debe preservar endpoints, transporte, credenciales, destinatarios
  y catálogos ya personalizados por cada consumidor.
- Las rutas y secretos pertenecen al proyecto: documentar la entrada POST
  requerida sin copiar ni sobrescribir `routes/post.php` o `.env`.

### Correos automáticos

- Usar `App\Core\Mail\TransactionalEmail` para mensajes del proyecto y
  `AccountEmail::create()` para el proveedor de Accounts. Mantener el
  membrete común de Liquid Art Developers y la identificación del proyecto.
  WebAdmin, Commerce y el formulario canónico ya aplican el diseño.
- Entregar HTML y texto por el transporte de CORE. Con PHPMailer propio,
  adjuntar el isotipo con `TransactionalEmail::embedLogo($mailer)` una vez
  asignado el HTML. Reservar `contentHtml` para fragmentos de confianza
  con datos escapados. Verificar el MIME sin envío, un solo enlace de
  credenciales por versión y la ausencia de secretos en registros y capturas.
- Preservar el grupo de contacto personalizado completo, sus traducciones,
  remitentes y destinatarios. Consultar `docs/transactional-email.md` en CORE.

### SCSS

- Cargar configuración con `@use '../config' as c;` o la ruta equivalente.
- Escribir estilos nuevos mobile-first.
- Priorizar aire visual en paneles, formularios y compositores: reservar mediante
  `clamp()` un padding generoso entre borde y contenido y un gap claro entre
  grupos funcionales. Reducirlo progresivamente en viewports estrechos solo
  para preservar el ancho útil de controles; no compactar una composición
  simplemente porque sus elementos todavía quepan en una fila.
- Usar nesting dentro del selector del recurso, incluidos los `@media`.
- Usar `@media (min-width: c.$tablet)` y `@media (min-width: c.$desktop)`; evitar `max-width` salvo motivo concreto.
- Usar variables de configuración para colores, tipografías, medidas y breakpoints siempre que existan.
- Antes de crear una variable, buscar su equivalente en la configuración
  compartida. No duplicar la paleta, los breakpoints ni las medidas con
  alias del cliente. Mantener los ajustes de marca en el consumidor.
- Limitar los recursos estándar a las familias cromáticas `color00`,
  `color01`, `color02` y `color03`, incluidos sus `bis` y filtros
  `colorNNSVG`. `color04` es un terciario opcional del tema y no debe ser una
  dependencia de un recurso distribuido; tampoco usar `color05+` ni los
  aliases legacy `filterColor*`.
- Mantener en cada stack el contrato cromático v2: blancos en `color00`,
  negros y grises en `color01`, corporativo principal en `color02`,
  secundario en `color03` y terciario opcional en `color04`. Cada familia
  dispone de variantes y filtro SVG. Las variables adicionales pertenecen al
  proyecto.
- Si una rejilla depende de `items`, no fijar una cantidad de columnas que
  contradiga al controlador. Preferir `auto-fit` cuando conserve el diseño o
  emitir un modificador saneado `recurso--items-N` y cubrir en SCSS los rangos
  admitidos.
- Validar las cantidades mínima, predeterminada y máxima, además de una última
  fila incompleta. Centrarla o redistribuirla cuando dejar una tarjeta huérfana
  alineada al inicio rompa la composición.
- Evitar selectores globales y dependencias de una vista concreta.
- No exigir un selector ancestro, hermano o modificador del `body/main/section`
  consumidor para que el recurso tenga su ancho, separación, contraste o
  comportamiento correctos. Un recurso destinado a CORE debe conservar su
  presentación al copiar su sniper desde showroom a cualquier vista.

### JavaScript

- Crear JS solo cuando aporte comportamiento.
- Exportar una función `init` siguiendo el patrón de recursos existentes.
- Acotar selectores a la raíz del recurso y soportar varias instancias.
- Basar items variables en índices/elementos del DOM, no en claves de idioma usadas como `data-*`.
- Limpiar listeners, animaciones, timelines, `ScrollTrigger`, RAF, observadores o WebGL cuando el recurso pueda reinicializarse.
- Registrar import e inicialización en la entrada de la vista. Al promover
  el recurso a CORE, añadir el init del showroom al módulo dinámico
  `src/js/showroom/<categoria>.js` y sus estilos a
  `src/scss/showroom/<categoria>.scss`; no volver a convertir
  `templates.js`/`templates.scss` en bundles monolíticos.
- En LAB, usar `src/js/showroom/local/<categoria>.js` para el ejemplo
  local e importar allí su SCSS. CORE descubrirá ese hook sin que el
  proyecto personalice el entrypoint gestionado.

## Jerarquía de encabezados

Revisar el HTML final de cada idioma. En la página pública debe haber un
solo H1 en el header principal antes de main. Cada sección temática del main
presenta un H2. Los artículos autónomos de la sección tienen H3 y sus
subdivisiones con título usan H4, H5 y H6 según la profundidad real. No
saltar niveles por estética, duplicar títulos ni titular cajas de layout.
Comprobar el resultado con y sin datos y al inyectar un nivel diferente.

La vista consumidora decide el nivel semántico. Si se inyecta `{header-primary}` con un nivel distinto, recalcular los descendientes de forma relativa y limitar el resultado a `h6`.

El nivel por defecto depende de la raíz: `2` para un recurso `section` y `3` para un recurso `article`. La inyección de otro nivel cambia los encabezados, no las etiquetas estructurales del recurso.

Usar el helper compartido del stack:

```php
// Recurso raíz article: h3 principal y h4 hijo por defecto.
$headerLevels = resolve_header_levels($params, '{header-primary}', 3);
$primaryTag   = 'h' . $headerLevels['base'];
$secondaryTag = 'h' . $headerLevels['child'];
$deeperTag    = 'h' . min($headerLevels['base'] + 2, 6);
```

`resolve_header_levels()` consume `header_level` desde `$params`, también puede inferirlo del markup inyectado y devuelve `base` y el hijo inmediato. Calcular profundidades adicionales relativamente con `min(..., 6)`. No usar el nombre obsoleto `base_heading_level` ni codificar en el template una jerarquía específica de una sola URL.

## Validación

Antes de entregar:

1. Ejecutar `php -l` en cada PHP modificado.
2. Ejecutar el actualizador de idiomas para las vistas afectadas y revisar el diff.
3. Verificar cantidad de `$items`, prefijos, `$pad`, `$letter` y unicidad de claves.
4. Verificar placeholders sin resolver y estructura de objetos `data-lang`.
5. Verificar imports/inits de la vista y de la categoría del showroom.
6. Compilar o ejecutar las pruebas frontend pertinentes.
7. Inspeccionar el recurso en navegador en mobile, tablet y desktop cuando esté disponible.
8. Auditar que ningún SCSS de recurso use `color04+` ni `filterColor*`.
9. Comparar `git status --short` y confirmar que no se tocó copy o trabajo ajeno.
10. Si el recurso se ha creado o modificado directamente en CORE, aplicar la
    rutina de `liquidstack-resource-migration` para regenerar y validar
    `manifests/managed-file-history.json` después del último cambio y antes
    del commit o release. No editar ese historial desde el consumidor ni
    confundirlo con `.liquidstack/core/managed-files.json`.

Al entregar, indicar qué se reutilizó, qué queda local y, si hubo promoción,
en qué consumidores se verificó la versión gestionada y qué queda pendiente.
