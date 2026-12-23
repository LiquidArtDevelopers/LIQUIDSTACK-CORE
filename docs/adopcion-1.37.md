# Adoptar Core 1.37

## Antes de cambiar el proyecto

Trabaja en una copia versionada. Conserva el lock, los archivos del proyecto, el directorio Media y una copia verificada de la base de datos. Revisa los módulos directos en Composer y el contrato PHP, incluida la extensión DOM para Calendar y Blog. Los proyectos que fijan PHPMailer 6 pueden conservar su versión durante la actualización de Core. Para instalaciones nuevas utiliza la rama 7.5 compatible.

```sh
composer require "liquidstack/core:^1.37" --with-all-dependencies
composer show liquidstack/core --locked
composer liquidstack:doctor --format=json
composer liquidstack:migrate --plan --format=json
composer liquidstack:migrate --dry-run --format=json
```

Revisa el diff, los grupos preservados y los destinos del plan antes de aplicar cambios. Comprueba primero la migración en una base desechable. Composer actualiza el código sin ejecutar migraciones de negocio. La versión anterior puede restaurarse recuperando conjuntamente la copia de archivos, dependencias y base correspondiente.

## Módulos

El plan identifica la migración `0008_webadmin_calendar_end` como destructiva por el cambio de restricciones del esquema. El comando de aplicación ordinario la bloquea. Revisa el plan y verifica una copia restaurable antes de autorizar `--allow-destructive --backup-confirmed`. Estos parámetros no crean la copia. Repite el ensayo hasta que no queden migraciones pendientes ni bloqueos.

- [Calendar](webadmin-calendar.md) y [Forms](../src/Core/WebAdmin/Forms/README.md) acompañan a WebAdmin. La secuencia 0006, 0007 y 0008 incorpora las tablas y capacidades, y admite fin conocido, desconocido o eventos de día completo. Comprueba permisos, publicaciones y el [cambio de intervalo](calendar-flexible-end-migration.md) antes de abrir las rutas al público.
- [Accounts](accounts-authentication.md) se activa con `composer require liquidstack/accounts`. Configura su clave independiente, conexión, proveedor, rutas y [roles](accounts-roles-profiles.md). La navegación puede consultar el contexto de la sesión. Cada destino comprueba sus permisos en el servidor. El paquete no importa identidades ni integra proveedores específicos de un cliente.
- Blog conserva la selección existente. Revisa [enlaces permanentes](blog-external-permalinks.md) y el plan de adopción de la vista de artículo si la habías personalizado. Commerce sigue siendo independiente de Blog.

## Recursos y contenido

| Grupo | Recursos |
| --- | --- |
| Agenda y encuentros | `moduleSportsFixtures01`, `sectionEventAgenda01` |
| Composición y contacto | `sectionEditorial01`, `moduleEditorialBody01`, `moduleContacts01` |
| Tablas, mapas y documentos | `moduleEditorialTable01`, `moduleMap01`, `sectionDocumentLibrary01` |
| Medios y pie | `moduleImageGrid01`, `heroSports01`, `footerClub01` |
| Categorías y formularios | `moduleBirthCategory01`, `moduleForm01` |
| Calendar de WebAdmin | `heroCalendar01`, `sectionCalendar01`, `moduleCalendarGrid01`, `sectionCalendarSlider01`, `sectionCalendarEvent01` |

Usa las llamadas del showroom en la vista correspondiente. Comprueba la edición de atributos y medios en desarrollo, con más de una instancia y en cada idioma. Los contenidos administrados se guardan en la entidad propietaria. Los adaptadores de proyecto tienen un [contrato separado](webadmin-inline-content.md).

Para activar formularios en un proyecto anterior añade a `App/config/routes/post.php` las entradas `'/_liquidstack/forms/submit' => 'formPublicSubmit.php'` y `'/_liquidstack/forms/inline' => 'formPublicInline.php'`. Registra la definición JSON, la acción local y las rutas de retorno en `forms.php`, `forms-actions.php` y `forms-public.php` dentro de `App/config`. Consulta el [ejemplo](../examples/forms/conditional-example.json) y la configuración de BASE. No asignes acciones de envío reales a la demostración.

El proyecto conserva sus rutas, cabecera y configuración. Consulta la [política de URL](public-url-policy.md) para prefijos, barra final y equivalencias. Repite la sincronización de recursos, compila con Vite y prueba acceso anónimo y autorizado, cambio de idioma, recarga SSR, móvil y teclado. Antes de promover otra versión comprueba la [integración SQL](webadmin-mysql-integration-test.md).
