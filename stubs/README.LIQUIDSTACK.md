# Manual del stack LiquidStack

> Fichero gestionado por `liquidstack/core`. No lo personalices: usa el
> `README.md` del proyecto para documentación propia del cliente.

Todos los comandos se ejecutan desde la raíz del stack.

## Revisión de páginas públicas

La [guía de auditoría](.codex/skills/seo-content/references/auditoria.md)
explica cómo comprobar acceso, recursos de terceros, indexación y contenido por
idioma. Para revisar el HTML de todas las páginas de los mapas, usa
`python vendor/liquidstack/core/tools/check-sitemaps.py https://example.com --pages`
con tu origen HTTPS. Cada página añade una solicitud. El modo sin opciones
conserva la comprobación rápida de los XML. En Commerce una ruta de producto
con sintaxis inválida vuelve al enrutador de la web para que sirva su 404.

## Jornadas de Calendar y marca del correo

Para usar **Calendario → Jornadas**, revisa el plan de migraciones de
WebAdmin, aplica la migración aditiva `0009_webadmin_calendar_days` en el
entorno previsto y recompila los recursos del sitio. La agenda general y
cada colección de `App/config/calendar-collections.php` tienen horarios
independientes. Los eventos existentes siguen disponibles mientras la
migración está pendiente. Consulta la guía de jornadas y plantillas en
`vendor/liquidstack/core/docs/webadmin-calendar.md`.

Los mensajes generados con `TransactionalEmail` admiten un logotipo de
proyecto opcional. Coloca el PNG en `public/assets/mail/` y configura su
nombre de archivo, texto alternativo y ancho en
`App/config/transactional-email.php`. Si omites la configuración se conserva
el nombre en texto. Verifica los adjuntos CID con `preSend()` siguiendo
`vendor/liquidstack/core/docs/transactional-email.md`.

## Incorporar los cambios de 1.37

WebAdmin incluye Calendar y Forms sin activar Blog ni Commerce. Las migraciones
0006 a 0008 incorporan categorías, eventos y excepciones, formularios con
revisiones y eventos sin hora de fin. Revisa los permisos de los roles propios.
La migración 0008 está marcada como destructiva por el cambio de restricciones.
Comprueba el plan y una copia restaurable antes de autorizarla. Repite el
ensayo tras aplicar los cambios. Composer por sí solo no migra la base.

Para habilitar el formulario universal añade estas dos entradas al array
existente de `App/config/routes/post.php`.

```php
'/_liquidstack/forms/submit' => 'formPublicSubmit.php',
'/_liquidstack/forms/inline' => 'formPublicInline.php',
```

Registra las fuentes JSON y los destinos locales en los ficheros de proyecto
`App/config/forms.php`, `forms-actions.php` y `forms-public.php`. El ejemplo sin
envío de BASE se basa en `vendor/liquidstack/core/examples/forms/conditional-example.json`.
Cada acción debe estar expresamente registrada por el proyecto.

El acceso privado se selecciona de forma independiente.

```powershell
composer require "liquidstack/accounts:*" --with-all-dependencies
```

Define `LIQUIDSTACK_ACCOUNTS_SECURITY_KEY` con una clave aleatoria independiente,
las rutas del portal y un proveedor de admisión. Los permisos se comprueban
en cada destino, incluso si su enlace está oculto en el megamenú.

Las rutas de varios idiomas admiten una `translation_key` compartida. Usa
`LANG_DEFAULT_PREFIX=0` para omitir el prefijo principal y
`URL_TRAILING_SLASH=1` para activar la barra final si tu mapa de rutas y
servidor lo admiten. La cabecera y las rutas siguen perteneciendo al proyecto.
Consulta `vendor/liquidstack/core/docs/adopcion-1.37.md` para adaptar la
navegación, los recursos, el editor en línea y las vistas del Blog.

## Levantar y compilar

```powershell
npm install
npm run lad
```

LAD muestra los puertos reales de PHP y Vite; pueden cambiar si están ocupados.
Para generar producción:

