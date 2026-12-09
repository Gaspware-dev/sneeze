<?php

declare(strict_types=1);

/**
 * PluginApi facade: Studio. PluginApi keeps the public methods and delegates here; capability
 * checks go through PluginApiContext. Plugins never construct this class.
 */
final class PluginApiStudio extends PluginApiPart
{
    /** @var list<array<string, mixed>> */
    private array $workspaces = [];

    /** @var list<array<string, mixed>> */
    private array $sideTabs = [];

    /** @var list<array<string, mixed>> */
    private array $writePanels = [];

    /** @var list<array<string, mixed>> */
    private array $mediaPanels = [];

    /** @var list<array<string, mixed>> */
    private array $dashboardPanels = [];

    /** @var list<array<string, mixed>> */
    private array $settingsPanels = [];

    /** @var list<array<string, mixed>> */
    private array $toolbarItems = [];

    /** @var list<array<string, mixed>> */
    private array $pageFields = [];

    /** @var list<array<string, mixed>> */
    private array $pageKinds = [];

    /** @var list<array<string, mixed>> */
    private array $navDestinations = [];

    /** @var list<array<string, mixed>> */
    private array $fieldActions = [];

    /** @var list<array<string, mixed>> */
    private array $pageSettingsPanels = [];

    /**
     * Add a workspace to the studio navigation.
     *
     * @param array<string, mixed> $spec
     */
    public function workspace(array $spec): void
    {
        $this->requireCapability('studio');
        $item = $this->contribution($spec);
        $item['section'] = self::navSection($spec['section'] ?? 'plugins');
        $item['order'] = isset($spec['order']) ? (int) $spec['order'] : 0;
        $this->workspaces[] = $item;
    }

    /**
     * Add a tab to the studio side pane.
     *
     * @param array<string, mixed> $spec
     */
    public function sideTab(array $spec): void
    {
        $this->requireCapability('studio');
        $this->sideTabs[] = $this->contribution($spec);
    }

    /**
     * Mount a panel under the Write tab. It is not cleared when the selection changes.
     *
     * @param array<string, mixed> $spec
     */
    public function writePanel(array $spec): void
    {
        $this->requireCapability('studio');
        $this->writePanels[] = $this->contribution($spec);
    }

    /**
     * Mount a panel at the end of the Media workspace.
     *
     * @param array<string, mixed> $spec
     */
    public function mediaPanel(array $spec): void
    {
        $this->requireCapability('studio');
        $this->mediaPanels[] = $this->contribution($spec);
    }

    /**
     * Mount a panel on the studio dashboard, below the core cards, in #dashboard-plugin-slots.
     *
     * @param array{id: string, label: string, admin?: bool, html?: string, script?: string, style?: string, order?: int} $spec
     */
    public function dashboardPanel(array $spec): void
    {
        $this->requireCapability('studio');
        $panel = $this->contribution($spec);
        $panel['order'] = max(-1000, min(1000, (int) ($spec['order'] ?? 0)));
        $this->dashboardPanels[] = $panel;
    }

    /**
     * Mount a panel at the end of the Settings workspace.
     *
     * @param array<string, mixed> $spec
     */
    public function settingsPanel(array $spec): void
    {
        $this->requireCapability('studio');
        $this->settingsPanels[] = $this->contribution($spec);
    }

    /**
     * Mount controls in the top bar, before the user menu.
     *
     * @param array<string, mixed> $spec
     */
    public function toolbarItem(array $spec): void
    {
        $this->requireCapability('studio');
        $this->toolbarItems[] = $this->contribution($spec);
    }

    /**
     * @return array{workspaces: list<array<string, mixed>>, side_tabs: list<array<string, mixed>>, write_panels: list<array<string, mixed>>, media_panels: list<array<string, mixed>>, settings_panels: list<array<string, mixed>>, toolbar_items: list<array<string, mixed>>}
     */
    public function contributions(): array
    {
        return [
            'workspaces' => $this->workspaces,
            'side_tabs' => $this->sideTabs,
            'write_panels' => $this->writePanels,
            'media_panels' => $this->mediaPanels,
            'dashboard_panels' => $this->dashboardPanels,
            'settings_panels' => $this->settingsPanels,
            'toolbar_items' => $this->toolbarItems,
            'page_fields' => $this->pageFields,
            'page_kinds' => $this->pageKinds,
            'nav_destinations' => $this->navDestinations,
            'field_actions' => $this->fieldActions,
            'page_settings_panels' => $this->pageSettingsPanels,
        ];
    }

    /**
     * Declare a custom page field. The studio draws it in the page settings, state.page.meta carries its value,
     * and it is saved with the page. Read it with pageMeta(), or in templates as {{page.meta.<plugin id>.<key>}}.
     *
     * @param array{key: string, label: string, type?: string, options?: list<string|array{value: string, label?: string}>, help?: string} $spec
     */
    public function pageField(array $spec): void
    {
        $this->requireCapability('studio');
        $this->pageFields[] = PageMeta::declare($this->pluginId, $spec);
    }

