# Wiki source

`Plugin-API-v6.md` is the content of the GitHub wiki page "Plugin-API-v6", for Plugin API 6. It covers every API level, from the Media Manager (API 3) and deploy targets (API 4) to the site files, collaboration and CMS features (API 5 and 6), so one page documents the whole plugin contract. (It replaces `Plugin-API-v5.md`; the wiki's old v5 page can stay for reference.)

It is `docs/PLUGIN-API.md` with the wiki page title. Regenerate both with:

```
php tools/plugin-api-docs.php > docs/PLUGIN-API.md
{ echo '# Plugin API v6'; sed 1d docs/PLUGIN-API.md; } > docs/wiki/Plugin-API-v6.md
```

To publish it, copy the file over the wiki's `Plugin-API-v6.md`.