```powershell
npm run build
```

El despliegue de código usa SSH con verificación del servidor y una entrega
incremental de los archivos gestionados que cambian respecto a la versión
instalada. La primera entrega parte de un paquete completo verificado. Mantén
la DB, Media, copias, secretos y `.env` privados fuera del paquete y del alcance
de la limpieza. Al volver al desarrollo, recupera el perfil local con LAD.

### PHP web en Dinahosting

Con WebAdmin activo, CORE crea `public/.php.ini` si falta, con
`zend.exception_ignore_args=On`, y preserva cualquier copia existente.
Al desplegar en Dinahosting, incluye este archivo oculto junto al `index.php`
del document root efectivo (`www`), no en la raíz privada del backend.
Comprueba que PHP web aplica la directiva: el valor del CLI no lo demuestra.
Otros proveedores pueden requerir otro mecanismo; si el hosting impide el
cambio, soporte debe activarlo y recargar PHP. No lo sustituyas por `ini_set`
ni desactives la protección de WebAdmin.

## Actualizar CORE sin cambiar los módulos activos

```powershell
git status --short
composer require "liquidstack/core:^1.37" --with-all-dependencies
npm install
composer show liquidstack/core --locked
composer liquidstack:doctor --format=json
composer liquidstack:migrate --plan --format=json
composer liquidstack:migrate --dry-run --format=json
```

El comando anterior deja `^1.37` en `composer.json`. Ese caret permite que cada
actualización instale la última release estable `1.x`; no lo sustituyas por una
versión exacta como `1.37`.

Un update sincroniza código y recursos. Nunca migra la DB, crea cuentas,
inicializa Media ni envía correo automáticamente.

## Base de datos y biblioteca Media del proyecto

En cuanto dispongas de acceso al hosting, utiliza desde desarrollo y
producción la misma DB de producción y la misma biblioteca Media persistente
del servidor. Por ejemplo, al guardar un artículo desde tu equipo, el texto,
la imagen destacada y las imágenes interiores se guardan directamente en el
hosting. Lo mismo ocurre con las fichas y galerías de Commerce. El contenido
conserva su estado de borrador o publicado sin esperar a un push.

| Situación | Dónde trabajar |
| --- | --- |
| Hosting disponible | Conecta a la DB de producción y usa la biblioteca del servidor desde el primer artículo. |
| Sin acceso inicial al hosting | Usa DB y Media locales de forma temporal y migra ambas una sola vez cuando tengas acceso. |
| Interrupción del acceso compartido | Detén la operación y muestra el error. Evita cualquier retorno automático a datos locales. |
| Pruebas y demos | Usa DB, Media y correo aislados de producción. |

WebAdmin, Blog y Commerce comparten una sola conexión `LIQUIDSTACK_DB_*`.
No existen dos bloques simultáneos «local» y «producción»: cada runtime usa el
único bloque de su `.env` privado. CORE no carga por sí solo
`.env.development` o `.env.production`; si el proyecto usa perfiles, su
tooling materializa primero el perfil elegido en `.env`.

Conserva `DEV_MODE=1`, el origen de desarrollo y HMR en el equipo local.
Desactiva los datos de ejemplo cuando uses producción. En Commerce configura
`LIQUIDSTACK_COMMERCE_DEVELOPMENT_FIXTURES=0`. Antes de escribir,
ejecuta `composer liquidstack:doctor --format=json` y verifica la identidad
del servidor y la base seleccionada, especialmente si usas un túnel.

Media sigue siendo filesystem. Cambiar la conexión de DB no traslada las
imágenes ni da acceso a sus archivos. En el servidor configura
`LIQUIDSTACK_WEBADMIN_MEDIA_STORAGE_ROOT` como ruta absoluta, privada y
persistente fuera de la raíz pública y del árbol reemplazado por el despliegue.
Si se configura, una ruta relativa como `storage/liquidstack/webadmin/media` es
inválida. Dejar la variable vacía en desarrollo con origen loopback activa
almacenamiento local, válido solo para el arranque sin hosting o pruebas aisladas.

