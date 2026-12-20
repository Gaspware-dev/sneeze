<?php

declare(strict_types=1);

/**
 * plugin.json schema. PluginManifest::describe() is the field list a future
 * documentation page should render. parse() reads only those fields; unknown keys are listed in unknown_fields and ignored.
 */
class PluginManifest
{
    public const SEMVER_PATTERN = '/^\d+\.\d+\.\d+(-[A-Za-z0-9.]+)?$/';

    public const ID_PATTERN = '/^[a-z][a-z0-9-]{0,40}$/';

    /** @var list<string> */
    public const CAPABILITIES = ['site.read', 'site.write', 'studio', 'routes', 'compile', 'deploy', 'http', 'mail'];

    /** @var list<string> */
    public const SETTING_TYPES = ['text', 'secret', 'number', 'checkbox', 'select'];

    /**
     * @var array<string, array{type: string, required: bool, summary: string}>
     */
    public const FIELDS = [
        'id' => [
            'type' => 'string',
            'required' => true,
            'summary' => 'Stable id. Lowercase letters, digits, and hyphens. Must match the directory name.',
        ],
        'name' => [
            'type' => 'string',
            'required' => true,
            'summary' => 'Name shown in the Plugins workspace.',
        ],
        'version' => [
            'type' => 'string',
            'required' => true,
            'summary' => 'Plugin version string. Sneeze does not interpret it.',
        ],
        'description' => [
            'type' => 'string',
            'required' => true,
            'summary' => 'One paragraph shown in the Plugins workspace. May be empty.',
        ],
        'api' => [
            'type' => 'integer',
            'required' => true,
            'summary' => 'Plugin API version this plugin was written for. Sneeze loads PluginApi::MIN_VERSION through PluginApi::VERSION. Use 2 when the class implements SneezePluginLifecycle. Use 3 for the Media Manager methods, readSiteFile, removeSiteFile, audit, studioUrl, publish() with oldSlugAction, or sneeze.url. Use 4 for deployTarget(). Use 6 for page kinds, rendition(), users(), permission(), signedUrl(), mail() and the other calls added in API 6.',
        ],
        'entry' => [
            'type' => 'string',
            'required' => true,
            'summary' => 'PHP file inside the plugin directory. Loaded only when the plugin is enabled.',
        ],
        'class' => [
            'type' => 'string',
            'required' => true,
            'summary' => 'Class defined by entry. Must implement SneezePlugin.',
        ],
        'capabilities' => [
            'type' => 'list<string>',
            'required' => true,
            'summary' => 'Subset of site.read, site.write, studio, routes, compile, deploy, http, mail. PluginApi refuses methods the list does not include. http needs http_hosts or http_hosts_from_settings. mail lets the plugin send email with PluginApi::mail().',
        ],
        'premium' => [
            'type' => 'boolean',
            'required' => false,
            'summary' => 'Marks a paid plugin. The Plugins screen shows a premium badge and the plugin\'s license state (from PluginApi::licenseVerifier()). Sneeze does not sell or enforce licenses; the plugin checks its own.',
        ],
        'http_hosts' => [
            'type' => 'list<string>',
            'required' => false,
            'summary' => 'Hosts PluginApi::http() may call, such as "api.example.com" or "*.example.com". Required when capabilities include http. Requests go over https only, never to private addresses.',
        ],
        'http_hosts_from_settings' => [
            'type' => 'list<string>',
            'required' => false,
            'summary' => 'Keys of text settings whose value an admin types on the Plugins screen (a host name such as mastodon.social, or an https address) and that PluginApi::http() may call in addition to http_hosts. For services the person chooses, like a Mastodon instance. A value that is not a plain host name with a dot, or that is an IP address, is ignored; no wildcards. Satisfies the http capability on its own.',
        ],
        'requires' => [
            'type' => 'object<plugin id, minimum version>',
            'required' => false,
            'summary' => 'Plugins this one needs, as {"cms": "1.2.0"} (the version is the minimum, "*" for any). API 7. A plugin whose requirement is not installed, not enabled or too old does not boot, and the Plugins screen says which one is missing.',
        ],
        'min_sneeze' => [
            'type' => 'string',
            'required' => false,
            'summary' => 'Oldest Sneeze release this plugin runs on, as semver ("2.1.5" or "2.2.0-beta.1"). Older Sneeze refuses to install, enable or boot the plugin with "Needs Sneeze X or newer". api is the contract the plugin was written for; min_sneeze is for a fix or behaviour that only exists from a given release.',
        ],
        'author' => [
            'type' => 'string',
            'required' => false,
            'summary' => 'Who made the plugin. Shown on the Plugins screen. Informational.',
        ],
        'license' => [
            'type' => 'string',
            'required' => false,
            'summary' => 'SPDX license id such as MPL-2.0. Shown on the Plugins screen. Informational.',
        ],
        'homepage' => [
            'type' => 'string',
            'required' => false,
            'summary' => 'https address of the plugin\'s home page. Shown as a link. Anything that is not an https URL is ignored. Informational.',
        ],
        'tags' => [
            'type' => 'list<string>',
            'required' => false,
            'summary' => 'Up to 5 short labels. Informational; only the first 5 are kept.',
        ],
        'settings' => [
            'type' => 'list<{key, label, type}>',
            'required' => false,
            'summary' => 'Options the Plugins screen edits. type is text, secret, number, checkbox, or select. select requires options as strings or {value, label} pairs. Secret values are write-only in JSON.',
        ],
    ];

