# Redacción visual de Blog

Este laboratorio es opcional. Se prepara por separado del editor de artículos que WebAdmin ya usa. El módulo instalado por Composer no ejecuta npm ni expone esta página. El laboratorio puede abrirse en un documento propio o en un marco del mismo origen con acceso restringido al equipo editorial.

## Probar el componente

En esta carpeta, con Node 22 o posterior, ejecuta `npm ci --ignore-scripts`, `npm test` y `npm run build`. Sirve únicamente el contenido generado en `dist` desde el origen de pruebas. Usa una sesión autorizada de WebAdmin para trabajar con Media. Una subida crea un activo real en la biblioteca de ese entorno.

1. Escribe el título del artículo y pega el cuerpo. Con el cursor en un párrafo o con una selección puedes aplicar H2, H3, listas y énfasis dentro del mismo texto. El título del artículo conserva el H1.
2. Nuevo texto, Foto y Vídeo insertan debajo de la fila seleccionada. El lápiz cambia una foto o un vídeo en su posición. La galería también permite colocar una foto en el cursor. El vídeo acepta un enlace o un iframe de YouTube y conserva únicamente los datos validados.
3. En Ordenar puedes arrastrar cada pieza, formar hasta tres columnas o extraer una de ellas a otra fila. El botón de puntos también admite el teclado. Ajusta la anchura, los espacios y el índice con sus controles. En Vista previa desaparecen los controles.
4. Descarga el borrador y ábrelo de nuevo para conservarlo entre sesiones. El archivo JSON contiene el texto y las referencias a los medios. Trátalo como contenido privado. Las fotos permanecen en la biblioteca de origen.

## Configuración

El HTML incluye los textos de interfaz en castellano. El idioma del artículo puede ser distinto. Antes de cargar el módulo, el proyecto puede definir estos atributos en el elemento `html`.

| Atributo | Uso |
|---|---|
| `data-content-language` | Idioma del contenido, con el idioma del documento como valor inicial. |
| `data-section-label` | Nombre de la sección sobre el H1. |
| `data-index-label` | Encabezado del índice. |
| `data-media-root` | Raíz del gestor de medios del mismo origen. Por defecto usa `/admin/media`. El valor vacío desactiva la galería. |

La tipografía se adapta con `--blog-heading-font` y `--blog-body-font`. El WebAdmin del proyecto controla las sesiones, permisos y protección CSRF de Media. El reproductor se monta al pulsar el botón de reproducción con consentimiento social y se retira al revocarlo. Si el entorno bloquea los marcos externos, conserva su política durante las pruebas privadas.

## Contrato de la composición

El documento emite `liquidstack:blog-ready` en su ventana al inicializarse y `liquidstack:blog-change` cuando se edita. El anfitrión del mismo origen puede usar `window.LiquidStackBlogRedaction.readDraft()` y `loadDraft(snapshot)`. El formato `liquidstack.blog.redaction` versión 1 contiene el campo `document`. Se valida y copia antes de cambiar el contenido. Al abrir otro borrador se descartan el historial y la selección del anterior. El laboratorio mantiene el contenido en memoria y evita compartir datos mediante almacenamiento persistente del navegador.

La vista previa representa la composición en memoria. Para activar este editor en el formulario de Blog todavía hay que implementar la lectura y escritura reversibles del formato de servidor `liquidstack.blog.document`, la traducción de la interfaz y la comparación con la vista pública. Las proporciones libres, los espacios en píxeles, la anchura del índice y las imágenes dentro del texto necesitan representación explícita. Mantener el editor vigente para documentos con módulos avanzados. Verificar los permisos, las revisiones y los conflictos de edición antes de activar la publicación. No enviar el JSON del laboratorio a la ruta de publicación.
