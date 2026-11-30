<?php

declare(strict_types=1);

/**
 * Optional lifecycle hooks for a plugin class. Plugin API 2.
 *
 * Implement this next to SneezePlugin when a plugin owns state that should
 * not outlive it: database tables, files under the site root, media, or
 * options. Each method receives a fresh PluginApi for the plugin, with the
 * same capabilities as boot(). boot() has not run on that instance, so do not
 * rely on hooks or routes registered there.
 *
 * - onEnable runs after an admin enables the plugin. Create tables or seed
 *   options here. If it throws, the plugin is disabled again and the error is
 *   shown.
 * - onDisable runs before an admin disables the plugin, and before an
 *   uninstall of an enabled plugin. Keep data. Stop anything scheduled or
 *   remove files that only make sense while the plugin runs. If it throws,
 *   the plugin is still disabled and the error is shown as a warning.
 * - onUninstall runs when an admin removes the plugin's data or deletes the
 *   plugin. It runs whether the plugin is enabled or disabled. Drop tables,
 *   remove files the plugin wrote, and delete anything else it owns. Core
 *   removes this plugin's options and its enabled flag afterwards. If it
 *   throws, nothing is removed unless the admin forces the delete.
 *
 * Every method should be safe to run more than once.
 */
interface SneezePluginLifecycle
{
    public function onEnable(PluginApi $api): void;

    public function onDisable(PluginApi $api): void;

    public function onUninstall(PluginApi $api): void;
}
