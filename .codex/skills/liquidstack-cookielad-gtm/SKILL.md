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
3. Configura `COOKIE_LAD_KEY` en el entorno privado de cada destino.
   Conserva el color del sitio en `COOKIE_LAD_COLOR` con seis dígitos
   hexadecimales sin almohadilla. El color de reserva es `000000`.
   Con la clave vacía la web funciona sin el widget. Para comprobar un
   banner en localhost el proveedor también exige una clave válida.
   Nunca uses una clave de otro proyecto.
4. Mantén el idioma y las preferencias en CookieLAD. La persistencia
   opcional de preferencias depende de `cookie_custom`. La sesión necesaria
   de autenticación sigue siendo independiente.

## Google Tag Manager y head público

- Configura únicamente el identificador de contenedor `GTM-…` en `GTM_ID`.
  Usa el ID confirmado del proyecto. Vacío o inválido omite ambos scripts.
  Conserva las tres variables en `.env.example` sin valores de clientes.
  Para un proyecto existente verifica los valores del head desplegado,
  del entorno local y del entorno persistente del servidor antes del cambio.
  Un despliegue que conserve un `.env` antiguo puede desactivar una etiqueta.
- BASE ya incluye las llamadas siguientes en `App/includes/_globalHead.php`.
  En consumidores anteriores, sustituye los bloques previos en sus mismas
  posiciones y conserva los límites de los heads públicos y privados.

```php
<?= \App\Core\Http\PublicHeadTags::gtm($_ENV, $cspNonce ?? null) ?>
<?= \App\Core\Http\PublicHeadTags::cookieLad($_ENV, $cspNonce ?? null) ?>
```

- El helper de CORE mantiene el fragmento acordado con el ID del entorno,
  el inicializador de `dataLayer` y el loader oficial de CookieLAD.
  Los dos se activan de manera independiente. Evita duplicar scripts,
  añadir eventos, Analytics directo, listeners o condiciones adicionales
  por entorno, ruta, cookies o consentimiento. La configuración de disparo
  se realiza en el contenedor. Comprueba los controles de consentimiento
  ya existentes antes de migrar una implementación distinta.
- El segundo argumento es el nonce de la respuesta en bruto. CORE lo valida
  y añade a los scripts externos e inline. Las políticas públicas por defecto
  de Blog y Calendar incorporan los orígenes para las integraciones activas.
  Conserva `strict-dynamic`, los permisos específicos de cada proyecto y
  las restricciones del panel y áreas privadas. Verifica las políticas propias
  de los proyectos que sustituyen las predeterminadas.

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
