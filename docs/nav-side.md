# Navegación lateral navSide01

Para una cabecera que solo muestre el disparador del menú, usar este recurso
en un contenedor neutro. El panel tiene su propio landmark de navegación.
`navInline01` mantiene los enlaces en la cabecera de escritorio y
`navMegamenu01` despliega grupos. Ambas alternativas conservan sus API.

```php
echo controller('navSide01', 1, [
    'items' => 5,
    'active' => 0,
    'modifier' => 'projectNavigation',
    '{top}' => $brand,
    '{footer}' => $actions,
]);
```

- El índice distingue instancias. Reservar 80 para la muestra en
  `/es/showroom/common` y `/es/templates/common`.
- Usar de 1 a 26 enlaces con `navSide01_01_a_link`, `navSide01_01_b_link`,
  etc. Cada objeto contiene `text`, `title` y `href`. Indicar la ruta localizada
  desde la raíz, un ancla o URL HTTP(S). `active` es opcional, de base cero.
  Si no hay enlaces válidos, el controlador devuelve una cadena vacía.
- Configurar `navSide01_01_open` y `navSide01_01_close` con `text`.
  Hidratar el slug del consumidor con el actualizador de idiomas.
- `{top}` y `{footer}` admiten HTML de confianza generado en el servidor.
  Ambos son opcionales. Mantener el crédito y la marca en el consumidor.
- En la entrada de la vista, `@use './resources/navSide01'` y
  `import initNavSide01 from './resources/_navSide01.js'`. Llamar a
  `const dispose = initNavSide01()` una vez montado el DOM y ejecutar
  `dispose()` al desmontar. El módulo usa ScrollSmoother si ya está activo.
- Personalizar `--side-font`, `--side-bg`, `--side-color`, `--side-accent`,
  `--side-trigger-bg`, `--side-trigger-color`, `--side-backdrop` y
  `--side-width` sobre el modificador del proyecto.

## Recorridos de prueba

1. Abrir la categoría en ambos idiomas y ambos alias. Comprobar una sola
   muestra, apertura desde teclado y puntero, foco inicial en cerrar, tabulación,
   Escape, clic exterior, toque de cierre y devolución del foco. Repetir
   interrumpiendo la entrada y con movimiento reducido.
2. Desplazar una lista larga dentro del panel sin mover la página. Usar un
   ancla de la página y comprobar que el scroll vuelve a estar disponible.
   Desmontar con el menú abierto, reiniciar y alternar dos instancias.
3. En un consumidor desechable y en DEV, editar con Ctrl + doble clic ambos
   botones y cada enlace, incluidos sus destinos y títulos. Guardar, recargar,
   verificar los JSON y cambiar de idioma. Probar también el cierre del editor
   sin guardar. Con JS deshabilitado, comprobar la apertura mediante Popover
   en un navegador compatible.
4. Ejecutar `NavSide01ContractTest` y el guion
   `tests/Resources/browser/nav-side.cjs` con Playwright Core y
   `CHROME_BIN` de la instalación QA. El argumento es la URL local de
   la categoría common en LAD.
