# Ortografía local de SchoolPress

El editor revisa palabras y ofrece sugerencias. El motor desconoce la gramática, el sentido de una frase y posibles nombres propios que falten en los diccionarios. Las sugerencias requieren la decisión de quien escribe.

## Uso

`ui/spell-engine.js` expone `misspelled(lang, words)` y `suggestions(lang, word)`, ambas con resultado `Promise<string[]>`. Los códigos admitidos son `eu` y `es`. La interfaz separa el texto en palabras y decide cuándo revisar. El motor devuelve palabras originales únicas, comprueba en Unicode NFC y omite entradas vacías, separadas por espacios, con controles o de más de 100 unidades UTF-16. Cada consulta de sugerencias devuelve hasta ocho alternativas. Un fallo de carga rechaza la promesa para poder indicar que la revisión no está disponible.

La primera petición crea un worker de módulo de la pestaña. Hunspell y cada diccionario se cargan una vez bajo demanda. Solo se piden recursos estáticos locales. Ni las palabras ni las sugerencias forman parte de una petición HTTP. `disposeSpellEngine()` libera los diccionarios y cancela las solicitudes pendientes. También se ejecuta en `pagehide`.

`build-entries.mjs` publica los ficheros en `/assets/egunkaria/spell/`. El servidor debe permitir `'wasm-unsafe-eval'` si aplica CSP al worker. El módulo usa `crypto.randomUUID()`, que requiere un contexto seguro.

## Fuentes y licencias

- [Hunspell 1.7.3](https://github.com/hunspell/hunspell/tree/v1.7.3), MPL 1.1, GPL o LGPL. Los avisos y licencias originales se conservan en [licenses/hunspell](licenses/hunspell/).
- [@farscrl/hunspell-wasm 1.0.1](https://github.com/farscrl/hunspell-wasm/tree/63f4605a9185b9fa211910eea68510dea8095d4c), [MIT](licenses/hunspell-wasm.txt). Su [compilación nativa](https://github.com/farscrl/hunspell-wasm/tree/63f4605a9185b9fa211910eea68510dea8095d4c/native) usa [Emscripten 6.0.6](https://github.com/emscripten-core/emscripten/tree/6.0.6) y conserva sus [licencias](licenses/emscripten.txt).
- Euskera. [Xuxen 5.4.10](https://xuxen.eus/deskargatu), [LGPL v3](licenses/eu/LICENSE.txt). Se extraen `eu_ES.aff` y `eu_ES.dic` del [ZIP oficial](https://xuxen.eus/static/hunspell/xuxen_5.4.10_hunspell.zip), renombrados a `eu.aff` y `eu.dic`. SHA-256 del ZIP `5A82E3E37B2A48FB0B1DDFEB995524D89838B5FBE2729AC833235FA10968B415`.
- Castellano. [RLA-ES 2.9](https://github.com/sbosio/rla-es/releases/tag/v2.9), [GPL v3+, LGPL v3+ o MPL 1.1+](licenses/es/LICENSE.md). Se extraen `es_ES.aff` y `es_ES.dic` del [OXT oficial](https://github.com/sbosio/rla-es/releases/download/v2.9/es_ES.oxt), renombrados a `es.aff` y `es.dic`. SHA-256 del OXT `3EEA87836B24B6004AA1EE6FD285B6C71774B0996AEC70D096D75D5526EFB4AC`.

## Regenerar el paquete del navegador

Desde un directorio temporal con npm, tar y esbuild 0.28.2, sin instalar dependencias en la raíz del proyecto, ejecutar lo siguiente y copiar el resultado como `spell/hunspell.js`.

```sh
npm pack @farscrl/hunspell-wasm@1.0.1 --ignore-scripts
tar -xf farscrl-hunspell-wasm-1.0.1.tgz
esbuild package/dist/index.mjs --bundle --platform=browser --format=esm --target=es2022 --minify --legal-comments=inline --outfile=hunspell.js
```

Integridad npm del paquete original `sha512-tLhy/UvXTDqbHx+F/9+L48USQK7qyujxlUd0LuASLmxRS7r1lGaud9tSeq9nJT9oaFl9PAgORFuJh8OSwiT1fw==`. El paquete generado integra WebAssembly y pesa unos 1,52 MB. Los recursos sin comprimir de euskera suman 5,07 MB y los de castellano 0,89 MB.
