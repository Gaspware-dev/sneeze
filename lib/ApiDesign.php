<?php

declare(strict_types=1);

/** Part of the studio API: see Router, which serves these routes. */
final class ApiDesign
{
    /** Templates, block types, design tokens, header/footer, fonts, texts, navigation and site tools. */
    public static function routes(Router $r): void
    {
        $r->add('GET', '/api/templates', 'auth', static function (): void {
            Response::json(['templates' => TemplateRepository::all()]);
        });

        $r->add('POST', '/api/templates', 'csrf+admin', static function (array $p, array $user): void {
            $template = TemplateRepository::save(Api::jsonBody());
            Auth::audit((int) $user['id'], 'save_template', (string) ($template['name'] ?? $template['slug'] ?? ''), ['template_id' => (int) ($template['id'] ?? 0)]);
            Response::json(['template' => $template]);
        });

        $r->add('POST', '/api/templates/{id:int}/duplicate', 'csrf+admin', static function (array $p, array $user): void {
            $template = TemplateRepository::duplicate($p['id']);
            Auth::audit((int) $user['id'], 'save_template', (string) ($template['name'] ?? $template['slug'] ?? ''), ['duplicated_from' => $p['id']]);
            Response::json(['template' => $template]);
        });

        $r->add('GET', '/api/templates/{id:int}', 'admin', static function (array $p): void {
            Response::json(['template' => TemplateRepository::get($p['id'])]);
        });

        $r->add(['PUT', 'POST'], '/api/templates/{id:int}', 'admin+csrf', static function (array $p, array $user): void {
            $id = $p['id'];
            $body = Api::jsonBody();
            $body['id'] = $id;
            $template = TemplateRepository::save($body);
            Auth::audit((int) $user['id'], 'save_template', (string) ($template['name'] ?? $template['slug'] ?? ''), ['template_id' => $id]);
            Response::json(['template' => $template]);
        });

        $r->add('DELETE', '/api/templates/{id:int}', 'admin+csrf', static function (array $p, array $user): void {
            $id = $p['id'];
            $gone = TemplateRepository::get($id);
            TemplateRepository::delete($id);
            Auth::audit((int) $user['id'], 'delete_template', (string) ($gone['name'] ?? $gone['slug'] ?? $id));
            Response::json(['ok' => true]);
        });

        $r->add('GET', '/api/block-types', 'auth', static function (): void {
            Response::json(['block_types' => BlockTypeRepository::all()]);
        });

        $r->add('GET', '/api/block-types/{id:int}/sample', 'auth', static function (array $p): void {
            $type = BlockTypeRepository::get($p['id']);
            Response::html((new Compiler())->compileBlockSample($type));
        });

        $r->add('POST', '/api/block-types', 'csrf+admin', static function (array $p, array $user): void {
            $type = BlockTypeRepository::save(Api::jsonBody());
            Auth::audit((int) $user['id'], 'save_block_type', (string) ($type['name'] ?? $type['slug'] ?? ''), ['block_type_id' => (int) ($type['id'] ?? 0)]);
            Response::json(['block_type' => $type]);
        });

        $r->add('POST', '/api/block-types/{id:int}/duplicate', 'csrf+admin', static function (array $p, array $user): void {
            $type = BlockTypeRepository::duplicate($p['id']);
            Auth::audit((int) $user['id'], 'save_block_type', (string) ($type['name'] ?? $type['slug'] ?? ''), ['duplicated_from' => $p['id']]);
            Response::json(['block_type' => $type]);
        });

        $r->add('GET', '/api/block-types/{id:int}', 'auth', static function (array $p): void {
            Response::json(['block_type' => BlockTypeRepository::get($p['id'])]);
        });

        $r->add(['PUT', 'POST'], '/api/block-types/{id:int}', 'csrf+admin', static function (array $p, array $user): void {
            $id = $p['id'];
            $body = Api::jsonBody();
            $body['id'] = $id;
            $type = BlockTypeRepository::save($body);
            Auth::audit((int) $user['id'], 'save_block_type', (string) ($type['name'] ?? $type['slug'] ?? ''), ['block_type_id' => $id]);
            Response::json(['block_type' => $type]);
        });

        $r->add('DELETE', '/api/block-types/{id:int}', 'csrf+admin', static function (array $p, array $user): void {
            $id = $p['id'];
            $gone = BlockTypeRepository::get($id);
            BlockTypeRepository::delete($id);
            Auth::audit((int) $user['id'], 'delete_block_type', (string) ($gone['name'] ?? $gone['slug'] ?? $id));
            Response::json(['ok' => true]);
        });

        $r->add('GET', '/api/design', 'auth', static function (): void {
            Response::json([
                'tokens' => DesignRepository::tokens(),
                'stylesheets' => DesignRepository::stylesheets(),
                'scripts' => DesignRepository::scripts(),
                'chrome' => DesignRepository::chrome(),
                'toolchain' => ToolchainRepository::settings(),
            ]);
        });

        $r->add('GET', '/api/navigation', 'admin', static function (): void {
            Response::json(Api::navigationPayload());
        });

        $r->add('PUT', '/api/navigation', 'csrf+admin', static function (array $p, array $user): void {
            NavRepository::save(Api::jsonBody());
            Auth::audit((int) $user['id'], 'save_navigation');
            Response::json(Api::navigationPayload());
        });

        $r->add('GET', '/api/design/chrome', 'admin', static function (): void {
            Response::json(['chrome' => DesignRepository::chrome()]);
        });

        $r->add('PUT', '/api/design/chrome', 'csrf+admin', static function (array $p, array $user): void {
            $chrome = DesignRepository::saveChrome(Api::jsonBody());
            Auth::audit((int) $user['id'], 'save_chrome', 'header & footer');
            Response::json(['chrome' => $chrome]);
        });

        // Preset settings as editable HTML, for "Switch to custom HTML".
        $r->add('POST', '/api/design/chrome/render', 'csrf+admin', static function (): void {
            $layout = ChromeLayouts::normalize(Api::jsonBody()['layout'] ?? []);
            Response::json([
                'header_html' => ChromeLayouts::renderHeader($layout['header']),
                'footer_html' => ChromeLayouts::renderFooter($layout['footer']),
            ]);
        });

        $r->add('GET', '/api/design/fonts/usage', 'admin', static function (): void {
            Response::json(['usage' => Fonts::usageReport()]);
        });

        $r->add('POST', '/api/design/fonts/google', 'csrf+admin', static function (array $p, array $user): void {
            $b = Api::jsonBody();
            try {
                $fonts = Fonts::importGoogle((string) ($b['family'] ?? ''), is_array($b['weights'] ?? null) ? $b['weights'] : [400, 700], !empty($b['italic']), is_array($b['subsets'] ?? null) ? $b['subsets'] : ['latin'], (int) $user['id']);
            } catch (PluginException $e) {
                Response::error('Could not download the font: ' . $e->getMessage(), 502);
            }
            Auth::audit((int) $user['id'], 'import_google_font', (string) ($b['family'] ?? ''));
            Response::json(['fonts' => $fonts]);
        });

        $r->add('GET', '/api/design/fonts', 'admin', static function (): void {
            Response::json(['fonts' => Fonts::settings()]);
        });

        $r->add('PUT', '/api/design/fonts', 'admin+csrf', static function (array $p, array $user): void {
            $fonts = Fonts::save(Api::jsonBody());
            Auth::audit((int) $user['id'], 'save_fonts', (string) count($fonts['files']) . ' files');
            Response::json(['fonts' => $fonts]);
        });

        $r->add('GET', '/api/site-texts', 'admin', static function (): void {
            Response::json(['site_texts' => SiteTexts::settings()]);
        });

        $r->add('PUT', '/api/site-texts', 'admin+csrf', static function (array $p, array $user): void {
            $texts = SiteTexts::save(Api::jsonBody());
            Auth::audit((int) $user['id'], 'save_site_texts', $texts['preset']);
            Response::json(['site_texts' => $texts]);
        });

        $r->add('GET', '/api/site-details', 'admin', static function (): void {
            Response::json(['site_details' => SiteDetails::settings()]);
        });

        $r->add('PUT', '/api/site-details', 'admin+csrf', static function (array $p, array $user): void {
            $details = SiteDetails::save(Api::jsonBody());
            Auth::audit((int) $user['id'], 'save_site_details', '');
            Response::json(['site_details' => $details]);
        });

        $r->add('GET', '/api/external-links', 'admin', static function (): void {
            Response::json(ExternalLinks::payload());
        });

        $r->add('POST', '/api/external-links', 'admin+csrf', static function (): void {
            Response::json(ExternalLinks::payload(ExternalLinks::run()));
        });

        $r->add('GET', '/api/site-tools', 'admin', static function (): void {
            Response::json(SiteTools::payload());
        });

        $r->add('PUT', '/api/site-tools', 'admin+csrf', static function (array $p, array $user): void {
            $report = SiteTools::save(Api::jsonBody(), new Publisher());
            Auth::audit((int) $user['id'], 'save_site_tools', implode(', ', array_keys(array_filter($report, static fn ($r) => $r === 'written' || $r === 'removed'))));
            Response::json(SiteTools::payload($report));
        });

        $r->add('PUT', '/api/design/tokens', 'csrf+admin', static function (array $p, array $user): void {
            $body = Api::jsonBody();
            $tokens = DesignRepository::saveTokens($body['tokens'] ?? $body);
            Auth::audit((int) $user['id'], 'save_tokens', 'design tokens');
            Response::json(['tokens' => $tokens]);
        });

        $r->add('PUT', '/api/design/toolchain', 'csrf+admin', static function (array $p, array $user): void {
            $toolchain = ToolchainRepository::save(Api::jsonBody());
            Auth::audit((int) $user['id'], 'save_toolchain');
            Response::json(['toolchain' => $toolchain]);
        });

        $r->add('POST', '/api/design/stylesheets', 'csrf+admin', static function (array $p, array $user): void {
            $sheet = DesignRepository::saveStylesheet(Api::jsonBody());
            Auth::audit((int) $user['id'], 'save_stylesheet', (string) ($sheet['name'] ?? ''));
            Response::json(['stylesheet' => $sheet]);
        });

        $r->add(['PUT', 'POST'], '/api/design/stylesheets/{id:int}', 'csrf+admin', static function (array $p, array $user): void {
            $body = Api::jsonBody();
            $body['id'] = $p['id'];
            $sheet = DesignRepository::saveStylesheet($body);
            Auth::audit((int) $user['id'], 'save_stylesheet', (string) ($sheet['name'] ?? ''));
            Response::json(['stylesheet' => $sheet]);
        });

        $r->add('DELETE', '/api/design/stylesheets/{id:int}', 'csrf+admin', static function (array $p, array $user): void {
            DesignRepository::deleteStylesheet($p['id']);
            Auth::audit((int) $user['id'], 'delete_stylesheet', (string) $p['id']);
            Response::json(['ok' => true]);
        });

        $r->add('POST', '/api/design/scripts', 'csrf+admin', static function (array $p, array $user): void {
            $script = DesignRepository::saveScript(Api::jsonBody());
            Auth::audit((int) $user['id'], 'save_script', (string) ($script['name'] ?? ''));
            Response::json(['script' => $script]);
        });

        $r->add(['PUT', 'POST'], '/api/design/scripts/{id:int}', 'csrf+admin', static function (array $p, array $user): void {
            $body = Api::jsonBody();
            $body['id'] = $p['id'];
            $script = DesignRepository::saveScript($body);
            Auth::audit((int) $user['id'], 'save_script', (string) ($script['name'] ?? ''));
            Response::json(['script' => $script]);
        });

        $r->add('DELETE', '/api/design/scripts/{id:int}', 'csrf+admin', static function (array $p, array $user): void {
            DesignRepository::deleteScript($p['id']);
            Auth::audit((int) $user['id'], 'delete_script', (string) $p['id']);
            Response::json(['ok' => true]);
        });
    }
}
