<?
// Entry point of the plugin's remove script, takes every command this plugin created out of /usr/bin before the plugin
// files and the configuration are deleted. Without it the commands would keep working until the next reboot
// Commands that point anywhere else and files the plugin did not create are never touched

// Reachable through the web server this file would remove every command on a plain request, so it only runs on the command line
if (PHP_SAPI !== 'cli')
    exit(1);

require_once __DIR__ . '/helper_basics.php';
require_once __DIR__ . '/helper_links.php';

// A folder entry that is not a list of files is ignored, only the folder paths matter here
$dirs = array_keys(array_filter(load_json(tools_file), 'is_array'));

// Every wrapper that points into a configured folder, then every custom command
remove_links_where(fn($source_path) => is_inside_dirs($source_path, $dirs));
remove_all_command_wrappers();

echo 'Removed the commands of ' . plugin_title . " from /usr/bin.\n";