<?php
declare(strict_types=1);

/**
 * Copy: 1–8 words in the heading, 12–32 in the paragraph, 1–5 per control.
 * The optional trusted action slot accepts a link or neutral module without headings.
 */
function controller_sectionParticles02(int $i = 0, array $params = []): string
{
    $prefix = 'sectionParticles02_' . sprintf('%02d', max(0, $i)) . '_';
    $text = static function (string $suffix) use ($prefix): string {
        $value = $GLOBALS[$prefix . $suffix]->text ?? '';
        return is_string($value) ? htmlspecialchars(trim($value), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') : '';
    };
    $title = $text('headerPrimary');
    if ($title === '') return '';
    $level = max(2, resolve_header_levels($params, '{header-primary}', 2)['base']);
    $class = $params['{classVar}'] ?? '';
    $content = $params['{content}'] ?? $params['content'] ?? '';
    $vars = [
        '{classVar}' => is_string($class) && preg_match('/\A[a-zA-Z][a-zA-Z0-9_-]{0,63}\z/', $class)
            ? $class : $prefix . 'classVar',
        '{prefix}' => $prefix,
        '{heading}' => 'h' . $level,
        '{title}' => $title,
        '{text}' => $text('p'),
        '{pause}' => $text('pause'),
        '{play}' => $text('play'),
        '{editor}' => filter_var($_ENV['DEV_MODE'] ?? false, FILTER_VALIDATE_BOOLEAN) ? ' data-inline-group' : '',
        '{content}' => is_string($content) && !preg_match('/<\s*(?:h[1-6]|header|section|article|main|nav)\b/i', $content)
            ? $content : '',
    ];

    // Only named controls reach the template. Accept the original {kebab-case} and PHP snake_case.
    $read = static fn (string $key): mixed => $params['{' . $key . '}'] ?? $params[str_replace('-', '_', $key)] ?? null;
    $limits = [
        'black-hole-mass' => [0.4, 0.1, 1.25],
        'gravitational-lensing' => [2.4, 0.5, 3],
        'doppler-strength' => [1, 0, 2],
        'disk-inner-radius' => [4.1, 2, 5],
        'disk-outer-radius' => [14.5, 6, 20],
        'disk-brightness' => [5, 0.5, 5],
        'disk-temperature' => [50, 1, 50],
        'temperature-falloff' => [5.22, 0.25, 15],
        'disk-edge-softness-inner' => [0.18, 0, 0.5],
        'disk-edge-softness-outer' => [0.5, 0, 0.5],
        'turbulence-scale' => [1.81, 0.1, 2],
        'turbulence-stretch' => [0.75, 0.1, 10],
        'turbulence-sharpness' => [7.4, 0.1, 10],
        'disk-rotation-speed' => [-8.7, -20, 20],
        'turbulence-cycle-time' => [5, 5, 30],
        'turbulence-lacunarity' => [3, 1.2, 4],
        'turbulence-persistence' => [0.8, 0.1, 0.98],
        'star-density' => [0.1, 0.004, 0.18],
        'star-size' => [1.2, 0.6, 2.5],
        'star-brightness' => [0.1, 0.05, 3],
        'star-drift' => [0.04, -1.5, 1.5],
        'nebula1-scale' => [2, 0.5, 10],
        'nebula1-density' => [0.5, -1, 1],
        'nebula1-brightness' => [0.08, 0, 1],
        'nebula2-scale' => [5.5, 0.5, 12],
        'nebula2-density' => [0.05, -1, 1],
        'nebula2-brightness' => [0.21, 0, 1],
        'bloom-strength' => [0.68, 0, 3],
        'bloom-radius' => [0.2, 0, 1],
        'bloom-threshold' => [0.4, 0, 1],
        'step-size' => [1, 0.2, 3],
        'lens-chroma' => [0.16, 0, 1],
        'hole-x' => [0.68, 0.08, 0.92],
        'hole-y' => [0.52, 0.08, 0.92],
        'mouse-influence' => [0.06, 0, 0.2],
    ];
    foreach ($limits as $key => [$default, $min, $max]) {
        $raw = $read($key);
        $vars['{' . $key . '}'] = (string) (is_numeric($raw) && is_finite((float) $raw)
            ? max($min, min($max, (float) $raw)) : $default);
    }
    foreach (['stars-enabled', 'nebula-enabled'] as $key) {
        $raw = $read($key);
        $vars['{' . $key . '}'] = in_array($raw, [false, 0, '0', 'false', 'no'], true) ? 'false' : 'true';
    }
    foreach (['star-background-color' => '#020816', 'nebula1-color' => '#113844', 'nebula2-color' => '#1b214a'] as $key => $default) {
        $raw = $read($key);
        $vars['{' . $key . '}'] = is_string($raw) && preg_match('/\A#(?:[a-f0-9]{3}|[a-f0-9]{6})\z/i', $raw)
            ? $raw : $default;
    }
    return render('App/templates/_sectionParticles02.html', $vars);
}