Si PHP local no tiene acceso seguro a la biblioteca productiva, abre desde
desarrollo el WebAdmin del servidor por HTTPS para editar y subir archivos.
Bloquea la edición local paralela y sirve las variantes públicas desde el
hosting. Verifica desde ambos entornos que el contenido publicado y todas sus
imágenes se ven antes de desplegar código. Revisa los borradores únicamente
en el gestor autenticado.

### Caso 1: crear contenido en DB local y promoverlo después

Usa este recorrido solo si comenzaste sin acceso al hosting. En cuanto
dispongas de acceso, respalda origen y destino, comprueba la restauración
y haz el traslado conjunto de DB y Media. Los pasos de importación completa
requieren un destino vacío. Si ya hay datos, concilia los contenidos sin
sobrescribirlos. Consulta la [guía de promoción](.codex/skills/liquidstack-module-operations/references/production-db-media-promotion.md).

1. Configura el `.env` local con `LIQUIDSTACK_DB_HOST=127.0.0.1` o
   `localhost`, crea una DB vacía y sigue «Aplicar migraciones pendientes» y
   «Primera activación de WebAdmin».
2. Crea el contenido en WebAdmin. Las imágenes se guardan en
   `LIQUIDSTACK_WEBADMIN_MEDIA_STORAGE_ROOT`, no dentro de la DB.
3. Antes del corte, congela escrituras y crea un backup conjunto de DB y Media.
   Verifica que `.staging` esté vacío.
4. Exporta la DB completa —estructura, datos y `ls_module_migrations`— a una
   ubicación privada fuera del repositorio. Este bloque solicita la contraseña
   sin incluirla en el historial de consola:

   ```powershell
   $LsDumpTool = (Resolve-Path -LiteralPath (Read-Host 'Ruta de mysqldump.exe')).Path
   $LsBackupDir = (Resolve-Path -LiteralPath (Read-Host 'Directorio privado para el backup')).Path
   $LsLocalHost = Read-Host 'Host de la DB local'
   [int] $LsLocalPort = Read-Host 'Puerto de la DB local'
   $LsLocalDb = Read-Host 'Nombre de la DB local'
   $LsLocalUser = Read-Host 'Usuario de la DB local'
   $LsDumpFile = Join-Path $LsBackupDir ("liquidstack-$((Get-Date).ToString('yyyyMMdd-HHmmss')).sql")
   & $LsDumpTool "--host=$LsLocalHost" "--port=$LsLocalPort" `
       "--user=$LsLocalUser" --password --single-transaction --quick `
       --default-character-set=utf8mb4 "--result-file=$LsDumpFile" $LsLocalDb
   if ($LASTEXITCODE -ne 0) { throw 'Falló la exportación de la DB.' }
   Get-Item -LiteralPath $LsDumpFile | Select-Object FullName, Length
   ```

5. Crea en el hosting una DB realmente vacía y su usuario acotado. Impórtala
   mediante el panel del proveedor o, si el cliente MySQL puede llegar al
   destino mediante red confiable/VPN/túnel, con:

   ```powershell
   $LsMysqlTool = (Resolve-Path -LiteralPath (Read-Host 'Ruta de mysql.exe')).Path
   $LsDumpFile = (Resolve-Path -LiteralPath (Read-Host 'Ruta del dump SQL')).Path
   $LsProdHost = Read-Host 'Host o extremo local del túnel'
   $LsProdPort = Read-Host 'Puerto'
   $LsProdDb = Read-Host 'Nombre de la DB productiva vacía'
   $LsProdUser = Read-Host 'Usuario de la DB productiva'
   $LsSqlPath = $LsDumpFile.Replace('\', '/')
   if ($LsSqlPath -match '\s') { throw 'Mueve el dump a una ruta privada sin espacios.' }
   if ((Read-Host 'Escribe IMPORTAR para continuar') -cne 'IMPORTAR') { throw 'Importación cancelada.' }
   & $LsMysqlTool "--host=$LsProdHost" "--port=$LsProdPort" `
       "--user=$LsProdUser" --password "--database=$LsProdDb" `
       --default-character-set=utf8mb4 "--execute=SOURCE $LsSqlPath"
   if ($LASTEXITCODE -ne 0) { throw 'Falló la importación de la DB.' }
   ```

