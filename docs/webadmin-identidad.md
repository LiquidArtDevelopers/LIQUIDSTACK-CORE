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
la imagen local de `public/assets/` si existe. El nombre ya es texto visible,
por lo que el atributo alternativo del logo decorativo queda vacío. Se omiten
direcciones externas y archivos inexistentes. La configuración no carga
recursos del sitio público en la página de acceso.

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

## Comprobaciones al recibir la versión

Probar sin configuración y con ella. Abrir el menú con teclado y cerrarlo con
Escape. Comprobar el foco, los enlaces al sitio y el resumen. Con un editor y
un administrador, revisar permisos en los accesos rápidos, idiomas, filtrado,
edición y estados vacíos. Incluir títulos largos y pantallas de 320 px, tableta
y escritorio. Usar cuentas y contenido de prueba en una instalación aislada.