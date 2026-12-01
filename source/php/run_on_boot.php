<?
// Entry point of the plugin install script, runs at install and at every boot
// Writes the cron file of the update schedules and creates the /usr/bin command of every enabled tool from tools.json
// and every enabled custom command from commands.json, the output ends up in the install log

// Reachable through the web server this file would rebuild every command on a plain request, so it only runs on the command line
if (PHP_SAPI !== 'cli')
    exit(1);

require_once __DIR__ . '/helper_basics.php';
require_once __DIR__ . '/helper_links.php';
require_once __DIR__ . '/helper_settings.php';

// The cron file of the schedules is written again from the stored settings, so its lines always call run_updates.php
// the way the installed version expects. The .plg runs update_cron right after this script
$cron_error = apply_schedule_cron(load_update_schedule());

if ($cron_error !== null)
    echo "{$cron_error}\n";

if (!file_exists(tools_file) && !file_exists(commands_file)) {
    echo "No tools.json or commands.json found. Skipping sync.\n";
    exit(0);
}

echo 'Syncing ' . plugin_title . " into /usr/bin...\n";

// A folder entry that is not a list of files is ignored instead of stopping the whole sync
$tool_data = array_filter(load_json(tools_file), 'is_array');
$command_data = load_json(commands_file);
$dirs = array_keys($tool_data);

// Every command that points into a configured folder is removed first, so nothing stale survives an update of the plugin,
// commands that point anywhere else are never touched. The custom command wrappers go as well, so their names are free
// for the tools exactly like at a fresh boot, sync_command_wrappers() creates them again afterwards
remove_links_where(fn($source_path) => is_inside_dirs($source_path, $dirs));
remove_all_command_wrappers();

$problems = array_merge(sync_dir_links($dirs, $tool_data), sync_command_wrappers($command_data, $tool_data));

foreach ($problems as $problem)
    echo "Skipped: {$problem}\n";

$entry_count = array_sum(array_map('count', $tool_data));
$command_count = count($command_data);
$problem_count = count($problems);

// Each noun takes the plural form unless its count is exactly one
$tool_word = $entry_count === 1 ? 'tool' : 'tools';
$command_word = $command_count === 1 ? 'custom command' : 'custom commands';
$problem_word = $problem_count === 1 ? 'problem' : 'problems';

echo "Done, {$entry_count} {$tool_word} and {$command_count} {$command_word} checked, {$problem_count} {$problem_word}.\n";