    /**
     * @return list<array{name: string, type: string, required: bool, summary: string}>
     */
    public static function describe(): array
    {
        $out = [];
        foreach (self::FIELDS as $name => $meta) {
            $out[] = [
                'name' => $name,
                'type' => $meta['type'],
                'required' => $meta['required'],
                'summary' => $meta['summary'],
            ];
        }
        return $out;
    }

    /**
     * Read and validate plugin.json in a plugin directory.
     *
     * @return array{
     *   id: string,
     *   name: string,
     *   version: string,
     *   description: string,
     *   api: int,
     *   entry: string,
     *   class: string,
     *   capabilities: list<string>,
     *   settings: list<array{key: string, label: string, type: string}>
     * }
     */
    public static function parse(string $directory): array
    {
        return self::validate($directory, true);
    }

    /**
     * Validate a zip's contents before they are moved into data/plugins/{id}.
     * The folder name is not required to match the id yet.
     *
     * @return array{
     *   id: string,
     *   name: string,
     *   version: string,
     *   description: string,
     *   api: int,
     *   entry: string,
     *   class: string,
     *   capabilities: list<string>,
     *   settings: list<array{key: string, label: string, type: string}>
     * }
     */
    public static function validatePackage(string $directory): array
    {
        return self::validate($directory, false);
    }

    /**
     * @return array{
     *   id: string,
     *   name: string,
     *   version: string,
     *   description: string,
     *   api: int,
     *   entry: string,
     *   class: string,
     *   capabilities: list<string>,
     *   settings: list<array{key: string, label: string, type: string}>
     * }
     */
    private static function validate(string $directory, bool $matchDirectory): array
    {
        $directory = rtrim($directory, '/');
        $path = $directory . '/plugin.json';
        if (!is_file($path)) {
            throw new PluginException('Missing plugin.json');
        }
        $raw = file_get_contents($path);
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($data)) {
            throw new PluginException('plugin.json is not a JSON object');
        }

        // Unknown top-level keys are a warning, not an error, so a field added in a later Sneeze does not break this one.
        $unknown = array_values(array_map('strval', array_diff(array_keys($data), array_keys(self::FIELDS))));
        foreach (self::FIELDS as $name => $meta) {
            if ($meta['required'] && !array_key_exists($name, $data)) {
                throw new PluginException('plugin.json is missing ' . $name);
            }
        }

        $id = $data['id'] ?? '';
        if (!is_string($id) || !preg_match(self::ID_PATTERN, $id)) {
            throw new PluginException('Plugin id must match ' . self::ID_PATTERN);
        }
        if ($matchDirectory && basename($directory) !== $id) {
            throw new PluginException('Plugin id must match its directory name');
        }

        $name = self::stringField($data, 'name', true);
        $version = self::stringField($data, 'version', true);
        $description = self::stringField($data, 'description', false);
        if (!is_int($data['api'] ?? null)) {
            throw new PluginException('plugin.json api must be an integer');
        }

        $entry = self::stringField($data, 'entry', true);
        self::assertInside($directory, $entry, 'entry');
        if (!str_ends_with(strtolower($entry), '.php')) {
            throw new PluginException('Plugin entry must be a PHP file');
        }
        if (!is_file($directory . '/' . $entry)) {
            throw new PluginException('Plugin entry does not exist');
        }

