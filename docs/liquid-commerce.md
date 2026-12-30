# Liquid Commerce

Liquid Commerce es un modulo interno de `liquidstack/core`. El nombre
`liquidstack/commerce` es un selector logico, no un paquete fisico separado.
Commerce depende de WebAdmin y no depende de Blog.

## Activacion y exposicion publica

La dependencia directa `liquidstack/commerce` activa providers, navegacion,
capacidades y migraciones. Retirar el selector deja de registrar el modulo,
pero nunca elimina datos, medios ni ficheros publicados.

La configuracion project-owned vive en `App/config/modules/commerce.php` y
separa la seleccion del modulo de su exposicion publica. El scaffold nace con
`public.enabled=true` para que BASE y los proyectos nuevos tengan el catalogo
disponible; un consumidor puede cambiarlo a `false` mientras prepara rutas y
contenido. Las migraciones siempre se planifican y aplican mediante los
comandos explicitos de LiquidStack; Composer no conecta a la DB ni crea
contenido.

Commerce, WebAdmin y cualquier otro modulo activo usan el mismo perfil fisico
de conexion. Commerce conserva un namespace de tablas propio, cuyo prefijo
neutral es `ls_commerce_`.

## Producto y localizaciones

`Product` es la identidad interna estable. El copy project-owned puede mostrar
Productos, Vehiculos, Furgonetas u otra denominacion.

Un producto separa:

- estado editorial: `draft`, `active`, `inactive` o `archived`;
- disponibilidad: `available`, `reserved`, `sold` o `unavailable`;
- referencia opcional, fechas y bloqueo optimista;
- precio opcional en unidades menores y moneda ISO; sin precio se presenta
  como consulta comercial, nunca como cero.

Al crear un producto se reserva una variante para cada locale activo. El locale
principal debe contener los campos publicables. Una variante sin traduccion no
copia el texto principal: se resuelve como fallback en lectura y WebAdmin la
identifica expresamente. El fallback publico es `noindex, follow`, usa canonical
hacia la variante principal y no entra en sitemap ni `hreflang` hasta disponer
de traduccion real.

## Taxonomias, atributos y URL

Las categorias tienen identidad estable, padre opcional, orden y
localizaciones. Se rechazan ciclos y profundidades fuera del limite. Las
etiquetas son planas, con identidad estable y traducciones. Un producto puede
pertenecer a varias categorias, pero una unica categoria canonica determina su
URL; las restantes solo participan en filtros.

La ruta publica localizada sigue esta forma:

```text
/{base}/{familia}/{subfamilia}/{producto}
```

El path completo se registra de forma unica por locale. Renombrar o mover una
categoria o cambiar el slug crea historia y redireccion; nunca se reconstruye
una URL publicada sin conservar su ciclo anterior.

Las caracteristicas son definiciones tipadas y reutilizables asociables a
categorias. Los tipos iniciales son texto, numero, booleano, seleccion simple,
seleccion multiple y fecha. Las etiquetas y opciones se localizan; los valores
numericos y booleanos son comunes y el texto libre puede localizarse. Cada
definicion declara unidad, orden y si puede participar en filtros. No se crean
columnas dinamicas ni se usa un JSON opaco como indice publico.

En la primera versión, las definiciones y opciones de atributos son
append-only: pueden crearse y asignarse, pero renombrarlas, reordenarlas o
archivarlas queda fuera del contrato hasta disponer de historial y migración de
valores. Los valores de cada producto sí son editables.

## Medios

Commerce reutiliza Media de WebAdmin para portada y galeria. ALT y caption
pertenecen al uso localizado, no al asset global. Un provider de uso impide
retirar un medio todavia referenciado. No existe un segundo storage Commerce.

## Modo consulta

El unico modo transaccional inicial es `inquiry`. La UI publica denomina
"Lista de interes" a la cesta, aunque el dominio conserve una cesta reusable.
La venta no aparece como opcion seleccionable hasta que existan pedidos,
inventario, impuestos, proveedor de pago, webhooks y reembolsos probados.

