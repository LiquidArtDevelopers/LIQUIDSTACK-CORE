<?php
declare(strict_types=1);

/**
 * Copy: 0 palabras. Separador decorativo, sin encabezado ni campos editables.
 * Cada índice identifica su propio trazado. El tema define los colores en SCSS.
 */
function controller_moduleWaveDivider01(int $i = 0, array $params = []): string
{
    $pad = sprintf('%02d', max(0, $i));
    $class = $params['{classVar}'] ?? '';
    $classes = ['moduleWaveDivider01'];
    if (is_string($class) && preg_match('/\A[a-zA-Z][a-zA-Z0-9_-]*\z/', $class)) {
        $classes[] = $class;
    }
    if (($params['reverse'] ?? false) === true) {
        $classes[] = 'moduleWaveDivider01--reverse';
    }
    if (($params['animated'] ?? true) === false) {
        $classes[] = 'moduleWaveDivider01--static';
    }

    return render('App/templates/_moduleWaveDivider01.html', [
        '{classes}' => implode(' ', $classes),
        '{path-id}' => "moduleWaveDivider01-{$pad}-path",
    ]);
}
