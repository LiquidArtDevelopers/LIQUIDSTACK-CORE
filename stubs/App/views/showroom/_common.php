<?php
/**
 * Artículos comunes: composiciones directas de imagen, título y texto.
 */
$commonButtonPrimary = controller('moduleButtonType01', 0);
$commonButtonSecondary = controller('moduleButtonType02', 0);
?>
<section>
<?php
echo controller('art01', 0, [
    '{a-button-secondary}' => $commonButtonSecondary,
    '{b-button-secondary}' => $commonButtonSecondary,
    '{button-primary}' => $commonButtonPrimary,
    'items' => 2,
]);

echo controller('art05', 0, ['items' => 3]);
echo controller('art05v1', 0, ['items' => 3]);
echo controller('art07', 0);

echo controller('art14', 0, [
    '{button-primary}' => $commonButtonPrimary,
]);

echo controller('art15', 0);

// art16 con CTA inyectado y variante con contenido por defecto.
echo controller('art16', 0, [
    '{button-primary}' => $commonButtonPrimary,
]);
echo controller('art16', 0);

echo controller('art20', 0, [
    '{button-primary}' => $commonButtonSecondary,
]);

echo controller('art23', 0);

echo controller('art25', 0, [
    '{button-primary}' => $commonButtonPrimary,
]);

echo controller('art26', 0, [
    '{button-primary}' => $commonButtonPrimary,
]);

echo controller('art29', 0);

// moduleWaveDivider01 · @use './resources/moduleWaveDivider01' en la vista.
// Asigna un índice distinto a cada transición. No necesita JavaScript.
echo controller('moduleWaveDivider01', 0, [
    'reverse' => false,
    'animated' => true,
]);
?>
</section>

<?php
// Horizontal navigation with optional account and language actions.
echo controller('navInline01', 80, ['items' => 5]);
// navSide01 · panel lateral con acciones opcionales en {top} y {footer}.
echo controller('navSide01', 80, ['items' => 5, 'active' => 0]);
echo controller('footerClub01', 10, [
    'items' => 2, 'nav_groups' => 2, 'nav_items' => 2, 'contact_items' => 1,
    '{contact-form}' => controller('moduleEditorialBody01', 0),
]);
?>
