<?php
/**
 * Partículas y fondos canvas/WebGL.
 *
 * BASE y los consumidores pueden añadir recursos propios mediante
 * App/views/showroom/_local.php sin modificar este catálogo canónico.
 */
?>
<?php
// aniBackground01 es una clase utilitaria reutilizable:
// - defaults en src/js/resources/_aniBackground01.js.
// - countDesktop/countTablet/countMobile recomendado: 8 - 500.
?>
<div class="aniBackground01"></div>

<?php
$particlesButtonPrimary = controller('moduleButtonType01', 0);
$particlesButtonSecondary = controller('moduleButtonType02', 0);
$particlesStep1Title = controller('moduleH2Type01', 6);
$particlesStep2Title = controller('moduleH2Type01', 7);
$particlesStep3Title = controller('moduleH2Type01', 8);

$particlesStep1Text = $GLOBALS['moduleH1Type02_00_p01_text']->text ?? '';
$particlesStep2Text = $GLOBALS['moduleH1Type02_00_p02_text']->text ?? '';
$particlesStep3Text = $GLOBALS['moduleTest_00_p_text']->text ?? '';

// sectionParticles01:
// - particles-count: 1400 - 32000; bg-count: 0 - 30000.
// - size: 0.6 - 3.5; depth: 6 - 44; speed: 0.2 - 2.2.
// - shape-ratio: 0.3 - 1; shape-scale: 0.25 - 1.2.
// - step-vh: 80 - 240; items recibe los steps con su HTML en content.
// Las claves PHP usan snake_case y el controlador genera los data-*.
//
// Matrix, conjunto: ratio 0.3-1, scale 0.2-1.3, offset X -0.45..0.45
// y hold 0-0.85.
// Cortina BG: cols 10-420, rows 12-320, column-density 0.2-2.5,
// column-fill 0.3-1.8, column-alpha 0.5-2.2, noise-density 0-2.5
// y row-spacing 1-6. matrix_bg_density (0.2-2.5) es el fallback.
// Los equivalentes matrix_cols/rows/density/column_*/noise_*/row_spacing
// solo actúan cuando no se proporcionan controles matrix_bg_*.
// Glifos/movimiento: font-scale 0.4-1.2 y speed 0.5-14.
// Imagen-palabra: count 60-máximo disponible, letter-gap 0-0.2,
// particle-scale 0.5-1.2, image-scale 0.18-0.8, boost 1-10,
// step 1-4 y offsets X/Y -0.4..0.4.
$particlesItems = [
    [
        'align' => 'left',
        'shape' => 'cube',
        'shape_ratio' => '0.94',
        'shape_scale' => '0.9',
        'shape_offset_x' => '0.26',
        'content' => <<<HTML
        <div class="sectionParticles01-copy">
            {$particlesStep1Title}
            <p data-lang="moduleH1Type02_00_p01_text">{$particlesStep1Text}</p>
            <div class="sectionParticles01-cta">{$particlesButtonPrimary}</div>
        </div>
        HTML,
    ],
    [
        'align' => 'right',
        'shape' => 'matrix',
        'shape_ratio' => '1',
        'shape_scale' => '1.3',
        'shape_offset_x' => '0',
        'shape_hold' => '1',
        'matrix_bg_cols' => '360',
        'matrix_bg_rows' => '160',
        'matrix_bg_density' => '2',
        'matrix_bg_column_density' => '2.2',
        'matrix_bg_column_fill' => '1.6',
        'matrix_bg_column_alpha' => '0.2',
        'matrix_bg_noise_density' => '0.35',
        'matrix_bg_row_spacing' => '1',
        'matrix_font_scale' => '0.40',
        'matrix_speed' => '5',
        'matrix_word_src' => '/assets/img/resources/sectionParticles01/matrix.png',
        'matrix_word_count' => '6000',
        'matrix_word_letter_gap' => '0',
        'matrix_word_particle_scale' => '1',
        'matrix_word_image_scale' => '0.34',
        'matrix_word_image_boost' => '8',
        'matrix_word_image_step' => '1',
        'matrix_word_image_offset_x' => '-0.17',
        'matrix_word_image_offset_y' => '0',
        'content' => <<<HTML
        <div class="sectionParticles01-copy">
            {$particlesStep2Title}
            <p data-lang="moduleH1Type02_00_p02_text">{$particlesStep2Text}</p>
            <div class="sectionParticles01-cta">{$particlesButtonSecondary}</div>
        </div>
        HTML,
    ],
    [
        'align' => 'left',
        'shape' => 'blackhole',
        'shape_ratio' => '0.92',
        'shape_scale' => '1.1',
        'shape_depth' => '1.6',
        'shape_depth_jitter' => '0.18',
        'shape_offset_x' => '0.18',
        'bh_disk_inner' => '0.34',
        'bh_disk_outer' => '0.74',
        'bh_disk_thickness' => '0.08',
        'bh_halo' => '0.26',
        'bh_rim' => '0.16',
        'bh_tilt' => '18',
        'content' => <<<HTML
        <div class="sectionParticles01-copy">
            {$particlesStep3Title}
            <p data-lang="moduleTest_00_p_text">{$particlesStep3Text}</p>
            <div class="sectionParticles01-cta">{$particlesButtonPrimary}</div>
        </div>
        HTML,
    ],
];

