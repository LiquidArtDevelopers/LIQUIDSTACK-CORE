# Cuenta remitente de Comunicados

[Comunicados](communications.md) usa por defecto la cuenta de WebAdmin. La opción **Cuenta remitente** permite personalizar el correo de los comunicados. Las invitaciones, la recuperación de contraseña y los demás mensajes de WebAdmin conservan su propia configuración.

## Activación en un proyecto

1. Comprueba que WebAdmin y la tarea programada usan el mismo origen, configuración SMTP, clave de seguridad y directorio privado de Comunicados. Se necesita OpenSSL para guardar una cuenta SMTP distinta.
2. En `App/config/communications.php`, conserva las opciones del proyecto y añade `'manage_sender' => true`. La gestión de la cuenta requiere acceso a Comunicados y una cuenta activa con el rol protegido `system_superadmin` o `site_admin`.
3. El servidor de WebAdmin ya está autorizado. Para autorizar otro proveedor, añade sus nombres de servidor exactos en `smtp_hosts`. Por ejemplo, si el centro utiliza ese servicio, puede añadir `'smtp_hosts' => ['smtp.gmail.com']`. No se admiten comodines, puertos en el nombre ni URL. La variable opcional `LIQUIDSTACK_COMMUNICATIONS_SMTP_HOSTS` sustituye esta lista adicional con nombres separados por comas. Una lista vacía deja solo el servidor original.

## Guardar y comprobar

En **Comunicaciones → Envío de correos → Configurar correo → Cuenta remitente**, indica el nombre y la dirección que el proveedor permite usar. «Responder a» es opcional. La firma admite hasta 1000 caracteres de texto plano, incluidos los saltos de línea. Vaciarla elimina la firma de texto. En **Firma de correo** se configura además una firma gráfica común con formato, enlaces y un logotipo. Cuando se activa, esta firma se usa en lugar de la firma de texto. Cada lote conserva la versión revisada aunque se modifique después.

- Para conservar el servidor y la cuenta, deja la contraseña en blanco. La identidad se guarda sin copiar la contraseña de WebAdmin.
- Para cambiar de cuenta, servidor, puerto o cifrado, introduce la contraseña de la cuenta elegida. Las combinaciones admitidas son 465 con SMTPS y 587 con STARTTLS.
- Al introducir una contraseña, el servidor comprueba la conexión TLS, el certificado y la autenticación SMTP antes de guardar. Usa una dirección IPv4 pública verificada y conserva el nombre del servidor para la validación del certificado. Hay un máximo de cinco comprobaciones por proyecto en diez minutos. La comprobación no envía mensajes. Para confirmar que el proveedor acepta el remitente y que llega al buzón, realiza un envío autorizado con **Prueba de envío** a una o dos direcciones y comprueba la recepción con sus destinatarios. El estado «Aceptado» refleja solo la confirmación del servidor SMTP.
- Con captura local, se mantiene el buzón de desarrollo configurado en WebAdmin. El formulario solo permite editar la identidad y la firma. No se intenta conectar con un proveedor externo.
- Espera a que termine el trabajo pendiente antes de modificar la cuenta o seleccionar **Volver a la cuenta del panel**. Cada cambio comprueba la versión del formulario. Si otra persona ha editado la cuenta, recarga la página y revisa sus cambios.

## Protección y rotación

La configuración se guarda en `communications/campaign-sender.v1`, en el almacenamiento privado junto a Media. Restringe sus permisos y protege las copias de seguridad. Las contraseñas nunca se devuelven al formulario.

En producción, cuando se omite `LIQUIDSTACK_COMMUNICATIONS_ENCRYPTION_KEY`, CORE deriva una clave de cifrado exclusiva a partir de la clave de seguridad de WebAdmin. La firma de identidad tiene otro propósito criptográfico. Si el operador prefiere una clave dedicada, debe configurarla con 32 bytes aleatorios codificados en Base64 estándar. Una variable presente pero vacía o incorrecta bloquea el guardado y la apertura de credenciales propias. Elimina la variable cuando quieras usar la derivación de WebAdmin.

El formato actual protege el perfil con credenciales mediante AES-256-GCM. Queda ligado al origen, al transporte y al servidor, puerto, cifrado, usuario y contraseña SMTP de base. La autorización del servidor de destino se vuelve a comprobar al abrir el perfil. Los registros anteriores firmados y los cifrados con su clave dedicada original siguen siendo legibles. Los antiguos cifrados se actualizan al guardar. El formato anterior carecía del vínculo con el SMTP de base.

Antes de cambiar de origen, clave, proveedor o credenciales de base, deja terminar la cola y restaura la cuenta del panel con la configuración todavía válida. Tras la rotación, vuelve a guardar la cuenta propia y verifica el resultado. Si la configuración ya no puede verificarse, detén los envíos afectados y recupera la configuración válida con mantenimiento. No sustituyas automáticamente un remitente ilegible por otro.

## Comprobación local

Desde la raíz de CORE, ejecuta `php vendor/bin/phpunit --configuration phpunit.xml.dist --do-not-cache-result tests/Communications/CampaignSenderTest.php`. Las pruebas usan dominios reservados, archivos temporales y una comprobación SMTP simulada. No requieren acceso a ningún buzón.
