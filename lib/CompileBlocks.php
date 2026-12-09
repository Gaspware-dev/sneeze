<?php

declare(strict_types=1);

/** Block rendering: slots, variants, field data, editable wrappers, one-page section extras, preview block chrome. */
final class CompileBlocks
{
    public function __construct(private CompileContext $ctx, private Interpolator $interpolator)
    {
    }

    /**
     * One-page options for the page's "Show in menu" sections (top-level blocks): alternating colors, a
     * reveal animation, share buttons and titles that follow the section. Does nothing for pages without
     * menu sections, or while every switch is off.
     *
     * @param list<array<string, mixed>> $blocks
     */
    public function planSections(array $blocks, bool $preview): void
    {
        $this->ctx->sectionExtras = [];
        $this->ctx->curPreview = $preview;
        $one = OnePage::settings();
        $index = 0;
        foreach ($blocks as $block) {
            if (($block['slot'] ?? 'content') !== 'content') {
                continue;
            }
            $data = is_array($block['data'] ?? null) ? $block['data'] : [];
            $settings = BlockOptions::cleanSettings($data['_settings'] ?? null);
            if (empty($settings['menu'])) {
                continue;
            }
            $extra = [];
            if (!empty($one['alternate']) && $index % 2 === 1) {
                $extra['alt'] = true;
            }
            if (!empty($one['reveal'])) {
                $extra['anim'] = $one['reveal'];
            }
            if (!empty($one['share_links'])) {
                $extra['share'] = true;
            }
            if (!empty($one['hash_title'])) {
                $extra['title'] = ($settings['menu_label'] ?? '') !== '' ? $settings['menu_label'] : (string) ($block['block_type']['name'] ?? '');
            }
            if ($extra !== []) {
                $this->ctx->sectionExtras[$block['id'] ?? 0] = $extra;
            }
            $index++;
        }
    }

    public function renderBlocks(array $blocks, string $slot, bool $preview, int|string $parentId = 0): string
    {
        $matched = [];
        foreach ($blocks as $block) {
            if (($block['slot'] ?? 'content') !== $slot) {
                continue;
            }
            $matched[] = $block;
        }
        if ($preview && $matched === [] && !CompileContext::$viewOnly) {
            return $this->dropzoneHtml($parentId, $slot, 0, 'Add a block');
        }

        $html = '';
        foreach ($matched as $index => $block) {
            if ($preview && !CompileContext::$viewOnly) {
                $html .= $this->dropzoneHtml($parentId, $slot, $index, '');
            }
            $html .= $this->renderBlock($block, $preview, $parentId, $slot, $index);
        }
        if ($preview && !CompileContext::$viewOnly) {
            $html .= $this->dropzoneHtml($parentId, $slot, count($matched), '');
        }
        return $html;
    }

    /**
     * Let plugins compute or change the data a block renders with (the block.data hook).
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $type
     * @return array<string, mixed>
     */
    private function filterBlockData(array $data, array $type, int|string $blockId, string $slot, bool $preview): array
    {
        $next = PluginHooks::filter(PluginHooks::BLOCK_DATA, $data, [
            'preview' => $preview,
            'page' => $this->ctx->currentPage,
            'block' => [
                'id' => $blockId,
                'slug' => (string) ($type['slug'] ?? ''),
                'slot' => $slot,
            ],
        ]);
        return is_array($next) ? $next : $data;
    }

    private function dropzoneHtml(int|string $parentId, string $slot, int $index, string $label): string
    {
        $labelAttr = $label !== '' ? htmlspecialchars($label, ENT_QUOTES, 'UTF-8') : 'Drop here';
        $cls = $label !== '' ? 'sneeze-dropzone' : 'sneeze-dropzone sneeze-dropzone--slim';
        return '<div class="' . $cls . '" data-sneeze-parent="' . htmlspecialchars((string) $parentId, ENT_QUOTES, 'UTF-8')
            . '" data-sneeze-slot="' . htmlspecialchars($slot, ENT_QUOTES, 'UTF-8')
            . '" data-sneeze-index="' . $index . '">' . $labelAttr . '</div>';
    }

