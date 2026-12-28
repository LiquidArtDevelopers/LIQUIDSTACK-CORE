# Correo transaccional de LiquidStack

CORE mantiene el membrete, el imagotipo de Liquid Art Developers, la tipografía,
los colores y el pie de los mensajes. El proyecto identifica el servicio y
aporta su contenido, idioma, remitente, destino y enlaces. El diseño no cambia
la configuración SMTP ni añade copias o destinatarios.

## Actualizar un proyecto

1. Cuando la versión con esta mejora esté publicada y sea compatible con
   el requisito del consumidor, ejecuta `composer update liquidstack/core --with-dependencies`
   desde la raíz de desarrollo del proyecto. Comprueba la versión resuelta
   con `composer show --locked liquidstack/core`, revisa la sincronización de
   archivos y ejecuta `composer liquidstack:doctor`. La versión 1.51.0 todavía
   usa el membrete anterior. La nueva admite la misma API de envío.
2. WebAdmin usa el diseño en invitaciones y recuperaciones, tanto en el
   envío inmediato como en la cola. Commerce lo usa en las consultas de la
   tienda y el acuse al cliente. Los mensajes ya enviados siguen intactos.
3. Las versiones canónicas de `formContact.php`, `_phpmailer.php` y los dos
   HTML de contacto se actualizan juntas. Si el instalador detecta un cambio
   local conserva el grupo. Compara los cuatro archivos con los originales
   del paquete y adapta las diferencias propias antes de adoptar el grupo.
   Las plantillas nuevas son fragmentos. Evita anidar documentos HTML.
4. En un proveedor de Accounts usa `AccountEmail::create($message, $brand, $url)`
   y entrega el resultado mediante el transporte de WebAdmin configurado.
   Construye la URL con el origen de confianza del proyecto, la ruta de
   activación o recuperación y el token codificado. El cuarto argumento
   distingue el alta pública y el quinto acepta una zona horaria. La fecha
   de caducidad procede del mensaje de Accounts.
5. Si usas `moduleContactMessage01`, prepara el HTML en el adaptador
   de entrega para cada borrador. Mantén los destinatarios y el estado de
   envío que define [el contrato del formulario](module-contact-message-01.md).

## Identidad visual del proyecto

La cabecera oscura incluye el imagotipo L17s de Liquid Art Developers y
el nombre del proyecto. La tabla principal ocupa hasta 600 píxeles. Los
botones centrados conservan un único enlace de acción en HTML, incluso en
la versión VML para Outlook clásico.

Para mostrar la marca propia en la cabecera, guarda un PNG transparente
con buen contraste en `public/assets/mail/` y crea
`App/config/transactional-email.php` en el proyecto consumidor.

```php
<?php
declare(strict_types=1);

return ['logo' => 'proyecto.png', 'alt' => 'Mi proyecto', 'width' => 136];
```

`width` es la anchura visible en píxeles, de 24 a 152. La altura conserva
la proporción del PNG y debe quedar entre 12 y 80 píxeles. Para pantallas de
alta densidad exporta a doble resolución. El archivo admite hasta 128 KiB y
1024 píxeles por lado. Usa un nombre de hasta 64 letras minúsculas o dígitos,
con guion o guion bajo interiores, y la extensión `.png`. El texto alternativo
debe identificar la marca en un máximo de 120 bytes.

Los dos logos viajan dentro del correo mediante CID. Si falta el PNG,
la configuración es inválida o se detecta un enlace simbólico, la cabecera
mantiene el nombre del proyecto en texto y el logo de Liquid Art Developers.
El consumidor conserva la propiedad de su configuración y de su PNG. En
procesos CLI que gestionen varios proyectos, establece el directorio de
cada uno con `Paths::setProjectRoot()` antes de generar y preparar el MIME.

Incluye el archivo de configuración y el PNG junto con el `composer.lock`
revisado en el despliegue. En producción instala la versión fijada con
`composer install --no-dev --prefer-dist` según el flujo del proyecto. Con
una instancia de PHPMailer de prueba, comprueba los dos adjuntos en línea
mediante `preSend()` antes de enviar correos reales.

## Crear un aviso propio

```php
use App\Core\Mail\TransactionalEmail;
use App\Core\WebAdmin\Mail\WebAdminMailMessage;

$message = new WebAdminMailMessage(
    $recipient,
    null,
    $subject,
    $plainText,
    TransactionalEmail::fromText($locale, $brand, $subject, $plainText)
);
$transport->send($message);
```

Para avisos con botón se puede usar `TransactionalEmail::render()` con
`actionLabel` y `actionUrl`. Conserva también la URL en texto plano.
El enlace debe proceder del proyecto y usar HTTPS. El desarrollo admite
HTTP en loopback. `contentHtml` admite exclusivamente fragmentos de confianza
con los datos interpolados previamente escapados. Para datos libres del
usuario usa `fromText()`. El idioma de reserva es castellano.

Si un adaptador gestiona su propio PHPMailer, asigna el HTML a `Body`,
el texto a `AltBody` y llama a `TransactionalEmail::embedLogo($mailer)`
antes del envío. Los transportes de CORE ya lo hacen. El PNG se incluye en
el mensaje por CID y el nombre sigue siendo legible con imágenes bloqueadas.

## Comprobación sin envío

Ejecuta `php vendor/bin/phpunit tests/Mail tests/WebAdmin/Mail` en CORE.
Las pruebas construyen el MIME con `preSend()`, sin conectar con SMTP.
Comprueban las dos versiones, las referencias CID de ambos PNG, el escape del contenido
y un único enlace de credenciales por versión. No registres cuerpos, URL
privadas ni tokens en los logs.
