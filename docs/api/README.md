# Plugin API docs (versioned)

Published with GitHub Pages: https://gaspware-dev.github.io/sneeze/ (`/latest/` = current API, `/vN/` = a specific version).

- The current version (`PluginApi::VERSION`) is generated from the code on every deploy. It is not stored here.
- `vN/PLUGIN-API.md` for older versions is frozen. Do not edit it except to fix typos.
- v1 to v5 were reconstructed by running the generator against the code as of each API version's last commit. v6, v7 and v8 were frozen from the code just before the next API version was added.

When bumping `PluginApi::VERSION` to N+1, freeze the old page first, before the bump:

    mkdir -p docs/api/vN && php tools/plugin-api-docs.php > docs/api/vN/PLUGIN-API.md

Build locally: `php tools/build-api-docs-site.php _site`.
