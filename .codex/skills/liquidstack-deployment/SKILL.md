---
name: liquidstack-deployment
description: "Configuración, revisión y validación de CI/CD y despliegues de proyectos LiquidStack: GitHub Actions, build de producción, artefactos, sitemap y robots estáticos, módulos dinámicos y QA posterior. Usar al crear o modificar workflows, pipelines o runbooks de despliegue de un stack consumidor; no usar para publicar releases del paquete liquidstack/core."
---

# LiquidStack Deployment

## Preparación

1. Leer las instrucciones del consumidor, ejecutar `git status --short` e
   identificar rama de publicación, public root y método real de despliegue.
2. Inspeccionar `composer.json`, `package.json`, `.env.production`,
   `.gitignore`, `vite.config.*` y los scripts de build; no asumir que todos
   los stacks tienen exactamente los mismos comandos.
3. Mantener credenciales, tokens SSH/FTP, claves de base de datos y el `.env`
   persistente fuera del repositorio y de los logs. El `.env` temporal que CI
   prepare para construir tampoco debe entrar en el artefacto ni sobrescribir
   el `.env` persistente del servidor. Un workflow nuevo requiere autorización
   para crear secretos, entornos o mutar producción.
4. Separar release de CORE, build del consumidor y despliegue: una etiqueta de
   `liquidstack/core` no publica por sí sola ninguna web consumidora.

## Primer despliegue de un proyecto local

1. Identificar si se trata de la primera instalación, una instalación ya
   operativa o un entorno previo de pruebas. Confirmar el dominio y el
   destino reales. Conservar el trabajo íntegramente local mientras falte
   hosting. Distinguir la publicación de código del traslado de contenido.
2. Si el primer despliegue incluye llevar datos a producción, seguir la
   [guía de promoción de la base y Media](../liquidstack-module-operations/references/production-db-media-promotion.md).
   Coordinar el respaldo, la instalación y las comprobaciones con
   [GitHub Actions](../liquidstack-github-actions/SKILL.md). Mantener
   separados el traslado inicial y las entregas recurrentes de código.
3. Antes de abrir el dominio, verificar los datos y la biblioteca en el
   servidor, la protección de documentos y los permisos. Después, comprobar
   por HTTPS la revisión desplegada, las rutas de cada idioma y los accesos
   activos. [Pasar el desarrollo a consulta de producción](../liquidstack-module-operations/references/shared-production.md)
   y comprobar WebAdmin y el acceso público a cuentas en el dominio real.

## Integridad del artefacto

- Conservar el paquete de Composer completo. WebAdmin lee las plantillas
  de acceso desde `vendor/liquidstack/core/stubs/App/templates/` en cada instalación.
  Ejecutar el diagnóstico en el artefacto final. Si aparece
  `templates.missing_or_invalid`, reconstruirlo antes de activar la versión.
  Probar con GET anónimo el formulario de acceso y el de recuperación
  bajo el prefijo configurado (por defecto `/admin/login` y `/admin/password/forgot`).
  Validar el formulario recibido además del estado HTTP. HEAD no basta.
- Conservar el almacenamiento privado de medios fuera de las versiones
  y comprobar permisos, directorios ocultos y límites de `open_basedir`.
  Probar una imagen publicada y confirmar tipo MIME, contenido y caché
  tras el cambio. Verificar que un original privado siga sin ser público.

## Contrato del build de producción

- Cuando `package.json` use el contrato LiquidStack habitual, ejecutar
  `npm run build`; no sustituirlo por una llamada directa a `vite build`.
  El lifecycle de npm ejecuta antes `prebuild`, y el script `build` debe aplicar
  el perfil de producción, ejecutar `php App/tools/build-sitemap.php` y
  compilar Vite.
- Instalar antes las dependencias necesarias para esos pasos. Usar el lockfile
  efectivo del proyecto (`composer install` y `npm ci` cuando corresponda),
  sin `--no-plugins` ni `--no-scripts` cuando CORE deba sincronizar sus piezas,
  y hacer fallar el job si instalación, pruebas, sitemap o Vite fallan.
- Confirmar que `RAIZ` es el dominio HTTPS canónico de producción, nunca
  localhost, staging ni un host legado. El generador estático vigente usa esa
  clave aunque otros pasos admitan aliases. `.env.production` debe contener
  solo overrides no secretos; los secretos proceden del entorno protegido del
  workflow.
- Construir una sola vez y desplegar ese mismo workspace o artefacto. El
  paquete que llega al servidor debe contener, además del runtime que necesite
  el hosting, `public/sitemap.xml`, `public/robots.txt`, el manifest de Vite y
  los assets generados. En un destino Apache debe incluir también
  `public/.htaccess`. No generar el sitemap en un job y desplegar después otro
  checkout sin esos resultados.
- En local, restaurar el perfil de desarrollo tras probar un build. En CI el
  job es efímero y debe conservar el perfil de producción hasta empaquetar.

## PHP web y Dinahosting

