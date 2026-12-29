<?php

declare(strict_types=1);

namespace App\Core\Blog\EditorPreferences\Http;

use App\Core\Blog\EditorPreferences\BlogEditorPreferencesState;
use App\Core\Blog\EditorPreferences\BlogHeadingDefaultStyle;
use App\Core\Blog\StructuredContent\Presentation\BlogHeadingPresetCatalog;
use App\Core\WebAdmin\Http\WebAdminShellContext;
use App\Core\WebAdmin\Http\WebAdminShellRenderer;
use App\Core\WebAdmin\Http\WebAdminUi;
use InvalidArgumentException;

/** Server-rendered, JavaScript-independent global heading preferences form. */
final class BlogEditorPreferencesHtmlRenderer
{
    /** @var list<string> */
    private const LEVELS = ['h2', 'h3', 'h4', 'h5', 'h6'];

    private readonly WebAdminShellRenderer $shellRenderer;

    public function __construct(
        private readonly BlogHeadingPresetCatalog $presetCatalog =
            new BlogHeadingPresetCatalog(),
        ?WebAdminShellRenderer $shellRenderer = null
    ) {
        $this->shellRenderer = $shellRenderer ?? new WebAdminShellRenderer();
    }

    public function render(
        string $blogBasePath,
        #[\SensitiveParameter] string $csrf,
        BlogEditorPreferencesState $state,
        WebAdminShellContext $shell
    ): string {
        if (
            preg_match('#\A/[a-z0-9][a-z0-9/_-]*\z#', $blogBasePath) !== 1
            || $csrf === ''
            || strlen($csrf) > 4096
        ) {
            throw new InvalidArgumentException(
                'Invalid Blog editor preferences presentation.'
            );
        }

        $form = '<article class="blogEditorPreferences" '
            . 'aria-labelledby="blog-editor-preferences-title">'
            . '<header class="blogAdminPage__workspaceHeader">'
            . '<p class="blogAdminPage__eyebrow">' . WebAdminUi::text('Contenido · Blog', 'Edukiak · Bloga') . '</p>'
            . '<h1 id="blog-editor-preferences-title">' . WebAdminUi::text('Estilo editorial', 'Argitalpen-estiloa') . '</h1></header>'
            . $this->shellRenderer->blogTabs($shell)
            . '<p class="blogEditorPreferences__intro">' . WebAdminUi::text(
                'Elige el estilo de los títulos nuevos. Los artículos ya guardados conservan su diseño.',
                'Aukeratu izenburu berrien estiloa. Gordetako artikuluek beren diseinua mantenduko dute.'
            ) . '</p>'
            . '<form class="blogEditorPreferences__form" method="post" action="'
            . $this->escape(rtrim($blogBasePath, '/') . '/settings/presentation')
            . '"><input type="hidden" name="csrf" value="'
            . $this->escape($csrf) . '"><input type="hidden" '
            . 'name="lock_version" value="' . $state->lockVersion() . '">';

        foreach (self::LEVELS as $level) {
            $form .= $this->headingFieldset(
                $level,
                $state->preferences()->headingDefault($level)
            );
        }

        $form .= '<footer class="blogEditorPreferences__actions '
            . 'webadminActionGroup">'
            . '<button class="webadminAction webadminAction--primary" '
            . 'type="submit">' . WebAdminUi::text('Guardar estilo editorial', 'Argitalpen-estiloa gorde')
            . '</button></footer></form></article>';

        return $this->shellRenderer->render(
            WebAdminUi::text('Estilo editorial del Blog', 'Blogaren argitalpen-estiloa'),
            $form,
            $shell
        );
    }

    private function headingFieldset(
        string $level,
        BlogHeadingDefaultStyle $style
    ): string {
        $upper = strtoupper($level);
        $description = $this->levelDescription($level);
        $html = '<details class="blogEditorPreferences__group">'
            . '<summary class="webadminAction webadminAction--secondary">'
            . '<strong>' . $upper . '</strong> ' . $description . '</summary>'
            . '<fieldset class="blogEditorPreferences__level">'
            . '<legend class="webadmin-srOnly">' . $upper . ' ' . $description . '</legend>'
            . '<div class="blogEditorPreferences__presetGrid" '
            . 'role="radiogroup" aria-label="'
            . WebAdminUi::text('Dise&ntilde;o visual de ' . $upper, $upper . ' mailaren diseinua') . '">';

        foreach ($this->presetCatalog->presets() as $preset) {
            $id = 'blog-style-' . $level . '-preset-' . $preset->token();
            $label = WebAdminUi::text($preset->label(), match ($preset->token()) {
                BlogHeadingPresetCatalog::BASE => 'Oinarria',
                BlogHeadingPresetCatalog::MODULE_H2_TYPE01 => 'Lerroa',
                BlogHeadingPresetCatalog::MODULE_H2_TYPE02 => 'Gradientea',
                default => $preset->label(),
            });
            $html .= '<label class="blogEditorPreferences__preset" for="'
                . $this->escape($id) . '"><input id="'
                . $this->escape($id) . '" type="radio" name="'
                . $level . '_preset" value="'
                . $this->escape($preset->token()) . '"'
                . ($style->preset() === $preset->token() ? ' checked' : '')
                . '><span class="blogEditorPreferences__presetName">'
                . $this->escape($label) . '</span><span class="'
                . 'blogEditorPreferences__presetPreview '
                . $this->escape($preset->previewClass()) . '">'
                . '<span class="blogEditor__previewHeading">'
                . WebAdminUi::text('Ejemplo de t&iacute;tulo ' . $upper, $upper . ' izenburuaren adibidea')
                . '</span></span></label>';
        }
        $html .= '</div><div class="blogEditorPreferences__controls">'
            . $this->select(
                $level,
                'font_size',
                WebAdminUi::text('Tama&ntilde;o', 'Tamaina'),
                [
                    'small' => 'S',
                    'default' => 'M',
                    'large' => 'L',
                    'xlarge' => 'XL',
                ],
                $style->fontSize()
            )
            . $this->select(
                $level,
                'font_weight',
                WebAdminUi::text('Grosor', 'Lodiera'),
                [
                    'default' => WebAdminUi::text('Predeterminado', 'Lehenetsia'),
                    'regular' => WebAdminUi::text('Regular', 'Arrunta'),
                    'medium' => WebAdminUi::text('Medio', 'Ertaina'),
                    'semibold' => WebAdminUi::text('Seminegrita', 'Erdi lodia'),
                    'bold' => WebAdminUi::text('Negrita', 'Lodia'),
                ],
                $style->fontWeight()
            )
            . $this->colorChoices($level, $style->textColor())
            . $this->alignmentChoices($level, $style->textAlign())
            . '</div></fieldset></details>';

        return $html;
    }

