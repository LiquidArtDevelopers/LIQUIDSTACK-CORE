# Auditoría técnica y editorial

Aplicar al lanzar una web, cambiar contenidos o rutas y revisar una incidencia.
Dimensionar las pruebas al cambio. Consultar solo propiedades autorizadas.
Mantener credenciales, correos, direcciones IP y parámetros de validación
fuera de cualquier informe o fichero del repositorio.

## Línea base y diagnóstico

- Anotar hora y zona, revisión publicada, versiones de CORE y módulos, origen,
  cliente, método, estado por salto y URL final. Comprobar DNS, certificado,
  variantes HTTP y HTTPS con y sin www, portada, ruta profunda, página de
  módulo y recursos estáticos. Verificar GET y HEAD donde estén soportados.
- Ante un fallo de un agente, repetir con un cliente identificado y la misma
  solicitud sin User-Agent. Comparar por separado acceso directo y referencia.
  No confundir un error interno de una herramienta con un código HTTP. El texto
  de una cabecera no autentica a Googlebot. Contrastar la prueba publicada de
  Search Console y, si se dispone de ellos, los registros de origen y proxy.
  Distinguir reglas del alojamiento, aplicación y terceros. Evitar excepciones
  generales al cortafuegos y tratamientos de contenido específicos por bot.
  Los clientes HTTP propios deben identificarse con un User-Agent estable y
  descriptivo. Si ModSecurity exige esa cabecera, buscar en el registro de
  errores la hora, mensaje e identificador exactos de la regla. No extrapolar
  el número de una regla a otro servidor ni suplantar un rastreador.
- Comparar las rutas públicas por idioma y los contenidos de módulos activos
  con robots, el índice, los mapas hijos y el HTML inicial. Revisar también las
  excepciones fuera de los mapas, incluidas paginación, búsqueda, listas privadas,
  alias y borradores. Comprobar fechas de modificación solo si son fiables.
  Un índice correcto con cero descubrimientos exige contrastar fecha, hijos y
  registros en la siguiente lectura. No deducir cuántas páginas faltan por la
  diferencia entre conjuntos de fechas distintas.

Para los sitios con índice automático, en el consumidor, con Python 3 y un origen
público HTTPS de confianza, usar el verificador de la versión instalada.

```sh
python vendor/liquidstack/core/tools/check-sitemaps.py https://example.com
python vendor/liquidstack/core/tools/check-sitemaps.py https://example.com --pages --delay 0.5
```

El segundo comando añade un GET por URL del inventario. Acordar capacidad y
ventana antes de recorrer catálogos grandes. El control de HTML espera una
canónica propia, un H1, ausencia de restricciones de indexación y seguimiento
y retorno local de los idiomas declarados en HTML. No visita otros dominios.
Revisar manualmente las variantes internacionales, mapas con documentos no
HTML y políticas especiales. Comparar con el inventario editorial para detectar
omisiones de páginas, idiomas o secciones completas. Comprobar la jerarquía
por separado con el mapa de expectativas y `scripts/check-headings.php`.

## Red y terceros

Probar cada plantilla afectada desde una página limpia de Playwright. Importar
el observador desde la raíz del consumidor en la prueba del proyecto. Activar
la opción solo donde se espere la integración oficial en producción.

```js
import {watchPublicResources} from './.codex/skills/seo-content/scripts/public-resources.mjs';
const finish = watchPublicResources(page, origin, {cookieLad: true});
try {
    await page.goto(origin + path, {waitUntil: 'load'});
    await page.waitForLoadState('networkidle');
} finally {
    await finish();
}
```

Para aplicaciones con tráfico continuo, esperar a la señal de carga propia del
módulo y muestrear un intervalo acotado. Comprobar portada, interiores profundos,
idiomas, Blog y Commerce cuando estén presentes. El observador detecta fallos
HTTP y de red del sitio, y comprueba la validación del proveedor si se activa.
Investigar recursos de terceros con el iniciador de red, sin persistir secretos.
Comparar con ejemplos de rastreo. Una ruta relativa en código inyectado puede
producir URL fantasma. Reproducir su resolución antes de atribuir la causa.

En un entorno de prueba, una ruta que no existe debe recibir un 404 real.
Distinguirla de una indisponibilidad de datos, que debe seguir dando 503.
Probar GET y HEAD, listados paginados, fichas y enlaces anteriores. Si el mismo
fallo aparece en dos consumidores, localizar el propietario del código y cubrir
el arreglo en su origen. No enmascararlo redirigiendo al inicio.

## Decisión por URL

1. Registrar consulta, fecha, idioma, mercado y resultados que compiten por
   la búsqueda. Anotar quién busca, tarea, decisión, términos secundarios,
   prueba verificable, acción siguiente y URL principal. Contrastar con consultas
   y conversiones cuando existan. No inventar demanda ni posiciones.
2. En un índice ayudar a elegir por necesidad. En la ficha explicar alcance,
   criterios de elección, entregables, límites y cómo pedir presupuesto. En el
   proyecto documentar qué se hizo y con qué evidencia. Las imágenes deben
   ilustrar la función descrita, con permiso y sin datos privados. Identificar
   cualquier ejemplo ficticio. Diferenciar trabajo publicado de planes futuros.
3. En una zona responder a la contratación local desde proyectos acreditados.
   Evitar combinar todos los servicios con cada ciudad. Para productos con web
   propia distinguir la visita al producto de una consulta de integración.
4. Si varias URL aparecen para una consulta, segmentar por idioma, país, fechas,
   dispositivo e intención. Verificar canónica elegida y enlaces entrantes. Antes
   de fusionar, confirmar que responden a la misma necesidad y que se perjudican.
   La coincidencia temática por sí sola no acredita canibalización.
5. Contrastar HTML inicial y renderizado, enlaces de texto, imágenes, formulario,
   accesibilidad, teclado y vistas estrechas. Repetir tras publicar. Informar por
   separado de bloqueos confirmados, mejoras de captación y oportunidades futuras.
   Comparar consultas sin marca, clics, contactos cualificados, cambios de URL y
   errores nuevos en periodos equivalentes, por ejemplo a 30, 60 y 90 días cuando
   exista muestra. Mantener el histórico diferenciado de las solicitudes nuevas.
