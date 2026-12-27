# Instagram en WebAdmin

El proyecto activa la pantalla de forma explícita. Una cuenta personal pública puede aparecer en la web sin cambiar de tipo y sin contraseña. La persona responsable elige las publicaciones. Instagram decide qué novedades muestra en su propio recuadro de perfil. La fecha, el número de entradas y su disponibilidad dependen de Instagram.

## Opción 1. Perfil público y selección manual

1. Activa WebAdmin e instala la versión de CORE que incluye `WebAdminSocialProvider` y `moduleInstagram01`. No hay cambios de base de datos.
2. Crea el archivo del consumidor `App/config/modules/social.php`. Las claves de la aplicación y las autorizaciones no forman parte del archivo.
3. Reserva una carpeta privada y persistente por proyecto. En servidores que sustituyen la carpeta del código usa la variable `LIQUIDSTACK_SOCIAL_STORAGE` con una ruta absoluta fuera del directorio público. Por defecto se usa `storage/webadmin/social` dentro del proyecto. El proceso de PHP debe poder crear la carpeta de la cuenta y escribir en ella. Se rechazan rutas públicas y enlaces simbólicos.
4. Abre «Redes sociales» con una de las dos cuentas administrativas protegidas. Comprueba el perfil y los permisos para insertar sus publicaciones. Ve a «Compartir» y «Copiar enlace» en cada publicación de Instagram. Pega el enlace de la publicación o del reel, ordena y pulsa «Publicar selección».
5. Comprueba la portada sin consentimiento y con ambos permisos. Para retirar una publicación, borra su enlace y vuelve a publicar. En modo manual puedes ocultar la galería dejando los tres campos vacíos y desmarcando el perfil.

```php
<?php
return [
    'enabled' => true,
    'instagram' => [
        'username' => 'perfil_del_centro',
        'profile' => true,
        'mode' => 'manual',
        'posts' => [],
    ],
];
```

El nombre de usuario es fijo por proyecto, en minúsculas y sin arroba. Los demás valores del archivo son los iniciales. Tras la primera publicación prevalece la selección guardada. Un nuevo despliegue no debe restablecerla. El bloqueo impide escrituras simultáneas y cada guardado comprueba la revisión abierta. Ante un conflicto, compara los dos estados y vuelve a aplicar el cambio que siga correspondiendo.

Se admiten enlaces HTTPS con forma `/p/CODIGO/` y `/reel/CODIGO/`, con o sin usuario. Se elimina el seguimiento de la URL. Si el usuario está presente debe coincidir con el configurado. Un enlace corto de tipo `/share/...` debe abrirse antes para copiar la URL final. Los enlaces sin nombre de cuenta no permiten acreditar autoría por su formato. Hay que revisarlos antes de publicarlos. El editor no sigue redirecciones ni descarga los medios.

## Vista pública

```php
use App\Core\Modules\ModuleRegistry;
use App\Core\WebAdmin\Social\SocialStore;

$root = dirname(__DIR__, 2);
$gallery = [];
if (ModuleRegistry::forProject($root)->isEnabled('webadmin') && SocialStore::enabled($root)) {
    try {
        $gallery = (new SocialStore($root, $_ENV))->items();
    } catch (Throwable) {
        $gallery = [];
    }
}
if ($gallery) {
    echo controller('moduleInstagram01', 7, ['items_data' => $gallery]);
}
```

Instala los [estilos, inicializador, limpieza y traducciones de la galería](module-instagram01.md). El proyecto decide los textos localizados. Reserva títulos neutros para posiciones que cambien de publicación. La página puede usar un único aviso común de cookies con `show_consent => false` y exigir las mismas categorías al vídeo de YouTube con `consent_policy => 'social_and_marketing'`. Antes de aceptar o tras retirar cualquiera de las categorías no debe quedar una miniatura remota, un enlace activo de la galería ni un iframe. Prueba las dos categorías por separado.

## Opción 2. Conexión profesional

Solo para cuentas de empresa o creador. Configura [Instagram Login](https://developers.facebook.com/documentation/instagram-platform/instagram-api-with-instagram-login/business-login) con una aplicación de Meta autorizada. Para cuentas de clientes que la agencia no administra, verifica la [revisión y acceso avanzado](https://developers.facebook.com/documentation/instagram-platform/overview) antes de ofrecer el botón al cliente.

- Registra la URL HTTPS exacta de retorno. Con el prefijo predeterminado es `https://dominio-del-proyecto/admin/social/callback`. Usa el prefijo real del panel. Excluye la cadena de consulta de los registros y de las herramientas de métricas de esa ruta. El navegador recibe un código temporal de un solo uso.
- Configura exclusivamente en el servidor `LIQUIDSTACK_INSTAGRAM_APP_ID`, `LIQUIDSTACK_INSTAGRAM_APP_SECRET` y `LIQUIDSTACK_SOCIAL_ENCRYPTION_KEY`. Esta última contiene 32 bytes aleatorios codificados en Base64 exclusivos de este sitio. Guárdala separada de las copias del estado. Para cambiarla desconecta primero y vuelve a autorizar. `LIQUIDSTACK_INSTAGRAM_API_VERSION` es opcional, con valor predeterminado `v27.0`. Se necesitan cURL, OpenSSL, certificados de confianza y un origen `RAIZ` HTTPS válido.
- El administrador pulsa «Conectar Instagram» y autoriza en Instagram el permiso de lectura `instagram_business_basic`. No se solicita acceso a mensajes, comentarios ni publicación. La confirmación de vuelta exige la misma sesión de WebAdmin, actor, origen, CSRF, reto no consumido y versión vigente. Se valida en Meta que el usuario sea exactamente el configurado y sea profesional.
- Pulsa «Sincronizar» y elige «Mixto» para completar los huecos que dejen los enlaces fijos o «Automático» para mostrar las publicaciones recientes. El perfil opcional ocupa la primera de las tres posiciones. El modo automático conserva los enlaces fijos sin publicarlos. Al desconectar quedan en borrador hasta confirmar la selección manual.
- Programa una tarea privada cada 30 minutos con el entorno del sitio. El ejecutable debe cargar Composer y el entorno de la versión activa, comprobar el selector de WebAdmin y llamar a `(new SocialStore($root, $environment))->sync()`. El proyecto controla su programador, el usuario de ejecución y las alertas. No actives la tarea en modo exclusivamente manual sin conexión. No imprimas ni serialices el entorno o las respuestas.
- Un intento dentro de 15 minutos se descarta con `social.wait`. Un fallo conserva los últimos enlaces válidos durante 24 horas como máximo. Una respuesta válida vacía los retira. Se renueva el token durante los últimos diez días de validez. Si caduca, se revoca o se pierde la clave, vuelve a conectar la cuenta. «Desconectar» elimina la autorización guardada localmente y vacía las novedades. Si procede, revoca también la autorización desde la cuenta de Instagram.
- Se conserva una instantánea privada por cuenta. Solo los enlaces pasan al HTML público. Conexión, consulta y renovación no conceden consentimiento a los visitantes. Desactivar la pantalla no borra el estado. Antes de retirar la integración, desconecta, detén la tarea y aplica la política de conservación del sitio.

Consulta también la [matriz de pruebas de WebAdmin](webadmin-social-qa.md). Los ensayos con respuestas simuladas no validan ni la aprobación de Meta ni una autorización real.
