# Accounts: contrato de autenticación extensible

Accounts separa la autenticación de una identidad de su admisión al portal.
Incluye la estrategia de contraseña local. Cada proyecto puede conectar sus
propios proveedores de identidad y admisión.

## Puertos y responsabilidad

- Domain\AuthenticationProof es un marcador tipado. Cada adaptador define
  su prueba y valida su formato antes de realizar trabajo costoso.
- Domain\PasswordProof contiene correo y contraseña en memoria opaca;
  conserva el recorrido existente y no admite serialización.
- Domain\AuthenticationProvider expone providerId() y
  authenticate(AuthenticationProof): ?VerifiedIdentity. El identificador
  debe ser estable y pertenecer al proveedor registrado por el proyecto.
  null significa prueba rechazada; indisponibilidad y ambigüedad se
  comunican mediante excepciones tipadas.
- Domain\VerifiedIdentity contiene proveedor, sujeto estable, versión de
  autenticación observada opcional y correo observado opcional. Los campos
  de CAS y actualización de hash pertenecen exclusivamente a la estrategia
  local. No incluye permisos ni acredita admisión por sí mismo.
- Security\LocalPasswordAuthenticationProvider encapsula repositorio y
  CredentialVerifier: verifica contraseña y prepara CAS y rehash.
- CredentialVerifier mantiene su cometido de política y verificación de
  hashes. No representa un protocolo LDAP, OIDC o de autenticación remota.
- AdmissionProvider decide la incorporación inicial sin credencial local.
  El proyecto define qué fuente consulta y qué permisos concede. El acceso
  local y la recuperación de una cuenta ya admitida no vuelven a exigir
  ese proceso de alta.

El constructor de AccountsService conserva sus argumentos y añade al
final ?AuthenticationProvider $authentication = null, después de ?Clock.
Sin proveedor explícito utiliza la estrategia local.

La factory tipada del consumidor puede entregar el proveedor opcional en
AccountsProviderSet. El navegador no elige una clase o un proveedor y no
puede presentar directamente un VerifiedIdentity como credencial.

## Sesión nativa compartida por las estrategias

~~~php
AccountsService::authenticate(
    string $preauthToken,
    string $csrf,
    AuthenticationProof $proof,
    string $clientKey
): AccountsSession
~~~

login(preauthToken, csrf, email, password, clientKey) se conserva como
envoltorio que crea PasswordProof y delega en authenticate().

Se mantienen preautenticación y CSRF propios, límites por peer y, para
pruebas de contraseña, por correo canónico. Tras una identidad externa
verificada se añade el límite por proveedor/sujeto. Un adaptador remoto
debe acotar también protocolo, tamaño, tiempo, reintentos y coste antes
de sus llamadas externas.

La resolución de identidad es cerrada:

1. La estrategia local devuelve el UUID y versión/hash observados al
   verificar la contraseña.
2. Otros proveedores se resuelven exclusivamente mediante el vínculo
   existente external_links(provider, external_id). Un sujeto desconocido
   se rechaza aunque su correo coincida con el de una cuenta.
3. El correo observado solo se contrasta con la cuenta ya resuelta.
   No crea vínculos, fusiona identidades ni actualiza el correo.
4. La emisión bloquea la cuenta y comprueba de nuevo estado, auth_version,
   vínculo externo o hash local y consumo de preautenticación.
   Todo se confirma en una transacción.
5. Una cuenta suspendida siempre se rechaza. Si el proyecto exige
   aceptación o admite altas solo por invitación, la cuenta pendiente
   debe completar su activación local antes del acceso externo. En los
   demás proyectos una prueba externa válida del vínculo ya registrado
   permite activarla. La operación conserva los permisos existentes.
6. La estrategia local sigue exigiendo cuenta activa y hash local válido.
   Conserva CAS y rehash seguro. Una entrada bcrypt de 72 bytes o más
   exige reset para evitar rehash de un prefijo ambiguo.

Una cuenta externa vinculada puede autenticarse sin hash local. El acceso
al portal sigue dependiendo de los permisos guardados: autenticar o
activar una cuenta pendiente no concede portal.

## Versiones y protocolos futuros

observedAuthVersion, cuando se suministra, vincula la prueba al estado local
observado por el adaptador. Una suspensión o un reset que cambie la versión
provoca rechazo. La estrategia local siempre suministra versión y hash.

Sin versión observada externa, Accounts toma la versión local después de
verificar al proveedor y aplica CAS al emitir la sesión. Esto protege la
carrera entre resolución y emisión. No permite inferir si una prueba
remota comenzó antes de un reset local. Un protocolo con callback y
revocación de intentos pendientes deberá vincular la versión al estado de
inicio y devolverla con la identidad verificada.

El esquema existente admite alias de proveedor de hasta 64 bytes y clave
estable ASCII de hasta 190 bytes. Si un proveedor usa identificadores más
largos, su adaptador debe definir una representación estable sin colisiones
y un vínculo creado por un puerto confiable; no truncar ni derivar
identidades del correo.

## Altas por invitación y aceptación en el primer acceso

Aplica la migración de [activación de Accounts](accounts-activation.md)
antes de habilitar estas opciones en App/config/modules/accounts.php.
El catálogo de accesos del proyecto determina los permisos de la invitación.
El modo de alta se muestra en WebAdmin y reserva las altas al operador.
El formulario de recuperación sigue atendiendo las cuentas existentes.