6. Antes de copiar Media, crea fuera del repositorio un inventario relativo de
   bytes y SHA-256. Ejecuta el mismo bloque sobre la copia productiva y compara
   ambos CSV; el número de ficheros por sí solo no demuestra integridad:

   ```powershell
   $LsMediaRoot = (Resolve-Path -LiteralPath (Read-Host 'Ruta Media que se va a inventariar')).Path
   $LsInventoryDir = (Resolve-Path -LiteralPath (Read-Host 'Directorio privado para el inventario')).Path
   $LsStaging = Join-Path $LsMediaRoot '.staging'
   if ((Test-Path -LiteralPath $LsStaging) -and @(Get-ChildItem -LiteralPath $LsStaging -Force).Count -ne 0) {
       throw 'Media contiene un staging pendiente; detén el corte.'
   }
   $LsInventoryFile = Join-Path $LsInventoryDir ("media-$((Get-Date).ToString('yyyyMMdd-HHmmss')).csv")
   Get-ChildItem -LiteralPath $LsMediaRoot -Recurse -Force -File |
       ForEach-Object {
           [PSCustomObject]@{
               Path = $_.FullName.Substring($LsMediaRoot.Length).TrimStart('\', '/')
               Bytes = $_.Length
               Sha256 = (Get-FileHash -LiteralPath $_.FullName -Algorithm SHA256).Hash
           }
       } | Sort-Object Path | Export-Csv -LiteralPath $LsInventoryFile -NoTypeInformation -Encoding UTF8
   Get-Item -LiteralPath $LsInventoryFile | Select-Object FullName, Length
   ```

   Copia después la raíz completa a su ubicación productiva privada y
   persistente, incluidos marker, dotfiles y cuarentena. No uses una
   sincronización con borrado sobre una raíz viva y no ejecutes
   `media:init --adopt-existing` sobre una raíz que ya conserva su marker.
7. Configura el `.env` del servidor con sus `LIQUIDSTACK_DB_*` y
   `LIQUIDSTACK_WEBADMIN_MEDIA_STORAGE_ROOT`. Repite `doctor`, plan y dry-run.
   Si hay migraciones pendientes, aplica solo las autorizadas tras otro
   backup. Compara recuentos y prueba login, Media, Blog, Commerce e imágenes.
8. Conecta el perfil de desarrollo a la DB y a la biblioteca del servidor
   como se indica arriba. Retira la copia local del flujo editorial.

Conserva una copia recuperable de DB y Media del mismo punto lógico.

### Caso 2: desarrollar desde el principio contra una DB productiva vacía

1. Crea la DB y el usuario en el hosting. Desde el equipo local usa únicamente
   un endpoint autorizado y cifrado —preferentemente VPN o túnel—. CORE no
   configura todavía TLS/CA para una conexión MySQL pública directa.
2. En el `.env` privado local, `LIQUIDSTACK_DB_HOST` es el host remoto o el
   extremo local del túnel. En el `.env` privado del servidor puede ser
   `127.0.0.1` o el hostname interno del proveedor. No copies el `.env` local
   completo a producción.
3. Ejecuta `doctor`, plan y dry-run. Tras verificar la copia, aplica desde un
   único entorno el `--apply` autorizado. Escribe en producción incluso si lo
   lanzas desde el equipo local.
4. Inicializa Media en el servidor antes de la primera subida y ejecuta el
   onboarding con el origen HTTPS de producción. Verifica que el acceso desde
   desarrollo usa esa biblioteca. No hay una segunda copia que sincronizar.

### Datos demo heredados de BASE