        $class = self::stringField($data, 'class', true);
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $class)) {
            throw new PluginException('Plugin class name is invalid');
        }

        if (!is_array($data['capabilities'] ?? null) || !array_is_list($data['capabilities'])) {
            throw new PluginException('capabilities must be a list');
        }
        $capabilities = [];
        foreach ($data['capabilities'] as $capability) {
            if (!is_string($capability) || !in_array($capability, self::CAPABILITIES, true)) {
                throw new PluginException('Unknown capability: ' . (is_string($capability) ? $capability : gettype($capability)));
            }
            $capabilities[$capability] = $capability;
        }

        $hosts = [];
        if (array_key_exists('http_hosts', $data)) {
            if (!is_array($data['http_hosts']) || !array_is_list($data['http_hosts'])) {
                throw new PluginException('http_hosts must be a list');
            }
            foreach ($data['http_hosts'] as $host) {
                if (!is_string($host) || !preg_match('/^(\*\.)?[a-z0-9]([a-z0-9.-]{0,251}[a-z0-9])?$/i', $host) || !str_contains(ltrim($host, '*.'), '.')) {
                    throw new PluginException('http_hosts entries must be host names such as api.example.com or *.example.com');
                }
                $hosts[strtolower($host)] = strtolower($host);
            }
        }
        $hostSettings = [];
        if (array_key_exists('http_hosts_from_settings', $data)) {
            if (!is_array($data['http_hosts_from_settings']) || !array_is_list($data['http_hosts_from_settings'])) {
                throw new PluginException('http_hosts_from_settings must be a list');
            }
            foreach ($data['http_hosts_from_settings'] as $key) {
                if (!is_string($key) || !preg_match('/^[a-z][a-z0-9_]{0,40}$/', $key)) {
                    throw new PluginException('http_hosts_from_settings entries must be setting keys');
                }
                $hostSettings[$key] = $key;
            }
        }
        if (isset($capabilities['http']) && $hosts === [] && $hostSettings === []) {
            throw new PluginException('The http capability needs a non-empty http_hosts or http_hosts_from_settings list');
        }

        if (array_key_exists('premium', $data) && !is_bool($data['premium'])) {
            throw new PluginException('plugin.json premium must be true or false');
        }
        $premium = !empty($data['premium']);

        $minSneeze = '';
        if (array_key_exists('min_sneeze', $data)) {
            if (!is_string($data['min_sneeze']) || preg_match(self::SEMVER_PATTERN, $data['min_sneeze']) !== 1) {
                throw new PluginException('plugin.json min_sneeze must be a version such as "2.1.5" or "2.2.0-beta.1"');
            }
            $minSneeze = $data['min_sneeze'];
        }
        $author = '';
        $license = '';
        foreach (['author', 'license'] as $key) {
            if (array_key_exists($key, $data)) {
                if (!is_string($data[$key])) {
                    throw new PluginException('plugin.json ' . $key . ' must be a string');
                }
                $$key = mb_substr(trim($data[$key]), 0, 100);
            }
        }
        $homepage = '';
        if (array_key_exists('homepage', $data)) {
            if (!is_string($data['homepage'])) {
                throw new PluginException('plugin.json homepage must be a string');
            }
            $homepage = PluginMarketplace::cleanHomepage($data['homepage']);
        }
        $tags = [];
        if (array_key_exists('tags', $data)) {
            if (!is_array($data['tags']) || !array_is_list($data['tags'])) {
                throw new PluginException('plugin.json tags must be a list of strings');
            }
            foreach ($data['tags'] as $tag) {
                if (!is_string($tag)) {
                    throw new PluginException('plugin.json tags must be a list of strings');
                }
                $tag = mb_substr(trim($tag), 0, 30);
                if ($tag !== '' && count($tags) < 5) {
                    $tags[] = $tag;
                }
            }
        }

        $requires = [];
        if (array_key_exists('requires', $data)) {
            if (!is_array($data['requires']) || ($data['requires'] !== [] && array_is_list($data['requires']))) {
                throw new PluginException('plugin.json requires must be an object such as {"cms": "1.0.0"}');
            }
            foreach ($data['requires'] as $reqId => $reqVersion) {
                if (!is_string($reqId) || preg_match(self::ID_PATTERN, $reqId) !== 1 || $reqId === $id
                    || !is_string($reqVersion) || preg_match('/^(\*|[0-9][0-9A-Za-z.+-]{0,29})$/', $reqVersion) !== 1) {
                    throw new PluginException('plugin.json requires needs plugin ids with a minimum version such as "1.0.0" or "*"');
                }
                $requires[$reqId] = $reqVersion;
            }
        }

        if (array_key_exists('settings', $data) && (!is_array($data['settings']) || !array_is_list($data['settings']))) {
            throw new PluginException('settings must be a list');
        }
        $settings = [];
        $seen = [];
        foreach ($data['settings'] ?? [] as $setting) {
            if (!is_array($setting)) {
                throw new PluginException('Each setting must be an object');
            }
            $key = $setting['key'] ?? '';
            $label = $setting['label'] ?? '';
            $type = $setting['type'] ?? '';
            if (!is_string($key) || !preg_match('/^[a-z][a-z0-9_]{0,40}$/', $key)) {
                throw new PluginException('Setting key is invalid');
            }
            if (!is_string($label) || trim($label) === '') {
                throw new PluginException('Setting label is required');
            }
            if (!is_string($type) || !in_array($type, self::SETTING_TYPES, true)) {
                throw new PluginException('Setting type is invalid');
            }
            if (isset($seen[$key])) {
                throw new PluginException('Duplicate setting key: ' . $key);
            }
            $seen[$key] = true;
            $row = ['key' => $key, 'label' => $label, 'type' => $type];
            if ($type === 'select') {
                $row['options'] = self::selectOptions($setting);
            }
            $settings[] = $row;
        }
        foreach ($hostSettings as $key) {
            $found = array_values(array_filter($settings, static fn (array $row): bool => $row['key'] === $key));
            if ($found === [] || $found[0]['type'] !== 'text') {
                throw new PluginException('http_hosts_from_settings names "' . $key . '", which is not a text setting of this plugin');
            }
        }

        return [
            'id' => $id,
            'name' => $name,
            'version' => $version,
            'description' => $description,
            'api' => $data['api'],
            'entry' => $entry,
            'class' => $class,
            'capabilities' => array_values($capabilities),
            'http_hosts' => array_values($hosts),
            'http_hosts_from_settings' => array_values($hostSettings),
            'premium' => $premium,
            'requires' => $requires,
            'min_sneeze' => $minSneeze,
            'author' => $author,
            'license' => $license,
            'homepage' => $homepage,
            'tags' => $tags,
            'unknown_fields' => $unknown,
            'settings' => $settings,
        ];
    }

    /**
     * @param array<string, mixed> $setting
     * @return list<array{value: string, label: string}>
     */
    private static function selectOptions(array $setting): array
    {
        $options = $setting['options'] ?? null;
        if (!is_array($options) || !array_is_list($options) || $options === []) {
            throw new PluginException('Select setting requires options');
        }
        $out = [];
        $seen = [];
        foreach ($options as $option) {
            if (is_string($option)) {
                $value = $option;
                $label = $option;
            } elseif (is_array($option)) {
                $value = $option['value'] ?? '';
                $label = $option['label'] ?? '';
            } else {
                throw new PluginException('Select option is invalid');
            }
            if (!is_string($value) || $value === '' || !is_string($label) || trim($label) === '') {
                throw new PluginException('Select option is invalid');
            }
            if (isset($seen[$value])) {
                throw new PluginException('Duplicate select option: ' . $value);
            }
            $seen[$value] = true;
            $out[] = ['value' => $value, 'label' => trim($label)];
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function stringField(array $data, string $key, bool $nonEmpty): string
    {
        $value = $data[$key] ?? null;
        if (!is_string($value) || ($nonEmpty && trim($value) === '')) {
            throw new PluginException('plugin.json field ' . $key . ' must be a string');
        }
        return $nonEmpty ? trim($value) : $value;
    }

    private static function assertInside(string $directory, string $relative, string $label): void
    {
        $relative = str_replace('\\', '/', $relative);
        if (
            $relative === ''
            || str_starts_with($relative, '/')
            || str_contains($relative, "\0")
            || preg_match('#(^|/)\.\.(/|$)#', $relative)
        ) {
            throw new PluginException($label . ' escapes the plugin directory');
        }
        $full = $directory . '/' . $relative;
        $parent = realpath(dirname($full));
        $root = realpath($directory);
        if ($root === false || $parent === false || ($parent !== $root && !str_starts_with($parent, $root . DIRECTORY_SEPARATOR))) {
            throw new PluginException($label . ' escapes the plugin directory');
        }
    }
}
