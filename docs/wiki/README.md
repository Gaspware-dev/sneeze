# Wiki source

`Plugin-API-V2.0.0-RC1.md` is the content of the GitHub wiki page "Plugin-API: V2.0.0-RC1", updated for Plugin API 5. It covers the Media Manager (API 3), deploy targets (API 4), site file listing and the search, llms.txt and scheduler hooks (API 5), and the hooks added by the Form block, so one page documents the whole plugin contract.

It is `docs/PLUGIN-API.md` with the wiki page title. Regenerate both with:

```
php tools/plugin-api-docs.php > docs/PLUGIN-API.md
{ echo '# Plugin-API: V2.0.0-RC1'; sed 1d docs/PLUGIN-API.md; } > docs/wiki/Plugin-API-V2.0.0-RC1.md
```

To publish it, copy the file over the wiki's `Plugin-API:-V2.0.0-RC1.md`.