La cesta publica usa un token opaco en una cookie necesaria, host-only,
`HttpOnly` y `SameSite=Lax`; nunca guarda PII. En desarrollo adopta
`LIQUIDSTACK_DEV_PROJECT_ID` para no colisionar entre stacks que comparten
`localhost`, con independencia del puerto elegido. Los productos se conservan
por UUID y se revalidan al enviar la consulta.

La cookie es estrictamente funcional: no depende de una categoría opcional de
CookieLad y no se replica en `localStorage` ni `sessionStorage`. El JavaScript
público trabaja contra los endpoints de Commerce y el servidor mantiene el
estado autoritativo.

Los parámetros de simulación como `?items=` solo se interpretan en los
ejemplos de desarrollo identificados como tales. En la web pública, los
contadores, los botones y los enlaces proceden de la cesta del servidor,
también al sustituir los resultados de una búsqueda.

Las rutas localizadas de la lista se declaran en `inquiry_paths`. El
destinatario se obtiene de `LIQUIDSTACK_COMMERCE_INQUIRY_RECIPIENT` y conserva
`MAIL_ADMIN` solo como compatibilidad; la version del consentimiento se fija
con `LIQUIDSTACK_COMMERCE_PRIVACY_VERSION`.

Una consulta se persiste antes de contactar SMTP. Cada linea guarda una
instantanea de titulo, URL, imagen, precio visible y locale. En la misma
operacion se crean dos trabajos idempotentes del outbox Commerce: confirmacion
al visitante y aviso al destinatario administrativo configurado. Commerce
reutiliza el transporte SMTP de WebAdmin, pero no su outbox de credenciales.
Si el visitante cambia de idioma antes del envío, el idioma validado en el
formulario determina la consulta, sus líneas y las dos notificaciones. Los
consumidores que omiten el idioma opcional de contacto conservan el idioma
de creación de la cesta. Un reintento conserva el envío original.
Un fallo de correo no pierde la consulta y puede reintentarse mediante
`composer liquidstack:commerce-mail-dispatch`.

En producción debe programarse un worker periódico y acotado, por ejemplo:

```text
composer liquidstack:commerce-mail-dispatch --limit=20
```

Las dos notificaciones iniciales incluyen la instantánea localizada de los
productos, su referencia y precio cuando existan y una URL pública de la
portada. El correo nunca expone la ruta privada del almacenamiento de Media.

### Responder a una solicitud desde WebAdmin

En **Solicitudes** se puede buscar por nombre, correo, teléfono, título del
producto y referencia. La búsqueda usa los datos de la solicitud original.
Los filtros se aplican antes de paginar. El listado y el detalle muestran
la hora en la zona del perfil de WebAdmin y usan UTC si falta esa preferencia.
La interfaz sigue el idioma del panel. Para habilitar el selector se usa la
configuración de WebAdmin del proyecto.

El estado de respuesta está disponible cuando el perfil puede responder y
la instalación admite respuestas. Corresponde al último correo gestionado
desde Commerce. «En cola» incluye los envíos en curso en el filtro.
«Enviada» indica que el transporte aceptó el mensaje. Las llamadas, las
conversaciones de WhatsApp y las respuestas externas quedan fuera del registro.

En **Solicitudes → Ver solicitud**, el equipo puede escribir una respuesta
individual al correo que figura en la consulta. Para habilitar el formulario,
aplica la migración aditiva `0004_commerce_inquiry_replies` y configura el
transporte de correo de WebAdmin. Revisa antes el plan con
`composer liquidstack:migrate --plan` y prueba el cambio con
`composer liquidstack:migrate --dry-run` en una base desechable.
Si falta la migración o la configuración del transporte, la bandeja sigue
disponible para consulta y la opción de responder permanece desactivada.
Despliega primero la versión compatible de CORE e incluye el despachador
en la actualización. Antes de aplicar el cambio en producción, prepara
una copia recuperable. La nueva tabla conserva los mensajes y se elimina
cada respuesta al borrar su solicitud. Una versión que desconozca la
migración registrada puede bloquear el módulo. Para volver a esa versión,
coordina la restauración de la base con la del código y del despachador.
Los adaptadores personalizados pueden habilitar la función mediante
`CommerceAdminInquiryReplyRuntimeInterface`.