- Con WebAdmin activo, directamente o por otro módulo, CORE instala
  `public/.php.ini` solo si falta, con `zend.exception_ignore_args=On`.
  Las personalizaciones existentes se preservan; no trasladarlo a la raíz
  privada del backend ni tratarlo como un `.env`.
- En Dinahosting, incluir este dotfile en el artefacto/FTP junto al `index.php`
  del document root efectivo (`www` en su topología habitual). No asumir que
  copiarlo al servidor activa la directiva: comprobar el valor efectivo de PHP
  web por separado del CLI. Otros proveedores pueden usar otro mecanismo.
  Referencia del proveedor: [modificar parámetros PHP](https://dinahosting.com/ayuda/como-modificar-parametros-php/).
- Si PHP-FPM o la configuración del hosting impiden aplicarlo, pedir a soporte
  que active la directiva y recargue el servicio. No sustituirlo por `ini_set`,
  relajar el guard de seguridad ni publicar un `phpinfo()` con datos sensibles.
- Mantener también DB y Media privadas y persistentes: este fichero no
  sustituye su promoción ni autoriza copiar `.env` o storage dentro de `www`.

## Correo de invitaciones WebAdmin

- Invitar o reenviar desde `/admin/users` solo encola trabajo; no implica un
  envío SMTP. Antes de cerrar una producción con invitaciones habilitadas,
  verificar un scheduler externo activo que ejecute por proyecto
  `liquidstack:webadmin:mail:dispatch` en lotes de `--limit=1..100`. Composer
  no instala cron y el build no procesa la cola.
- Comprobar el PHP efectivo de la tarea, no solo `/admin`: el `.php.ini` del
  document root no garantiza `zend.exception_ignore_args=On` en consola.
  Cuando proceda, invocar el binario CLI verificado con
  `-d zend.exception_ignore_args=1`, sin cambiar ni relajar el guard del runtime.
- Usar rutas y directorio de trabajo explícitos, exclusión de solapes, estado
  privado persistente y alertas de fallo. Registrar únicamente códigos de
  salida y contadores seguros, nunca credenciales, destinatarios o tokens.
  Seguir el runbook de CORE
  `docs/mejoras-pendientes/webadmin-mail-scheduler-produccion.md`.
- Con autorización, probar una invitación a un buzón controlado y comprobar
  cola, aceptación SMTP y recepción por separado. `pending` con cero intentos
  apunta a una cola sin procesar, no a un rechazo del proveedor; `sent` prueba
  aceptación SMTP, no llegada al buzón. Verificar al menos una ejecución real
  del scheduler. No reenviar ni editar estados o fechas para simular éxito.
- La recuperación de contraseña es síncrona y no utiliza este outbox: no
  convertirla en una tarea ni enviar invitaciones ajenas desde ese POST.

## Sitemap estático

- `App/tools/build-sitemap.php` construye `public/sitemap.xml` desde
  `App/config/routes/get.php` y actualiza las declaraciones `Sitemap:` de
  `public/robots.txt`. Debe ejecutarse antes de cada despliegue, aunque el
  commit parezca modificar solo copy.
- Comprobar las rutas públicas concretas de `get.php` y las exclusiones
  `sitemap => false`. CORE agrupa las variantes por `translation_key` y,
  cuando falta, por `content`. Compartir la clave solo entre traducciones
  reales. Contrastar las URL de los XML con las canónicas, las alternancias
  recíprocas del HTML y el cambio de idioma seguido de recarga directa.
- Verificar por separado la portada (`ES_SIMPLIFICADO`), los interiores
  (`LANG_DEFAULT_PREFIX`) y la barra final (`URL_TRAILING_SLASH`). Conservar
  la grafía de las rutas existentes durante una migración.
- `App/config/sitemaps.php` permite un índice de compilación con `index_path`
  y mapas propios mediante `additional_paths`. Cuando un controlador ya
  sirve el índice, mantener esa ruta libre de archivos físicos. Verificar
  el resultado después de cualquier `postbuild` del consumidor.
- Consultar por GET y HEAD el índice y cada hijo anunciado. Comprobar host,
  estado 200, XML y ausencia de URL privadas o duplicadas. Calendar puede
  exponer `sitemap_path` si la agenda es pública. Su gestión pertenece a
  WebAdmin incluso en instalaciones sin Blog ni Commerce.
- No afirmar que una edición de copy cambia `<lastmod>`: comprobar primero si
  la versión instalada del generador lo emite. El contrato actual de CORE no
  incluye `lastmod` en el sitemap estático.
- Con `mode => auto`, robots anuncia solo el índice. El mapa de páginas se
  compila y los proveedores dinámicos se consultan en cada lectura del índice.
  Configurar `providers` para catálogos y `aliases` para migraciones, sin
  duplicar controladores en el consumidor. Consultar la guía de CORE
  `docs/sitemaps-1.50.md`. En el previo usar `publish => false` y noindex.
- Validar XML, origen, alternativos y anuncios tras el último paso del build.
  Probar también el receptor externo y la reversión de la entrega.

## Sitemap dinámico del Blog

- `/blog-sitemap.xml` es una respuesta PHP construida desde la base de datos de
  producción; no es un fichero que deba generarse, descargarse ni incluirse en
  el artefacto del workflow.
- Guardar o crear un borrador no lo anuncia. Tras publicar o republicar una
  variante con el runtime y la base de datos disponibles, la siguiente
  petición al endpoint debe reflejarla sin commit, build, cron ni despliegue.
  Retirarla debe eliminarla del sitemap.
- Solo se anuncian variantes publicadas e indexables. `noindex`, Dummy, estados
  incompletos o retirados quedan fuera; cada locale se evalúa por separado.
- El workflow debe validar el descubrimiento de Blog desde el índice cuando
  haya artículos indexables (línea directa solo en proyectos heredados) y
  desplegar su configuración/ruta. La base de datos y, si se activa LKG, su
  storage privado deben ser persistentes y no borrarse con cada release.
- La actualización del endpoint es inmediata tras la transacción de
  publicación; el rastreo y la indexación por buscadores ocurren después según
  sus propios tiempos y no pueden garantizarse desde el deploy.

## Comprobación de scripts públicos

Cuando cambie el head o sus orígenes, probar una página estática y las
listas y fichas de Blog y Calendar activos. Verificar una sola instancia
del fragmento, nonce de la respuesta en cada script donde la política lo
exija, carga en Red y ejecución real. Revisar los bloqueos en consola,
incluidas las peticiones del gestor de consentimiento. Comparar dos
respuestas sin registrar valores de nonce. Verificar que WebAdmin y el
acceso privado siguen sin cargar el contenedor público. En un perfil de
prueba aislado diferenciar carga, consentimiento y medición. No registrar
visitas de prueba en una propiedad real ni editar el contenedor del cliente.

## Validación del workflow

Antes de darlo por terminado:

1. Verificar que el trigger previsto ejecuta pruebas y `npm run build` antes
   del paso que sube archivos.
2. Comprobar dentro del artefacto que sitemap y robots existen, son válidos y
   usan exclusivamente el origen canónico de producción.
3. Confirmar que los ficheros de descubrimiento llegan realmente al document
   root y no quedan reemplazados por un checkout o build posterior; excluir
   expresamente del artefacto cualquier `.env` temporal de CI.
4. Hacer QA HTTP postdeploy: canonicalización de host/HTTPS, `200` para
   sitemap y robots, tipo de contenido correcto y
   `Cache-Control: public, no-cache, must-revalidate` sin `Expires` prolongado.
   Con Blog o WebAdmin activos, comprobar además que sus respuestas PHP no
   heredan una caducidad general del hosting que contradiga el `Cache-Control`
   del runtime; conservar por separado la caché larga de los assets estáticos.
5. Con Blog activo, comprobar `/blog-sitemap.xml`, su ETag, que no crea sesión
   y que una petición condicional puede devolver `304`.
6. No aplicar migraciones automáticamente solo por configurar CI/CD. Preparar
   plan y dry-run y mantener cualquier `apply` bajo autorización explícita.
7. Con invitaciones WebAdmin habilitadas, cerrar también el circuito de correo
   anterior. Un login operativo, un `doctor` correcto o un envío manual no
   demuestran que las invitaciones futuras se procesen automáticamente.

## Actualización de páginas abiertas

Core incorpora el aviso a las páginas HTML completas de producción servidas por
Application. No añadir otro modal en cada web. El idioma de la página prevalece
sobre LANG_DEFAULT y el primer idioma registrado en App/config/langs.php.

- Identificar la revisión activa de cada web. En despliegues por directorio o
  fichero privado .release se reconoce SHA-run-attempt. Si el alojamiento
  mantiene las dependencias aparte, usar LIQUIDSTACK_RELEASE_ID ligado a la
  activación o App/config/deployment-revision.php que devuelva la revisión
  publicada y null durante la transición. En su ausencia Core usa la referencia
  de Composer y el manifiesto de Vite. Probar también un cambio solo de PHP.
- Verificar tras la publicación que X-LiquidStack-Release coincide en el HTML
  y en /_liquidstack/release/check.js. Este último debe responder sin caché,
  sin sesión y sin redirección. Las rutas notice.js y notice.css han de cargar
  desde el mismo origen con la política de seguridad vigente. Mantener el
  versionado de recursos y la revalidación del HTML en el servidor y el CDN.
- Dejar una pestaña abierta entre dos despliegues. El aviso confirma dos veces
  el cambio y permite aplazar la recarga. Comprobar que la edición, el panel
  y las operaciones pendientes se conservan. Los editores externos pueden
  cancelar el evento liquidstack:before-reload o marcar data-ls-reload-blocked.
  Una subida sin activar en producción no debe generar el aviso.

## Entrega

Indicar qué dispara el workflow, qué commit se construye, qué artefacto se
despliega, qué entorno controla el origen canónico y qué comprobaciones se han
realizado. Distinguir siempre entre “el sitemap está disponible” y “el buscador
ya lo ha rastreado o indexado”.
