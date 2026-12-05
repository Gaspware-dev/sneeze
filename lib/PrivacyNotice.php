<?php

declare(strict_types=1);

/**
 * Text for the Privacy notice block: a plain starting point for a privacy policy, in English or Norwegian
 * Bokmål, filled in from Site details (who is responsible and how to reach them) and from the fields the
 * site's forms collect. It states what the site itself does; the block's "Extra text" is for everything
 * only the site owner knows (analytics, cookies, embedded services). It is not legal advice.
 */
final class PrivacyNotice
{
    public const LANGUAGES = ['en', 'nb'];

    /** @var array<string, array<string, string>> */
    private const TEXT = [
        'en' => [
            'heading' => 'Privacy policy',
            'intro' => 'This page explains how %s handles personal data collected through this website.',
            'controller' => 'Who is responsible',
            'org_number' => 'Organization number',
            'email' => 'Email',
            'phone' => 'Phone',
            'address' => 'Address',
            'collect' => 'What we collect and why',
            'forms' => 'When you send a message through a form on this site, we collect what you type into it: %s. We use it only to answer your request.',
            'spam' => 'To protect the forms from abuse we also store a one-way hash of your IP address with each message, not the address itself.',
            'no_forms' => 'This site has no forms and does not ask you for personal data.',
            'basis' => 'Legal basis',
            'basis_text' => 'We process this information because it is in our legitimate interest to answer enquiries (GDPR Article 6(1)(f)), or because it is needed to answer a request about an agreement (Article 6(1)(b)).',
            'keep' => 'How long we keep it',
            'keep_text' => 'We keep messages only as long as we need them to handle your request, and then delete them.',
            'keep_for' => 'We keep messages for %s, and then delete them.',
            'share' => 'Who receives it',
            'share_text' => 'Messages are stored on this site\'s server and sent by email to the address above. We do not sell personal data. We only share it with service providers who host the site or deliver email for us.',
            'rights' => 'Your rights',
            'rights_text' => 'You can ask us for access to the personal data we hold about you, to have it corrected or deleted, to restrict how we use it, to object to its use and to receive a copy of it.',
            'rights_contact' => 'Contact us at %s to use these rights.',
            'complain' => 'You can also complain to your national data protection authority.',
        ],
        'nb' => [
            'heading' => 'Personvernerklæring',
            'intro' => 'Denne siden forklarer hvordan %s behandler personopplysninger som samles inn gjennom nettstedet.',
            'controller' => 'Behandlingsansvarlig',
            'org_number' => 'Organisasjonsnummer',
            'email' => 'E-post',
            'phone' => 'Telefon',
            'address' => 'Adresse',
            'collect' => 'Hva vi samler inn og hvorfor',
            'forms' => 'Når du sender en melding gjennom et skjema på nettstedet, samler vi inn det du skriver i det: %s. Vi bruker opplysningene bare til å svare på henvendelsen din.',
            'spam' => 'For å beskytte skjemaene mot misbruk lagrer vi også en enveis-hash av IP-adressen din sammen med hver melding, ikke selve adressen.',
            'no_forms' => 'Nettstedet har ingen skjemaer og ber ikke om personopplysninger fra deg.',
            'basis' => 'Behandlingsgrunnlag',
            'basis_text' => 'Vi behandler opplysningene fordi vi har en berettiget interesse i å svare på henvendelser (personvernforordningen artikkel 6 nr. 1 bokstav f), eller fordi det er nødvendig for å svare på en forespørsel om en avtale (artikkel 6 nr. 1 bokstav b).',
            'keep' => 'Hvor lenge vi lagrer dem',
            'keep_text' => 'Vi lagrer meldinger bare så lenge vi trenger dem for å behandle henvendelsen din, og sletter dem deretter.',
            'keep_for' => 'Vi lagrer meldinger i %s, og sletter dem deretter.',
            'share' => 'Hvem som mottar dem',
            'share_text' => 'Meldinger lagres på nettstedets server og sendes på e-post til adressen over. Vi selger ikke personopplysninger. Vi deler dem bare med leverandører som drifter nettstedet eller leverer e-post for oss.',
            'rights' => 'Dine rettigheter',
            'rights_text' => 'Du kan be om innsyn i personopplysningene vi har om deg, om at de rettes eller slettes, om begrenset behandling, du kan protestere mot behandlingen og be om å få en kopi.',
            'rights_contact' => 'Kontakt oss på %s for å bruke disse rettighetene.',
            'complain' => 'Du kan også klage til Datatilsynet (datatilsynet.no).',
        ],
    ];

