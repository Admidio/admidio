---
name: admidio-plugins
description: Implement or modify Admidio plugin manifests, discovery, settings, extension contributions, or lifecycle fixtures.
---

# Plugins

Inspect a comparable bundled plugin's `plugin.json` and `plugin.php` and relevant classes under
`src/Infrastructure/Plugins/`. Core features remain native unless a plugin is requested.

Follow the current manifest schema for identity/version/requirements, plugin-local PSR-4 autoload,
preferences and settings. Copy a verified manifest without assuming every possible field is mandatory.
Mappings stay inside the plugin directory and cannot claim other namespaces. Languages/templates
live in the plugin's own directories and use its naming conventions.

Only `plugin.json` is required. The optional `plugin.php` registers contributions once, returns
nothing and guards against direct execution; it is not an HTTP entry point. The menu entry leads
to `modules/index.php`; a plugin without that page gets none. Further entries are created in
`db_scripts/install.php` with `men_name_intern` `<plugin-id>-...`; the installer links them to the
plugin's component. Per-organization setup reacts to the actions `plugin_enabled`/`plugin_disabled`.
`PluginRegistry` governs discovery and installed/enabled/built-in state.
Do not independently scan folders or instantiate unavailable plugin classes in web, CLI or tests.
Use existing loader/installer/package/store/pages abstractions where appropriate.

Database scripts live in `db_scripts/` (`install.sql`, `update_x_y.xml`, `uninstall.sql`); when each
one runs, including the takeover of a plugin from before the plugin system, is described in
`plugins/hello-world/README.md` and `PluginInstaller::install()`.

Contribute through hooks, including `PluginWidget::register()` for overview widgets and
`PluginPanel::HOOK` for preference panels. Read manifest settings through `$plugin->getSettingValues()`;
do not add them to core definitions. Read the [hooks skill](../admidio-hooks/SKILL.md) for contracts
and [CLI skill](../admidio-cli/SKILL.md) for plugin-local `cli.php`.

Keep dummy plugins in `tests/fixtures/plugins/`, never in production `plugins/`. Exercise lifecycle
and permissions through the registry using existing fixture patterns.
