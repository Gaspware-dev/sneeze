<?php

declare(strict_types=1);

/**
 * Builds the markup for the Form block: the field list, the destination, the
 * honeypot and the optional captcha widget. Published pages stay plain HTML;
 * only the block's small script talks to the endpoint.
 */
class FormBlock
{
    public const DEFAULT_FIELDS = "Name | text | required\nEmail | email | required\nMessage | textarea | required";
    public const TRAP_SNEEZE = 'website';
    public const TRAP_EXTERNAL = '_gotcha';
    public const TYPES = ['text', 'email', 'tel', 'url', 'number', 'textarea', 'select', 'checkbox'];

    public const CAPTCHA = [
        'turnstile' => ['class' => 'cf-turnstile', 'src' => 'https://challenges.cloudflare.com/turnstile/v0/api.js', 'field' => 'cf-turnstile-response', 'verify' => 'https://challenges.cloudflare.com/turnstile/v0/siteverify'],
        'hcaptcha' => ['class' => 'h-captcha', 'src' => 'https://js.hcaptcha.com/1/api.js', 'field' => 'h-captcha-response', 'verify' => 'https://hcaptcha.com/siteverify'],
        'recaptcha' => ['class' => 'g-recaptcha', 'src' => 'https://www.google.com/recaptcha/api.js', 'field' => 'g-recaptcha-response', 'verify' => 'https://www.google.com/recaptcha/api/siteverify'],
    ];

    /**
     * Field types plugins add through the forms.fields filter (API 7): {type: {html, label?, wrap?}}. html is the
     * markup of the control with {{id}}, {{name}}, {{label}} and {{required}} (the attribute, or nothing) filled in;
     * wrap: false drops the label and the field wrapper, so the html is the whole field. Use the type in the form's
     * field list as "Rating | stars".
     *
     * @return array<string, array{html: string, label: string, wrap: bool}>
     */
    public static function customTypes(): array
    {
        $raw = PluginHooks::filter('forms.fields', []);
        $out = [];
        foreach (is_array($raw) ? $raw : [] as $type => $def) {
            if (is_string($type) && preg_match('/^[a-z][a-z0-9_-]{1,30}$/', $type) === 1 && !in_array($type, self::TYPES, true)
                && is_array($def) && is_string($def['html'] ?? null) && trim($def['html']) !== '') {
                $out[$type] = ['html' => $def['html'], 'label' => (string) ($def['label'] ?? $type), 'wrap' => ($def['wrap'] ?? true) !== false];
            }
        }
        return $out;
    }

    /**
     * @return list<array{name: string, label: string, type: string, required: bool, options: list<string>, if: ?array{field: string, value: string}, step: int, step_title: string}>
     */
    public static function parseFields(string $spec): array
    {
        if (trim($spec) === '') {
            $spec = self::DEFAULT_FIELDS;
        }
        $fields = [];
        $seen = [];
        $step = 0;
        $stepTitle = '';
        foreach (preg_split('/\R/', $spec) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            // "--- Your details" starts a new step of a multi-step form.
            if (str_starts_with($line, '---')) {
                $step++;
                $stepTitle = mb_substr(trim(ltrim($line, '-')), 0, 80);
                continue;
            }
            $parts = array_map('trim', explode('|', $line));
            $label = $parts[0];
            if ($label === '') {
                continue;
            }
            $typeSpec = strtolower($parts[1] ?? 'text');
            $options = [];
            if (str_starts_with($typeSpec, 'select:')) {
                $options = array_values(array_filter(array_map('trim', explode('/', substr($parts[1], 7))), 'strlen'));
                $typeSpec = 'select';
            }
            $type = in_array($typeSpec, self::TYPES, true) || isset(self::customTypes()[$typeSpec]) ? $typeSpec : 'text';
            if ($type === 'select' && $options === []) {
                $type = 'text';
            }
            $name = self::fieldName($label);
            $base = $name;
            for ($n = 2; isset($seen[$name]); $n++) {
                $name = $base . '_' . $n;
            }
            $seen[$name] = true;
            $required = isset($parts[2]) && in_array(strtolower($parts[2]), ['required', 'req', '*', 'yes'], true);
            // Optional fourth part: "if: Topic = Sales" shows the field only while that field has that value.
            $showIf = null;
            if (isset($parts[3]) && preg_match('/^if\s*:\s*(.+?)\s*=\s*(.+)$/i', $parts[3], $c) === 1) {
                $showIf = ['field' => self::fieldName($c[1]), 'value' => trim($c[2])];
            }
            $fields[] = ['name' => $name, 'label' => $label, 'type' => $type, 'required' => $required, 'options' => $options, 'if' => $showIf, 'step' => $step, 'step_title' => $stepTitle];
            if (count($fields) >= 20) {
                break;
            }
        }
        return $fields;
    }

