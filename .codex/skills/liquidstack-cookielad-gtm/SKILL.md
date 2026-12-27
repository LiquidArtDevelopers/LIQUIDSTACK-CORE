---
name: liquidstack-cookielad-gtm
description: "Instalar o revisar CookieLAD y Google Tag Manager en el head público de un consumidor LiquidStack. Usar al recibir el fragmento de GTM, activar el banner de cookies, cambiar de dominio o comprobar consentimiento, carga y CSP del Blog. La configuración de etiquetas y Analytics corresponde al responsable del contenedor."
---

# CookieLAD y Tag Manager en LiquidStack

Localiza el head que renderiza la web, normalmente `App/includes/_globalHead.php`.
Comprueba las inclusiones de portadas, interiores, Blog y Commerce. Respeta las
plantillas independientes de acceso, WebAdmin y cuentas privadas. Identifica
antes lo instalado para evitar duplicados. Respeta el alcance por servicio. Pedir la instalación de GTM y la revisión
de CookieLAD solo autoriza a modificar GTM en el head. Al revisar, informa
de las diferencias y conserva el código, el registro y el contenedor.

## CookieLAD

1. Confirma el origen HTTPS final tras las redirecciones. En el proyecto
   CookieLAD busca el registro activo del origen en `config/keys.json`.
   Reutiliza su clave de integración pública. Si falta, confirma antes la
   autorización para el alta y sigue el README del proveedor con `php scripts/create-api-key.php --domain="https://dominio/"`
   desde ese proyecto. Cada origen que sirve páginas necesita su registro.
   Publica las altas autorizadas según el procedimiento incremental del
   proveedor, preservando los demás registros. El commit local no activa la clave.
2. Valida desde el origen real con `api/validate-key.php`. Exige `valid: true`
   y que `domain` coincida con ese origen sin barra final. Un HTTP 200 o la
   excepción de localhost no acredita el dominio. Si no puedes validar la
   clave, identifica qué falta. Nunca reutilices la de otra web.
3. Identifica el color primario en la configuración de marca del consumidor
   (por ejemplo `src/scss/_config.scss`). Usa seis dígitos hexadecimales sin
   `#`. Inserta una vez el loader oficial `defer` que indica el README de
   CookieLAD, con los parámetros `key` y `color`. Si el head ya lo incluye,
   reutilízalo y comprueba sus valores efectivos (`COOKIE_LAD_KEY` y
   `COOKIE_LAD_COLOR` en BASE) en el servidor y en desarrollo.
   Mantén las claves y los colores de clientes fuera de CORE y de BASE.
4. El loader debe poder arrancar en **todas** las páginas del head público
   configurado, también en la primera visita. No añadas filtros por entorno,
   ruta, host, cookies, aceptación o GTM. CookieLAD gestiona el aviso, el idioma del widget y
   las preferencias. Conserva el contrato de `cookie_custom` para recordar
   preferencias opcionales y la independencia de la sesión necesaria.

## Fragmento de Google Tag Manager

- Espera al código que entregue el usuario. Copia el bloque **literalmente**
  una sola vez en el head global, con sus identificadores, atributos, orden,
  inicialización y llamadas. Elimina solo los escapes de presentación del
  chat. Si ya está, compara el resultado y evita otra inserción.
  Si encuentras otro ID o dos bloques, identifica el origen antes de sustituir
  o eliminar nada. No apiles contenedores.
- No sustituyas el fragmento por otro ejemplo ni conviertas el identificador
  en una variable. No añadas condiciones por dominio, entorno, ruta,
  consentimiento o cookies. Tampoco añadas eventos, `noscript`, otro
  inicializador, Analytics directo, listeners ni una segunda implementación
  de Consent Mode. El responsable del contenedor configura allí el disparo
  condicional de etiquetas y Google Analytics.
- La única adaptación prevista para GTM es la seguridad del Blog cuando su
  política lo requiera. Tras preparar `$headScriptNonceAttribute`, añade en
  listado y artículo el nonce de **esa respuesta** a las etiquetas externas
  e inline del bloque. Limita la diferencia al atributo. En las otras vistas
  conserva el fragmento recibido. Si el encargo exige literalidad sin
  excepciones, confirma antes la adaptación.
- Aplica también el nonce al loader de CookieLAD cuando la CSP lo requiera.
  Revisa la consola y las familias de orígenes efectivamente bloqueadas según
  «CSP de las páginas públicas» en `liquidstack-module-operations`. Usa los
  permisos mínimos de la integración aprobada. Conserva `strict-dynamic`,
  evita comodines y nonces fijos. No amplíes la política de páginas privadas.

## Comprobar el resultado

- En producción y en los idiomas activos, revisa el HTML original, la red y
  la consola en portada, una interior, el listado y un artículo del Blog si
  lo hay, y Commerce si está activo. Confirma una sola carga por integración,
  el color e idioma del aviso, la clave validada y el nonce del Blog en dos
  respuestas distintas. Comprueba que el contenedor entregado se inicializa.
- Con una sesión de prueba limpia, revisa la primera visita, rechazo, selección,
  aceptación, recarga y cambio de preferencias. Contrasta las categorías de
  CookieLAD con las cookies y solicitudes observadas. No alteres las
  preferencias de una sesión personal para simular una primera visita.
- Distingue la presencia del código, la ejecución del contenedor, el envío
  de mediciones y su recepción en Analytics. Si se anticipa una medición,
  identifica la solicitud y el estado de consentimiento. Informa al responsable
  sin cambiar GTM ni añadir bloqueos al sitio. Si se pide confirmar la medición,
  contrasta el evento, hora y destino de una visita consentida en la propiedad
  de Analytics correcta con acceso autorizado. Un HTTP correcto del colector
  solo confirma el envío. Si falta esa evidencia, indica que la recepción está
  sin verificar. No generes eventos artificiales en producción.