Reinstalar el proyecto, actualizar CORE o aplicar migraciones no actualiza el
contenido de una DB ya importada. Si se reutiliza una DB procedente de una
versión anterior de BASE, conservará sus posts, assets y referencias antiguos.
Las migraciones no actualizan ni reponen esos datos demo.

Para obtener el snapshot demo actual, importa el `example_liquidstack_dev.sql`
de la misma versión de BASE únicamente sobre una DB de pruebas aislada y
vacía tras un backup. Cuando ese SQL ya contenga los posts y metadatos Media,
prepara el almacenamiento de pruebas con estos comandos.

```powershell
composer liquidstack:media:init --yes --format=json
composer liquidstack:demo-blog-media:install
```

El segundo comando solo existe en proyectos derivados de BASE que conserven
su instalador demo: copia los AVIF, pero no crea filas ni referencias en la DB.
Mantén la instalación demo separada del contenido real y sus archivos.

### Caso 3: añadir módulos a un stack y DB existentes

Primero actualiza CORE:

```powershell
composer require "liquidstack/core:^1.37" --with-all-dependencies
```

Después ejecuta solo la opción necesaria. Blog y Commerce incluyen WebAdmin,
pero no se incluyen entre sí.

```powershell
# Solo WebAdmin
composer require "liquidstack/webadmin:*" --with-all-dependencies
```

```powershell
# Blog + WebAdmin
composer require "liquidstack/blog:*" --with-all-dependencies
```

```powershell
# Commerce + WebAdmin
composer require "liquidstack/commerce:*" --with-all-dependencies
```

```powershell
# Blog + Commerce + WebAdmin
composer require "liquidstack/blog:*" "liquidstack/commerce:*" `
    --with-all-dependencies
```

Revisa qué necesita la DB sin escribir:

```powershell
composer liquidstack:doctor --format=json
composer liquidstack:migrate --plan --format=json
composer liquidstack:migrate --dry-run --format=json
```

`composer require` no aplica migraciones ni borra datos. Antes de continuar,
comprueba que WebAdmin y todos los módulos activos usan la misma conexión y que
sus prefijos no colisionan con tablas existentes. En proyectos nuevos debe ser
`connection => liquidstack`; conserva `shared` únicamente en un consumidor
legacy que ya lo utilice de forma intencionada y común a todos los módulos.

Si acabas de añadir Blog, prepara su vista pública antes de migrar:

```powershell
composer liquidstack:blog:adopt-public-shell
npm run build
composer liquidstack:blog:adopt-public-shell --apply --yes
composer liquidstack:doctor --format=json
```

Commerce nace con `public.enabled=true` en
`App/config/modules/commerce.php`. Ponlo en `false` mientras prepares el
catálogo si todavía no debe ser público.

Después del dry-run, crea y verifica un backup conjunto de la DB y del storage
Media actuales. Aplica el plan mediante la sección siguiente y cierra la
adopción. Ejecuta las operaciones de Media y onboarding en el servidor cuando
uses la DB de producción. Compila en el entorno de build.

```powershell
composer liquidstack:media:init --yes --format=json
composer liquidstack:webadmin:onboard --yes --format=json
composer liquidstack:doctor --format=json
npm install
npm run build
```

`media:init` es idempotente sobre una raíz ya inicializada. Repetir onboarding
tras añadir un módulo reconcilia las capacidades y las dos identidades
protegidas; no equivale a repetirlo después de una actualización ordinaria.
Comprueba `/admin`, la web pública y las rutas Blog o Commerce añadidas.

## Aplicar migraciones pendientes

`--plan` no conecta. `--dry-run` consulta la DB sin escribir. Antes de aplicar,
comprueba el host de `LIQUIDSTACK_DB_*` y crea un backup recuperable de DB y
Media. Si el stack local apunta a producción, `--apply` escribirá en producción.

Tras revisar el plan y el backup:

```powershell
composer liquidstack:migrate --apply --yes --format=json
composer liquidstack:migrate --dry-run --format=json
composer liquidstack:doctor --format=json
```

No continúes hasta obtener cero pendientes y cero bloqueadores. Usa
`--allow-destructive --backup-confirmed` únicamente cuando el plan marque una
migración como destructiva; esos flags no crean el backup:

```powershell
composer liquidstack:migrate --apply --yes --format=json `
    --allow-destructive --backup-confirmed
composer liquidstack:migrate --dry-run --format=json
```

