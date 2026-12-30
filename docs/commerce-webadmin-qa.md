# Recorridos de Commerce en WebAdmin

Usar un consumidor de prueba instalado con Composer, con dos idiomas y
una base aislada. Preparar un perfil editor y otro de lectura, dos categorías,
una etiqueta y varias imágenes. Conservar el identificador de cada producto
de prueba para contrastar la ficha y las rutas públicas.

## Alta y corrección

1. Abrir **Añadir producto** desde el resumen y desde Productos. En móvil,
   comprobar que la apertura evita el teclado. Abrir la ayuda y pulsar Escape.
   Debe cerrarse solo la ayuda y volver el foco al botón de información.
   Con un nombre escrito, pulsar Escape tres veces seguidas. Comprobar que
   queda una sola confirmación. Descartar y volver a abrir. No debe quedar
   ningún diálogo huérfano. Repetir con una categoría.
2. Intentar continuar sin nombre y con espacios. Comprobar el foco. Escribir
   un nombre con tildes, volver desde Venta, ajustar la dirección a mano y
   comprobar que se conserva al escribir de nuevo el nombre.
3. Probar sin precio, con cero, con coma decimal y con un importe no válido.
   Repetir con referencia y dirección duplicadas. Corregir el dato señalado
   sin perder los demás. Hacer doble clic en Guardar borrador. Debe quedar
   una sola ficha sin publicar. Una confirmación de guardado no debe activar
   un aviso de salida.

## Direcciones compartidas con Blog y Calendario

1. Abrir el alta de un producto. Escribir «Furgón  Ñ / 2026» y comprobar
   `furgon-n-2026`. Teclear «Mi ruta» en la dirección y modificar el título.
   Verificar que se conserva `mi-ruta` al cambiar de paso, guardar y reabrir.
   Borrar la dirección y salir del campo para recuperar la sugerencia.
2. Repetir con categorías y etiquetas de Commerce, incluida la cancelación
   del diálogo. Los códigos internos de atributos mantienen su formato propio.
3. En Blog, abrir el editor de un nuevo borrador con título. Ir directamente
   a Vista previa y comprobar que la dirección propuesta queda guardada.
   Revisar también el alta y la edición de categorías en el editor.
4. En Calendario, comprobar las categorías y un evento en dos idiomas.
   Personalizar una dirección y cambiar ambos títulos. Solo la otra sugerencia
   debe actualizarse. Verificar que las direcciones bloqueadas siguen intactas.

Ejecutar `node --test tests/WebAdmin/Http/WebAdminSlugFields.test.cjs`.

## Venta y clasificación

1. Intentar activar sin categoría. Guardar la categoría principal una sola
   vez. Añadir otra y una etiqueta. Comprobar que la principal no aparece
   como casilla adicional. Probar descartar y continuar editando al salir
   de una sección con cambios.
2. Activar. Abrir catálogo y ficha en ambos idiomas. Buscar por referencia,
   cancelar el archivo y después confirmarlo. El filtro debe conservarse.
   Repetir las peticiones sin desactivar la caché. Los listados ya no deben
   incluir el producto y las fichas deben devolver 404. Reactivarlo y verificar
   ambas rutas. Cambiar a Vendido y comprobar la retirada previa confirmación.
3. Abrir la ficha en dos sesiones y guardar precios distintos. Debe prevalecer
   el primero. En el segundo editor debe quedar disponible el valor escrito.
   Cambiar solo el precio en otro idioma y verificar que se conserva la
   herencia de texto y los metadatos de la ficha.

## Fotos e idiomas

1. Buscar en una biblioteca con más de seis imágenes libres. Probar sin
   coincidencias, seleccionar una portada y luego otra. Corregir el conflicto
   y comprobar el aviso de texto alternativo vacío. Guardar portada y galería.
2. Traducir una imagen y cambiarla de portada a galería. El texto y el pie
   deben seguir con la imagen. Comprobar una traducción simultánea obsoleta.
   Quitar una foto de la ficha y comprobar que permanece en la biblioteca.
3. Si falta un recurso ya asignado en una lista parcial, comprobar que el
   formulario no permite reemplazar a ciegas las asignaciones.

## Organización y permisos

1. Crear una categoría y una etiqueta, traducirlas y probar duplicados.
   Las traducciones deben quedar agrupadas y las pendientes identificadas.
   Intentar elegir como superior la propia categoría y una descendiente.
2. Crear un atributo de selección. Comprobar el código sugerido y probar un
   duplicado. Sin opciones, el editor de producto debe explicar cómo añadirlas.
   Crear una opción en los dos idiomas y elegirla en el producto. Sin valor
   previo, el selector debe esperar una elección.
3. Revisar solicitudes, ajustes y el perfil de lectura. Comprobar también
   un consumidor sin Commerce. No debe cargar recursos del editor en el
   resumen. Probar la navegación con teclado y en móvil, tableta y escritorio.

## Productos y solicitudes

1. Abrir Catálogo, Categorías, Etiquetas y Atributos desde Productos. Recargar
   cada destino y comprobar la pestaña activa. Revisar también el acceso
   directo de un perfil con permiso exclusivo de taxonomías.
2. En un borrador, crear una categoría sin abandonar el alta. Probar un slug
   duplicado, corregirlo y guardar. Reabrir el producto y cambiar la principal
   desde Clasificación conservando la anterior como secundaria. Revisar los
   dos idiomas y la ausencia de desplazamiento lateral en móvil.
3. En una instalación aislada con `phone_region` en `ES`, preparar solicitudes
   ficticias sin teléfono, con fijo y con móvil. Comprobar los destinos de
   llamada y WhatsApp sin contactar con terceros. Confirmar que no se ofrece
   el editor de respuesta sin permisos de gestión, transporte o migración.
4. Con correo simulado, abrir **Responder por correo**, comprobar el destinatario
   fijo y el asunto localizado, rechazar un mensaje en blanco y pulsar Escape
   con un borrador. Seguir editando, enviar dos veces seguidas y comprobar
   una única fila. Verificar que la confirmación indica encolado. Reabrir
   antes y después de procesar la cola para contrastar el estado. Comprobar
   con el transporte simulado el destinatario, el cuerpo de texto y HTML
   y la dirección de respuesta del equipo.

### Contexto del catálogo y seguimiento de consultas

- Filtrar un catálogo de más de 25 coincidencias y editar desde la segunda
  página. Cambiar de idioma, guardar la clasificación o las fotos y volver
  al listado. Se mantienen los filtros y la página, también al guardar
  el producto desde el editor con JavaScript activo.
- Avanzar de Ficha a Venta al crear. En escritorio se llega a la categoría
  principal o al precio si no está disponible la clasificación. En móvil,
  avanzar y retroceder deja visible el paso sin abrir el teclado.
- Buscar una consulta por contacto y por referencia. Combinar con el último
  estado de correo y comprobar la paginación y Limpiar filtros. Verificar que
  un perfil de solo lectura puede buscar y carece del filtro de respuesta.
- Comparar listado y detalle en horario de verano e invierno, con y sin
  zona configurada. Probar castellano y euskera como idiomas del panel,
  con el producto y la solicitud en el otro idioma.

Las regresiones del servidor están en `tests/Commerce`. Ejecutar también
`tests/WebAdmin/Http`, `tests/Modules` y `composer test:module-e2e` para
verificar la integración con el panel y la distribución opcional.
