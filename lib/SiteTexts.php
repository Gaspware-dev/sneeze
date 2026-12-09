<?php

declare(strict_types=1);

/**
 * The words the published site says on its own: form status messages, "Back to top", "Link copied", the
 * menu button label and so on. The studio always stays English; these are only the public strings.
 *
 * Stored once in config.json as {"preset": "en", "texts": {"back_to_top": "Til toppen"}}. A built-in preset
 * (English or Norwegian Bokmål) supplies every string, and a text set here overrides the preset for that
 * one key. Values are read at publish time, so changing them needs a publish to show on the site.
 */
final class SiteTexts
{
    public const PRESETS = ['en' => 'English', 'nb' => 'Norwegian Bokmål'];

    public const MAX_LENGTH = 200;

    /**
     * key => [label for the studio form, English, Norwegian Bokmål]. Keys are stable: plugins and templates
     * may rely on them.
     */
    private const TEXTS = [
        'form_success' => ['Form: sent message', 'Thanks, your message was sent.', 'Takk, meldingen din er sendt.'],
        'form_submit' => ['Form: send button', 'Send', 'Send'],
        'form_no_destination' => ['Form: no destination', 'This form has no destination yet.', 'Dette skjemaet har ingen mottaker ennå.'],
        'form_next' => ['Form: next step button', 'Next', 'Neste'],
        'form_back' => ['Form: previous step button', 'Back', 'Tilbake'],
        'form_step' => ['Form: step progress ({n} and {total})', 'Step {n} of {total}', 'Steg {n} av {total}'],
        'form_wait' => ['Form: sent too fast', 'Please take a moment to fill in the form.', 'Ta deg tid til å fylle ut skjemaet.'],
        'form_failed' => ['Form: send failed', 'Sorry, that did not send. Please try again.', 'Beklager, meldingen ble ikke sendt. Prøv igjen.'],
        'form_network' => ['Form: network error', 'Network error. Please try again.', 'Nettverksfeil. Prøv igjen.'],
        'form_noscript' => ['Form: JavaScript needed', 'Please enable JavaScript to send this form.', 'Slå på JavaScript for å sende dette skjemaet.'],
        'form_trap' => ['Form: hidden trap field label', 'Leave this field empty', 'La dette feltet stå tomt'],
        'form_err_wait' => ['Form: server, sent too fast', 'Please take a moment to fill in the form, then send it again.', 'Ta deg tid til å fylle ut skjemaet, og send det på nytt.'],
        'form_err_rate' => ['Form: server, too many sends', 'Too many submissions. Try again in a minute.', 'For mange innsendinger. Prøv igjen om et minutt.'],
        'form_err_busy' => ['Form: server, busy', 'The form is busy. Try again in a minute.', 'Skjemaet er opptatt. Prøv igjen om et minutt.'],
        'form_err_captcha' => ['Form: server, captcha failed', 'Captcha check failed. Please try again.', 'Robotsjekken feilet. Prøv igjen.'],
        'form_err_empty' => ['Form: server, empty form', 'The form is empty.', 'Skjemaet er tomt.'],
        'form_err_send' => ['Form: server, could not send', 'Your message could not be sent.', 'Meldingen din kunne ikke sendes.'],
        'back_to_top' => ['Back to top button', 'Back to top', 'Til toppen'],
        'link_copied' => ['Link copied note', 'Link copied', 'Lenken er kopiert'],
        'copy_link_section' => ['Copy section link button', 'Copy link to this section', 'Kopier lenke til denne seksjonen'],
        'copy_link_prompt' => ['Copy link prompt', 'Copy this link', 'Kopier denne lenken'],
        'sections_nav' => ['Section dots label', 'Sections', 'Seksjoner'],
        'menu_toggle' => ['Menu button label', 'Menu', 'Meny'],
        'skip_link' => ['Skip to content link', 'Skip to content', 'Hopp til innhold'],
        'table_region' => ['Table scroll area label', 'Table', 'Tabell'],
        'code_copy' => ['Code copy button', 'Copy', 'Kopier'],
        'code_copied' => ['Code copied note', 'Copied', 'Kopiert'],
        'menu_label' => ['Main menu label', 'Main', 'Hovedmeny'],
        'language_nav' => ['Language switcher label', 'Language', 'Språk'],
        'map_open' => ['Map: open link', 'Open in OpenStreetMap', 'Åpne i OpenStreetMap'],
        'map_load' => ['Map: load button', 'Show map', 'Vis kart'],
        'map_notice' => ['Map: privacy notice', 'Showing the map loads it from OpenStreetMap, which receives your IP address.', 'Når kartet vises, lastes det fra OpenStreetMap, som da mottar IP-adressen din.'],
        'event_more' => ['Event: link label', 'More info', 'Mer info'],
        'months' => ['Month names (comma separated)', 'January,February,March,April,May,June,July,August,September,October,November,December', 'januar,februar,mars,april,mai,juni,juli,august,september,oktober,november,desember'],
        'consent_message' => ['Consent banner: message', 'We use cookies and similar technology for features that need your consent. You can accept or reject them.', 'Vi bruker informasjonskapsler og lignende teknologi til funksjoner som krever samtykke fra deg. Du kan godta eller avslå.'],
        'consent_accept' => ['Consent banner: accept button', 'Accept', 'Godta'],
        'consent_reject' => ['Consent banner: reject button', 'Reject', 'Avslå'],
        'consent_policy' => ['Consent banner: privacy link', 'Privacy policy', 'Personvernerklæring'],
        'compare_before' => ['Before/after: before tag', 'Before', 'Før'],
        'compare_after' => ['Before/after: after tag', 'After', 'Etter'],
        'compare_label' => ['Before/after: slider label', 'Compare before and after', 'Sammenlign før og etter'],
        'newsletter_email' => ['Newsletter: email field', 'Email address', 'E-postadresse'],
        'newsletter_join' => ['Newsletter: button', 'Subscribe', 'Abonner'],
        'gallery_prev' => ['Gallery: previous image', 'Previous image', 'Forrige bilde'],
        'gallery_next' => ['Gallery: next image', 'Next image', 'Neste bilde'],
        'toc_label' => ['Table of contents: heading and label', 'On this page', 'På denne siden'],
        'cd_days' => ['Countdown: days', 'days', 'dager'],
        'cd_hours' => ['Countdown: hours', 'hours', 'timer'],
        'cd_minutes' => ['Countdown: minutes', 'minutes', 'minutter'],
        'cd_seconds' => ['Countdown: seconds', 'seconds', 'sekunder'],
        'announce_label' => ['Announcement bar label', 'Announcement', 'Melding'],
        'announce_close' => ['Announcement bar: close button', 'Dismiss announcement', 'Lukk melding'],
        'theme_toggle' => ['Light/dark switch label', 'Switch between light and dark', 'Bytt mellom lys og mørk'],
        'dialog_close' => ['Dialog close button', 'Close', 'Lukk'],
    ];

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::TEXTS);
    }

    /** @return array{preset: string, texts: array<string, string>} */
    public static function stored(): array
    {
        $raw = Config::get(ConfigKeys::SITE_TEXTS, []);
        $raw = is_array($raw) ? $raw : [];
        $preset = is_string($raw['preset'] ?? null) && isset(self::PRESETS[$raw['preset']]) ? $raw['preset'] : 'en';
        $texts = [];
        foreach (is_array($raw['texts'] ?? null) ? $raw['texts'] : [] as $key => $value) {
            if (is_string($key) && isset(self::TEXTS[$key]) && is_string($value) && trim($value) !== '') {
                $texts[$key] = mb_substr(trim($value), 0, self::MAX_LENGTH);
            }
        }
        return ['preset' => $preset, 'texts' => $texts];
    }

    /** One public string: the override when set, else the preset's. An unknown key comes back as the key. */
    public static function get(string $key): string
    {
        if (!isset(self::TEXTS[$key])) {
            return $key;
        }
        $stored = self::stored();
        return $stored['texts'][$key] ?? self::preset($stored['preset'], $key);
    }

    /** @return array<string, string> every key with its final text */
    public static function all(): array
    {
        $stored = self::stored();
        $out = [];
        foreach (self::TEXTS as $key => $_) {
            $out[$key] = $stored['texts'][$key] ?? self::preset($stored['preset'], $key);
        }
        return $out;
    }

    public static function preset(string $preset, string $key): string
    {
        $row = self::TEXTS[$key] ?? null;
        if ($row === null) {
            return $key;
        }
        return $preset === 'nb' ? $row[2] : $row[1];
    }

    /** The studio form: stored choices plus every key with its label, preset texts and current text. */
    public static function settings(): array
    {
        $stored = self::stored();
        $items = [];
        foreach (self::TEXTS as $key => $row) {
            $items[] = [
                'key' => $key,
                'label' => $row[0],
                'en' => $row[1],
                'nb' => $row[2],
                'value' => $stored['texts'][$key] ?? '',
                'text' => $stored['texts'][$key] ?? self::preset($stored['preset'], $key),
            ];
        }
        return ['preset' => $stored['preset'], 'presets' => self::PRESETS, 'items' => $items];
    }

    /**
     * @param array<string, mixed> $body preset, and texts: key => string. A text equal to the preset's, or empty,
     *                                   is not stored, so changing the preset later still changes it.
     */
    public static function save(array $body): array
    {
        $preset = $body['preset'] ?? 'en';
        if (!is_string($preset) || !isset(self::PRESETS[$preset])) {
            Response::error('Unknown language preset');
        }
        $texts = [];
        foreach (is_array($body['texts'] ?? null) ? $body['texts'] : [] as $key => $value) {
            if (!is_string($key) || !isset(self::TEXTS[$key])) {
                Response::error('Unknown text: ' . (is_string($key) ? $key : ''));
            }
            $value = is_scalar($value) ? trim((string) $value) : '';
            if ($value === '' || $value === self::preset($preset, $key)) {
                continue;
            }
            if (mb_strlen($value) > self::MAX_LENGTH) {
                Response::error('Texts can be at most ' . self::MAX_LENGTH . ' characters');
            }
            $texts[$key] = $value;
        }
        Config::set(ConfigKeys::SITE_TEXTS, ['preset' => $preset, 'texts' => $texts]);
        Config::save();
        return self::settings();
    }

    /** HTML-escaped for a text node or attribute. */
    public static function e(string $key): string
    {
        return htmlspecialchars(self::get($key), ENT_QUOTES, 'UTF-8');
    }
}