## Acceso por invitación y documentos escolares

En un proyecto con Accounts y WebAdmin, `registration_mode=invitation` en
`App/config/modules/accounts.php` reserva el alta al personal autorizado.
Configura las rutas públicas por idioma, el proveedor de correo, los permisos
iniciales y, si el proyecto requiere aceptación versionada, `acceptance_version`
y los textos de `acceptance`. La ficha de usuario permite mantener un alias
interno y comprobar la activación y el último inicio de sesión.

Al actualizar Accounts comprueba el plan de migraciones, incluida
`0003_accounts_activation`, en el entorno de destino. Verifica el respaldo,
aplica únicamente los cambios revisados y vuelve a comprobar el plan antes
de habilitar la nueva interfaz. Las invitaciones de usuarios web se gestionan
por separado de las de operadores del panel.

Para activar Documentos escolares configura `App/config/modules/school-documents.php`
y un directorio persistente de escritura fuera de la raíz pública mediante
`LIQUIDSTACK_WEBADMIN_SCHOOL_DOCUMENTS_ROOT`. El calendario se puede publicar
por curso. Los horarios y documentos reservados requieren un permiso de
Accounts en cada petición. Verifica con y sin sesión las descargas y la
revocación. Consulta `vendor/liquidstack/core/docs/webadmin-school-documents.md`
y `vendor/liquidstack/core/docs/accounts-roles-profiles.md`.

## Scripts del head público

En Blog y Calendar reutiliza el nonce generado en cada respuesta. Calcula
`$headScriptNonceAttribute` antes de usarlo en las etiquetas externas e inline.
Los proyectos con un mismo head y los mismos servicios pueden mantener sus
orígenes HTTPS en `App/config/public-security-sources.php` y requerir ese mapa
como `security_sources` en `blog-public.php` y `calendar.php` bajo
`App/config/modules`. Un proveedor propio `security_policy` de Blog sigue
gestionando su propia lista. Revisa los avisos de `liquidstack:doctor` y la
consola del navegador. Mantén separados el consentimiento, los permisos de
carga de recursos y las pantallas privadas del panel.

## Instagram en WebAdmin

Con WebAdmin activo puedes habilitar «Redes sociales» bajo el prefijo del
panel, por defecto `/admin/social`. El proyecto crea `App/config/modules/social.php`.

```php
<?php
return [
    'enabled' => true,
    'instagram' => [
        'username' => 'perfil_del_centro',
        'profile' => true,
        'mode' => 'manual',
        'posts' => [],
    ],
];
```

Sustituye el usuario por el identificador real en minúsculas, sin arroba.
Para una cuenta pública personal basta el modo manual. Activa el perfil para
reservar un marco y pega hasta dos enlaces de publicaciones. Al desactivarlo
caben tres enlaces. Comprueba con la persona responsable que puedan insertarse
y mostrarse en la web. El panel no descarga contenido para validar enlaces.

El estado privado vive en `storage/webadmin/social`. Si cada despliegue crea
una carpeta de versión, fija `LIQUIDSTACK_SOCIAL_STORAGE` a una ruta absoluta
privada y persistente por proyecto. Inclúyela en las copias de seguridad.
La galería pública se integra en la vista mediante `moduleInstagram01`. El panel
por sí solo no inserta bloques en la web. Consulta la [guía del proveedor](vendor/liquidstack/core/docs/webadmin-social.md)
para configurar la vista, el consentimiento y la sincronización opcional de cuentas profesionales.

## Primera activación de WebAdmin

