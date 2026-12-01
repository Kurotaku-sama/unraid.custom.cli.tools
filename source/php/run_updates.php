<?
// Updates and update checks on the command line: used by the schedules of the plugin (cron and event/disks_mounted)
// and by anyone who runs updates on their own, e.g. through the User Scripts plugin.
// Without a target nothing happens, the usage is printed. --scheduled does what the Settings say, a call of its own
// is the wish itself and includes every tool it names. Disabled tools are only included with --force.
// Exits with 1 when something failed.

// Reachable through the web server, a plain request would start every update, so it only runs on the command line
if (PHP_SAPI !== 'cli')
    exit(1);

require_once __DIR__ . '/helper_basics.php';
require_once __DIR__ . '/helper_updates.php';
require_once __DIR__ . '/helper_settings.php';
require_once __DIR__ . '/helper_bundles.php';
require_once __DIR__ . '/helper_update_scripts.php';

// Printed when the call names no target and after an unknown option
const update_usage = <<<'TEXT'
Usage: php run_updates.php (--all | <name> ...) [options]
       php run_updates.php --event array_start

Targets:
  --all                  every tool
  <name>                 only these tools, by the name the tool list shows: the display name, otherwise the
                         file name. Case does not count. Give a tool a display name when a script updates it,
                         a file name changes with every update.
  --event array_start    the scheduled run when the schedule follows the start of the array, used by the plugin