echo controller('sectionParticles01', 0, [
    'items' => $particlesItems,
]);

// sectionParticles02. Fondo WebGL autónomo con pausa y arrastre sobre el lienzo.
// El título, párrafo y los textos de pausa y reproducción pertenecen a la instancia.
// El slot {content} admite una acción opcional sin encabezados. Rangos y valores
// iniciales en el controlador y en docs/section-particles02.md.
echo controller('sectionParticles02', 0, [
    'hole_x' => 0.68,            // 0.08–0.92 desde la izquierda.
    'hole_y' => 0.52,            // 0.08–0.92 desde abajo.
    'mouse_influence' => 0.06,  // 0–0.2. Cero desactiva el arrastre.
    'disk_rotation_speed' => -8.7, // -20–20.
    'stars_enabled' => true,
    'nebula_enabled' => true,
    'star_background_color' => '#020816',
    'nebula1_color' => '#153f77',
    'nebula2_color' => '#0d1d3d',
]);

// moduleBubbleCloud01. 0–26 términos editables en el catálogo, con claves
// moduleBubbleCloud01_00_a_text, ... y moduleBubbleCloud01_00_hint.
// Para datos de servidor, sustituir items por 'labels' => ['Neo', 'Trinity']
// y 'hint' => $instrucciones. Texto plano, sin edición de los datos externos.
$cloud = controller('moduleBubbleCloud01', 0, [
    'items' => 8,
    'gravity' => 0.18, // Atracción hacia el centro, 0–1.
    'bounce' => 0.72,  // Restitución en los choques, 0–1.
    'links' => false,  // true añade líneas de proximidad sin fuerza magnética.
    'scroll_push' => 0.65, // Empuje del desplazamiento, 0–1. 0 lo desactiva.
    'pointer_push' => 0.6, // Empuje al pasar el ratón, 0–1. 0 lo desactiva.
]);
echo controller('sectionEditorial01', 96, ['{content}' => $cloud]);

// moduleBubbleCloud02. El enlace nace al acercar dos burbujas y se afina
// hasta romperse. Edita moduleBubbleCloud02_00_hint y _a_text … _z_text.
// Para datos de servidor, sustituye items por 'labels' => ['Red', 'Pulso']
// y 'hint' => $instrucciones. Los textos externos no se editan en línea.
$magneticCloud = controller('moduleBubbleCloud02', 0, [
    'items' => 10,        // 0–26 términos del catálogo.
    'gravity' => 0.01,    // Atracción hacia el centro, 0–1.
    'bounce' => 0.68,     // Restitución en los choques, 0–1.
    'magnetism' => 0.65,  // Fuerza de los enlaces elásticos, 0–1.
    'reach' => 200,       // Separación máxima entre bordes, 80–400 px.
    'scroll_push' => 0.65, // Empuje del desplazamiento, 0–1.
    'pointer_push' => 0.6, // Empuje al pasar el ratón, 0–1.
    // '{classVar}' => 'custom-cloud',
]);
echo controller('sectionEditorial01', 97, ['{content}' => $magneticCloud]);