    public static function fieldName(string $label): string
    {
        $slug = strtolower((string) preg_replace('/[^a-z0-9]+/i', '_', $label));
        $slug = trim($slug, '_');
        if ($slug === '' || str_starts_with($slug, '_')) {
            $slug = 'field';
        }
        if (in_array($slug, ['form_id', 'website', 'captcha_token'], true)) {
            $slug .= '_value';
        }
        return substr($slug, 0, 40);
    }

    /**
     * Extra keys the compiler hands to the block template.
     *
     * @return array<string, string>
     */
    public static function context(array $data, bool $preview = false): array
    {
        $external = (string) ($data['destination'] ?? 'Sneeze') === 'External URL';
        $endpoint = trim((string) ($data['endpoint'] ?? ''));
        $formId = self::formId((string) ($data['form_id'] ?? ''));
        $action = '';
        if ($external) {
            $action = preg_match('#^https?://#i', $endpoint) ? $endpoint : '';
        } else {
            $action = Config::sneezeOrigin() . Config::adminUrl('api/forms/submit');
        }
        $success = trim((string) ($data['success_message'] ?? ''));
        $submit = trim((string) ($data['submit_label'] ?? ''));
        $provider = strtolower((string) ($data['captcha'] ?? 'none'));
        $siteKey = trim((string) ($data['captcha_site_key'] ?? ''));
        $fieldsHtml = self::fieldsHtml(self::parseFields((string) ($data['fields'] ?? '')), $formId);
        $trap = $external ? self::TRAP_EXTERNAL : self::TRAP_SNEEZE;
        $hidden = $external ? '' : '<input type="hidden" name="form_id" value="' . self::e($formId) . '">';

        // The Studio preview always shows the form itself so it stays editable.
        $modal = ($data['variant_show'] ?? '') === 'modal' && !$preview;
        $label = trim((string) ($data['modal_label'] ?? ''));
        [$open, $close] = $modal ? FormModal::wrap($formId, $label !== '' ? $label : 'Contact us') : ['', ''];

        return [
            'f_open' => $open,
            'f_close' => $close,
            'f_dom_id' => $modal ? '' : FormModal::ID_PREFIX . $formId,
            'f_action' => $action,
            'f_mode' => $external ? 'external' : 'sneeze',
            'f_form_id' => $formId,
            'f_success' => $success !== '' ? $success : SiteTexts::get('form_success'),
            'f_submit' => $submit !== '' ? $submit : SiteTexts::get('form_submit'),
            'f_texts' => self::textAttributes(),
            'f_noscript' => SiteTexts::get('form_noscript'),
            'f_trap_label' => SiteTexts::get('form_trap'),
            'f_fields_html' => $hidden . $fieldsHtml,
            'f_trap' => $trap,
            'f_captcha_html' => self::captchaHtml($provider, $siteKey),
            'f_misconfigured' => $action === '' ? '1' : '',
        ];
    }

