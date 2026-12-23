<?php
/**
 * Universal form. Neutral root; its outer section owns the H2.
 * Copy: title 2-10 words; label 1-14; help 0-60; information 0-500.
 * Between 1 and 64 fields; zero or more independent informational blocks.
 * Accepts only a prepared FormsService state. No sessions, clocks, recipients,
 * admission decisions or persistence are started from this renderer.
 * Copy uses stable semantic IDs and the native inline-provider extension.
 */
function controller_moduleForm01(int $i = 0, array $params = []): string
{
    $state = $params['state'] ?? null;
    $definition = is_array($state) ? ($state['definition'] ?? null) : null;
    if (!is_array($state) || !is_array($definition) || ($definition['schema_version'] ?? null) !== 1
        || !is_array($definition['fields'] ?? null) || !is_array($definition['copy'] ?? null)) return '';
    $validId = static fn (mixed $v): bool => is_string($v) && preg_match('/\A[a-z][a-z0-9_-]{0,63}\z/', $v) === 1;
    $key = $definition['key'] ?? null;
    $locale = $state['locale'] ?? 'es';
    $owner = $state['owner'] ?? 'code';
    $revision = $definition['revision'] ?? null;
    $action = $state['action'] ?? $definition['action'] ?? null;
    if (!$validId($key) || !is_string($locale) || !is_array($definition['copy'][$locale] ?? null)
        || !in_array($owner, ['code', 'admin'], true) || !is_scalar($revision)
        || !is_string($action) || !str_starts_with($action, '/') || str_starts_with($action, '//')
        || preg_match('/[\x00-\x20\x7f\\\\<>"`]/', $action)
        || !is_string($state['csrf'] ?? null) || !is_string($state['nonce'] ?? null)
        || !is_string($state['challenge'] ?? null)) return '';
    $fields = $definition['fields'];
    if ($fields === [] || count($fields) > 64 || (isset($params['items']) && $params['items'] !== count($fields))) return '';
    $seen = [];
    foreach ($fields as $field) {
        if (!is_array($field) || !$validId($field['id'] ?? null) || isset($seen[$field['id']])
            || !in_array($field['type'] ?? null, ['text', 'email', 'tel', 'date', 'textarea', 'select', 'radio', 'checkbox', 'checkboxes', 'multiselect', 'number'], true)) return '';
        $seen[$field['id']] = true;
        $options = [];
        foreach ($field['options'] ?? [] as $option) {
            if (!is_array($option) || !$validId($option['id'] ?? null) || isset($options[$option['id']])) return '';
            $options[$option['id']] = true;
        }
    }
    $escape = static fn (mixed $v): string => htmlspecialchars(is_scalar($v) ? (string) $v : '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $id = 'moduleForm01-' . $key . '-' . sprintf('%02d', max(0, $i));
    $copy = $definition['copy'][$locale];
    $facts = is_array($state['facts'] ?? null) ? $state['facts'] : [];
    $get = static function (array $source, string $path): string {
        $value = $source;
        foreach (explode('.', $path) as $part) {
            if (!is_array($value) || !array_key_exists($part, $value)) return '';
            $value = $value[$part];
        }
        return is_scalar($value) ? (string) $value : '';
    };
    $format = static function (string $value) use ($facts): string {
        return preg_replace_callback('/\{(year|birth_year_min|birth_year_max)(?::([a-z][a-z0-9_-]{0,63}))?\}/', static function (array $m) use ($facts): string {
            if ($m[1] === 'year') return isset($facts['year']) ? (string) $facts['year'] : $m[0];
            $ranges = is_array($facts['date_ranges'] ?? null) ? $facts['date_ranges'] : [];
            $range = isset($m[2]) ? ($ranges[$m[2]] ?? []) : (count($ranges) === 1 ? reset($ranges) : []);
            $date = is_array($range) ? ($range[$m[1] === 'birth_year_min' ? 'min' : 'max'] ?? null) : null;
            return is_string($date) && preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $date) ? substr($date, 0, 4) : $m[0];
        }, $value) ?? $value;
    };
    $meta = static function (string $path) use ($escape, $get, $copy, $key, $owner, $revision, $locale): string {
        $langKey = 'moduleForm01_' . $key . '_' . str_replace('.', '_', $path);
        return ' data-lang-format="ssr" data-lang="' . $escape($langKey) . '" data-inline-provider="forms"'
            . ' data-form-key="' . $escape($key) . '" data-form-owner="' . $owner . '" data-form-revision="' . $escape($revision) . '"'
            . ' data-form-copy-key="' . $escape($path) . '" data-form-locale="' . $escape($locale) . '"'
            . ' data-form-copy-template="' . $escape($get($copy, $path)) . '"';
    };
    $text = static fn (string $path, string $tag = 'span', string $attributes = ''): string => '<' . $tag . $attributes . $meta($path) . '>' . $escape($format($get($copy, $path))) . '</' . $tag . '>';
    if (trim($get($copy, 'title')) === '' || trim($get($copy, 'submit')) === '') return '';
    $ui = is_array($state['ui'] ?? null) ? $state['ui'] : [];
    $uiText = static fn (string $name): string => $escape(is_string($ui[$name] ?? null) ? $ui[$name] : '');
    $values = is_array($state['values'] ?? null) ? $state['values'] : [];
    $errors = is_array($state['errors'] ?? null) ? $state['errors'] : [];
    $error = static fn (string $name): string => '<span id="' . $id . '-' . $escape($name) . '-error" class="moduleForm01-error" data-form-error="' . $escape($name) . '"' . (isset($errors[$name]) ? '' : ' hidden') . '>' . $escape($errors[$name] ?? '') . '</span>';
    // Radios cannot be unchecked natively. A display-only empty choice lets a
    // no-JS visitor clear a former branch after changing its controlling field.
    // It is not a definition option, a fee or an admitted canonical option ID.
    $conditionalRadios = [];
    foreach ($definition['rule_sets'] ?? [] as $set) foreach ($set['rules'] ?? [] as $rule) {
        foreach ($rule['show_fields'] ?? [] as $target) if (is_string($target)) $conditionalRadios[$target] = true;
    }
    $fieldHtml = '';
    foreach ($fields as $field) {
        $name = $field['id']; $type = $field['type']; $fieldId = $id . '-' . $name;
        $base = 'fields.' . $name;
        if (trim($get($copy, $base . '.label')) === '') return '';
        $value = $values[$name] ?? '';
        $multiple = in_array($type, ['checkboxes', 'multiselect'], true) || ($field['multiple'] ?? false) === true;
        $postedName = 'fields[' . $name . ']' . ($multiple ? '[]' : '');
        $required = ($field['required'] ?? false) === true;
        $attrs = ' aria-describedby="' . $fieldId . '-help ' . $fieldId . '-error"' . (isset($errors[$name]) ? ' aria-invalid="true"' : '')
            // A required checkbox group means at least one choice, not every
            // checkbox. The native server validates the group, as the JS does.
            . ($required && $type !== 'checkboxes' ? ' required' : '') . (($field['derived'] ?? false) === true ? ' data-form-derived="true"' : '');
        foreach (['min', 'max', 'max_length', 'autocomplete'] as $attribute) {
            if (isset($field[$attribute]) && is_scalar($field[$attribute])) $attrs .= ' ' . ($attribute === 'max_length' ? 'maxlength' : $attribute) . '="' . $escape($field[$attribute]) . '"';
        }
        $selected = static fn (string $option): bool => $multiple ? in_array($option, is_array($value) ? $value : [], true) : (is_scalar($value) && (string) $value === $option);
        $help = $text($base . '.help', 'p', ' class="moduleForm01-help" id="' . $fieldId . '-help"');
        $control = '';
        if (in_array($type, ['radio', 'checkboxes'], true) || ($type === 'checkbox' && ($field['options'] ?? []) !== [])) {
            if ($type === 'radio' && isset($conditionalRadios[$name])) {
                $clearId = $fieldId . '--clear';
                $control .= '<label class="moduleForm01-choice" data-form-option="" for="' . $clearId . '">'
                    . '<input id="' . $clearId . '" type="radio" name="' . $postedName . '" value=""' . $attrs . ($selected('') ? ' checked' : '') . '>'
                    . '<span data-form-ui="clear_selection">' . $uiText('clear_selection') . '</span></label>';
            }
            foreach ($field['options'] ?? [] as $option) {
                $optionId = $option['id']; $inputId = $fieldId . '-' . $optionId;
                $control .= '<label class="moduleForm01-choice" data-form-option="' . $escape($optionId) . '" for="' . $inputId . '">'
                    . '<input id="' . $inputId . '" type="' . ($type === 'radio' ? 'radio' : 'checkbox') . '" name="' . $postedName . '" value="' . $escape($optionId) . '"' . $attrs . (($option['disabled'] ?? false) === true ? ' disabled' : '') . ($selected($optionId) ? ' checked' : '') . '>'
                    . $text($base . '.options.' . $optionId) . '</label>';
            }
            $fieldHtml .= '<fieldset class="moduleForm01-field moduleForm01-field--choices" data-form-field="' . $name . '"><legend>' . $text($base . '.label') . '</legend>' . $help
                . '<div class="moduleForm01-choices">' . $control . '</div>' . $error($name) . '</fieldset>';
            continue;
        }
        if ($type === 'select' || $type === 'multiselect') {
            $control = '<select id="' . $fieldId . '" name="' . $postedName . '"' . $attrs . ($multiple ? ' multiple' : '') . '>';
            if (!$multiple) $control .= '<option value="" data-form-ui="choose">' . $uiText('choose') . '</option>';
            foreach ($field['options'] ?? [] as $option) {
                $optionId = $option['id'];
                $control .= '<option value="' . $escape($optionId) . '" data-form-option="' . $escape($optionId) . '"' . (($option['disabled'] ?? false) === true ? ' disabled' : '') . ($selected($optionId) ? ' selected' : '') . $meta($base . '.options.' . $optionId) . '>' . $escape($format($get($copy, $base . '.options.' . $optionId))) . '</option>';
            }
            $control .= '</select>';
        } elseif ($type === 'textarea') {
            $control = '<textarea id="' . $fieldId . '" name="' . $postedName . '" rows="5"' . $attrs . ' data-form-placeholder="' . $base . '.placeholder" placeholder="' . $escape($format($get($copy, $base . '.placeholder'))) . '">' . $escape($value) . '</textarea>';
        } elseif ($type === 'checkbox') {
            $control = '<input id="' . $fieldId . '" type="checkbox" name="' . $postedName . '" value="1"' . $attrs . (in_array($value, [true, 1, '1'], true) ? ' checked' : '') . '>';
        } else {
            $control = '<input id="' . $fieldId . '" type="' . $type . '" name="' . $postedName . '" value="' . $escape($value) . '"' . $attrs . ' data-form-placeholder="' . $base . '.placeholder" placeholder="' . $escape($format($get($copy, $base . '.placeholder'))) . '">';
        }
        $wide = in_array($type, ['textarea', 'checkbox'], true) ? ' moduleForm01-field--wide' : '';
        $fieldHtml .= '<div class="moduleForm01-field' . $wide . '" data-form-field="' . $name . '">'
            . ($type === 'checkbox' ? '<label class="moduleForm01-choice" for="' . $fieldId . '">' . $control . $text($base . '.label') . '</label>' : '<label for="' . $fieldId . '">' . $text($base . '.label') . '</label>' . $control)
            . $help . $error($name) . '</div>';
    }
    $levels = resolve_header_levels($params, '{header-primary}', 3);
    $heading = 'h' . max(2, min(6, $levels['base']));
    $blocks = '';
    foreach ($definition['blocks'] ?? [] as $block) {
        if (!is_array($block) || !$validId($block['id'] ?? null) || !in_array($block['type'] ?? null, ['text', 'notice', 'table'], true)) return '';
        $name = $block['id']; $base = 'blocks.' . $name;
        $title = $get($copy, $base . '.title');
        $body = $get($copy, $base . '.text');
        // Stable optional nodes let inline editing add/remove copy immediately
        // without rebuilding controls or losing visitor values and nonces.
        $inside = $text($base . '.title', $heading, ' data-form-optional-copy id="' . $id . '-block-' . $name . '-title"' . (trim($title)===''?' hidden':''));
        $inside .= $text($base . '.text', 'p', ' data-form-optional-copy' . (trim($body)===''?' hidden':''));
        if ($block['type'] === 'table') {
            if (trim($title) === '') return '';
            $table = $copy['blocks'][$name] ?? [];
            $columns = is_array($table['columns'] ?? null) ? $table['columns'] : [];
            $rows = is_array($table['rows'] ?? null) ? $table['rows'] : [];
            if ($columns === [] || count($columns) > 15 || count($rows) > 150) return '';
            $inside .= '<div class="moduleForm01-table-scroll" role="region" tabindex="0" aria-labelledby="' . $id . '-block-' . $name . '-title"><table><thead><tr>';
            foreach ($columns as $columnIndex => $_) $inside .= $text($base . '.columns.' . $columnIndex, 'th', ' scope="col"');
            $inside .= '</tr></thead><tbody>';
            foreach ($rows as $rowIndex => $row) {
                if (!is_array($row) || count($row) !== count($columns)) return '';
                $inside .= '<tr>';
                foreach ($row as $cellIndex => $_) $inside .= $text($base . '.rows.' . $rowIndex . '.' . $cellIndex, $cellIndex === 0 ? 'th' : 'td', $cellIndex === 0 ? ' scope="row"' : '');
                $inside .= '</tr>';
            }
            $inside .= '</tbody></table></div>';
        }
        // Form help, notices and tables are contextual, not standalone articles.
        $blocks .= '<div class="moduleForm01-block moduleForm01-block--' . $block['type'] . '" data-form-block="' . $name . '">' . $inside . '</div>';
    }
    $complete = ($state['status'] ?? '') === 'success' || ($state['complete'] ?? false) === true;
    $terminal = $complete || ($state['terminal'] ?? false) === true;
    $status = is_string($state['status'] ?? null) ? $state['status'] : 'idle';
    $message = is_string($state['message'] ?? null) ? $state['message'] : '';
    $modifier = is_string($params['modifier'] ?? null) && preg_match('/\A[a-z][a-z0-9-]{0,40}\z/', $params['modifier']) ? ' moduleForm01--' . $params['modifier'] : '';
    // Export only the service's public projection. Values, errors and CSRF never
    // enter the definition; visitor input is not exposed to the inline editor.
    $public = ['definition' => $definition, 'facts' => $facts, 'ui' => $ui, 'ui_by_locale' => $state['ui_by_locale'] ?? [], 'locale' => $locale, 'owner' => $owner, 'status' => $status, 'terminal' => $terminal, 'definition_hash' => $state['definition_hash'] ?? ''];
    $public['inline'] = [];
    foreach (['context', 'save'] as $inlineKey) {
        $inlinePath = $state['inline'][$inlineKey] ?? '';
        if (is_string($inlinePath) && ($inlinePath === '' || (str_starts_with($inlinePath, '/') && !str_starts_with($inlinePath, '//') && !preg_match('/[\x00-\x20\x7f\\\\<>"`]/', $inlinePath)))) $public['inline'][$inlineKey] = $inlinePath;
    }
    return render('App/templates/_moduleForm01.html', [
        '{id}' => $id, '{modifier}' => $modifier, '{action}' => $escape($action), '{key}' => $escape($key), '{owner}' => $owner,
        '{revision}' => $escape($revision), '{locale}' => $escape($locale), '{nonce}' => $escape($state['nonce']), '{csrf}' => $escape($state['csrf']),
        '{definition-hash}' => $escape($state['definition_hash'] ?? ''), '{configuration}' => $escape(json_encode($public, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE)),
        '{title}' => $text('title'), '{intro}' => $text('intro', 'p', ' class="moduleForm01-intro" data-form-optional-copy' . (trim($get($copy,'intro'))===''?' hidden':'')), '{fields}' => $fieldHtml, '{blocks}' => $blocks,
        '{captcha}' => $uiText('captcha'), '{challenge}' => $escape($state['challenge']), '{captcha-error}' => $error('captcha_answer'),
        '{captcha-invalid}' => isset($errors['captcha_answer']) ? ' aria-invalid="true"' : '',
        '{sending}' => $uiText('sending'), '{review}' => $uiText('review'), '{submit}' => $text('submit'), '{disabled}' => $terminal ? ' disabled' : '',
        '{status}' => $escape($status), '{message}' => $escape($message), '{status-hidden}' => $message === '' ? ' hidden' : '',
    ]);
}
