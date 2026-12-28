# Trabajar desde desarrollo con el contenido de producción

Aplicar por defecto en proyectos con Blog, Calendar o Commerce cuando el
hosting esté operativo. La web local lee la base de producción. Al entrar
en `/admin`, el navegador abre el gestor del servidor por HTTPS. Ese gestor
guarda los artículos, eventos y productos en la misma base y las imágenes
en la biblioteca Media privada del hosting. Los borradores siguen privados
y la publicación del contenido es independiente del despliegue del código.

## Configurar o adaptar el proyecto

1. Revisar los módulos activos, el lanzador, el autoload de desarrollo y
   la configuración efectiva del consumidor. Si ya hay una conexión y un
   acceso al gestor verificados, conservarlos y pasar a las comprobaciones.
   Si hay contenido temporal anterior al hosting, seguir primero la
   [promoción coordinada de la base y Media](production-db-media-promotion.md).
   Nunca importar una copia local sobre producción activa.
2. Mantener el `.env` local privado con `DEV_MODE=1`, la `RAIZ` de localhost
   que use el supervisor y HMR. Para la conexión `liquidstack`, configurar
   `LIQUIDSTACK_DB_HOST`, `LIQUIDSTACK_DB_PORT`, `LIQUIDSTACK_DB_NAME`,
   `LIQUIDSTACK_DB_USER`, `LIQUIDSTACK_DB_PASSWORD` y
   `LIQUIDSTACK_DB_CHARSET=utf8mb4` con el destino real del proyecto a
   través de su canal seguro autorizado. Respetar las comprobaciones de
   identidad y cifrado de ese canal y limitar los permisos de lectura.
   Revisar las variables heredadas y los cambios de entorno al arrancar.
3. En el mismo `.env` local, activar `LIQUIDSTACK_SHARED_PRODUCTION=1`.
   Si el proyecto ya usa una variable propia en el segundo argumento de
   `SharedProductionHttp`, mantener ese nombre y una sola activación.
   Conservar credenciales y ajustes locales fuera de Git y del despliegue.
4. Reutilizar `App\Core\Development\SharedProductionHttp`. Si falta la
   integración, registrar un archivo del consumidor en `autoload-dev.files`
   de Composer. Seguir el ejemplo de `docs/shared-production-http.md` del
   paquete con el origen HTTPS fijo del proyecto y conservar los alias de
   Commerce en `commerceAliases`. Regenerar el autoload con
   `composer dump-autoload`. Comprobar que el PHP integrado usa cURL y la
   instalación de producción con `--no-dev` omite esa entrada.

## Comprobar antes de editar

- Con la URL PHP que anuncia `npm run lad`, contrastar la conexión efectiva
  con el servidor y esquema previstos. Usar consultas de solo lectura y
  comprobar `ls_module_migrations` y recuentos de los módulos activos. Si
  falla el acceso, detener la edición y avisar. Nunca cambiar a otra base
  o biblioteca para seguir trabajando.
- Probar GET de `/admin`, `/admin/media` y las rutas activas como
  `/admin/blog` o `/admin/calendar`. Comprobar la redirección al mismo
  camino HTTPS del dominio oficial y la llegada al acceso o al panel remoto.
  La redirección descarta parámetros. Elegir allí el registro que se quiere
  editar e iniciar sesión en el servidor si corresponde.
- Comparar las rutas públicas por idioma y los bytes y tipo MIME de una
  imagen publicada en ambos orígenes. `SharedProductionHttp` admite GET y
  HEAD de variantes AVIF públicas de Blog y Commerce. Calendar tiene su
  propio `media_path`. Verificar esa ruta por separado y comprobar los
  eventos publicados. No dar por cubiertos otros ficheros ni exponer
  originales o documentos privados.
- Registrar lo comprobado sin secretos ni datos personales. Si faltan
  imágenes publicadas o permisos, indicar el límite. Reservar altas y
  subidas de prueba para una base y biblioteca desechables con correo
  aislado. Desactivar los datos de ejemplo y las colas locales sobre
  producción. Toda escritura contra la base compartida es real.
