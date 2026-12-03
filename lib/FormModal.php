<?php

declare(strict_types=1);

/**
 * Forms in a dialog. A Form or Contact block set to "modal" renders a trigger button and a native
 * <dialog>; a link to `sz:form` or `sz:form:<form id>` (button, hero, menu, header button) opens it.
 * Without script the link jumps to the dialog's anchor and a :target rule shows it, so the form still works.
 * The script loads only on pages that have a dialog, a form link or the floating contact button.
 */
final class FormModal
{
    public const ID_PREFIX = 'sz-form-';

    /** True for `sz:form`, `sz:form:<id>` and `sz:print` (the only sz: links there are; PrintStyles handles the last). */
    public static function isOpenUrl(string $url): bool
    {
        return preg_match('/^sz:(form(:[a-z0-9-]{1,40})?|print)$/i', preg_replace('/[\x00-\x20\x7f]+/', '', $url) ?? '') === 1;
    }

    /**
     * Turn sz:form links into anchors and add the dialog CSS and script when the page needs them.
     *
     * @param array{css: string, jsHead: string, jsFoot: string} $assets
     * @param array<string, mixed> $onePage OnePage::settings()
     * @return array{0: string, 1: array<string, string>}
     */
    public static function apply(string $html, array $assets, bool $preview, array $onePage): array
    {
        $first = null;
        if (preg_match('/<dialog class="sz-dialog" id="' . self::ID_PREFIX . '([a-z0-9-]+)"/', $html, $m) === 1
            || preg_match('/\sid="' . self::ID_PREFIX . '([a-z0-9-]+)"/', $html, $m) === 1) {
            $first = $m[1];
        }
        $links = 0;
        $html = preg_replace_callback(
            '/href="sz:form(?::([a-z0-9-]{1,40}))?"/i',
            static function (array $m) use ($first, &$links): string {
                $links++;
                $id = strtolower($m[1] ?? '') ?: ($first ?? 'contact');
                return 'href="#' . self::ID_PREFIX . $id . '" data-sz-form="' . $id . '"';
            },
            $html
        ) ?? $html;

        $dialogs = str_contains($html, 'class="sz-dialog"');
        $label = trim((string) ($onePage['contact_button'] ?? ''));
        $fab = $label !== '' && !$preview;
        if (!$dialogs && $links === 0 && !$fab) {
            return [$html, $assets];
        }
        $assets['css'] = rtrim($assets['css']) . "\n\n/* form dialog */\n" . self::css($fab);
        if (!$preview) {
            $cfg = $fab ? ['fab' => ['label' => $label, 'form' => (string) ($onePage['contact_form'] ?? '')]] : [];
            $json = json_encode($cfg ?: new stdClass(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) ?: '{}';
            $assets['jsFoot'] = rtrim($assets['jsFoot']) . "\n\n/* form dialog */\n(function(C){" . self::script() . '})(' . $json . ');';
        }
        return [$html, $assets];
    }

    /** Opening and closing markup around a form block shown as a dialog. */
    public static function wrap(string $formId, string $label): array
    {
        $id = self::ID_PREFIX . $formId;
        $l = htmlspecialchars($label, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        return [
            '<div class="sz-modal-host"><a class="btn sz-modal-open" href="#' . $id . '" data-sz-form="' . $formId . '">' . $l . '</a>'
            . '<dialog class="sz-dialog" id="' . $id . '" aria-label="' . $l . '">'
            . '<a class="sz-dialog__close" href="#" data-sz-close aria-label="Close">&times;</a>',
            '</dialog></div>',
        ];
    }

    public static function css(bool $fab): string
    {
        $css = <<<'CSS'
.sz-modal-host{text-align:center;padding:1.5rem 0}
.sz-dialog{width:min(100% - 2rem,40rem);max-height:calc(100vh - 2rem);overflow:auto;padding:1.5rem;border:0;border-radius:var(--radius-md,8px);background:var(--color-white,#fff);color:inherit;box-shadow:0 20px 60px rgba(0,0,0,.35);text-align:left}
.sz-dialog::backdrop{background:rgba(0,0,0,.55)}
.sz-dialog:target:not([open]){display:block;position:fixed;inset:0;margin:auto;height:fit-content;z-index:80}
.sz-dialog .sneeze-form,.sz-dialog .sz-contact{padding:.5rem 0 0;max-width:none;width:auto;grid-template-columns:1fr}
.sz-dialog__close{position:absolute;top:.5rem;right:.75rem;font-size:1.75rem;line-height:1;text-decoration:none;color:inherit}
html.sz-modal-open{overflow:hidden}
@media (prefers-reduced-motion:no-preference){.sz-dialog[open]{animation:sz-dlg .2s ease-out}@keyframes sz-dlg{from{opacity:0;transform:translateY(8px)}}}
CSS;
        if ($fab) {
            $css .= "\n.sz-fab{position:fixed;left:50%;bottom:1.25rem;transform:translateX(-50%);z-index:50;padding:.8rem 1.4rem;border:0;border-radius:999px;background:var(--color-brand,#d04c4c);color:#fff;font:inherit;font-weight:600;cursor:pointer;box-shadow:0 4px 16px rgba(0,0,0,.28)}\n"
                . ".sz-fab:hover{filter:brightness(.94)}.sz-fab:focus-visible{outline:3px solid currentColor;outline-offset:3px}\n"
                . "@media (max-width:760px){.sz-fab{left:auto;right:1rem;transform:none}}\n";
        }
        return $css;
    }

    private static function script(): string
    {
        return 'var d=document,root=d.documentElement,P="' . self::ID_PREFIX . '";'
            . 'function target(id){return id?d.getElementById(P+id):d.querySelector(".sz-dialog,[id^=\'"+P+"\']")}'
            . 'function open(t){if(!t)return false;if(t.tagName==="DIALOG"&&t.showModal){if(!t.open){t.showModal();root.classList.add("sz-modal-open");'
            . 'var f=t.querySelector("input:not([type=hidden]):not([tabindex]),textarea,select");if(f&&f.focus)f.focus()}}'
            . 'else{t.scrollIntoView({behavior:matchMedia("(prefers-reduced-motion: reduce)").matches?"auto":"smooth"})}return true}'
            . 'd.addEventListener("click",function(e){var a=e.target.closest&&e.target.closest("[data-sz-form]");'
            . 'if(a){if(open(target(a.getAttribute("data-sz-form"))))e.preventDefault();return}'
            . 'var c=e.target.closest&&e.target.closest("[data-sz-close]");if(c){e.preventDefault();c.closest("dialog").close();return}'
            . 'if(e.target.tagName==="DIALOG"&&e.target.classList.contains("sz-dialog")){var r=e.target.getBoundingClientRect();'
            . 'if(e.clientX<r.left||e.clientX>r.right||e.clientY<r.top||e.clientY>r.bottom)e.target.close()}});'
            . 'd.addEventListener("close",function(e){if(e.target.classList&&e.target.classList.contains("sz-dialog"))root.classList.remove("sz-modal-open")},true);'
            . 'if(C.fab){var t=target(C.fab.form)||target("");if(t){var b=d.createElement("button");b.type="button";b.className="sz-fab";b.setAttribute("data-sz-float","");'
            . 'b.textContent=C.fab.label;b.setAttribute("data-sz-form",t.id.slice(P.length));d.body.appendChild(b)}}'
            . 'if(location.hash.indexOf("#"+P)===0){var h=d.getElementById(location.hash.slice(1));if(h&&h.tagName==="DIALOG"){history.replaceState(null,"",location.pathname+location.search);open(h)}}';
    }
}
