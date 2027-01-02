---
name: seo-content
description: "Redacción, revisión y planificación de contenido SEO en proyectos LiquidStack: titles, meta descriptions, H1/H2/H3, escalada entre portada, categorías y fichas, ALT, copy on-page, arquitectura de keywords por URL e idioma, canibalización, topónimos, intención de búsqueda, tono, datos confirmados y límites de extensión. Usar cuando Codex deba crear, auditar o ajustar textos orientados a posicionamiento orgánico."
---

# SEO Content

## Auditoría obligatoria al preparar o publicar un sitio

1. Antes de cambiar el contenido, realiza el [diagnóstico de acceso y rastreo](references/auditoria.md).
   Registra el origen, fecha, revisión, inventario, incidencias reproducibles y
   consultas disponibles. Si falta acceso a una propiedad, separa lo comprobado
   de lo pendiente. No solicites indexación ni cambies infraestructura por una auditoría.
2. Para cada familia de URL e idioma identifica qué intenta resolver el visitante,
   con qué alternativas compara la oferta, qué prueba puede ver y qué acción le
   permite avanzar. Contrasta búsquedas reales, competencia y consultas de clientes.
   Distingue hipótesis editoriales de problemas de canibalización medidos.
3. Antes de entregar, valida la escalada de encabezados del recorrido y los enlaces
   de servicio, zona, proyecto y producto. Tras publicar, repite el rastreo de
   las páginas afectadas, los mapas y las pruebas de red del navegador. Registra
   la versión que se sirve y el próximo dato que permitirá evaluar el resultado.

## Fuentes y alcance

1. Respetar las instrucciones aplicables y cargar las skills locales
   complementarias del proyecto.
2. Leer por completo las referencias locales de cliente, marca y arquitectura
   SEO que resulten pertinentes.
3. Revisar los controladores del recurso para respetar sus rangos mínimos y
   máximos.
4. Aplicar primero las instrucciones más específicas del proyecto o del
   usuario.

No convertir datos de otro cliente ni valores dummy de templates en hechos del proyecto actual.

## Datos confirmados

- Reutilizar solo servicios, valores, partners, coberturas, direcciones, teléfonos, correos, fechas y claims confirmados.
- Buscar la evidencia en instrucciones del cliente, JSON de idiomas, código y documentación vigente.
- Tratar como no confirmado lo que no aparezca en esas fuentes.
- Marcar la información esencial ausente y solicitar confirmación; no inventarla.
- Registrar los datos nuevos validados en la referencia local del proyecto
  antes de reutilizarlos en otras URLs o idiomas.
- Mantener separadas la guía SEO común y la información particular del cliente.

## Arquitectura SEO

En proyectos con índice automático, mantener un inventario de las URL
canónicas por origen e idioma. Comparar el HTML servido, sus cabeceras
robots, los alternativos y los XML. Una ficha dinámica puede reemplazar los
metadatos del JSON de su plantilla. Declarar la política efectiva en la ruta.
Conservar los XML históricos como alias de transición sin anunciarlos en el
índice. Verificar aparte las propiedades externas y Search Console.

Cuando una URL o idioma no tenga directrices suficientes, definir o proponer primero cuatro vectores:

- servicio, solución o producto
- atributos diferenciadores
- finalidad, aplicación o sector
- localidad

Asignar una intención de búsqueda clara y comprobar que no compita con otra URL del mismo idioma.
Si se crean rutas o cambian sus objetivos, actualizar primero el mapa SEO del
proyecto y después redactar.

## Jerarquía editorial entre URL

Antes de componer las vistas, anota por idioma qué página desarrolla cada tema
y qué páginas lo presentan. Usa la URL canónica de la ficha como identidad.
El texto puede adaptarse al contexto. El tamaño visual se controla con CSS.

| Vista | H1 único | H2 de sección | H3 de artículo |
| --- | --- | --- | --- |
| Portada | Empresa o entidad | Familia de servicios | Servicio concreto |
| Índice de familia | Familia de servicios | Servicio concreto | Ejemplo o especialidad |
| Ficha | Servicio concreto | Aspecto que se explica | Caso, variante o paso autónomo |

- Si las tres vistas presentan el mismo servicio, comprueba la progresión
  **H3 de portada → H2 de categoría → H1 de ficha**. Vincula los encabezados
  de presentación a la ficha correspondiente. Sirve también para productos,
  tecnología y casos. La portada puede mostrar una selección.
- En una red territorial, el índice puede presentar provincias como H2 y
  localidades como H3. En la provincia las localidades pasan a H2 y los
  proyectos a H3. En la localidad el tema principal pasa a H1. Basa la
  agrupación en trabajos acreditados y en la intención de cada página.
- Distingue la presentación editorial de un índice de navegación. Una lista
  de enlaces bajo un H2 genérico no desarrolla las especialidades de la
  categoría. Acompaña cada tema con información útil para elegir. Conserva
  como enlaces normales los atajos, las migas y las referencias secundarias.
- Aplica el contrato de `dev-stack`. El primer encabezado es el H1 en un
  `header` antes de `main`. Cada `section` temática comienza con H2. Cada
  `article` autónomo de la sección abre con H3. Usa H4 y niveles posteriores
  para subdivisiones reales. Si un artículo único expresa toda la sección,
  puede aportar el único H2 conforme a `liquidstack-resource-migration`.
