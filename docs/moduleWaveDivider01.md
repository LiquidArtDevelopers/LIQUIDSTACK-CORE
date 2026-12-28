# moduleWaveDivider01

Separador decorativo de tres ondas SVG. Coloca la llamada entre dos bloques
contiguos con fondos uniformes y sin espacio libre entre ellos. El ejemplo de
`/showroom/common` también está en `/templates/common`. Usa un índice distinto
por instancia en la página, incluidos los fragmentos de cabecera y pie.

```php
// De la superficie inicial a la final.
echo controller('moduleWaveDivider01', 0);

// Para volver de la segunda a la primera.
echo controller('moduleWaveDivider01', 1, ['reverse' => true]);

// Variante de tema estática.
echo controller('moduleWaveDivider01', 2, [
    '{classVar}' => 'wave-footer',
    'animated' => false,
]);
```

En la hoja de la vista, carga el parcial una sola vez. Si el tema cambia los
colores, usa en las ondas las mismas variables que pintan los fondos vecinos.

```scss
@use './resources/moduleWaveDivider01';

.wave-footer {
    --wave-start: var(--page-background);
    --wave-end: var(--footer-background);
    --wave-far: #3794a95c;
    --wave-near: #328dba88;
    --wave-height: clamp(4rem, 6vw, 8rem);
}
```

Por defecto el fondo pasa de `color01` a `color00` con dos planos
translúcidos de `color02` y `color03`. La opción booleana `reverse`
intercambia el inicio y el final. El color de llegada debe ser opaco para
cubrir la unión. El navegador desactiva la animación si el visitante prefiere
movimiento reducido. No requiere JS, datos de servidor ni objetos de idioma.

El valle frontal alcanza la coordenada 51 del intervalo 24–53. El trazado
se prolonga hasta después del lienzo. Una franja del color de llegada cubre
el borde inferior desde el 95 % de la altura, por encima de las tres ondas.
Así se evitan las líneas durante el desplazamiento fraccionario o con zoom.
Para comprobarlo, ejecuta `node tests/Resources/browser/wave-divider.cjs
http://localhost:1309/es/showroom/common` con Playwright Core y Chrome,
ajustando el origen al que indique el supervisor.
