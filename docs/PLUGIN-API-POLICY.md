# Plugin API compatibility policy

Plugins in the wild call `PluginApi` methods, hooks and `plugin.json` fields. This policy is the promise to their authors. The reference is [PLUGIN-API.md](PLUGIN-API.md); frozen pages for older versions are under `docs/api/`.

## What is promised

- `PluginApi::MIN_VERSION` is the oldest `api` a plugin may declare. Every plugin from `MIN_VERSION` up to `PluginApi::VERSION` loads and keeps working. Today `MIN_VERSION` is 1.
- A public `PluginApi` method keeps its name, parameters, return shape and capability for as long as its API version is supported. New optional parameters may be added at the end.
- The `PluginApi` class stays the only entry point. Internally the calls live in per-capability facades (`PluginApiSite`, `PluginApiMedia`, `PluginApiStudio`, `PluginApiRoutes`, `PluginApiCompile`, `PluginApiDeploy`, `PluginApiHttp`, `PluginApiMail`); plugins never use those classes directly and may not rely on them.
- Methods added in API N refuse a plugin whose `plugin.json` declares an older `api` (for API 8 and later), so a plugin cannot depend on something it never declared.

## Deprecation

1. A method, hook, filter or manifest field is deprecated in API N by marking it in the reference (`Deprecated in API N, use X`) and in the changelog.
2. A deprecated item keeps working for at least two API versions after the one that deprecated it (deprecated in 8: still works in 9 and 10).
3. Using a deprecated item writes one `PluginLog` notice (Settings → Activity) per plugin and request, naming the plugin, the item and its replacement. It never changes the result.
4. Behaviour of a deprecated item is frozen: bug fixes only, no new features.

## Removal

- An item is removed only when `PluginApi::MIN_VERSION` is raised past the API version that last supported it. Raising `MIN_VERSION` is the only way to break a plugin on purpose.
- A `MIN_VERSION` raise is announced in `CHANGELOG.md` one release ahead of the release that makes it, together with the list of affected items and their replacements. Plugins that declare an API below the new minimum then show "API not supported" on the Plugins screen instead of failing at runtime.
- Security fixes are the exception: a method that cannot be made safe may be restricted or removed at once, with a changelog entry.

## Checks

- `tests/fixtures/plugin-api/v1` to `v7` are tiny plugins written for each frozen API version. `tests/suite/99b-plugins-api8.php` installs, enables and calls each under the current API; the build fails if one stops loading.
- When you add API N+1, freeze the current docs first (`docs/api/README.md`), add a fixture for the version you are freezing, and keep every earlier fixture.