    /** data-* attributes the form script reads for its status messages; the published site's words. */
    private static function textAttributes(): string
    {
        $out = '';
        foreach (['no_destination' => 'form_no_destination', 'wait' => 'form_wait', 'failed' => 'form_failed', 'network' => 'form_network', 'next' => 'form_next', 'back' => 'form_back', 'step' => 'form_step'] as $attr => $key) {
            $out .= ' data-t-' . str_replace('_', '-', $attr) . '="' . SiteTexts::e($key) . '"';
        }
        return $out;
    }

    public static function formId(string $raw): string
    {
        $id = strtolower((string) preg_replace('/[^a-z0-9]+/i', '-', trim($raw)));
        $id = trim($id, '-');
        return $id === '' ? 'contact' : substr($id, 0, 40);
    }

    /**
     * @param list<array{name: string, label: string, type: string, required: bool, options: list<string>}> $fields
     */
    public static function fieldsHtml(array $fields, string $formId): string
    {
        $out = '';
        $prefix = 'sf-' . substr(md5($formId), 0, 6) . '-';
        $conditional = false;
        $steps = count(array_unique(array_column($fields, 'step')));
        $currentStep = null;
        $stepNo = 0;
        foreach ($fields as $f) {
            if ($steps > 1 && ($f['step'] ?? 0) !== $currentStep) {
                $out .= ($currentStep !== null ? '</fieldset>' : '') . '<fieldset class="sneeze-form__step" style="border:0;margin:0;padding:0;min-width:0" data-step="' . $stepNo++ . '">'
                    . (($f['step_title'] ?? '') !== '' ? '<legend>' . self::e((string) $f['step_title']) . '</legend>' : '');
                $currentStep = $f['step'] ?? 0;
            }
            $before = strlen($out);
            $id = $prefix . $f['name'];
            $label = self::e($f['label']);
            $req = $f['required'] ? ' required' : '';
            $name = self::e($f['name']);
            $custom = self::customTypes()[$f['type']] ?? null;
            if ($custom !== null) {
                $control = strtr($custom['html'], [
                    '{{id}}' => $id, '{{name}}' => $name, '{{label}}' => $label, '{{required}}' => ltrim($req),
                ]);
                $out .= $custom['wrap']
                    ? '<div class="sneeze-form__field sneeze-form__field--' . self::e($f['type']) . '"><label for="' . $id . '">' . $label . ($f['required'] ? ' <span aria-hidden="true">*</span>' : '') . '</label>' . $control . '</div>'
                    : $control;
                self::wrapConditional($out, $before, $f, $conditional);
                continue;
            }
            if ($f['type'] === 'checkbox') {
                $out .= '<div class="sneeze-form__field sneeze-form__field--check"><label for="' . $id . '"><input type="checkbox" id="' . $id . '" name="' . $name . '" value="Yes"' . $req . '> ' . $label . '</label></div>';
                self::wrapConditional($out, $before, $f, $conditional);
                continue;
            }
            $out .= '<div class="sneeze-form__field"><label for="' . $id . '">' . $label . ($f['required'] ? ' <span aria-hidden="true">*</span>' : '') . '</label>';
            if ($f['type'] === 'textarea') {
                $out .= '<textarea id="' . $id . '" name="' . $name . '" rows="5"' . $req . '></textarea>';
            } elseif ($f['type'] === 'select') {
                $out .= '<select id="' . $id . '" name="' . $name . '"' . $req . '><option value="">Choose…</option>';
                foreach ($f['options'] as $opt) {
                    $out .= '<option>' . self::e($opt) . '</option>';
                }
                $out .= '</select>';
            } else {
                $auto = ['email' => 'email', 'tel' => 'tel'][$f['type']] ?? '';
                $out .= '<input type="' . $f['type'] . '" id="' . $id . '" name="' . $name . '"' . $req . ($auto !== '' ? ' autocomplete="' . $auto . '"' : '') . '>';
            }
            $out .= '</div>';
            self::wrapConditional($out, $before, $f, $conditional);
        }
        if ($steps > 1) {
            $out .= '</fieldset>';
        }
        if ($conditional) {
            $out .= '<script>(function(s){var f=s.closest("form");if(!f)return;function n(x){return f.elements[x]}function v(e){if(!e)return"";if(e.type==="checkbox")return e.checked?"Yes":"";return e.value}'
                . 'function u(){f.querySelectorAll("[data-if]").forEach(function(w){var show=v(n(w.dataset.if)).toLowerCase()===w.dataset.ifValue.toLowerCase();w.hidden=!show;w.querySelectorAll("input,select,textarea").forEach(function(c){c.disabled=!show})})}'
                . 'f.addEventListener("input",u);f.addEventListener("change",u);u()})(document.currentScript)</script>';
        }
        if ($steps > 1) {
            $out .= self::stepScript();
        }
        return $out;
    }

