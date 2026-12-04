<?php

declare(strict_types=1);

/** Part of the studio API: see Api::handle(), which routes to this class. */
final class ApiDesign
{
    public static function handle(string $method, string $uri, array $user): void
    {
        if ($uri === '/api/templates' && $method === 'GET') {
            Response::json(['templates' => TemplateRepository::all()]);
        }

        if ($uri === '/api/templates' && $method === 'POST') {
            Auth::verifyCsrf();
            Auth::requireAdmin();
            $template = TemplateRepository::save(Api::jsonBody());
            Auth::audit((int) $user['id'], 'save_template', (string) ($template['name'] ?? $template['slug'] ?? ''), ['template_id' => (int) ($template['id'] ?? 0)]);
            Response::json(['template' => $template]);
        }

        if (preg_match('#^/api/templates/(\d+)/duplicate$#', $uri, $m) && $method === 'POST') {
            Auth::verifyCsrf();
            Auth::requireAdmin();
            $template = TemplateRepository::duplicate((int) $m[1]);
            Auth::audit((int) $user['id'], 'save_template', (string) ($template['name'] ?? $template['slug'] ?? ''), ['duplicated_from' => (int) $m[1]]);
            Response::json(['template' => $template]);
        }

        if (preg_match('#^/api/templates/(\d+)$#', $uri, $m)) {
            Auth::requireAdmin();
            $id = (int) $m[1];
            if ($method === 'GET') {
                Response::json(['template' => TemplateRepository::get($id)]);
            }
            if ($method === 'PUT' || $method === 'POST') {
                Auth::verifyCsrf();
                $body = Api::jsonBody();
                $body['id'] = $id;
                $template = TemplateRepository::save($body);
                Auth::audit((int) $user['id'], 'save_template', (string) ($template['name'] ?? $template['slug'] ?? ''), ['template_id' => $id]);
                Response::json(['template' => $template]);
            }
            if ($method === 'DELETE') {
                Auth::verifyCsrf();
                $gone = TemplateRepository::get($id);
                TemplateRepository::delete($id);
                Auth::audit((int) $user['id'], 'delete_template', (string) ($gone['name'] ?? $gone['slug'] ?? $id));
                Response::json(['ok' => true]);
            }
        }

        if ($uri === '/api/block-types' && $method === 'GET') {
            Response::json(['block_types' => BlockTypeRepository::all()]);
        }

        if (preg_match('#^/api/block-types/(\d+)/sample$#', $uri, $m) && $method === 'GET') {
            $type = BlockTypeRepository::get((int) $m[1]);
            Response::html((new Compiler())->compileBlockSample($type));
        }

        if ($uri === '/api/block-types' && $method === 'POST') {
            Auth::verifyCsrf();
            Auth::requireAdmin();
            $type = BlockTypeRepository::save(Api::jsonBody());
            Auth::audit((int) $user['id'], 'save_block_type', (string) ($type['name'] ?? $type['slug'] ?? ''), ['block_type_id' => (int) ($type['id'] ?? 0)]);
            Response::json(['block_type' => $type]);
        }

        if (preg_match('#^/api/block-types/(\d+)/duplicate$#', $uri, $m) && $method === 'POST') {
            Auth::verifyCsrf();
            Auth::requireAdmin();
            $type = BlockTypeRepository::duplicate((int) $m[1]);
            Auth::audit((int) $user['id'], 'save_block_type', (string) ($type['name'] ?? $type['slug'] ?? ''), ['duplicated_from' => (int) $m[1]]);
            Response::json(['block_type' => $type]);
        }

        if (preg_match('#^/api/block-types/(\d+)$#', $uri, $m)) {
            $id = (int) $m[1];
            if ($method === 'GET') {
                Response::json(['block_type' => BlockTypeRepository::get($id)]);
            }
            if ($method === 'PUT' || $method === 'POST') {
                Auth::verifyCsrf();
                Auth::requireAdmin();
                $body = Api::jsonBody();
                $body['id'] = $id;
                $type = BlockTypeRepository::save($body);
                Auth::audit((int) $user['id'], 'save_block_type', (string) ($type['name'] ?? $type['slug'] ?? ''), ['block_type_id' => $id]);
                Response::json(['block_type' => $type]);
            }
            if ($method === 'DELETE') {
                Auth::verifyCsrf();
                Auth::requireAdmin();
                $gone = BlockTypeRepository::get($id);
                BlockTypeRepository::delete($id);
                Auth::audit((int) $user['id'], 'delete_block_type', (string) ($gone['name'] ?? $gone['slug'] ?? $id));
                Response::json(['ok' => true]);
            }
        }

        if ($uri === '/api/design' && $method === 'GET') {
            Response::json([
                'tokens' => DesignRepository::tokens(),
                'stylesheets' => DesignRepository::stylesheets(),
                'scripts' => DesignRepository::scripts(),
                'chrome' => DesignRepository::chrome(),
                'toolchain' => ToolchainRepository::settings(),
            ]);
        }

        if ($uri === '/api/navigation' && $method === 'GET') {
            Auth::requireAdmin();
            Response::json(Api::navigationPayload());
        }

        if ($uri === '/api/navigation' && $method === 'PUT') {
            Auth::verifyCsrf();
            Auth::requireAdmin();
            NavRepository::save(Api::jsonBody());
            Auth::audit((int) $user['id'], 'save_navigation');
            Response::json(Api::navigationPayload());
        }

        if ($uri === '/api/design/chrome' && $method === 'GET') {
            Auth::requireAdmin();
            Response::json(['chrome' => DesignRepository::chrome()]);
        }

        if ($uri === '/api/design/chrome' && $method === 'PUT') {
            Auth::verifyCsrf();
            Auth::requireAdmin();
            $chrome = DesignRepository::saveChrome(Api::jsonBody());
            Auth::audit((int) $user['id'], 'save_chrome', 'header & footer');
            Response::json(['chrome' => $chrome]);
        }

        if ($uri === '/api/design/chrome/render' && $method === 'POST') {
            // Preset settings as editable HTML, for "Switch to custom HTML".
            Auth::verifyCsrf();
            Auth::requireAdmin();
            $layout = ChromeLayouts::normalize(Api::jsonBody()['layout'] ?? []);
            Response::json([
                'header_html' => ChromeLayouts::renderHeader($layout['header']),
                'footer_html' => ChromeLayouts::renderFooter($layout['footer']),
            ]);
        }

        if ($uri === '/api/design/fonts/usage' && $method === 'GET') {
            Auth::requireAdmin();
            Response::json(['usage' => Fonts::usageReport()]);
        }

        if ($uri === '/api/design/fonts/google' && $method === 'POST') {
            Auth::verifyCsrf();
            Auth::requireAdmin();
            $b = Api::jsonBody();
            try {
                $fonts = Fonts::importGoogle((string) ($b['family'] ?? ''), is_array($b['weights'] ?? null) ? $b['weights'] : [400, 700], !empty($b['italic']), is_array($b['subsets'] ?? null) ? $b['subsets'] : ['latin'], (int) $user['id']);
            } catch (PluginException $e) {
                Response::error('Could not download the font: ' . $e->getMessage(), 502);
            }
            Auth::audit((int) $user['id'], 'import_google_font', (string) ($b['family'] ?? ''));
            Response::json(['fonts' => $fonts]);
        }

        if ($uri === '/api/design/fonts') {
            Auth::requireAdmin();
            if ($method === 'GET') {
                Response::json(['fonts' => Fonts::settings()]);
            }
            if ($method === 'PUT') {
                Auth::verifyCsrf();
                $fonts = Fonts::save(Api::jsonBody());
                Auth::audit((int) $user['id'], 'save_fonts', (string) count($fonts['files']) . ' files');
                Response::json(['fonts' => $fonts]);
            }
        }

        if ($uri === '/api/site-texts') {
            Auth::requireAdmin();
            if ($method === 'GET') {
                Response::json(['site_texts' => SiteTexts::settings()]);
            }
            if ($method === 'PUT') {
                Auth::verifyCsrf();
                $texts = SiteTexts::save(Api::jsonBody());
                Auth::audit((int) $user['id'], 'save_site_texts', $texts['preset']);
                Response::json(['site_texts' => $texts]);
            }
        }

        if ($uri === '/api/site-details') {
            Auth::requireAdmin();
            if ($method === 'GET') {
                Response::json(['site_details' => SiteDetails::settings()]);
            }
            if ($method === 'PUT') {
                Auth::verifyCsrf();
                $details = SiteDetails::save(Api::jsonBody());
                Auth::audit((int) $user['id'], 'save_site_details', '');
                Response::json(['site_details' => $details]);
            }
        }

        if ($uri === '/api/external-links') {
            Auth::requireAdmin();
            if ($method === 'GET') {
                Response::json(ExternalLinks::payload());
            }
            if ($method === 'POST') {
                Auth::verifyCsrf();
                Response::json(ExternalLinks::payload(ExternalLinks::run()));
            }
        }

        if ($uri === '/api/site-tools') {
            Auth::requireAdmin();
            if ($method === 'GET') {
                Response::json(SiteTools::payload());
            }
            if ($method === 'PUT') {
                Auth::verifyCsrf();
                $report = SiteTools::save(Api::jsonBody(), new Publisher());
                Auth::audit((int) $user['id'], 'save_site_tools', implode(', ', array_keys(array_filter($report, static fn ($r) => $r === 'written' || $r === 'removed'))));
                Response::json(SiteTools::payload($report));
            }
        }

        if ($uri === '/api/design/tokens' && $method === 'PUT') {
            Auth::verifyCsrf();
            Auth::requireAdmin();
            $body = Api::jsonBody();
            $tokens = DesignRepository::saveTokens($body['tokens'] ?? $body);
            Auth::audit((int) $user['id'], 'save_tokens', 'design tokens');
            Response::json(['tokens' => $tokens]);
        }

        if ($uri === '/api/design/toolchain' && $method === 'PUT') {
            Auth::verifyCsrf();
            Auth::requireAdmin();
            $toolchain = ToolchainRepository::save(Api::jsonBody());
            Auth::audit((int) $user['id'], 'save_toolchain');
            Response::json(['toolchain' => $toolchain]);
        }

        if ($uri === '/api/design/stylesheets' && $method === 'POST') {
            Auth::verifyCsrf();
            Auth::requireAdmin();
            $sheet = DesignRepository::saveStylesheet(Api::jsonBody());
            Auth::audit((int) $user['id'], 'save_stylesheet', (string) ($sheet['name'] ?? ''));
            Response::json(['stylesheet' => $sheet]);
        }

        if (preg_match('#^/api/design/stylesheets/(\d+)$#', $uri, $m) && ($method === 'PUT' || $method === 'POST')) {
            Auth::verifyCsrf();
            Auth::requireAdmin();
            $body = Api::jsonBody();
            $body['id'] = (int) $m[1];
            $sheet = DesignRepository::saveStylesheet($body);
            Auth::audit((int) $user['id'], 'save_stylesheet', (string) ($sheet['name'] ?? ''));
            Response::json(['stylesheet' => $sheet]);
        }

        if (preg_match('#^/api/design/stylesheets/(\d+)$#', $uri, $m) && $method === 'DELETE') {
            Auth::verifyCsrf();
            Auth::requireAdmin();
            DesignRepository::deleteStylesheet((int) $m[1]);
            Auth::audit((int) $user['id'], 'delete_stylesheet', (string) $m[1]);
            Response::json(['ok' => true]);
        }

        if ($uri === '/api/design/scripts' && $method === 'POST') {
            Auth::verifyCsrf();
            Auth::requireAdmin();
            $script = DesignRepository::saveScript(Api::jsonBody());
            Auth::audit((int) $user['id'], 'save_script', (string) ($script['name'] ?? ''));
            Response::json(['script' => $script]);
        }

        if (preg_match('#^/api/design/scripts/(\d+)$#', $uri, $m) && ($method === 'PUT' || $method === 'POST')) {
            Auth::verifyCsrf();
            Auth::requireAdmin();
            $body = Api::jsonBody();
            $body['id'] = (int) $m[1];
            $script = DesignRepository::saveScript($body);
            Auth::audit((int) $user['id'], 'save_script', (string) ($script['name'] ?? ''));
            Response::json(['script' => $script]);
        }

        if (preg_match('#^/api/design/scripts/(\d+)$#', $uri, $m) && $method === 'DELETE') {
            Auth::verifyCsrf();
            Auth::requireAdmin();
            DesignRepository::deleteScript((int) $m[1]);
            Auth::audit((int) $user['id'], 'delete_script', (string) $m[1]);
            Response::json(['ok' => true]);
        }
    }
}