El envío exige sesión válida, token CSRF y permisos `webadmin.access`,
`commerce.inquiries.view` y `commerce.inquiries.manage`. Los roles
`system_superadmin` y `site_admin` ya los incluyen. La transacción comprueba
de nuevo la autorización antes de escribir en `inquiry_reply_outbox`.

La ruta `POST /commerce/inquiries/reply` es relativa al prefijo de WebAdmin.
Acepta únicamente formularios `application/x-www-form-urlencoded` con
`csrf`, `inquiry` (UUID de la solicitud), `operation` (UUID v4 del formulario),
`subject` (una línea de hasta 180 caracteres y 255 bytes) y `message`
(texto de hasta 10.000 caracteres). El servidor obtiene el destinatario
de la solicitud y rechaza campos adicionales, incluidas las copias.

El remitente es el configurado en WebAdmin. En las respuestas individuales,
`Reply-To` apunta al buzón que recibe las consultas, definido en
`LIQUIDSTACK_COMMERCE_INQUIRY_RECIPIENT` o, en su ausencia, en `MAIL_ADMIN`.
Si no hay un buzón válido, se omite esa cabecera.

Al volver a abrir la solicitud, los gestores con acceso al editor ven el
estado de la última respuesta. El panel distingue un mensaje en cola, en
curso, enviado o fallido. El estado enviado indica que el transporte aceptó
el mensaje. El detalle no recupera los textos de los correos anteriores.

Con `Accept: application/json`, la respuesta `202 {"queued":true}` confirma
que el mensaje ha quedado en cola. Sin JavaScript se vuelve al detalle con
`303` y el fragmento `#reply-queued`. El despachador periódico de Commerce
alterna las notificaciones iniciales y las respuestas con un único límite
por lote. Si solo se admite un mensaje, toma el más antiguo disponible.
Para verificar la entrega, comprueba
el resultado del despachador y la recepción en el buzón de destino.

Conserva el mismo `operation` al reintentar un envío. Si coinciden la
solicitud, el autor, el destinatario y el contenido normalizado, el servidor
confirma la operación anterior sin duplicarla. Reutilizar la clave con datos
diferentes devuelve `409`. Si el envío anterior falló definitivamente,
el reintento devuelve `409` con `reply_failed`. Para redactar otra respuesta,
vuelve a abrir la solicitud. El envío se limita al contacto de esa solicitud.
La persona no necesita una cuenta ni queda suscrita a campañas o avisos.

### Llamar o abrir WhatsApp

Para interpretar números españoles de nueve cifras sin prefijo internacional,
añade `'phone_region' => 'ES',` en la raíz de
`App/config/modules/commerce.php`. El idioma de la web o de la consulta
no determina el país. Si se omite la clave, solo generan enlace los
números válidos con prefijo internacional explícito (`+` o `00`).
La opción de WhatsApp se reserva para números españoles de nueve cifras
que empiezan por 6 o por 71, 72, 73 o 74. Los fijos válidos conservan la
opción de llamada. El texto de contacto original permanece intacto.
El panel no consulta a WhatsApp al cargar una solicitud. Al pulsar el botón,
el enlace abre el destino en el navegador o en la aplicación disponible.
La disponibilidad de la cuenta se comprueba allí. La acción de llamada
usa `tel:` y depende del dispositivo.

### Comprobar el flujo en desarrollo

En el repositorio de CORE, ejecuta las pruebas con datos ficticios y
transporte de correo simulado.

```sh
php vendor/bin/phpunit tests/Commerce --filter 'InquiryReply|CommerceAdminHttpTest|CommerceInquiryPhone|CommerceConfigTest'
```

La cobertura incluye permisos parciales, CSRF, reintentos, fallos del
transporte y números con formatos ambiguos o caracteres no permitidos.

## Interes publico y privacidad

El contador representa solicitudes aceptadas, no aperturas ni altas en cesta.
No se presenta como numero de usuarios porque una persona anonima puede enviar
mas de una solicitud. La proyeccion publica admite umbral y tramos, por ejemplo
"Mas de 5 solicitudes de informacion". Idempotencia, rate limit y proteccion
anti-bot preceden al incremento.

El límite antiabuso persiste únicamente HMACs de la IP y del correo. El valor
bruto no se guarda en esa tabla: como máximo se aceptan diez intentos por IP en
diez minutos y tres por dirección en una hora. Superar un límite responde `429`
sin crear una consulta ni incrementar el contador.

