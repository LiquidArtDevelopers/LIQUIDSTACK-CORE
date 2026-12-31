---
name: liquidstack-scheduled-courses
description: Instalar o actualizar Cursos como submódulo opcional de Commerce, su navegación de WebAdmin, el catálogo público, las reservas y el simulador aislado.
---

# Cursos con horario y aforo

Aplicar junto a dev-stack y liquidstack-module-operations. Consultar `vendor/liquidstack/core/examples/commerce-scheduled` y la configuración de cada instalación.

## Seleccionar e instalar

1. Solo si se necesitan cursos, habilitar Commerce y Accounts junto a WebAdmin. Mantener el carrito ordinario sin cambios. No crear un proxy para una instalación que no necesita tiempo real. Verificar PHP web y CLI, PDO MySQL y SQLite para el ensayo, mbstring y curl. El adaptador directo de Stripe requiere `stripe/stripe-php` compatible con la versión 24. Mantener las claves de plataforma fuera de los clientes que usan el servicio central.
2. Partir de los ejemplos de configuración y adaptadores. Instalar la configuración del proyecto en `App/config/scheduled.php`, la entrada y consola en `App/app/scheduled/` y añadir `App/app/scheduled/entry.php` al array `autoload.files` del proyecto. No habilitar ventas al instalar. Elegir rutas libres con el prefijo real de WebAdmin y definir los idiomas, programas, cuenta, marca y proveedores de identidad del cliente. Mantener los datos de muestra en una closure opcional `simulation.seed` que solo se invoca al instalar el ensayo.
3. Ejecutar Composer, regenerar el autoload y revisar la sincronización de recursos. Si existe un grupo personalizado, comparar todas sus entradas antes de adoptar. Mantener el SCSS de marca fuera de las fuentes gestionadas. Verificar las entradas de Vite, el portal, los assets y el catálogo, tanto en el sitio como en el showroom. El editor en línea modifica el contenido editorial del padre. Fechas, precios y plazas solo se cambian desde gestión.
4. Si no existen todavía, desplegar desde los ejemplos los directorios privados de herramientas `tools/scheduled-realtime` y, si procede, `tools/scheduled-push`. Instalar sus dependencias bloqueadas con npm en sus directorios. Los servicios externos al árbol de la web requieren su propia actualización y supervisión.

## Reservas y ensayo

- Reutilizar el subdominio, puerto y proxy del proyecto siempre que admitan el protocolo y los ámbitos necesarios. Si faltan, provisionar alojamiento, DNS, certificado, proxy inverso con Upgrade HTTP/1.1 en `/scheduled/ws` y el puerto interno asignado. No copiar el puerto de otra instalación. Otros consumidores pueden compartir el acceso por rutas independientes.
- Ajustar `SCHEDULED_WS_URL`, `SCHEDULED_WS_PORT`, `SCHEDULED_WS_ORIGINS` con orígenes permitidos exactos, `SCHEDULED_WS_SECRET` y `SCHEDULED_WS_STATE` privado. Mantener `SCHEDULED_WS_PUBLISH` en loopback con publicación firmada. No exponer ese listener al navegador. Operar el supervisor, los avisos y los vencimientos. Verificar TLS, respuesta 101, ticket, publicación firmada y aislamiento. No sondear periódicamente el inventario.
- Para ensayar usar `SCHEDULED_ADMIN_ENABLED=1`, `SCHEDULED_ENABLED=0`, `SCHEDULED_SALES_ENABLED=0` y `SCHEDULED_SIMULATION_DIR` absoluto fuera del proyecto y de la raíz pública. Reservar `admin_access` a `system_superadmin`. Verificar sesión, permisos, operación abierta después de revocar el rol y que las URL ordinarias no creen borradores.
- Usar `php App/app/scheduled/cli.php simulation-install` solo en un directorio de ensayo nuevo. Para un ensayo existente comprobar primero con la versión anterior, guardar una copia privada coherente de SQLite, ejecutar `simulation-upgrade` con la versión nueva antes de aceptar tráfico y validar integridad, recuentos y `simulation-check`. Ninguna petición web debe migrar ni reinstalar tablas. Para producción ordinaria usar `doctor`, `migrate --plan` y el protocolo de copia restaurable y confirmación de la consola del módulo.
- Habilitar explícitamente las rutas públicas de simulación, sin enlaces de navegación, sin sitemap, con noindex y sin caché compartida. Cualquiera que conozca la ruta puede participar. No introducir datos reales. Validar cierre y reapertura desde la gestión.
- Para integrar una tabla usar el snippet `App/includes/_moduleCourseCatalog01.php` dentro de una sección editorial. Configurar `embedded_views` por programa con `week` o `cards`. Cargar el inicializador y su SCSS solo en las vistas correspondientes. Verificar dos instancias y cambio de idioma. Mantener el contenido previo cuando no se activa la integración.
- Probar con dos navegadores y el gestor, última plaza, rechazo, reintento, doble confirmación, caducidad desconectado, liberación parcial, cambio de sesión, cierre y reconexión. La transacción del servidor decide la disponibilidad. La baja sin reembolso mantiene el pago y requiere decidir si se libera la plaza.
- Antes de abrir ventas comprobar autorizaciones, cuenta conectada, trabajos, conciliación y entrega. El carrito combinado del ensayo no valida un cobro real. Nunca convertir datos de simulación en datos comerciales.
