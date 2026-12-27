# Correo transaccional de LiquidStack

CORE mantiene el membrete, el isotipo de Liquid Art Developers, la tipografía,
los colores y el pie de los mensajes. El proyecto identifica el servicio y
aporta su contenido, idioma, remitente, destino y enlaces. El diseño no cambia
la configuración SMTP ni añade copias o destinatarios.

## Actualizar un proyecto

1. Actualiza `liquidstack/core` con Composer. Revisa la sincronización de
   archivos y ejecuta el diagnóstico habitual de los módulos del proyecto.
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
Comprueban las dos versiones, la referencia al PNG, el escape del contenido
y un único enlace de credenciales por versión. No registres cuerpos, URL
privadas ni tokens en los logs.
