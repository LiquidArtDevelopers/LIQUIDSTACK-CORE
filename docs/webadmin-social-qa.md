# Pruebas de Redes sociales en WebAdmin

El proyecto activa la pantalla mediante la configuración del consumidor en `App/config/modules/social.php`. WebAdmin sirve `/social` bajo su prefijo privado, por defecto `/admin/social`. El menú y la autorización comprueban `webadmin.users.capabilities.manage`, capacidad administrativa no delegable ya presente en los dos roles protegidos. La integración usa el runtime HTTP y la sesión de WebAdmin. La galería pública y su consentimiento se documentan en [moduleInstagram01](module-instagram01.md).

## Matriz de recorridos

| Recorrido | Comprobación esperada |
|---|---|
| Instalar o retirar | CORE solo carece de proveedor social. WebAdmin, Blog y Commerce habilitan navegación y rutas privadas únicamente con configuración válida y activa. No se registra una ruta pública. |
| Entrar desde el menú o por URL | Página con un único título y contenido principal. Sin sesión se vuelve al inicio de sesión. Sin capacidad se devuelve 403. No se cargan imágenes, scripts ni iframes externos. |
| Cuenta personal pública | El modo manual funciona sin credenciales de Meta. Los modos mixto y automático están desactivados. Elegir perfil más dos enlaces, o desmarcarlo y elegir hasta tres. Revisar la publicación tras guardar y recargar. |
| Editar, ordenar y retirar | Pegar el enlace de Compartir, con nombre de cuenta o parámetros. Subir el segundo y el tercer enlace con ratón o teclado. Sin JavaScript se pueden reordenar pegando las URL en su posición. Guardar los tres campos vacíos y desmarcar el perfil oculta la galería manual. |
| Corregir errores | Verificar enlaces repetidos, destino ajeno, usuario distinto, HTML, demasiadas publicaciones y modo sin conectar. La selección inválida nunca modifica la portada. Las propuestas corregibles se conservan escapadas. |
| Concurrencia y pérdida de sesión | Guardar desde otra pestaña, volver atrás y repetir el envío. El conflicto devuelve 409 y permite comparar sin sobrescribir. Probar también CSRF incorrecto, origen ajeno, baja de permisos y transporte no admitido. |
| Conectar o cancelar | La persona inicia la conexión con un POST autenticado. El retorno GET del proveedor carece de la cookie Strict. Un formulario del mismo origen recupera la sesión para confirmar. La activación requiere CSRF, estado de un solo uso, vigencia de diez minutos, sesión inicial y cuenta prevista. Probar sin JS, cancelación, estado ajeno, caducado o reutilizado. |
| Actualizar y desconectar | Con un proveedor simulado, conectar, sincronizar, repetir antes de 15 minutos, publicar en automático y desconectar. Comprobar la respuesta 429 y que los enlaces en borrador no vuelvan a mostrarse al desconectar. Verificar de nuevo las opciones manuales. |
| Navegación pública | Rechazo total o una sola categoría mantienen el álbum sin tráfico a Instagram. Con ambas categorías, revisar la presentación y los enlaces. Probar la retirada del permiso y el regreso al modo manual. |

Probar en escritorio, tableta y móvil. Revisar zoom, caracteres largos, foco de teclado, lectura de mensajes de resultado, conservación de entradas tras un error y ausencia de desbordamiento horizontal. Repetir en un consumidor aislado con la distribución instalada por Composer y activos actualizados.

## Pruebas repetibles

Desde CORE, con dependencias de desarrollo y SQLite, ejecutar

```sh
php vendor/bin/phpunit --do-not-cache-result tests/WebAdmin/Social tests/Social
php vendor/bin/phpunit --do-not-cache-result tests/Modules/CanonicalModuleDistributionTest.php tests/WebAdmin/WebAdminOperationalDoctorTest.php
node tests/WebAdmin/Social/browser/oauth-return.cjs
node tests/Resources/browser/instagram-consent.cjs
```

Para las pruebas de navegador, usar Node con `playwright-core` accesible en `NODE_PATH` y Chrome en `CHROME_BIN` o Chromium instalado por Playwright. El ejecutable de PHP puede indicarse con `PHP_BINARY`. La prueba de retorno de OAuth intercepta todas las peticiones del navegador, usa una cuenta ficticia, genera una copia temporal mínima y prueba la cancelación con y sin JavaScript. No envía la autorización a Instagram. Las respuestas de la API se simulan en PHPUnit.

Una conexión con Meta real exige un sitio HTTPS, una aplicación autorizada y una persona con acceso a la cuenta profesional. La prueba simulada cubre el comportamiento de la interfaz y del servidor sin certificar la autorización de ningún cliente.