Después de las migraciones, revisa los dos correos de mantenimiento y
titular del proyecto. Inicializa Media si está activo y prepara el acceso.

```powershell
composer liquidstack:media:init --yes --format=json
composer liquidstack:webadmin:onboard --yes --format=json
composer liquidstack:doctor --format=json
```

En una base nueva comprueba `awaiting_first_password=2`, `queued_invites=0`
y `sent=0`. Las dos cuentas se guardan sin contraseña. La instalación no envía
correo. Antes de entrar confirma que el origen HTTPS y el SMTP de producción
son los del proyecto. En una prueba local usa el origen anunciado por LAD y
un capturador de correo.

1. Abre el acceso al panel y pulsa «Crear o recuperar contraseña».
2. Indica el correo de la cuenta que vas a usar y abre el enlace que recibas.
3. Comprueba el sitio y la dirección que muestra el formulario. Guarda tu
   contraseña y entra. Si el enlace caduca, pide otro desde el mismo acceso.

Cada cuenta se activa por separado. Tras entrar puedes cambiar la clave en
«Mi perfil». Repetir la instalación conserva las contraseñas y la titularidad.
Las invitaciones de otros administradores y editores se gestionan desde
«Equipo del panel». Consulta la [guía del alta](vendor/liquidstack/core/docs/webadmin-bootstrap.md).

## Variables esenciales

La plantilla comentada completa es `.env.example`. Nunca versiones `.env` con
secretos reales.