    /**
     * Add a small action button next to block fields in the Write tab, for example an AI "improve" or "write alt text"
     * button. The button calls the handler the plugin script registers with sneeze.studio.onFieldAction(id, fn).
     *
     * @param array{id: string, label: string, types?: list<string>, script?: string, style?: string, admin?: bool, icon?: string} $spec
     */
    public function fieldAction(array $spec): void
    {
        $this->requireCapability('studio');
        $item = $this->contribution($spec);
        $types = [];
        foreach ((array) ($spec['types'] ?? ['text', 'textarea', 'richtext']) as $type) {
            if (is_string($type) && preg_match('/^[a-z]{2,20}$/', $type)) {
                $types[$type] = $type;
            }
        }
        $item['types'] = array_values($types);
        $item['icon'] = mb_substr((string) ($spec['icon'] ?? ''), 0, 4);
        unset($item['html']);
        $this->fieldActions[] = $item;
    }

    /**
     * Mount HTML in the page settings, below SEO & social, in #page-plugin-slots. Listen with
     * sneeze.studio.on("page") to fill it for the open page.
     *
     * @param array{id: string, label: string, admin?: bool, html?: string, script?: string, style?: string} $spec
     */
    public function pageSettingsPanel(array $spec): void
    {
        $this->requireCapability('studio');
        $this->pageSettingsPanels[] = $this->contribution($spec);
    }

    /**
     * Own a kind of page. See the method list for the spec. The kind is stored as "<plugin id>.<id>" on pages.
     *
     * @param array<string, mixed> $spec
     * @return array<string, mixed> the declared kind
     */
    public function pageKind(array $spec): array
    {
        $this->requireCapability('site.write');
        $kind = PageKinds::register($this->pluginId, $spec);
        $this->pageKinds[] = $kind;
        return $kind;
    }

    /**
     * Offer a menu destination (see the method list for the spec). Stored as "<plugin id>.<id>".
     *
     * @param array<string, mixed> $spec
     * @return array<string, mixed> the declared destination
     */
    public function navDestination(array $spec): array
    {
        $this->requireCapability('site.write');
        $dest = NavDestinations::register($this->pluginId, $spec);
        $this->navDestinations[] = $dest;
        return $dest;
    }

    /**
     * @param array<string, mixed> $spec
     * @return array<string, mixed>
     */
    public function starterTheme(array $spec): array
    {
        $this->requireApi(8, 'starterTheme');
        $this->requireCapability('studio');
        return Starter::registerTheme($this->pluginId, $spec);
    }

    /** @return list<array<string, mixed>> */
    public function pageKinds(): array
    {
        $this->requireApi(8, 'pageKinds');
        $this->requireCapability('site.read');
        return array_values(PageKinds::all());
    }

    private static function navSection(mixed $section): string
    {
        $section = is_string($section) ? $section : '';
        if (!in_array($section, ['content', 'site', 'system', 'plugins'], true)) {
            return 'plugins';
        }
        return $section;
    }

    /**
     * @param array{key: string, label: string, type?: string, options?: list<string|array{value: string, label?: string}>, help?: string} $spec
     */
    public function userField(array $spec): void
    {
        $this->requireCapability('studio');
        UserProfiles::declare($this->pluginId, $spec);
    }

    /**
     * @param array<string, mixed> $spec
     * @return array<string, mixed>
     */
    public function pageListColumn(array $spec): array
    {
        $this->requireCapability('studio');
        return PluginListColumns::register($this->pluginId, $spec);
    }

    /**
     * @param array<string, mixed> $spec
     * @return array<string, mixed>
     */
    private function contribution(array $spec): array
    {
        $id = $spec['id'] ?? '';
        $label = $spec['label'] ?? '';
        if (!is_string($id) || !preg_match(PluginManifest::ID_PATTERN, $id)) {
            throw new PluginException('Studio contribution id is invalid');
        }
        if (!is_string($label) || trim($label) === '') {
            throw new PluginException('Studio contribution label is required');
        }
        $html = (string) ($spec['html'] ?? '');
        if (strlen($html) > 200000) {
            throw new PluginException('Studio contribution HTML is too large');
        }
        return [
            'id' => $id,
            'label' => trim($label),
            'admin' => !empty($spec['admin']),
            'html' => $html,
            'script_url' => $this->assetUrl(isset($spec['script']) ? (string) $spec['script'] : ''),
            'style_url' => $this->assetUrl(isset($spec['style']) ? (string) $spec['style'] : ''),
            'plugin_id' => $this->pluginId,
            'plugin_name' => (string) ($this->manifest['name'] ?? $this->pluginId),
        ];
    }

    private function assetUrl(string $relative): ?string
    {
        if ($relative === '') {
            return null;
        }
        $relative = str_replace('\\', '/', $relative);
        if (!str_starts_with($relative, 'assets/')) {
            throw new PluginException('Studio assets must live under assets/');
        }
        $inside = substr($relative, strlen('assets/'));
        $abs = $this->api->path('assets/' . $inside);
        if (!is_file($abs)) {
            throw new PluginException('Studio asset not found: ' . $relative);
        }
        $ext = strtolower(pathinfo($abs, PATHINFO_EXTENSION));
        if (!in_array($ext, Plugins::ASSET_EXTENSIONS, true)) {
            throw new PluginException('Studio asset type is not allowed');
        }
        return 'plugin-assets/' . $this->pluginId . '/' . $inside;
    }
}