- Evita inventar secciones para completar la tabla. Dos páginas pueden
  mencionar el mismo tema con funciones distintas. Revisa si sus H1 y sus
  propuestas compiten por la misma consulta antes de considerar una fusión.

### Comprobación automática

Mantén en el proyecto un mapa de expectativas independiente del HTML
observado. Incluye todas las rutas del recorrido en cada idioma. En
`links`, la clave es la ruta de destino y el valor es el nivel esperado
en la página de origen. Conviene fijar `h1` en la ficha para detectar un
destino equivocado incluso si la respuesta HTTP es correcta.

Cuando el orden de los temas sea importante, usa `within` para asociar
cada destino H3 con la sección que le corresponde. Identifica la sección
por el enlace de su H2 o por su atributo `id` con `#`. Así se detecta, por
ejemplo, una localidad bajo la provincia equivocada. En `h2` puedes
especificar títulos de secciones que deben aparecer aunque no tengan enlace.
Al trabajar en varios idiomas, toma esos títulos de los catálogos de cada
idioma y comprueba su cobertura por separado.

```json
{
  "/": {
    "lang": "es",
    "links": {"/servicios/web": 3},
    "within": {"/servicios/web": "#servicios"}
  },
  "/servicios": {"lang": "es", "links": {"/servicios/web": 2}},
  "/servicios/web": {"lang": "es", "h1": "Desarrollo web a medida", "h2": ["Cómo trabajamos"]}
}
```

Con PHP CLI, ext-dom y lectura HTTP habilitada, ejecuta desde el consumidor
contra la web levantada. También admite el JSON por entrada estándar.

```sh
php .codex/skills/seo-content/scripts/check-headings.php http://localhost:1314 mapa.json
```

El comprobador consulta una vez cada ruta sin seguir redirecciones y revisa
el HTML inicial. Acepta el enlace dentro del título o envolviéndolo, con
ruta absoluta desde la raíz o URL del mismo origen. Si el catálogo está
paginado, declara cada página con sus propios enlaces. Admite rutas como
`/productos?page=2` además de las rutas por segmentos. Las variantes de
prueba conservan su política de indexación. Para listados dinámicos,
contrasta la unión de los destinos del índice con todas las fichas publicadas.
Los encabezados ocultos, la navegación, los diálogos y el pie no satisfacen
una relación editorial. Devuelve 0 si cumple, 1 si falla
una página o relación y 2 si el mapa o la ejecución son inválidos.
Para pruebas sin red, usa `HeadingAudit::check($mapa, $leerHtml)` del
script adjunto. Añade el control a las pruebas de publicación y revisa en
navegador la visibilidad y la jerarquía tras la hidratación. El mapa
comprueba relaciones declaradas. La pertinencia del texto y la competencia
real en búsquedas requieren revisión editorial y datos de consultas.

## Topónimos

- Limitar el vector de localidad a un máximo de tres topónimos por URL e idioma.
- Cuando exista vector geográfico, usar un topónimo macroterritorial y uno o
  dos locales.
- No repetir la misma combinación exacta entre URLs.
- Distinguir el topónimo objetivo de los que solo amplían el alcance.

## Redacción

- Escribir para resolver la intención de búsqueda de principio a fin.
- Integrar keywords con naturalidad y añadir de tres a seis variantes
  semánticas o entidades útiles para los vectores no territoriales.
- No usar porcentajes de densidad. Evitar keyword stuffing, repeticiones
  mecánicas y repetir una misma palabra más de dos veces seguidas en un
  párrafo.
- Mantener un tono cercano, educativo y profesional.
- Explicar el vocabulario técnico para personas no especializadas.
- Sustentar afirmaciones verificables cuando proceda.
- Usar negrita con moderación, preferentemente en bloques introductorios, y
  nunca en títulos ni como sustituto de una jerarquía clara.
- Adaptar cada idioma; no traducir literalmente si perjudica naturalidad o intención.

## Elementos on-page

Comprobar:

- `title` único, persuasivo y dentro del límite indicado por el proyecto; si
  no existe uno, usar como referencia un máximo de 60-65 caracteres
- `meta description` orientada al clic y sin repetición forzada
- un solo H1, coherente con el title y la propuesta de valor
- H2/H3 que organicen la respuesta sin saltos semánticos
- introducción que cubra la propuesta de valor y el topónimo principal dentro
  de las primeras 100 palabras cuando aplique
- párrafos escaneables, anchors descriptivos y listas/tablas solo cuando ayuden
- uno o dos H2/H3 relevantes cuando ayuden a resolver búsquedas relacionadas,
  sin forzar encabezados innecesarios
- comparativas, ventajas/inconvenientes y ejemplos concretos solo cuando
  aporten comprensión
- ALT fieles en una o dos imágenes clave cuando proceda, no usados para
  acumular keywords
- recursos visuales relevantes y su función dentro del contenido

## Zonas rojas

Evitar de forma taxativa:

- datos o claims no verificados
- keyword stuffing, doorway pages, cloaking o texto oculto
- contenido producido a escala sin valor real
- datos estructurados engañosos
- abuso de reputación o dominios caducados con fines manipulativos
- canibalización deliberada entre URLs

## Revisión

Antes de entregar, verificar:

1. límites del controlador, estructura local y progresión entre URL con el mapa de encabezados
2. ausencia de datos inventados
3. vectores e intención definidos por URL e idioma
4. diferenciación respecto a URLs cercanas
5. naturalidad de title, meta, headings, anchors y ALT
6. coherencia multilingüe sin traducción mecánica
