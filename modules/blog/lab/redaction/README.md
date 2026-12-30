# Redacción visual de Blog

WebAdmin abre este editor dentro de un marco del mismo origen para los artículos compatibles. El formulario de Blog controla la sesión, los permisos, el guardado, la revisión y la publicación. El editor permite escribir, organizar filas y probar distintos anchos de lectura. La vista previa del formulario sigue disponible para comprobar el resultado con la plantilla de la web.

## Compilación y distribución

Desde `modules/blog/lab/redaction`, con Node 22 o posterior, ejecuta

```sh
npm ci --ignore-scripts
npm test
npm run build
```

La última orden crea `dist/` para probar el componente sin el formulario de WebAdmin. Sirve solo esa carpeta por HTTP en un entorno de pruebas. Para actualizar los recursos del módulo en CORE ejecuta

```sh
node build.mjs --publish
```

El comando recompila el editor en `dist/`, copia el HTML, el paquete JavaScript y las dos hojas de estilo a `modules/blog/published/assets/redaction/` y añade la política de seguridad y las versiones de los recursos al HTML. También actualiza la versión del documento en `modules/blog/published/assets/blog-redaction.js`. Este último archivo contiene el adaptador de datos y debe existir antes de compilar. Distribuye el adaptador y los cuatro archivos del marco juntos por el procedimiento de recursos gestionados de CORE. El comando prepara archivos locales, sin desplegar la web ni ejecutar npm en los proyectos consumidores.

## Qué editor se abre

- El formato persistente es `liquidstack.blog.document` v2. El adaptador `BlogRedactionBridge` convierte las estructuras compatibles en una composición editable. El H1 pertenece al formulario. La portada permanece fuera de las filas editables.
- El adaptador conserva las filas de hasta tres columnas, sus proporciones, la separación vertical, los anchos del artículo y del índice y las referencias a fotos. Los datos de distribución se guardan en la propiedad `redaction` del documento v2. El servidor valida el documento al guardar.
- Las entradas anteriores con anchura centrada, secciones espaciadas y columnas desiguales se abren en Redacción. Al corregir texto, el adaptador conserva la estructura original siempre que siga siendo válida. Al cambiar la distribución genera las filas de Redacción. Los documentos v1 sencillos también pueden empezar por una entradilla sin H2.
- Las citas, los destacados y los títulos H2–H6 se editan dentro del texto. El índice incluye H2 y H3. Botones, separadores y otros elementos con formato avanzado se representan como fichas movibles y conservan sus datos en el anfitrión. La etiqueta de la ficha es texto y nunca se interpreta como HTML. No se pueden duplicar ni editar internamente desde la ficha.
- WebAdmin conserva el editor clásico si una composición antigua no tiene una representación segura en Redacción. Ningún cambio de formato se escribe en la base de datos por abrir el artículo.
- Si un documento ya tiene datos de `redaction` y la inicialización falla, WebAdmin bloquea el envío para impedir que se sobrescriba su composición. Comprueba las versiones del adaptador, del marco y de los recursos del editor antes de reintentar.
- Cuando WebAdmin determina que el artículo es de solo lectura, el anfitrión abre la composición en ese modo. El servidor sigue siendo responsable de autorizar o rechazar cada operación.

## Uso en WebAdmin

El botón **Ampliar** junto a la ayuda oculta temporalmente los menús y conserva las acciones de guardado y vista previa. Para volver, pulsa **Restaurar** o Escape. Los diálogos abiertos se cierran primero. El documento y el historial de deshacer se mantienen al cambiar de modo.

1. **Escribir.** El H1 se sincroniza con el título del formulario. Escribe o pega el cuerpo del artículo. Selecciona una frase o coloca el cursor en un párrafo para darle formato, convertirlo en H2 o H3 o crear listas. El botón Índice reúne los encabezados del texto.
2. **Añadir y editar.** Nuevo texto, Foto y Vídeo crean una fila debajo de la seleccionada. Puedes elegir otro destino o insertar una foto dentro del texto. El lápiz permite sustituir una foto o un vídeo en su ubicación actual. El vídeo acepta enlaces e incrustaciones de YouTube y conserva únicamente los datos validados.
3. **Ordenar.** Arrastra los seis puntos de cada pieza o usa el teclado para elegir el destino. A los lados se crean columnas. Arriba y abajo se crea una fila completa. Los separadores ajustan el reparto, la distancia entre filas y la anchura del índice. Las flechas permiten ajustar las medidas desde el teclado.
4. **Dispositivos.** Comprueba la composición a todo el ancho disponible o con el ancho limitado para tableta y móvil. Estas opciones no modifican las medidas guardadas. En modo de solo lectura son los únicos controles del editor.