Options:
  --check                only look for newer versions, nothing is installed
  --notify               also send the result as an Unraid notification
  --force                also include disabled tools
  --scheduled            do what the Settings say (Automatic Updates mode, each tool's own setting), only with --all
                         and without other options, used by the schedule

Disabled tools are skipped unless --force is given.
A call without --scheduled includes every tool it names, whatever their Automatic Updates setting is.
TEXT;

// The arguments: names or paths of tools, the switches and the event behind --event
$known_flags = ['--all', '--check', '--notify', '--force', '--scheduled'];
$targets = [];
$flags = [];
$event = null;

for ($index = 1; $index < count($argv); $index++) {
    $argument = $argv[$index];

    if ($argument === '--event') {
        $index++;
        $event = (string)($argv[$index] ?? '');
        continue;
    }

    if (strpos($argument, '--') !== 0) {
        $targets[] = trim($argument);
        continue;
    }

    if (!in_array($argument, $known_flags, true))
        exit_with_error("Unknown option {$argument}.", true);

    $flags[$argument] = true;
}

$is_all = isset($flags['--all']);
$is_forced = isset($flags['--force']);
$is_scheduled = isset($flags['--scheduled']);
$notify = isset($flags['--notify']);
$targets = array_values(array_filter($targets, fn($target) => $target !== ''));

// An event is a target of its own and takes no other target or switch
if ($event !== null) {
    if ($event !== 'array_start')
        exit_with_error("Unknown event \"{$event}\".", true);

    if (!empty($flags) || !empty($targets))
        exit_with_error('--event takes no other target or option.');

    // "At Startup of Array" runs every time, "At First Array Start Only" once per boot.
    // A marker in the RAM folder remembers that the first start already happened.
    $schedule = load_update_schedule();
    $temp_base_dir = get_temp_base_dir();
    $first_start_marker = "{$temp_base_dir}first_array_start_done";
    $is_first_start = !file_exists($first_start_marker);
    @touch($first_start_marker);

    $is_due = $schedule['frequency'] === 'array_start'
        || ($schedule['frequency'] === 'first_array_start' && $is_first_start);

    if ($is_due && is_update_schedule_active($schedule))
        run_scheduled_updates($schedule['mode']);

    exit(0);
}

// Without a target nothing is updated by mistake, the call only shows what it can do
if (!$is_all && empty($targets)) {
    $usage = update_usage;
    echo "{$usage}\n";
    exit(0);
}

if ($is_all && !empty($targets))
    exit_with_error('Use either --all or names of tools, not both.');

if ($is_scheduled && (!$is_all || count($flags) > 2))
    exit_with_error('--scheduled needs --all and takes no other option, the Settings decide what it does.');

if (!file_exists(tools_file))
    exit_with_error('Error: tools.json not found.');

// The scheduled run follows the mode of the Settings, a disabled schedule or mode does nothing
if ($is_scheduled) {
    $schedule = load_update_schedule();
    $has_failed = is_update_schedule_active($schedule) ? run_scheduled_updates($schedule['mode']) : false;
    exit($has_failed ? 1 : 0);
}

// Every name is resolved before anything runs, so a typo stops the call instead of ending it halfway
$entries = $is_all ? list_tool_entries() : [];
$tool_data = $is_all ? [] : load_json(tools_file);

foreach ($targets as $target) {
    // A tool is named by its shown name: the display name, otherwise the file name. Case does not count.
    // Enabled tools never share a name. Disabled ones may, they only count with --force.
    $wanted_name = mb_strtolower($target);
    $matches = [];

    foreach ($tool_data as $folder => $files) {
        foreach (is_array($files) ? $files : [] as $filename => $meta) {
            $filename = (string)$filename;
            $is_match = is_array($meta) && mb_strtolower(get_tool_shown_name($filename, $meta)) === $wanted_name;

            if ($is_match && ($is_forced || is_entry_enabled($meta['settings'] ?? [])))
                $matches[] = ['path' => (string)$folder, 'filename' => $filename];
        }
    }

    if (empty($matches))
        exit_with_error("Error: no enabled tool is shown as '{$target}'. Use the display name, or the file name of a tool without one. Add --force for a disabled tool.");

    if (count($matches) > 1) {
        $match_lines = [];

        foreach ($matches as $match)
            $match_lines[] = "  {$match['path']}/{$match['filename']}";

        $match_list = implode("\n", $match_lines);
        exit_with_error("Error: '{$target}' is the name of several tools, give each of them its own display name:\n{$match_list}");
    }

    $match = $matches[0];

    if (get_update_method($match['filename'], $tool_data[$match['path']][$match['filename']]) === null)
        exit_with_error("Error: '{$target}' has no update source set up.");

    $entries[] = $match;
}

// A tool named twice, e.g. once by its display name in two spellings, is handled once
$entries = array_values(array_unique($entries, SORT_REGULAR));

if (isset($flags['--check']))
    $has_failed = run_tool_checks($entries, $is_forced, $notify, $is_all);
else
    $has_failed = run_tool_updates($entries, $is_forced, $notify);

exit($has_failed ? 1 : 0);

// Ends with an error message for the terminal, followed by the usage when it helps to see every option
function exit_with_error($text, $show_usage = false) {
    $usage = update_usage;
    $usage_text = $show_usage ? "\n\n{$usage}" : '';
    fwrite(STDERR, "{$text}{$usage_text}\n");
    exit(1);
}

// Checks the given tools for a newer version without installing anything, returns whether a check failed.
// With --all the stored results are replaced as a whole, named tools only change their own.
// With $notify the tools with a newer version and the failed checks go out as an Unraid notification.
function run_tool_checks($entries, $is_forced, $notify, $is_all) {
    $results = [];
    $available = [];
    $failed = [];

    foreach ($entries as $entry) {
        $meta = get_participating_meta($entry['path'], $entry['filename'], $is_forced, false);

        if ($meta === null)
            continue;

        $result = array_merge($entry, check_entry_update($entry['path'], $entry['filename'], $meta));
        $results[] = $result;

        $latest_text = $result['latest'] !== '' ? " ({$result['latest']})" : '';
        echo "{$result['path']}/{$result['filename']}: {$result['state']}{$latest_text}\n";

        if ($result['message'] !== '')
            echo "{$result['message']}\n";

        if ($result['state'] === 'available')
            $available[] = $result['filename'];
        elseif ($result['state'] === 'error')
            $failed[] = $result['filename'];
    }

    store_update_check_results($results, $is_all);

    // The subject only uses the plural form for more than one tool
    if ($notify && !empty($available)) {
        $count = count($available);
        $update_word = $count === 1 ? 'update' : 'updates';
        send_unraid_notification("{$count} tool {$update_word} available", implode(', ', $available));
    }

    if ($notify && !empty($failed)) {
        $count = count($failed);
        $check_word = $count === 1 ? 'check' : 'checks';
        send_unraid_notification("{$count} tool update {$check_word} failed", implode(', ', $failed), 'warning');
    }

    return !empty($failed);
}

// Updates the given tools, returns whether one failed. With $notify the updated tools and the failures go out as an
// Unraid notification, tools already up to date are left out. Tools with an update command never count as updated,
// their output does not tell.
function run_tool_updates($entries, $is_forced, $notify) {
    $updated = [];
    $failed = [];
    $skipped = [];

    // Post update scripts that still run in the background while the next tool updates
    $pending_posts = [];

    foreach ($entries as $entry) {
        $pending_posts = report_finished_post_scripts($pending_posts, false, $failed);
        $meta = get_participating_meta($entry['path'], $entry['filename'], $is_forced, false);

        if ($meta === null)
            continue;

        $label = "{$entry['path']}/{$entry['filename']}";
        $result = execute_update_with_scripts($entry['path'], $entry['filename'], $meta);
        $is_skipped = !empty($result['skipped']);
        $status = $result['success'] ? 'OK' : 'FAILED';

        if ($is_skipped)
            $status = 'SKIPPED';

        echo "{$label}: {$status}\n{$result['output']}\n";
        $pending_posts = add_pending_post_script($pending_posts, $result, $label, $entry['filename']);

        // A tool that was updated has no pending update anymore
        if ($result['success'])
            clear_update_status($entry['path'], $entry['filename']);

        $is_unchanged = strpos((string)$result['output'], 'Already up to date') === 0;

        // A tool whose program was running was left alone on purpose, that is no failure
        if ($is_skipped)
            $skipped[] = $entry['filename'];
        elseif (!$result['success'])
            $failed[] = $entry['filename'];
        elseif (get_update_method($entry['filename'], $meta) !== 'command' && !$is_unchanged)
            $updated[] = $entry['filename'];
    }

    // The call only ends once every post update script has ended, each one at most until its time limit
    report_finished_post_scripts($pending_posts, true, $failed);

    if ($notify && !empty($updated)) {
        $count = count($updated);
        $tool_word = $count === 1 ? 'tool' : 'tools';
        send_unraid_notification("{$count} {$tool_word} updated", implode(', ', $updated));
    }

    if ($notify && !empty($failed)) {
        $count = count($failed);
        $update_word = $count === 1 ? 'update' : 'updates';
        send_unraid_notification("{$count} tool {$update_word} failed", implode(', ', $failed), 'warning');
    }

    if ($notify && !empty($skipped)) {
        $count = count($skipped);
        $update_word = $count === 1 ? 'update' : 'updates';
        $subject = "{$count} tool {$update_word} skipped, the program was running";
        send_unraid_notification($subject, implode(', ', $skipped));
    }

    return !empty($failed);
}

// The scheduled run: checks every enabled tool once and acts on the result by the mode of the Settings.
// Tools set to Automatic Updates: Yes are reported ("notify") or updated ("install", "install_silent").
// Tools set to No are only checked and marked in the list, they never get installed or reported.
// A tool with an update parameter cannot be checked without running it, so only the install modes run it,
// and only when it is set to Yes. Its output does not tell whether it changed, so only a failure is reported.
// One notification sums the run up, "install_silent" only sends one for failures. Returns whether something failed.
function run_scheduled_updates($mode) {
    $is_install_mode = $mode === 'install' || $mode === 'install_silent';
    $results = [];
    $available = [];
    $updated = [];
    $failed = [];
    $skipped = [];

    // Post update scripts that still run in the background while the next tool updates
    $pending_posts = [];

    foreach (list_tool_entries() as $entry) {
        $pending_posts = report_finished_post_scripts($pending_posts, false, $failed);
        $path = $entry['path'];
        $filename = $entry['filename'];
        $meta = get_participating_meta($path, $filename, false, true);

        if ($meta === null)
            continue;

        $is_auto = is_update_automatic_enabled($meta['settings'] ?? []);
        $shown_name = get_tool_shown_name($filename, $meta);

        if (get_update_method($filename, $meta) === 'command') {
            if (!$is_install_mode || !$is_auto)
                continue;

            $result = execute_update_with_scripts($path, $filename, $meta);
            $status = $result['success'] ? 'OK' : 'FAILED';

            if (!empty($result['skipped']))
                $status = 'SKIPPED';

            echo "{$path}/{$filename}: {$status}\n{$result['output']}\n";
            $pending_posts = add_pending_post_script($pending_posts, $result, "{$path}/{$filename}", $shown_name);

            // A tool whose program was running was left alone on purpose, that is no failure
            if (!empty($result['skipped']))
                $skipped[] = $shown_name;
            elseif (!$result['success'])
                $failed[] = $shown_name;

            continue;
        }

        $check = array_merge($entry, check_entry_update($path, $filename, $meta));
        $latest_text = $check['latest'] !== '' ? " ({$check['latest']})" : '';
        echo "{$path}/{$filename}: {$check['state']}{$latest_text}\n";

        // A failed check of a tool set to No stays quiet, like everything else about it
        if ($check['state'] === 'error' && $is_auto)
            $failed[] = "{$shown_name} ({$check['message']})";

        // Everything that is not installed now is only stored for the marks in the list:
        // no newer version, a tool set to No, or the mode "notify", which also reports the tools set to Yes
        if ($check['state'] !== 'available' || !$is_auto || !$is_install_mode) {
            $results[] = $check;

            if ($check['state'] === 'available' && $is_auto)
                $available[] = get_version_change_text($shown_name, $filename, $check['latest']);

            continue;
        }

        $result = execute_update_with_scripts($path, $filename, $meta);
        $status = $result['success'] ? 'OK' : 'FAILED';

        if (!empty($result['skipped']))
            $status = 'SKIPPED';

        echo "{$path}/{$filename}: {$status}\n{$result['output']}\n";
        $pending_posts = add_pending_post_script($pending_posts, $result, "{$path}/{$filename}", $shown_name);

        // An installed update leaves nothing to mark, a failed or skipped one stays marked
        if ($result['success'])
            $updated[] = get_version_change_text($shown_name, $filename, $check['latest']);
        elseif (!empty($result['skipped'])) {
            $results[] = $check;
            $skipped[] = $shown_name;
        } else {
            $results[] = $check;
            $failed[] = $shown_name;
        }
    }

    // The run only ends once every post update script has ended, each one at most until its time limit
    report_finished_post_scripts($pending_posts, true, $failed);

    // The run went through every tool, so its results replace the stored ones as a whole
    store_update_check_results($results, true);

    // "install_silent" keeps quiet about everything that did not fail
    if ($mode === 'install_silent') {
        $updated = [];
        $skipped = [];
    }

    $sections = [];
    $section_titles = [
        'Updates available' => $available,
        'Updated' => $updated,
        'Skipped, the program was running' => $skipped,
        'Failed' => $failed
    ];

    foreach ($section_titles as $title => $lines) {
        $lines_text = implode("\n", $lines);

        if (!empty($lines))
            $sections[] = "{$title}:\n{$lines_text}";
    }

    // The subject names what matters most: failures first, then installed updates, then found and skipped ones
    $failed_count = count($failed);
    $updated_count = count($updated);
    $available_count = count($available);
    $skipped_count = count($skipped);
    $subject = null;

    if ($failed_count > 0)
        $subject = $failed_count === 1 ? '1 tool update failed' : "{$failed_count} tool updates failed";
    elseif ($updated_count > 0)
        $subject = $updated_count === 1 ? '1 tool updated' : "{$updated_count} tools updated";
    elseif ($available_count > 0)
        $subject = $available_count === 1 ? '1 tool update available' : "{$available_count} tool updates available";
    elseif ($skipped_count > 0)
        $subject = $skipped_count === 1 ? '1 tool update skipped' : "{$skipped_count} tool updates skipped";

    if ($subject !== null)
        send_unraid_notification($subject, implode("\n\n", $sections), $failed_count > 0 ? 'warning' : 'normal');

    return !empty($failed);
}

// One line of the notification: the tool and the version it goes to, e.g. "ocrmypdf: 17.13.0 > 17.14.2".
// Without a readable version change (same name, e.g. a nightly build) the name of the new file is shown.
function get_version_change_text($shown_name, $old_name, $new_name) {
    [$old_version, $new_version] = get_version_display_texts($old_name, $new_name);

    if ($old_version === '' || $new_version === '' || $old_version === $new_version)
        return "{$shown_name}: {$new_name}";

    return "{$shown_name}: {$old_version} > {$new_version}";
}

// Reads one tool right before it is handled, returns its entry or null when it is skipped.
// Updates run for minutes, so a tool removed or disabled in the meantime is left out. A disabled tool says why,
// unless $is_quiet (the scheduled run), which skips it like tools without a way to update.
function get_participating_meta($path, $filename, $is_forced, $is_quiet) {
    $meta = load_json(tools_file)[$path][$filename] ?? null;

    if (!is_array($meta) || get_update_method($filename, $meta) === null)
        return null;

    if (!is_entry_enabled($meta['settings'] ?? []) && !$is_forced) {
        if (!$is_quiet)
            echo "{$path}/{$filename}: skipped, the tool is disabled. Add --force to include it.\n";

        return null;
    }

    return $meta;
}

// Remembers the post update script an update started. $label names the tool in the output,
// $name in the notification. The output of the update is already printed, the copy starts empty and successful,
// so once the script ends it only holds the script's part and whether the script failed.
function add_pending_post_script($pending_posts, $result, $label, $name) {
    if ($result['post_script'] === null)
        return $pending_posts;

    $pending_posts[] = [
        'success' => true,
        'output' => '',
        'post_script' => $result['post_script'],
        'label' => $label,
        'name' => $name
    ];

    return $pending_posts;
}

// Finishes the post update scripts that have ended, with $wait every one of them, and prints their output.
// A tool whose script failed goes into $failed. Returns the scripts that still run.
function report_finished_post_scripts($pending_posts, $wait, &$failed) {
    $collected = collect_post_scripts($pending_posts, $wait);

    foreach ($collected['finished'] as $finished) {
        $post_text = trim($finished['output']);
        echo "{$finished['label']}:\n{$post_text}\n";

        if (!$finished['success'])
            $failed[] = "{$finished['name']} (post update script)";
    }

    return $collected['pending'];
}