| Grupo | Variables | Función |
| --- | --- | --- |
| Entorno | `RAIZ`, `DEV_MODE`, `DISPLAY_ERROR` | Origen activo y modo de ejecución. |
| Idiomas | `LANG_DEFAULT`, `MULTILANG`, `ES_SIMPLIFICADO`, `LANG_SKIP_UPDATE` | Rutas e hidratación de idiomas. |
| CookieLad | `COOKIE_LAD_KEY`, `COOKIE_LAD_COLOR` | Widget de consentimiento; clave vacía lo desactiva. |
| DB modular | `LIQUIDSTACK_DB_HOST`, `LIQUIDSTACK_DB_PORT`, `LIQUIDSTACK_DB_NAME`, `LIQUIDSTACK_DB_USER`, `LIQUIDSTACK_DB_PASSWORD`, `LIQUIDSTACK_DB_CHARSET` | Única DB compartida por WebAdmin, Blog y Commerce. |
| Seguridad | `LIQUIDSTACK_WEBADMIN_SECURITY_KEY` | Clave base64url privada de 43 caracteres; sustituye el valor demo. |
| Bootstrap | `LIQUIDSTACK_WEBADMIN_SYSTEM_SUPERADMIN_EMAIL`, `LIQUIDSTACK_WEBADMIN_SITE_ADMIN_EMAIL` | Dos direcciones distintas para las cuentas protegidas de la primera instalación. |
| SMTP | `MAIL_HOST`, `MAIL_PORT`, `MAIL_ENCRYPTION`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_FROM_NAME` | Transporte compartido de correo. |
| Formularios | `MAIL_ADMIN`, `MAIL_LAD`, `MAIL_LAD_BIS`, `MAIL_WEB` | Destinatarios; no son credenciales SMTP. |
| Transporte WebAdmin | `LIQUIDSTACK_WEBADMIN_MAIL_TRANSPORT` | Usa `smtp` o `local_capture_smtp`. |
| Captura SMTP local | `LIQUIDSTACK_WEBADMIN_SMTP_HOST`, `LIQUIDSTACK_WEBADMIN_SMTP_PORT`, `LIQUIDSTACK_WEBADMIN_MAIL_FROM_ADDRESS`, `LIQUIDSTACK_WEBADMIN_MAIL_FROM_NAME` | Capturador loopback solo para desarrollo. |
| Media | `LIQUIDSTACK_WEBADMIN_MEDIA_STORAGE_ROOT` | Storage privado y persistente fuera del árbol sustituido por deploy. |
| Blog | `LIQUIDSTACK_BLOG_SITEMAP_CACHE_ROOT` | Caché persistente del sitemap cuando está activada. |
| Commerce | `LIQUIDSTACK_COMMERCE_INQUIRY_RECIPIENT`, `LIQUIDSTACK_COMMERCE_PRIVACY_VERSION`, `LIQUIDSTACK_COMMERCE_DEVELOPMENT_FIXTURES` | Consultas, consentimiento y fixtures solo de desarrollo. |

GSAP se instala desde el paquete público de npm y no requiere `GSAP_TOKEN` ni
un registro privado en `.npmrc`. Los consumidores que conservaban exactamente
el alias legacy se migran al actualizar CORE; ejecuta después `npm install`.
CORE no modifica el `.npmrc` privado e ignorado: si aún contiene únicamente la
configuración legacy de `npm.greensock.com`, elimínalo; si contiene otros
registros necesarios, retira solo las líneas de GreenSock antes de instalar.
Todos los módulos activos deben usar el mismo perfil físico de DB en
`App/config/modules/*.php`.

Para generar una clave WebAdmin válida sin mostrar otros secretos:

```powershell
php -r '$b=random_bytes(32); echo rtrim(strtr(base64_encode($b), "+/", "-_"), "="), PHP_EOL;'
```

## Operaciones opcionales

Ejecuta únicamente las que estén activas en el proyecto:

```powershell
# Caché del sitemap Blog configurada expresamente
composer liquidstack:blog:sitemap-cache:init

# Cola general de invitaciones WebAdmin
composer liquidstack:webadmin:mail:dispatch --limit=20 --format=json

# Correos de solicitudes Commerce
composer liquidstack:commerce-mail-dispatch --limit=20 --format=json
```

En producción, la caché del sitemap exige storage persistente compartido y
`--shared-storage-confirmed`. La adopción de Media legacy se reserva a una raíz
existente validada y a un backup conjunto ya comprobado:

```powershell
composer liquidstack:media:init --adopt-existing `
    --backup-confirmed --yes --format=json
```

## Actualizar JSON de idiomas estáticos

```powershell
php App/tools/update-languages.php global
php App/tools/update-languages.php templates
$LiquidStackContent = Read-Host 'Slug content de la vista'
php App/tools/update-languages.php $LiquidStackContent

# Solo tras retirar items del megamenu estructurado
php App/tools/update-languages.php global --prune-unused
```

`global` inspecciona includes globales, `templates` el showroom y el tercer
comando una vista cuyo `content` exista en `App/config/routes/get.php`. El
proceso normal es aditivo. `global --prune-unused` retira exclusivamente las
claves que ya no declara una instancia estructurada de `navMegamenu01` y
conserva las demás claves globales. Si el sniper usa colecciones runtime, la
poda se omite salvo que declare `catalog_dynamic_complete => true` y un
`catalog_contract` estático con todas sus claves posibles; revisa siempre el
diff. Para otras vistas,
usa `--prune-unused` solo sobre su `content` concreto. Blog y Commerce traducen
su contenido editorial desde WebAdmin/DB, no con este script.

### Imagen social de páginas estáticas

Las páginas estáticas pueden definir la imagen común de Open Graph y Twitter
en el JSON localizado de su `content`:

```json
"social_image": {
    "src": "assets/img/vistas/imagen-social-1200.avif"
}
```

La ruta puede ser relativa a `RAIZ` o una URL absoluta `http(s)`. Si la clave
existe en `global/{idioma}.json`, actúa como imagen general del proyecto; la
misma clave en el JSON de una página la sustituye solo para esa URL e idioma.
Los artículos Blog conservan prioridad y usan su portada publicada. Una clave
con `src` vacío omite `og:image` y `twitter:image` expresamente. El actualizador
de idiomas preserva `social_image` incluso con `--prune-unused`.

## Cierre de cualquier actualización

```powershell
npm run build
git diff --check
git status --short
```

Comprueba además las superficies activas: web pública, `/admin`, Blog y/o
Commerce.