    /**
     * The language to write in: the block's choice, or the language of the site texts when it is left on "auto".
     */
    public static function language(string $choice): string
    {
        if (in_array($choice, self::LANGUAGES, true)) {
            return $choice;
        }
        $preset = SiteTexts::stored()['preset'];
        return in_array($preset, self::LANGUAGES, true) ? $preset : 'en';
    }

    /** The heading when the block has none of its own. */
    public static function defaultHeading(string $lang): string
    {
        return self::TEXT[$lang]['heading'] ?? self::TEXT['en']['heading'];
    }

    /**
     * Block context: p_heading and p_html (the notice's HTML).
     *
     * @param array<string, mixed> $data
     * @return array<string, string>
     */
    public static function context(array $data): array
    {
        $lang = self::language((string) ($data['variant_language'] ?? 'auto'));
        $heading = trim((string) ($data['heading'] ?? ''));
        return [
            'p_heading' => $heading !== '' ? $heading : self::defaultHeading($lang),
            'p_html' => self::html($lang, trim((string) ($data['retention'] ?? ''))),
        ];
    }

    /**
     * Every distinct form field label on the site's pages, in the order the forms appear.
     *
     * @return list<string>
     */
    public static function formFields(): array
    {
        $labels = [];
        foreach (PageRepository::active() as $page) {
            self::collect(PageRepository::tree((int) $page['id']), $labels);
        }
        return array_keys($labels);
    }

    /**
     * @param array<int, mixed> $tree
     * @param array<string, true> $labels
     */
    private static function collect(array $tree, array &$labels): void
    {
        foreach ($tree as $node) {
            if (!is_array($node)) {
                continue;
            }
            if (in_array($node['block_type']['slug'] ?? '', ['form', 'contact'], true)) {
                $data = is_array($node['data'] ?? null) ? $node['data'] : [];
                if (($data['destination'] ?? 'Sneeze') !== 'External URL' || trim((string) ($data['endpoint'] ?? '')) !== '') {
                    foreach (FormBlock::parseFields((string) ($data['fields'] ?? '')) as $field) {
                        $labels[$field['label']] = true;
                    }
                }
            }
            if (is_array($node['children'] ?? null)) {
                self::collect($node['children'], $labels);
            }
        }
    }

    public static function html(string $lang, string $retention = ''): string
    {
        $t = self::TEXT[$lang] ?? self::TEXT['en'];
        $e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $d = SiteDetails::tokens();
        $name = (string) $d['legal_name'] !== '' ? (string) $d['legal_name'] : 'this site';
        $fields = self::formFields();

        $out = '<p>' . $e(sprintf($t['intro'], $name)) . '</p>';

        $out .= '<h3>' . $e($t['controller']) . '</h3><p><strong>' . $e($name) . '</strong>';
        foreach ([['org_number', 'org_number'], ['address', 'address'], ['email', 'email'], ['phone', 'phone']] as [$key, $label]) {
            $value = (string) $d[$key];
            if ($value === '') {
                continue;
            }
            $shown = match ($key) {
                'email' => '<a href="mailto:' . $e($value) . '">' . $e($value) . '</a>',
                'phone' => '<a href="tel:' . $e((string) $d['phone_link']) . '">' . $e($value) . '</a>',
                default => $e($value),
            };
            $out .= '<br>' . $e($t[$label]) . ': ' . $shown;
        }
        $out .= '</p>';

        $out .= '<h3>' . $e($t['collect']) . '</h3>';
        if ($fields !== []) {
            $out .= '<p>' . $e(sprintf($t['forms'], implode(', ', $fields))) . '</p><p>' . $e($t['spam']) . '</p>';
            $out .= '<h3>' . $e($t['basis']) . '</h3><p>' . $e($t['basis_text']) . '</p>';
            $out .= '<h3>' . $e($t['keep']) . '</h3><p>' . $e($retention !== '' ? sprintf($t['keep_for'], $retention) : $t['keep_text']) . '</p>';
            $out .= '<h3>' . $e($t['share']) . '</h3><p>' . $e($t['share_text']) . '</p>';
        } else {
            $out .= '<p>' . $e($t['no_forms']) . '</p>';
        }

        $out .= '<h3>' . $e($t['rights']) . '</h3><p>' . $e($t['rights_text']);
        if ((string) $d['email'] !== '') {
            $out .= ' ' . $e(sprintf($t['rights_contact'], (string) $d['email']));
        }
        $out .= ' ' . $e($t['complain']) . '</p>';
        return $out;
    }
}