La solicitud conserva la version del consentimiento de privacidad y una
politica de retencion. La purga de PII puede mantener un agregado anonimo sin
reidentificacion. Datos personales, destinatarios y credenciales nunca se
escriben en logs, manifiestos, argumentos CLI ni diagnosticos.

## Superficies

El menú muestra Productos y Solicitudes según los permisos. Dentro de
Productos, las pestañas dan acceso a Catálogo, Categorías, Etiquetas y
Atributos. Quien solo puede consultar taxonomías conserva un acceso directo.
Al dar de alta o editar un producto, **Nueva categoría** guarda la categoría
en el idioma de origen y la selecciona en la ficha. La categoría pertenece
al catálogo aunque se cancele la ficha. La asignación se confirma al guardar
el borrador o la clasificación. El repositorio PDO admite el alta conjunta
del borrador y la asignación mediante `CommerceCategorizedProductRepositoryInterface`.
Un adaptador sin esta capacidad mantiene el alta anterior.

Commerce aporta al shell compartido de WebAdmin la gestion de productos,
taxonomias, atributos, solicitudes y ajustes, filtrada por capacidades. La
capa publica usa hooks tipados y shells project-owned para catalogo, ficha y
consulta. Las vistas no consultan PDO ni emiten cabeceras de seguridad.

El panel carga `/assets/modules/commerce/admin.css` y `admin.js` en la gestión
de Commerce y en el resumen con acceso al catálogo. Los distribuye Composer
con el grupo gestionado `commerce-admin`. El editor reutiliza los diálogos,
el cambio de panel y las ayudas de WebAdmin. Al desactivar Commerce, el
resumen sin esa entrada de navegación deja de solicitar estos recursos.
El formulario HTML conserva sus rutas POST y los permisos del servidor.
Los campos de versión protegen la edición de la ficha, su clasificación y
sus imágenes frente a cambios de otra sesión. Los formularios antiguos
de clasificación y traducción de imágenes sin versión siguen siendo válidos.
Los repositorios personalizados que sustituyan a PDO para editar el catálogo
deben implementar `CommerceCatalogEditingRepositoryInterface`. Así, un fallo
al publicar o reclasificar no deja una ficha guardada a medias. Para validar
la versión al traducir imágenes, el adaptador de administración implementa
`CommerceAdminVersionedMediaRuntimeInterface`. El adaptador de CORE ya lo
hace. La traducción de etiquetas no dispone de ese control de versión.
Consulta el [inventario de recorridos del editor](commerce-webadmin-qa.md).

El navegador debe revalidar el HTML del catálogo y de las fichas antes de
reutilizarlo (`public, no-cache, must-revalidate`). Así, la siguiente petición
refleja los cambios de publicación o disponibilidad. Commerce añade
`Vary: Cookie` y conserva los demás criterios `Vary` del proyecto. Si hay
cookie de cesta o el proyecto ya exige `private` o `no-store`, la respuesta es
privada y no se almacena. La consulta comercial mantiene `no-store`.

Los recursos visuales Commerce pueden inspirarse en Blog, pero conservan
controladores, templates, SCSS, JS y semantica propios. Commerce distribuye
`artCommerceItem01`, `sectionCommerceCatalog01`,
`sectionCommerceCatalog02`, `sectionCommerceSlider01`,
`sectionCommerceStock01` y `sectionCommerceInquiry01`. Commerce no consulta tablas, repositorios ni
clases del dominio Blog.

Los dos catálogos comparten filtros reactivos de texto, categoría y etiqueta,
paginación de seis elementos y fallback GET sin JavaScript. El filtrado vuelve
a la primera página y actualiza resultados, historial y paginación sin una
recarga completa.

### Selección breve de productos

`sectionCommerceStock01` presenta de una a tres fichas sin filtros ni
carrusel. Consumirla solo con Commerce activo. Una vista que ya haya
requerido `App/app/_moduleCommercePublic.php` para el catálogo puede usar el
modelo que recibe. En otra página, preparar los productos y la selección
en un fichero de soporte propio mediante el adaptador de Commerce. Las
rutas locales de catálogo y contacto proceden de cada instalación.

