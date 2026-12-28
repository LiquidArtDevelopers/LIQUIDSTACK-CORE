# Desarrollo con la biblioteca de producción

Cuando el proyecto usa una única base de datos de producción, configura su
conexión por separado y verifica su identidad antes de escribir. Usa el
WebAdmin del alojamiento para gestionar Blog y Commerce. Ahí se guardan las
fotos y las variantes. El despliegue de código debe preservar la biblioteca
privada, la configuración, las sesiones y los datos. Mantén las pruebas
automatizadas aisladas.

Si trabajas con el servidor PHP de desarrollo y dispones de la extensión
cURL, puedes añadir un fichero al bloque `autoload-dev.files` de Composer.
Por ejemplo, en `scripts/shared-http.php` puedes usar lo siguiente.

```php
<?php

use App\Core\Development\SharedProductionHttp;

(new SharedProductionHttp('https://shop.example'))->handle(dirname(__DIR__));
```

Sustituye el dominio de ejemplo por el origen HTTPS fijo del proyecto.
Tras regenerar el autoload, activa `LIQUIDSTACK_SHARED_PRODUCTION=1` solo en
el entorno privado local. Conserva `DEV_MODE=1` y la `RAIZ` de localhost
elegida por el lanzador. El segundo argumento del constructor permite usar
el nombre de una variable propia. Si ya hay prefijos de medios de Commerce
localizados, pasa su lista explícita en `commerceAliases`.

- Solo actúa en el servidor integrado de PHP. Una instalación con
  `composer install --no-dev` omite el punto de entrada.
- El acceso GET a una ruta válida de `/admin` redirige al mismo path de
  producción sin parámetros. El usuario inicia sesión allí. Otros métodos
  no escriben a través de este servicio.
- Las rutas públicas de medios registradas admiten GET y HEAD. Se comprueba
  el certificado HTTPS, se limita la respuesta AVIF a 12 MiB y se omiten
  cookies y redirecciones. Un error de origen no activa una copia local.
- Al retirar la opción, el servidor conserva su enrutamiento habitual.
  Desactiva primero la conexión compartida si vas a volver a un entorno
  independiente. Este componente no configura ni migra la base de datos.
- Verifica la redirección y compara el contenido de una foto de Blog y una
  de Commerce en local y en el dominio. Comprueba también un borrador real
  autorizado desde WebAdmin y el estado de la publicación en ambos orígenes.

## Acceso a cuentas públicas

Si el consumidor tiene activo el módulo Accounts, el mismo punto de entrada
lee la configuración de rutas de cada idioma en
`App/config/modules/accounts.php`. Los GET de `home`, `login`, `recover`,
`documents` y `communications` abren la ruta exacta en producción. Se
descartan los parámetros y se omite el referente. La sesión se establece
en el dominio real. Los formularios de acceso y recuperación deben enviarse
allí.

Las páginas de registro específicas de un proyecto se declaran de forma
explícita. El siguiente ejemplo reserva también el destino POST local para
impedir que se procese un formulario antiguo.

```php
(new SharedProductionHttp(
    'https://shop.example',
    accountRegistrationPaths: ['/es/cuenta/registro', '/eu/kontua/erregistroa', '/en/account/register'],
    accountRegistrationAction: '/cuenta/registro',
))->handle(dirname(__DIR__));
```

Con altas solo por invitación se omiten las páginas de registro. Las
acciones privadas, los ficheros y la página `reset` devuelven 404. Abre
el enlace original del correo directamente en producción. Las peticiones
distintas de GET a las rutas de cuenta devuelven 405. Para el menú local,
el endpoint `context` devuelve el estado anónimo sin iniciar una sesión.
La comprobación de las rutas no necesita cookies, claves de usuario ni
conexión a la base de datos.
