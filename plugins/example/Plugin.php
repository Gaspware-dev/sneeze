<?php

declare(strict_types=1);

/**
 * Specimen plugin. It stays disabled until an admin enables it.
 * Copy this folder to data/plugins/example or use it as the shape of a new addon.
 */
class ExamplePlugin implements SneezePlugin
{
    public function boot(PluginApi $api): void
    {
        $api->toolbarItem([
            'id' => 'example-tool',
            'label' => 'Example',
            'html' => '<button type="button" class="btn btn--header btn--sm" id="example-toolbar">Example</button>',
        ]);

        $api->writePanel([
            'id' => 'example-write',
            'label' => 'Selection',
            'html' => '<p class="muted">Selected block: <strong id="example-selected">none</strong></p>',
        ]);

        $api->sideTab([
            'id' => 'example',
            'label' => 'Example',
            'html' => '<p class="muted">Reference plugin. Open page: <strong id="example-page">…</strong></p>'
                . '<p class="plugin-actions">'
                . '<button type="button" class="btn btn--ghost btn--sm" id="example-ping">Ping</button>'
                . '<button type="button" class="btn btn--ghost btn--sm" id="example-apply">Apply title</button>'
                . '<button type="button" class="btn btn--ghost btn--sm" id="example-patch">Patch block</button>'
                . '<button type="button" class="btn btn--ghost btn--sm" id="example-undo">Undo</button>'
                . '<button type="button" class="btn btn--ghost btn--sm" id="example-stream">Stream</button>'
                . '</p>'
                . '<pre id="example-out"></pre>',
            'script' => 'assets/panel.js',
        ]);

        $api->route('GET', 'ping', function () use ($api): array {
            return [
                'ok' => true,
                'plugin' => $api->id(),
                'note' => (string) $api->option('note', ''),
            ];
        });

        $api->route('POST', 'echo', function (array $body): array {
            return ['echo' => (string) ($body['message'] ?? '')];
        });

        $api->route('GET', 'admin-ping', function (): array {
            return ['ok' => true];
        }, ['admin' => true]);

        $api->route('GET', 'slow', function (): Generator {
            yield ['step' => 1];
            yield ['step' => 2, 'done' => true];
        }, ['stream' => true]);

        $api->filter(PluginHooks::COMPILE_HTML, function (mixed $html, array $context) use ($api): mixed {
            $note = trim((string) $api->option('note', ''));
            if ($note === '' || !empty($context['preview']) || !is_string($html)) {
                return $html;
            }
            $safe = str_replace(['--', '<', '>'], '', $note);
            $comment = '<!-- example:' . $safe . ' -->';
            if (preg_match('/<\/body>/i', $html)) {
                return preg_replace('/<\/body>/i', $comment . '</body>', $html, 1) ?? $html;
            }
            return $html . $comment;
        });
    }
}