~~~php
'registration_mode' => 'invitation',
'acceptance_version' => '2026-12-27',
'acceptance' => [
    'es' => [
        'prefix' => 'Acepto las',
        'terms_label' => 'condiciones de uso',
        'terms_url' => '/condiciones/#familias',
        'between' => 'y confirmo que he leído la',
        'privacy_label' => 'información de privacidad',
        'privacy_url' => '/privacidad/#familias',
        'suffix' => '.',
    ],
    'eu' => [
        'prefix' => '',
        'terms_label' => 'Erabilera-baldintzak',
        'terms_url' => '/eu/baldintzak/#familiak',
        'between' => 'onartzen ditut eta',
        'privacy_label' => 'pribatutasunari buruzko informazioa',
        'privacy_url' => '/eu/pribatutasuna/#familiak',
        'suffix' => ' irakurri dudala berresten dut.',
    ],
],
~~~

Incluye una entrada por cada idioma de public_paths. Usa texto plano y
rutas internas que empiecen por una barra, con un fragmento opcional.
El correo puede reutilizar los textos y rutas desde $config->acceptance($locale).
El formulario separa las etiquetas con espacios y añade el sufijo tal cual.

Cambia la versión al revisar los textos legales. Solo las activaciones
pendientes requieren marcar la casilla y enviar la versión mostrada. La
recuperación posterior de la contraseña conserva la aceptación original.
El alias opcional aparece exclusivamente en WebAdmin. La fecha del último
inicio de sesión se conserva al salir de la web.

## Cambiar la contraseña de una cuenta local

En una vista privada autenticada, incluye una sola vez
`<?= $page->passwordChangeForm() ?>`. El formulario Auth02 usa el idioma
y el CSRF de esa sesión. El helper devuelve una cadena vacía fuera de la
vista privada o si falta la sesión. En proyectos con autenticación
externa omite este formulario y enlaza la gestión de acceso del proveedor.

El POST a `$page->path('change-password')` recibe únicamente `locale`, `csrf`,
`current_password`, `password` y `password_confirmation` como formulario
`application/x-www-form-urlencoded`. El servidor verifica la contraseña
actual, exige una clave distinta que cumpla la política local y limita el
envío a cinco intentos por cuenta y veinte por cliente en quince minutos.
La escritura vuelve a comprobar la sesión y la credencial dentro de la
transacción. El cambio revoca todas las sesiones y enlaces de recuperación
de la cuenta y devuelve al acceso local con `?status=reset`.

Sin JavaScript el navegador recibe una redirección 303 o una página de
error sin contraseñas. Con `Accept: application/json` el éxito devuelve
`ok` y `redirect_url`. Los errores incluyen `code` y `message` traducido.
Los códigos más habituales son `invalidCurrent` (401), `csrf` (403),
`invalidPassword` (422) y `rate` (429 con `Retry-After`).

## Límites expresos

La suite usa un proveedor de pruebas para validar el contrato externo.
Accounts no implementa descubrimiento OIDC, redirección,
callback, state, nonce, PKCE, validación de tokens, LDAP ni transporte de
una API de contraseñas. Cada protocolo necesita su adaptador y pruebas
antes de declararse operativo.

La recuperación y el primer acceso gestionan la contraseña local.
No cambian la contraseña de LDAP o de un proveedor remoto.
Una futura integración externa deberá
definir también su recuperación y presentación.

## Contexto de navegación opcional

`GET /_liquidstack/accounts/context` devuelve sólo
`{"authenticated": boolean, "permissions": string[]}`. La ruta se monta
bajo el `backendPath` configurado; no acepta query, body ni formulario. HEAD
tiene el mismo estado/cabeceras, sin cuerpo. No devuelve nombre, email, UUID,
roles, CSRF, tokens ni valores de cookies.

Se valida autoridad, transporte y origen antes del runtime. Sin cookie o si
su formato es inválido se devuelve el contexto invitado sin abrir PDO,
inspeccionar el esquema, construir proveedores ni crear preautenticación.
Con una cookie plausible se usa `sessionReadonly()` y se revalidan expiración,
revocación, estado y permisos del principal en cada petición. No se renueva
la sesión ni se llama a admisión; tampoco se envía correo o modifica una cookie.
Una avería del runtime responde 503 privado; nunca acredita autenticación.

La respuesta es privada y `no-store`, con `Vary: Cookie, Accept`. Esta política
pertenece sólo al endpoint: no impone `noindex` ni caché privada al HTML público
que lo use como mejora progresiva. La visibilidad del menú no sustituye los
guards de las rutas privadas. Una cuenta autenticada sin permisos puede
devolver `authenticated: true` y la lista vacía.

## Pruebas del contrato

Las pruebas de contexto verifican el estado invitado, la revocación y
la ausencia de escrituras y cookies emitidas por esta consulta.

tests/Accounts/AccountsAuthenticationProviderTest.php cubre identidad
externa vinculada sin hash local, pendiente y activa, sin portal automático;
rechazo de sujetos desconocidos, correo contradictorio, namespace distinto
y actualización externa de hash; suspensión y reset durante autenticación,
CAS posterior a resolución, compatibilidad local, indisponibilidad y
envoltorios opacos no serializables.

Cada proyecto debe verificar la integración con sus proveedores externos
y los protocolos concretos que utilice.
