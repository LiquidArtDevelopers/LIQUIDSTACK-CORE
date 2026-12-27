# moduleContactMessage01

Formulario de contacto con POST nativo y mejora asíncrona opcional. Funciona sin
WebAdmin, base de datos ni transporte concreto. El proyecto decide si usa el
soporte de CORE o conserva su endpoint y su procesamiento de correo.

## Demostración

En `/showroom/forms-interactive` y `/templates/forms-interactive` hay un único
ejemplo. Con `preview => true` el formulario usa `method="dialog"`, ignora el
estado y la acción, valida en el navegador y muestra la confirmación de prueba.
No requiere sesión ni crea una solicitud HTTP.

## Vista pública

En la vista, inyectar el estado ya preparado por el backend. Usar un índice
distinto por instancia y el mismo identificador en el soporte y en el HTML.

```php
echo controller('moduleContactMessage01', 0, [
    'id' => 'contact',
    'header_level' => 2,
    'locale' => $locale,
    'action' => '/message',
    'state' => $state,
    'phone' => true,
    'async' => true,
]);
```

Incluir `@use '../resources/moduleContactMessage01';` en la entrada SCSS de la
vista. Para la mejora asíncrona, importar el inicializador en la entrada JS.

```js
import initContact from '../resources/_moduleContactMessage01.js';
const disposeContact = initContact(document);
if (import.meta.hot) import.meta.hot.dispose(disposeContact);
```

En navegación dinámica, liberar la instancia al desmontar la vista y pasar la
nueva raíz al inicializador. Un reinicio durante una solicitud deja el resultado
sin confirmar. El cliente no repite automáticamente una entrega.

Copiar las 21 claves `moduleContactMessage01_00_*` del catálogo de demostración
al catálogo propio de cada idioma. Ajustar el título, `privacy.href` a la ruta
local de privacidad y `sent` a la confirmación real. Las claves de otro índice
usan el mismo prefijo con su número de dos cifras. Para inyectar el catálogo
directamente, pasar `catalog` como mapa de claves a objetos de texto y enlace.
Los campos enviados y las credenciales se mantienen fuera del editor.

## Soporte opcional

Registrar en el proyecto la ruta POST elegida y las páginas GET correspondientes.
Compartir la configuración desde un fichero del backend del proyecto. La
semilla `App/app/_moduleContactMessage01.php` devuelve una fábrica sin efectos al
incluirla. La fábrica prepara dos borradores de texto plano con las traducciones
de `App/config/languages/_email/moduleContactMessage01/<idioma>.json`.

```php
// $origin viene de la configuración privada del servidor, sin barra final.
// $deliver es una Closure del proyecto que entrega los dos borradores.
$factory = require __DIR__ . '/_moduleContactMessage01.php';
$contact = $factory(
    id: 'contact',
    origin: $origin,
    returnPaths: ['es' => '/es/contacto', 'eu' => '/eu/kontaktua'],
    deliver: $deliver,
    validate: static fn (array $values, string $locale): array =>
        is_numeric($values['name']) ? ['name'] : [],
    phone: true
);
```

El proyecto inicia la sesión y preserva su bloqueo durante el procesamiento
para consumir cada token una sola vez. En el GET, admitir la consulta
`receipt` y preparar el estado antes de emitir HTML.

```php
header('Cache-Control: private, no-store');
header('Referrer-Policy: no-referrer');
$receipt = $request->query('receipt');
$state = $contact->open($_SESSION, $locale, is_string($receipt) ? $receipt : null);
```

En la ruta POST, entregar al despachador la respuesta de
`$contact->submit($request, $_SESSION)`. La semilla llama a
`$deliver($drafts, $visitorEmail, $locale)`. Los borradores `notification` y
`receipt` contienen `subject` y `text`. Enviar el primero al gestor definido en
el servidor y el segundo al correo validado del visitante. El remitente y las
credenciales pertenecen al transporte del proyecto. La confirmación nunca
reproduce el contenido escrito por el visitante. Devolver `sent` cuando se
acepten ambas entregas, `unavailable` si ninguna ha salido y `uncertain` si el
resultado es parcial o desconocido. Probar con un transporte de captura.

Para cada borrador, el adaptador de correo puede preparar el HTML con
`TransactionalEmail::fromText($locale, $brand, $draft['subject'], $draft['text'])`
y entregar el texto original como alternativa. El [transporte de CORE](transactional-email.md)
incrusta el logotipo. El formulario no necesita gestionar HTML ni credenciales.

También se puede instanciar `App\Core\Forms\ContactMessageForm` directamente.
En ese caso `deliver` recibe los campos validados y el idioma. El gancho
`validate` recibe los mismos argumentos y devuelve una lista de nombres de
campos visibles con error, vacía si se acepta el mensaje. Un backend propio
puede reutilizar exclusivamente `ContactMessageForm::fields($input, $phone)`,
que devuelve `values` y `errors`. En ese caso debe gestionar por su cuenta el
origen, los tokens, el límite de intentos y la entrega.

## Protocolo

- El POST usa `application/x-www-form-urlencoded` hasta 32 KiB. Requiere
  `locale`, `csrf`, `name` (100 caracteres), `email` (254), `message` (2000)
  y `privacy=1`. Dejar vacío el señuelo `company_website`. El teléfono opcional
  `phone` admite 7 a 15 cifras en 30 caracteres cuando se activa en ambos lados.
- Se conservan hasta ocho tokens por formulario y sesión durante 30 minutos.
  Por defecto se admiten tres intentos de entrega por sesión y formulario en
  diez minutos. Ajustar `maxAttempts` y `windowSeconds` en el constructor si
  procede. El proyecto puede aplicar límites adicionales antes del POST.
- En modo nativo, el servidor redirige con 303 al GET configurado. El recibo
  aleatorio permite una lectura durante 60 segundos en el mismo idioma, sesión
  e instancia. El estado incluye `csrf`, `status`, `errors` y `values`.
- Con `Accept: application/json`, la respuesta incluye únicamente `status`,
  `errors` y el token renovado `csrf`. El cliente indica `sending` mientras
  espera, conserva el texto si falla y vacía el formulario al confirmar el éxito.

| HTTP | Estado | Comportamiento |
| --- | --- | --- |
| 200 | `sent` | Entrega confirmada |
| 400 | `bad_request` | Solicitud rechazada antes de procesar, sin token |
| 409 | `expired` | Token usado, caducado o de otra instancia o idioma |
| 422 | `invalid` | Foco en el primer campo incorrecto |
| 429 | `limited` | Esperar el intervalo indicado por `Retry-After` |
| 502 | `uncertain` | Verificar el resultado antes de repetir |
| 503 | `unavailable` | Envío no disponible |

## Adopción desde LAB

Revisar el plan de actualización antes de retirar la copia local del controlador,
las tres plantillas y los recursos JS y SCSS. Retirar el ejemplo local, su
registro y sus imports duplicados cuando la categoría gestionada incluya
el formulario. Conservar la acción POST del proyecto, su tratamiento del
correo, las traducciones públicas y las personalizaciones de vista. La semilla
y sus traducciones solo se instalan si faltan. Para desactivar la integración
opcional basta con dejar de registrar su ruta y de invocar la fábrica.

Ejecutar las pruebas `ContactMessageFormTest`, `ModuleContactMessage01ContractTest`,
`InstallerResourceSyncTest::testContactMessageSeedInstallsOnceWithoutReplacingRoutesTransportOrCatalogs`
y `node --test tests/Resources/fixtures/contact-message.test.mjs`.