    private function renderBlock(array $block, bool $preview, int|string $parentId = 0, string $slot = 'content', int $index = 0): string
    {
        $type = $block['block_type'] ?? null;
        if (!$type) {
            return '';
        }
        $blockId = $block['id'] ?? 0;
        $children = $block['children'] ?? [];
        if (($type['slug'] ?? '') === GlobalSections::TYPE_SLUG) {
            return $this->renderGlobalReference($block, $type, $preview, $parentId, $slot, $index);
        }
        $schemaSlots = $type['schema']['slots'] ?? [];
        $slots = [];
        if (is_array($schemaSlots)) {
            foreach ($schemaSlots as $name) {
                $slots[(string) $name] = $this->renderBlocks($children, (string) $name, $preview, $blockId);
            }
        }
        foreach ($children as $child) {
            $name = (string) ($child['slot'] ?? 'content');
            if (!array_key_exists($name, $slots)) {
                $slots[$name] = $this->renderBlocks($children, $name, $preview, $blockId);
            }
        }

        $data = is_array($block['data'] ?? null) ? $block['data'] : [];
        $variants = self::variantChoices($type, $data);
        foreach ($variants as $group) {
            $data['variant_' . $group['name']] = $group['value'];
        }
        $data['variant_class'] = implode(' ', array_map(
            static fn(array $g): string => 'v-' . $g['name'] . '-' . $g['value'],
            $variants
        ));
        $data = $this->prepareData($type, $data, $preview);
        $data = $this->filterBlockData($data, $type, $blockId, $slot, $preview);
        $data['_slots'] = $slots;

        $templateHtml = $this->promoteHtmlFields((string) ($type['html'] ?? ''), $type, $preview, array_keys(BlockOptions::fieldColors($data)));
        $inner = $this->interpolator->render($templateHtml, $data);
        $filteredInner = PluginHooks::filter(PluginHooks::BLOCK_HTML, $inner, [
            'preview' => $preview,
            'block' => [
                'id' => $blockId,
                'slug' => (string) ($type['slug'] ?? ''),
                'slot' => $slot,
            ],
        ]);
        if (is_string($filteredInner)) {
            $inner = $filteredInner;
        }
        $wrap = BlockOptions::wrapper($blockId, $data, $this->ctx->extrasFor($blockId));
        if ($wrap !== null) {
            $inner = $wrap['open'] . $inner . '</div>';
        }
        if (!$preview || CompileContext::$viewOnly) {
            return $inner;
        }

        $id = htmlspecialchars((string) $blockId, ENT_QUOTES, 'UTF-8');
        $slug = htmlspecialchars((string) ($type['slug'] ?? ''), ENT_QUOTES, 'UTF-8');
        $parentAttr = htmlspecialchars((string) $parentId, ENT_QUOTES, 'UTF-8');
        $slotAttr = htmlspecialchars($slot, ENT_QUOTES, 'UTF-8');
        $tools = ['variants' => $variants, 'image' => false];
        foreach ($type['schema']['fields'] ?? [] as $field) {
            if (($field['type'] ?? '') === 'image') {
                $tools['image'] = true;
                break;
            }
        }
        $toolsAttr = htmlspecialchars((string) json_encode($tools, JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8');
        $nameAttr = htmlspecialchars((string) ($type['name'] ?? $type['slug'] ?? ''), ENT_QUOTES, 'UTF-8');
        return '<div class="sneeze-block" draggable="true" data-sneeze-block="' . $id
            . '" data-sneeze-name="' . $nameAttr
            . '" data-sneeze-tools="' . $toolsAttr
            . '" data-sneeze-type="' . $slug
            . '" data-sneeze-parent="' . $parentAttr
            . '" data-sneeze-slot="' . $slotAttr
            . '" data-sneeze-index="' . $index . '">' . $inner . '</div>';
    }

    /**
     * A Global section block: the section's blocks rendered plainly in place. The preview
     * wraps them in one selectable block (so the page's own block can be moved or removed)
     * with a label; the section itself is edited by opening it from the inspector.
     *
     * @param array<string, mixed> $block
     * @param array<string, mixed> $type
     */
    private function renderGlobalReference(array $block, array $type, bool $preview, int|string $parentId, string $slot, int $index): string
    {
        $blockId = $block['id'] ?? 0;
        $section = $block['_global'] ?? null;
        $inner = '';
        foreach ($block['children'] ?? [] as $i => $child) {
            $inner .= $this->renderBlock($child, false, 0, 'content', $i);
        }
        $data = is_array($block['data'] ?? null) ? $block['data'] : [];
        $wrap = BlockOptions::wrapper($blockId, $data, $this->ctx->extrasFor($blockId));
        if ($wrap !== null) {
            $inner = $wrap['open'] . $inner . '</div>';
        }
        if (!$preview || CompileContext::$viewOnly) {
            return $inner;
        }

        $e = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
        $label = $section === null ? 'Global section not found' : 'Global section: ' . $section['name'];
        $tools = $e((string) json_encode(['variants' => [], 'image' => false, 'global' => $section['id'] ?? 0], JSON_UNESCAPED_UNICODE));
        return '<div class="sneeze-block sneeze-global" draggable="true" data-sneeze-block="' . $e((string) $blockId)
            . '" data-sneeze-name="Global section'
            . '" data-sneeze-tools="' . $tools
            . '" data-sneeze-type="' . $e((string) $type['slug'])
            . '" data-sneeze-parent="' . $e((string) $parentId)
            . '" data-sneeze-slot="' . $e($slot)
            . '" data-sneeze-index="' . $index . '">'
            . '<span class="sneeze-global__tag">' . $e($label) . '</span>' . $inner . '</div>';
    }

    /**
     * Variant groups a block type offers (schema.variants) with the value chosen for this
     * block (data._variants), falling back to the first option. A stale or unknown choice
     * also falls back, so removing an option never breaks a page.
     *
     * @return list<array{name: string, label: string, value: string, options: list<array{value: string, label: string}>}>
     */
    public static function variantChoices(array $type, array $data): array
    {
        $chosen = is_array($data['_variants'] ?? null) ? $data['_variants'] : [];
        $out = [];
        foreach ($type['schema']['variants'] ?? [] as $group) {
            $name = (string) ($group['name'] ?? '');
            if (!preg_match('/^[a-z0-9_-]+$/i', $name) || !is_array($group['options'] ?? null)) {
                continue;
            }
            $options = [];
            foreach ($group['options'] as $option) {
                $value = (string) ($option['value'] ?? '');
                if (preg_match('/^[a-z0-9_-]+$/i', $value)) {
                    $options[] = ['value' => $value, 'label' => (string) ($option['label'] ?? $value)];
                }
            }
            if ($options === []) {
                continue;
            }
            $values = array_column($options, 'value');
            $value = (string) ($chosen[$name] ?? '');
            $out[] = [
                'name' => $name,
                'label' => (string) ($group['label'] ?? $name),
                'value' => in_array($value, $values, true) ? $value : $values[0],
                'options' => $options,
            ];
        }
        return $out;
    }

    private function prepareData(array $type, array $data, bool $preview = false): array
    {
        // Site details as text: {{site.email}} typed into a field is replaced when the page is published, and a
        // block's own HTML can use {{site.email}}, {{site.phone}} and so on. The studio preview keeps the tokens
        // as typed so inline editing never saves a replaced value.
        if (!$preview) {
            $data = $this->expandSiteTokens($type, $data);
        }
        if (str_contains((string) ($type['html'] ?? ''), 'site.')) {
            $data['site'] = [
                'title' => (string) Config::get(ConfigKeys::SITE_TITLE, 'Sneeze'),
                'web_base' => Config::siteWebBase(),
                'year' => date('Y'),
            ] + SiteDetails::tokens();
        }
        if (($type['slug'] ?? '') === 'heading') {
            $level = strtolower((string) ($data['level'] ?? 'h2'));
            if (!in_array($level, ['h1', 'h2', 'h3', 'h4'], true)) {
                $level = 'h2';
            }
            $text = htmlspecialchars((string) ($data['text'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            if ($preview) {
                $text = '<span class="sneeze-editable" contenteditable="true" data-sneeze-field="text">' . $text . '</span>';
            }
            $hc = BlockOptions::fieldColors($data)['text'] ?? null;
            if ($hc !== null) {
                $text = '<span class="sz-fc" style="color:' . htmlspecialchars($hc, ENT_QUOTES, 'UTF-8') . '">' . $text . '</span>';
            }
            $data['heading_html'] = '<' . $level . '>' . $text . '</' . $level . '>';
        }
        if (in_array($type['slug'] ?? '', ['form', 'contact'], true)) {
            $data = array_merge($data, FormBlock::context($data, $preview));
        }
        $data = array_merge($data, CoreBlocks::context((string) ($type['slug'] ?? ''), $data));
        if (($type['slug'] ?? '') === 'contact' && !$preview) {
            // A Contact section with no details of its own shows the ones set once in Site details.
            $details = SiteDetails::tokens();
            foreach (['email', 'phone', 'address'] as $key) {
                if (trim((string) ($data[$key] ?? '')) === '') {
                    $data[$key] = (string) $details[$key];
                }
            }
        }
        if (($type['slug'] ?? '') === 'spacer' && empty($data['height'])) {
            $data['height'] = 48;
        }
        $plainText = $data;
        if ($preview) {
            $data = $this->wrapEditableFields($type, $data);
        }
        return $this->applyFieldColors($type, $data, $plainText, $preview);
    }

    /**
     * Replace {{site.*}} tokens in a block's text fields. Rich text and HTML fields get the value escaped.
     *
     * @param array<string, mixed> $type
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function expandSiteTokens(array $type, array $data): array
    {
        foreach ($type['schema']['fields'] ?? [] as $field) {
            $name = is_array($field) ? (string) ($field['name'] ?? '') : '';
            if ($name === '' || !is_string($data[$name] ?? null) || !str_contains($data[$name], '{{site.')) {
                continue;
            }
            $data[$name] = SiteDetails::expand($data[$name], in_array($field['type'] ?? 'text', ['richtext', 'html'], true));
        }
        return $data;
    }

    /** Wraps fields that have a color (data._design.fields) so each can be colored on its own. */
    private function applyFieldColors(array $type, array $data, array $plain, bool $preview): array
    {
        $colors = BlockOptions::fieldColors($data);
        if ($colors === []) {
            return $data;
        }
        $esc = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        foreach ($type['schema']['fields'] ?? [] as $field) {
            $name = is_array($field) ? (string) ($field['name'] ?? '') : '';
            $kind = (string) ($field['type'] ?? 'text');
            if (!isset($colors[$name]) || !in_array($kind, ['text', 'textarea', 'richtext'], true)) {
                continue;
            }
            if (($type['slug'] ?? '') === 'heading' && $name === 'text') {
                continue;
            }
            if (!self::fieldInContent((string) ($type['html'] ?? ''), $name)) {
                continue;
            }
            $style = ' class="sz-fc" style="color:' . $esc($colors[$name]) . '"';
            if ($kind === 'text') {
                $inner = $preview ? (string) $data[$name] : $esc((string) ($plain[$name] ?? ''));
                $data[$name] = '<span' . $style . '>' . $inner . '</span>';
            } else {
                $data[$name] = '<div' . $style . '>' . (string) ($data[$name] ?? '') . '</div>';
            }
        }
        return $data;
    }

    /** True when a template prints the field as content, not inside an attribute. */
    private static function fieldInContent(string $html, string $name): bool
    {
        $tag = '\{\{\{?\s*' . preg_quote($name, '/') . '\s*\}?\}\}';
        if (preg_match('/=\s*["\'][^"\'<>]*' . $tag . '/', $html)) {
            return false;
        }
        return (bool) preg_match('/' . $tag . '/', $html);
    }

    private function wrapEditableFields(array $type, array $data): array
    {
        foreach ($type['schema']['fields'] ?? [] as $field) {
            if (!is_array($field)) {
                continue;
            }
            $name = (string) ($field['name'] ?? '');
            $kind = (string) ($field['type'] ?? 'text');
            if ($name === '' || !in_array($kind, ['text', 'textarea', 'richtext'], true)) {
                continue;
            }
            if (($type['slug'] ?? '') === 'heading' && $name === 'text') {
                continue;
            }
            $raw = (string) ($data[$name] ?? '');
            if ($kind === 'richtext' || $kind === 'textarea') {
                $data[$name] = '<div class="sneeze-editable sneeze-editable--rich" contenteditable="true" data-sneeze-field="'
                    . htmlspecialchars($name, ENT_QUOTES, 'UTF-8') . '" data-sneeze-rich="1">' . $raw . '</div>';
            } else {
                $data[$name] = '<span class="sneeze-editable" contenteditable="true" data-sneeze-field="'
                    . htmlspecialchars($name, ENT_QUOTES, 'UTF-8') . '">'
                    . htmlspecialchars($raw, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</span>';
            }
        }
        return $data;
    }

    /**
     * Textarea fields store HTML, so publish and preview print them raw.
     * Preview also prints plain text fields raw so the editable wrapper is not escaped.
     * An existing triple-brace tag is left unchanged.
     */
    private function promoteHtmlFields(string $html, array $type, bool $preview, array $colored = []): string
    {
        foreach ($type['schema']['fields'] ?? [] as $field) {
            if (!is_array($field)) {
                continue;
            }
            $name = (string) ($field['name'] ?? '');
            $kind = (string) ($field['type'] ?? 'text');
            if ($name === '') {
                continue;
            }
            if (($type['slug'] ?? '') === 'heading' && $name === 'text') {
                continue;
            }
            if ($kind !== 'textarea' && !($preview && $kind === 'text') && !in_array($name, $colored, true)) {
                continue;
            }
            $pattern = '/(?<!\{)\{\{\s*' . preg_quote($name, '/') . '\s*\}\}(?!\})/';
            $html = preg_replace($pattern, '{{{' . $name . '}}}', $html) ?? $html;
        }
        return $html;
    }
}
