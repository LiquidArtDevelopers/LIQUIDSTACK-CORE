# Identidad y gestión de WebAdmin

El consumidor puede añadir `App/config/webadmin-brand.php` en la raíz de la
aplicación. El nombre y el recurso local son propios de cada web.

```php
<?php

declare(strict_types=1);

return [
    'name' => 'Nombre del sitio',
    'logo' => '/assets/img/marca/sello.svg',
];
```

`WebAdminShellContextFactory` carga esta configuración al construir el menú
autenticado. Sin nombre válido se conserva LiquidStack. Con nombre, la marca
del sitio enlaza al resumen y la atribución de LiquidStack pasa al pie. Se usa
la imagen de `/assets/` en la raíz pública efectiva del sitio si existe. El nombre ya es texto visible,
por lo que el atributo alternativo del logo decorativo queda vacío. Se omiten
direcciones externas y archivos inexistentes.

## Acceso al panel

`WebAdminHttpController` pasa la misma configuración a
`WebAdminAuthHtmlRenderer`. El título de la pestaña y la cabecera identifican
el sitio al iniciar sesión, recuperar la contraseña, aceptar una invitación
y consultar el resultado de estas operaciones. Si falta el logo se conserva
el nombre. Si falta la configuración se muestra LiquidStack.

La presentación usa los slots de `artAuth02` y los formularios Auth02.
El imagotipo L17s y el fondo de Liquid Art Developers pertenecen a los archivos
gestionados de WebAdmin. La web aporta únicamente su marca local y el favicon.
El acceso funciona sin Blog, Commerce ni Media y sin cargar estilos públicos,
analítica, fuentes externas ni scripts de terceros. Verificar el formulario
con y sin JavaScript y la recuperación con un prefijo de panel personalizado.

## Módulos

- El resumen se compone a partir de módulos habilitados y permisos. El
  proveedor de Commerce en `Commerce/Dashboard/PdoCommerceDashboard.php` se
  incorpora desde `WebAdminHttpRuntimeFactory`. Productos y solicitudes tienen
  permisos independientes. El resumen de solicitudes solo consulta la cantidad.
  Sin Commerce el proveedor no devuelve secciones. Sin permiso de edición se
  ocultan las acciones de alta y los enlaces de edición.
- Blog comparte la representación del idioma entre el listado, la papelera,
  las categorías y el editor. Los nombres se conservan para lectores de
  pantalla. Si falta el recurso gráfico de un idioma se muestra su nombre.
  La vista resumida conserva ordenación, filtros, selección y estadísticas.
- La búsqueda de productos por título o SKU se aplica antes de paginar. El
  filtro de Media actúa sobre las etiquetas de la página visible. Las
  operaciones de cuarentena y su confirmación siguen dentro de Media.
- La actualización no requiere migrar datos. Sincronizar todos los recursos
  del módulo juntos. La URL de los estilos y scripts gestionados del panel
  incluye una huella calculada desde la copia de CORE, excepto si el módulo
  declara una revisión propia. El CSS de Vite conserva su URL compilada.

## Altas y edición

- Usar `webadminAction` para las acciones. Mantener el destino y el
  formulario de servidor. `webadmin.js` mejora los controles presentes en la
  página y no exige que otros módulos estén habilitados.
- Para un formulario en la misma página, usar `details[data-webadmin-dialog]`
  con un `summary` y un contenedor directo `[data-webadmin-dialog-body]`
  con título. Al cerrar el diálogo nativo se restaura el contenido en su
  posición y el foco vuelve al control de origen.
- Para una ruta de alta o edición corta, marcar su enlace con
  `data-webadmin-dialog-url` y el contenido de destino dentro de `main`
  con `data-webadmin-dialog-content`. El listado carga los recursos de su
  módulo y permite conexiones del mismo origen. Se conserva la navegación
  normal si el editor no se puede cargar. Los permisos, el token CSRF,
  las validaciones y el guardado se comprueban en las rutas habituales.
- El contenedor recibe `webadmin:dialog-open` y puede cancelar el cierre
  mediante `webadmin:dialog-before-close`. Reservar `data-webadmin-dialog-close`
  para salir del diálogo y `data-webadmin-return` para el enlace de vuelta
  de la vista independiente. Los editores largos conservan su propia página.
- Commerce lee la miniatura de portada solo cuando Media está disponible y
  el usuario tiene permiso de lectura. Sin imagen se mantiene la ficha.
  Forms permite dar de alta borradores si el proyecto registró acciones de
  envío. Sin acciones explica el requisito y no intenta guardar.

## Comprobaciones al recibir la versión

Probar sin configuración y con ella. Abrir el menú con teclado y cerrarlo con
Escape. Comprobar el foco, los enlaces al sitio y el resumen. Con un editor y
un administrador, revisar permisos en los accesos rápidos, idiomas, filtrado,
edición y estados vacíos. Incluir títulos largos y pantallas de 320 px, tableta
y escritorio. Usar cuentas y contenido de prueba en una instalación aislada.