    /** @param array<string, string> $options */
    private function select(
        string $level,
        string $field,
        string $label,
        array $options,
        string $selected
    ): string {
        $id = 'blog-style-' . $level . '-' . str_replace('_', '-', $field);
        $html = '<label class="blogEditorPreferences__control" for="'
            . $id . '"><span>' . $label . '</span><select id="' . $id
            . '" name="' . $level . '_' . $field . '">';
        foreach ($options as $value => $copy) {
            $html .= '<option value="' . $value . '"'
                . ($value === $selected ? ' selected' : '') . '>'
                . $copy . '</option>';
        }

        return $html . '</select></label>';
    }

    private function colorChoices(string $level, string $selected): string
    {
        $labels = [
            'default' => WebAdminUi::text('Tema', 'Gaiarena'),
            'color00' => WebAdminUi::text('Claro', 'Argia'),
            'color01' => WebAdminUi::text('Oscuro', 'Iluna'),
            'color02' => WebAdminUi::text('Principal', 'Nagusia'),
            'color03' => WebAdminUi::text('Secundario', 'Bigarren mailakoa'),
            'color04' => WebAdminUi::text('Color 04', '04 kolorea'),
            'color05' => WebAdminUi::text('Color 05', '05 kolorea'),
        ];
        $html = '<fieldset class="blogEditorPreferences__choiceSet">'
            . '<legend>' . WebAdminUi::text('Color', 'Kolorea') . '</legend>'
            . '<div class="blogEditorPreferences__choices">';
        foreach ($labels as $value => $label) {
            $id = 'blog-style-' . $level . '-color-' . $value;
            $html .= '<label class="blogEditorPreferences__choice '
                . 'blogEditorPreferences__choice--color" for="' . $id
                . '"><input id="' . $id . '" type="radio" name="'
                . $level . '_text_color" value="' . $value . '"'
                . ($selected === $value ? ' checked' : '') . '><span '
                . 'class="blogEditorPreferences__swatch" data-color="'
                . $value . '" aria-hidden="true"></span><span>' . $label
                . '</span></label>';
        }

        return $html . '</div></fieldset>';
    }

    private function alignmentChoices(string $level, string $selected): string
    {
        $labels = [
            'start' => [WebAdminUi::text('Izquierda', 'Ezkerrean'), '&#8676;'],
            'center' => [WebAdminUi::text('Centro', 'Erdian'), '&#8596;'],
            'end' => [WebAdminUi::text('Derecha', 'Eskuinean'), '&#8677;'],
            'justify' => [WebAdminUi::text('Justificar', 'Justifikatu'), '&#8646;'],
        ];
        $html = '<fieldset class="blogEditorPreferences__choiceSet">'
            . '<legend>' . WebAdminUi::text('Alineaci&oacute;n', 'Lerrokatzea') . '</legend>'
            . '<div class="blogEditorPreferences__choices">';
        foreach ($labels as $value => [$label, $icon]) {
            $id = 'blog-style-' . $level . '-align-' . $value;
            $html .= '<label class="blogEditorPreferences__choice" for="'
                . $id . '"><input id="' . $id . '" type="radio" name="'
                . $level . '_text_align" value="' . $value . '"'
                . ($selected === $value ? ' checked' : '')
                . '><span aria-hidden="true" title="' . $label . '">' . $icon
                . '</span><span class="webadmin-srOnly">' . $label
                . '</span></label>';
        }

        return $html . '</div></fieldset>';
    }

    private function levelDescription(string $level): string
    {
        return match ($level) {
            'h2' => WebAdminUi::text('Secciones principales', 'Atal nagusiak'),
            'h3' => WebAdminUi::text('Art&iacute;culos y temas', 'Artikuluak eta gaiak'),
            'h4' => WebAdminUi::text('Subapartados', 'Azpiatalak'),
            'h5' => WebAdminUi::text('Detalle de subapartado', 'Azpiatalaren xehetasunak'),
            default => WebAdminUi::text('Nivel de detalle final', 'Azken xehetasunak'),
        };
    }

    private function escape(string $value): string
    {
        return htmlspecialchars(
            $value,
            ENT_QUOTES | ENT_SUBSTITUTE,
            'UTF-8'
        );
    }
}