    /**
     * Turns the step fieldsets into a wizard: one step at a time, Back and Next buttons, a progress line, and
     * the real submit button only on the last step. Each step is checked before moving on. Without JavaScript
     * every step simply shows, one after another.
     */
    private static function stepScript(): string
    {
        return '<script>(function(s){function go(){var f=s.closest("form");if(!f)return;var st=[].slice.call(f.querySelectorAll(".sneeze-form__step"));if(st.length<2)return;'
            . 'var sub=f.querySelector("button[type=submit]"),i=0,d=f.dataset,p=document.createElement("p"),nav=document.createElement("div"),b=document.createElement("button"),n=document.createElement("button");'
            . 'p.className="sneeze-form__progress";p.setAttribute("aria-live","polite");nav.className="sneeze-form__nav";'
            . 'b.type=n.type="button";b.className=n.className="btn";b.textContent=d.tBack||"Back";n.textContent=d.tNext||"Next";nav.append(b,n);'
            . 'st[0].parentNode.insertBefore(p,st[0]);sub.parentNode.insertBefore(nav,sub);f.classList.add("is-stepped");'
            . 'function show(k){i=k;st.forEach(function(x,j){x.hidden=j!==k});b.hidden=k===0;n.hidden=k===st.length-1;sub.hidden=k!==st.length-1;'
            . 'p.textContent=(d.tStep||"Step {n} of {total}").replace("{n}",k+1).replace("{total}",st.length);var t=st[k].querySelector("legend");if(t)p.textContent+=": "+t.textContent}'
            . 'n.addEventListener("click",function(){var c=st[i].querySelectorAll("input,select,textarea");for(var j=0;j<c.length;j++){if(!c[j].reportValidity())return}show(i+1);st[i].scrollIntoView({block:"nearest"})});'
            . 'b.addEventListener("click",function(){show(i-1)});show(0)}if(document.readyState==="loading")document.addEventListener("DOMContentLoaded",go);else go()})(document.currentScript)</script>';
    }

    /**
     * Mark the field just written to $out (from offset $before) as shown only while another field has a value.
     * The field is hidden and its controls disabled until then, so it is neither required nor submitted.
     *
     * @param array<string, mixed> $f
     */
    private static function wrapConditional(string &$out, int $before, array $f, bool &$conditional): void
    {
        if (empty($f['if'])) {
            return;
        }
        $conditional = true;
        $markup = substr($out, $before);
        $attrs = ' data-if="' . self::e((string) $f['if']['field']) . '" data-if-value="' . self::e((string) $f['if']['value']) . '" hidden';
        $out = substr($out, 0, $before) . (preg_replace('/^<div\b/', '<div' . str_replace(['\\', '$'], ['\\\\', '\\$'], $attrs), $markup, 1) ?? $markup);
    }

    private static function captchaHtml(string $provider, string $siteKey): string
    {
        if (!isset(self::CAPTCHA[$provider]) || $siteKey === '') {
            return '';
        }
        $c = self::CAPTCHA[$provider];
        return '<div class="sneeze-form__captcha ' . $c['class'] . '" data-sitekey="' . self::e($siteKey) . '"></div>'
            . '<script src="' . $c['src'] . '" async defer></script>';
    }

    private static function e(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