La biblioteca de imágenes utiliza la sesión de WebAdmin, los permisos de Media y la protección CSRF del gestor. Una subida crea un activo real en la biblioteca del entorno, incluso si después se descarta la edición. El reproductor de YouTube solo se carga al pulsar Reproducir con el consentimiento social activo. El editor retira el reproductor si se revoca el consentimiento.

## Marco y configuración

El anfitrión carga `/assets/modules/blog/redaction/index.html` con los parámetros siguientes. Evita incluir títulos, contenido, identificadores privados o credenciales en la URL.

| Parámetro | Uso |
|---|---|
| `embedded=1` | Requiere un marco del mismo origen. El editor permanece oculto hasta que el anfitrión cargue un documento válido. |
| `readonly=1` | En modo integrado, muestra el artículo con los controles de tamaño y desactiva la edición, el pegado y los atajos. |
| `lang=es` o `lang=eu` | Idioma de la interfaz. Si se omite, se usa el atributo `lang` del HTML y, en su defecto, castellano. |
| `contentLanguage` | Etiqueta de idioma del artículo. Admite un idioma distinto del de la interfaz. |
| `mediaRoot` | Ruta del gestor de medios del mismo origen. Por defecto utiliza `/admin/media`. Un valor vacío o una ruta inválida desactiva la biblioteca. |
| `v` | Versión del documento HTML calculada al compilar. El anfitrión la toma del adaptador para renovar la caché. |

En una página propia también se pueden definir `data-content-language` y `data-media-root` en el elemento `html` antes de iniciar el editor. Los parámetros de la URL tienen prioridad. Los atributos `data-section-label` y `data-index-label` permiten personalizar el antetítulo y el encabezado del índice desde el HTML. La tipografía se adapta con `--blog-heading-font` y `--blog-body-font`.

## Contrato de la composición

El evento `liquidstack:blog-ready` indica que la API está disponible en la ventana del marco. El anfitrión también puede esperar al evento `load` del iframe y acceder a `frame.contentWindow.LiquidStackBlogRedaction`.

- `loadDraft(snapshot)` valida y copia una composición JSON procedente del anfitrión antes de mostrarla. Descarta el historial y la selección del artículo anterior. Rechaza cargas con diálogos o arrastres en curso.
- `readDraft()` devuelve una copia validada con las claves `schema`, `version` y `document`. El valor de `schema` es `liquidstack.blog.redaction` y la versión es `1`. Esta representación se usa para la edición en memoria y la exportación local. El formulario debe convertirla a v2 antes de guardarla.
- `setTitle(value)` sincroniza únicamente el H1 en modo editable. Conserva el cuerpo, el foco y el historial de cambios de la composición.
- `liquidstack:blog-change` se emite en la ventana del editor al modificar la composición. El anfitrión lee el nuevo estado con `readDraft()`. Las llamadas a `loadDraft` y `setTitle` no emiten este evento, lo que evita ciclos de actualización.

En modo integrado, la lectura y la actualización del H1 requieren una primera carga válida. Si una validación falla, corrige el dato antes de volver a intentarlo. No sustituyas automáticamente un borrador rechazado por uno vacío.

## Uso independiente y comprobaciones

Sin `embedded=1`, la página de laboratorio empieza con un artículo vacío y muestra Vista previa, Abrir borrador, Descargar borrador y Vaciar. Mantiene el borrador en memoria. Descarga una copia JSON antes de cerrar si necesitas recuperarlo. Trátala como contenido privado. El archivo conserva referencias a Media y las fotos permanecen en la biblioteca original.

Comprueba ambos idiomas, la carga desde la ventana anfitriona, el H1 en ambas direcciones, deshacer y rehacer, teclado, móvil, tableta y la reapertura del documento guardado. Incluye un artículo con opciones avanzadas y otro de solo lectura. Verifica también el funcionamiento con Media desactivado, con permiso de consulta y sin permiso de subida. Para probar subidas usa datos sintéticos en un entorno de pruebas.