```php
// sectionCommerceStock01 · Modelo de catálogo y cesta de Commerce.
echo controller('sectionCommerceStock01', 0, [
    'items' => 3,
    'header_level' => 2,
    'locale' => $lang,
    'items_data' => $commerceCatalog->items(),
    'selected_items' => $commerceCatalog->basketProductIds(),
    'catalog_path' => $catalogPath,
    'empty_path' => $contactPath,
]);
```

Incluir `@use './resources/sectionCommerceStock01';` en la hoja de la vista.
Las acciones públicas usan los POST nativos de alta y retirada y funcionan
sin JavaScript. Por defecto vuelven al catálogo. El soporte puede pasar
`return_to` cuando el destino esté autorizado por el módulo. Una ficha sin
consultas disponibles muestra el control desactivado. Con cero productos,
la sección ofrece el enlace de contacto si se configura `empty_path`.
Un límite `items` de cero oculta el recurso.

El parámetro `items_data` acepta `CommerceProductViewModel` y, opcionalmente,
`CommerceStockCard` de `App/app/commerce/CommerceStockCard.php` para indicar
una imagen de sustitución o identificar un ejemplo. El modelo y los datos
del catálogo siguen siendo la fuente de las fichas públicas. Hidratar el
slug de la vista para editar sus etiquetas. Las fichas de muestra de
`/showroom/commerce` y `/templates/commerce` usan el catálogo `templates`.
El JavaScript de demostración se carga en esa categoría, no envía datos ni
modifica la cesta del servidor. El catálogo vacío de desarrollo conserva
su ejemplo habitual.

El sincronizador agrupa el recurso con los tres hooks de la categoría de
Commerce porque estos importan el controlador, SCSS y JS. Si un consumidor
ha personalizado uno de estos ficheros, revisar la preservación del grupo
antes de incorporar el snippet. El catálogo, la ficha, la consulta y el
runtime común mantienen sus grupos de actualización independientes.

Al probar la adopción, recorrer en ambos accesos y en la vista real las
variantes sin productos, con una ficha y con tres. Probar teclado, dos
instancias, cambio de idioma, edición y recarga, atrás y adelante, imagen
ausente y producto no disponible. Comprobar la persistencia de la cesta
tras cada POST y la ausencia de solicitudes POST en la demostración.
Repetir en móvil, tableta y escritorio.

## Venta futura

Una ampliacion de venta creara pedidos y pagos separados de las consultas. La
cesta podra producir una `Inquiry` o, en un modo futuro explicitamente listo,
un `Order`. Una consulta historica nunca se convierte implicitamente en pedido
y LiquidStack nunca almacena datos de tarjeta.

## Puesta en marcha

1. Actualizar `liquidstack/core`. Si el proyecto todavía no selecciona el
   módulo, ejecutar después `composer require liquidstack/commerce`; el plugin
   registra el selector lógico `"*"` y cierra la dependencia WebAdmin sin
   instalar otro paquete físico.
2. Revisar `App/config/modules/commerce.php`; el scaffold usa
   `public.enabled=true`. Cambiarlo a `false` si el catálogo debe permanecer
   privado mientras se prepara.
3. Configurar `LIQUIDSTACK_COMMERCE_INQUIRY_RECIPIENT` y una versión estable en
   `LIQUIDSTACK_COMMERCE_PRIVACY_VERSION`; las credenciales SMTP siguen siendo
   las compartidas con WebAdmin.
4. Ejecutar `composer liquidstack:doctor`, `migrate --plan` y
   `migrate --dry-run`; crear un backup recuperable de DB y Media antes de
   autorizar `migrate --apply`.
5. Inicializar Media cuando corresponda, generar el bundle y completar el QA
   de WebAdmin, catálogo, ficha, lista de interés, correo y sitemap.
6. Si se desactivó durante la preparación, restaurar `public.enabled=true`
   únicamente cuando rutas, traducciones, política de privacidad y contenido
   estén listos.

Las migraciones, cambios de `.env`, inicialización de storage y envío de correo
son acciones explícitas. Ni `composer install` ni `composer update` escriben en
la DB o inventan configuración productiva.
