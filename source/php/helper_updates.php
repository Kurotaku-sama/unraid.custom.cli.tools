<?
// Updates of tools: choosing the update method, update commands, update locks, replacing a tool,
// update checks, notifications and downloads

require_once __DIR__ . '/helper_basics.php';
require_once __DIR__ . '/helper_links.php';
require_once __DIR__ . '/helper_extraction.php';
require_once __DIR__ . '/helper_releases.php';
require_once __DIR__ . '/helper_appimages.php';

// publish() of Unraid pushes a message through its Nchan module to every page that subscribed to the channel
if (!function_exists('publish') && is_file('/usr/local/emhttp/webGui/include/publish.php'))
    require_once '/usr/local/emhttp/webGui/include/publish.php';

// Nchan channels of the pages: the state of Update All and Check for Updates, and the step of every running update
const batch_channel = plugin_name . '_batch';
const update_step_channel = plugin_name . '_update_step';

// ========================
// Update methods
// ========================

// Lists every tool of tools.json in the order Update All, Check for Updates and the scheduled runs go through them.
// Tools without update scripts come first, then tools with only a post update script, tools with a pre update script
// come last. A post update script runs in the background while the next tool updates, a pre update script holds its
// update back until it has finished, so no tool waits for the script of another one.
// Inside each group the tools follow their folder, then their shown name.
function list_tool_entries() {
    $entries = [];

    foreach (load_json(tools_file) as $path => $files) {
        if (!is_array($files))
            continue;

        foreach ($files as $filename => $meta) {
            // A file name that looks like a number is an integer key in PHP
            $filename = (string)$filename;
            $settings = is_array($meta) ? ($meta['settings'] ?? []) : [];
            $has_pre = is_string($settings['pre_update_script'] ?? null) && $settings['pre_update_script'] !== '';
            $has_post = is_string($settings['post_update_script'] ?? null) && $settings['post_update_script'] !== '';
            $group = $has_pre ? 2 : ($has_post ? 1 : 0);
            $shown_name = is_array($meta) ? get_tool_shown_name($filename, $meta) : $filename;

            $entries[] = ['path' => (string)$path, 'filename' => $filename, 'group' => $group, 'name' => $shown_name];
        }
    }

    usort($entries, function($a, $b) {
        return ($a['group'] <=> $b['group'])
            ?: compare_names($a['path'], $b['path'])
            ?: compare_names($a['name'], $b['name']);
    });

    // The callers only need folder and file name
    $ordered = [];

    foreach ($entries as $entry)
        $ordered[] = ['path' => $entry['path'], 'filename' => $entry['filename']];

    return $ordered;
}

// Returns how an entry gets updated, chosen by its update source: "release" from the releases of a repository,
// "command" by its own update command, "appimage" by its update information.
// Null when it has none or the chosen one is not set up completely.
// Scripts only run through their wrapper and never get updated, even if a value reached storage
// (e.g. through a restored backup).
function get_update_method($filename, $meta) {
    $settings = $meta['settings'] ?? [];
    $provider = (string)($settings['update_provider'] ?? '');

    if (!is_bundle_entry($meta) && get_script_type($filename) !== null)
        return null;

    if (is_valid_update_provider($provider))
        return has_release_update_source($meta) ? 'release' : null;

    // An update command or update information belongs to a single file only
    if (is_bundle_entry($meta))
        return null;

    if ($provider === 'command' && (string)($settings['update_param'] ?? '') !== '')
        return 'command';

    if ($provider === 'appimage' && is_supported_update_info($meta['meta']['update_info'] ?? null))
        return 'appimage';

    return null;
}

// Runs the update of one entry the way it is set up
function execute_entry_update($target_path, $filename, $meta) {
    // A file name that looks like a number is an integer key in PHP
    $filename = (string)$filename;

    $method = get_update_method($filename, $meta);

    if ($method === 'release' && is_bundle_entry($meta))
        return execute_bundle_update($target_path, $filename, $meta);

    if ($method === 'release')
        return execute_file_release_update($target_path, $filename, $meta);

    if ($method === 'appimage')
        return execute_appimage_update($target_path, $filename, $meta);

    if ($method !== 'command')
        return get_update_result(false, "Error: No update source is set up for '{$filename}'.");

    // The update command runs the tool itself with its update arguments
    $full_tool_path = "{$target_path}/{$filename}";

    if (!is_safe_filename($filename) || !is_safe_dir_path($target_path))
        return get_update_result(false, 'Error: Invalid file name or folder path.');

    if (!file_exists($full_tool_path))
        return get_update_result(false, "Error: File not found at {$full_tool_path}");

    // Checked here as well, a value from a restored backup never reaches exec() unchecked
    $update_param = (string)($meta['settings']['update_param'] ?? '');

    if ($update_param !== '' && !is_valid_update_param($update_param))
        return get_update_result(false, 'Error: Update parameter contains disallowed characters.');

    // Two runs of a self updating tool at the same time could corrupt it
    $lock_handle = acquire_update_lock($full_tool_path, $lock_error);
    if ($lock_handle === null)
        return get_update_result(false, "Error: {$lock_error}");

    @chmod($full_tool_path, 0755);
    set_update_step($full_tool_path, 'Running the update command...');

    // Time and size of the file show afterwards whether the command replaced it or found no newer version
    $file_state = [@filemtime($full_tool_path), @filesize($full_tool_path)];

    $escaped_tool = quote_shell_arg($full_tool_path);
    $escaped_param = escapeshellcmd($update_param);
    $full_command = trim("{$escaped_tool} {$escaped_param}");
    $output = [];
    $exit_code = 0;

    exec("{$full_command} 2>&1", $output, $exit_code);
    clearstatcache(true, $full_tool_path);

    if ($exit_code === 0 && $file_state !== [@filemtime($full_tool_path), @filesize($full_tool_path)]) {
        $data = open_locked_json(tools_file, $handle);

        // The entry may have been removed while the command ran
        if ($data !== null) {
            if (isset($data[$target_path][$filename]))
                $data[$target_path][$filename]['meta']['timestamp_updated'] = time();

            write_locked_json($handle, tools_file, $data);
        }
    }

    release_update_lock($lock_handle);

    $final_output = implode("\n", $output);

    if ($final_output === '' && $exit_code === 0)
        $final_output = "Command executed successfully (no output).";
    elseif ($final_output === '')
        $final_output = "Command failed with exit code {$exit_code} (no output).";

    return get_update_result($exit_code === 0, $final_output, $full_command, $exit_code);
}

// The result of one update in the shape both update endpoints report it
function get_update_result($success, $output, $command = null, $exit_code = null) {
    return ['success' => $success, 'output' => $output, 'command' => $command, 'exit_code' => $exit_code];
}

// Takes the lock that allows one update per tool at a time, null when one runs or the lock cannot be created.
// $kind "scripts" is the lock of the update scripts, held around the whole update with its scripts.
function acquire_update_lock($full_tool_path, &$error, $kind = 'update') {
    $lock_path = get_update_lock_path($full_tool_path, $kind);

    // Close on exec (e): an update command or script that keeps running must not inherit the lock
    $lock_handle = fopen($lock_path, 'ce');

    if (!$lock_handle) {
        $error = 'Could not create the update lock.';
        return null;
    }

    // A finished update deletes the lock file. A process that opened the file just before that holds a lock
    // nobody finds anymore, so the file behind the path must still be the locked one.
    clearstatcache(true, $lock_path);
    $is_taken = !flock($lock_handle, LOCK_EX | LOCK_NB)
        || !file_exists($lock_path)
        || fileinode($lock_path) !== fstat($lock_handle)['ino'];

    if ($is_taken) {
        fclose($lock_handle);
        $error = 'An update for this tool is already running.';
        return null;
    }

    return $lock_handle;
}

// The file is removed before the lock is released, so nobody can lock the leftover
function release_update_lock($lock_handle) {
    @unlink(stream_get_meta_data($lock_handle)['uri']);
    release_lock($lock_handle);
}

// The lock file of a tool's update ($kind "update") or of its update scripts ($kind "scripts"),
// named by a hash of the tool's path
function get_update_lock_path($full_tool_path, $kind = 'update') {
    $temp_base_dir = get_temp_base_dir();
    $lock_hash = md5($full_tool_path);

    return "{$temp_base_dir}{$kind}_{$lock_hash}.lock";
}

// Writes the step a running update is at into its lock file and pushes it to the pages,
// so nobody thinks it stands still. A download passes its file and expected size.
// The reader then works out how far it got. The lock is advisory, writing into the locked file does not touch it.
function set_update_step($full_tool_path, $text, $download_file = '', $download_size = 0) {
    $step = ['text' => $text, 'file' => $download_file, 'size' => $download_size];
    @file_put_contents(get_update_lock_path($full_tool_path), json_encode($step));
    publish_update_step($full_tool_path);
}

// Pushes the current step of a tool's update to the open pages, also called while a download runs
function publish_update_step($full_tool_path) {
    if (!function_exists('publish'))
        return;

    $step = ['path' => $full_tool_path, 'step' => read_update_step($full_tool_path)];
    publish(update_step_channel, (string)json_encode($step, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
}

// The step of the update that runs for a tool, empty when none runs. A download gets its percentage.
function read_update_step($full_tool_path) {
    $step = json_decode((string)@file_get_contents(get_update_lock_path($full_tool_path)), true);

    // A running update script writes its step into the lock file of the scripts
    if (!is_array($step))
        $step = json_decode((string)@file_get_contents(get_update_lock_path($full_tool_path, 'scripts')), true);

    if (!is_array($step))
        return '';

    $text = (string)($step['text'] ?? '');
    $download_file = (string)($step['file'] ?? '');
    $download_size = (int)($step['size'] ?? 0);

    if ($download_file === '' || $download_size <= 0)
        return $text;

    // PHP caches file sizes, the download grows while it is read
    clearstatcache(true, $download_file);
    $percent = min(100, (int)floor((int)@filesize($download_file) / $download_size * 100));

    return "{$text} {$percent}%";
}

// ========================
// Replacing a tool
// ========================

// Puts a new version of a tool into its folder (an update or an uploaded file of another version).
// When the file name changes, the entry moves along with all its settings and the old file is removed.
// $extra_fields go into the meta of the entry, e.g. the marker of the release file a release update installed.
// Returns error (or null), sync_errors and whether the new file still carries update information.
function install_file_replacement($target_path, $file_name, $new_name, $download_path, $extra_fields = []) {
    $old_path = "{$target_path}/{$file_name}";
    $new_path = "{$target_path}/{$new_name}";
    $failure = fn($message) => ['error' => $message, 'sync_errors' => [], 'has_update_info' => false];

    // The slow copy out of /tmp happens outside of the lock, into a hidden file of the target folder.
    // Inside the lock only instant renames within that folder are left.
    $part_path = get_part_path($target_path);

    if (!@rename($download_path, $part_path)) {
        @unlink($part_path);
        return $failure('Could not move the new version into the folder, check the free space.');
    }

    @chmod($part_path, 0777);

    $data = open_locked_json(tools_file, $handle);
    if ($data === null) {
        $reason = error_get_last()['message'] ?? 'unknown reason';
        @unlink($part_path);
        return $failure("Could not open the configuration for writing: {$reason}");
    }

    // The entry or the wanted name may have changed while the new version was loading
    $entry_error = null;

    if (!isset($data[$target_path][$file_name]))
        $entry_error = 'The tool was removed in the meantime.';
    elseif (is_bundle_entry($data[$target_path][$file_name]))
        $entry_error = "'{$file_name}' is a tool bundle, a single file cannot replace it.";
    elseif ($new_name !== $file_name && (file_exists($new_path) || isset($data[$target_path][$new_name])))
        $entry_error = "A file named '{$new_name}' already exists in this folder.";

    if ($entry_error !== null || !@rename($part_path, $new_path)) {
        release_lock($handle);
        @unlink($part_path);
        return $failure($entry_error ?? 'Could not place the update in the folder.');
    }

    // The entry keeps every setting, only its update information is read again from the new file.
    // The marker of an earlier release update no longer describes the new file.
    $meta = with_update_info($data[$target_path][$file_name], $new_path);
    unset($meta['meta']['release_marker']);
    $meta['meta'] = array_merge($meta['meta'] ?? [], $extra_fields);
    $meta['meta']['timestamp_updated'] = time();

    if ($new_name !== $file_name)
        unset($data[$target_path][$file_name]);

    $data[$target_path][$new_name] = $meta;

    // A new file name changes the shown name of a tool without display name, two enabled tools never share one
    $name_warning = null;
    $shown_name = get_tool_shown_name($new_name, $meta);
    $is_enabled = is_entry_enabled($meta['settings'] ?? []);
    $collision = find_shown_name_collision($shown_name, $data, $target_path, $new_name);

    if ($new_name !== $file_name && $is_enabled && $collision !== null) {
        $data[$target_path][$new_name]['settings']['enabled'] = false;
        $name_warning = "The tool was disabled, another enabled tool is already shown as '{$shown_name}'.";
    }

    if (!write_json(tools_file, $data)) {
        release_lock($handle);

        // Under the same name the old file is already replaced, a new name leaves it untouched
        if ($new_name === $file_name)
            return $failure('The file was updated but the configuration could not be written.');

        @unlink($new_path);
        return $failure('Could not write the configuration, nothing was changed.');
    }

    // The old wrappers go before the new ones are created, the same names would count as taken otherwise
    if ($new_name !== $file_name) {
        remove_links_for_sources([$old_path]);
        @unlink($old_path);
    }

    $sync_errors = sync_entry_links($target_path, $new_name, $data);
    release_lock($handle);

    if ($name_warning !== null)
        $sync_errors[] = $name_warning;

    return ['error' => null, 'sync_errors' => $sync_errors, 'has_update_info' => isset($meta['meta']['update_info'])];
}

// ========================
// Update checks
// ========================

// Tells whether a newer version exists without installing anything. state is "available", "current",
// "unknown" (an update command can only be asked by running it) or "error", latest names the newer file.
function check_entry_update($target_path, $filename, $meta) {
    $filename = (string)$filename;
    $method = get_update_method($filename, $meta);

    // A release update compares the newest matching release file with the installed one
    if ($method === 'release') {
        $settings = $meta['settings'];
        $allow_prerelease = filter_var($settings['update_prerelease'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $found = find_release_asset(
            $settings['update_provider'],
            $settings['update_source'],
            (string)$settings['update_asset'],
            $allow_prerelease
        );

        if (isset($found['error']))
            return ['state' => 'error', 'latest' => '', 'message' => $found['error']];

        $is_installed = is_release_asset_installed($target_path, $filename, $meta, $found['asset']['marker']);
        return ['state' => $is_installed ? 'current' : 'available', 'latest' => $found['asset']['name'], 'message' => ''];
    }

    // An AppImage compares size and SHA-1 of the newest file with the file on disk
    if ($method === 'appimage') {
        $full_path = "{$target_path}/{$filename}";
        $target = resolve_appimage_update((string)$meta['meta']['update_info']);

        if (isset($target['error']))
            return ['state' => 'error', 'latest' => '', 'message' => $target['error']];

        if (!is_file($full_path))
            return ['state' => 'error', 'latest' => '', 'message' => 'The file was not found.'];

        // The checksum is only read when the size fits
        $is_installed = filesize($full_path) === $target['length']
            && strtolower((string)sha1_file($full_path)) === $target['sha1'];
        return ['state' => $is_installed ? 'current' : 'available', 'latest' => $target['file_name'], 'message' => ''];
    }

    if ($method !== 'command')
        return ['state' => 'error', 'latest' => '', 'message' => 'No update source is set up for this tool.'];

    return [
        'state' => 'unknown',
        'latest' => '',
        'message' => 'This tool updates itself through its update command, it can only be checked by running the update.'
    ];
}

// Stores check results: a tool with a newer version is marked, a checked tool without one is cleared.
// $replace_all replaces everything, so updated or removed tools drop out as well.
function store_update_check_results($results, $replace_all) {
    change_update_status(function($status) use ($results, $replace_all) {
        $stored = $replace_all ? [] : $status;

        foreach ($results as $result) {
            $key = "{$result['path']}/{$result['filename']}";

            if ($result['state'] === 'available')
                $stored[$key] = ['latest' => $result['latest'], 'checked_at' => time()];
            else
                unset($stored[$key]);
        }

        return $stored;
    });
}

// Forgets the check result of a tool after it was updated
function clear_update_status($target_path, $filename) {
    $key = "{$target_path}/{$filename}";

    change_update_status(function($status) use ($key) {
        unset($status[$key]);
        return $status;
    });
}

// Changes the stored check results in one locked step, the changer gets the current results and returns the new ones
function change_update_status($changer) {
    $current = open_locked_json(get_update_status_path(), $handle);
    if ($current === null)
        return;

    $changed = $changer($current);
    write_locked_json($handle, get_update_status_path(), $changed, false);
}

// The check results live in RAM, a reboot starts empty and the next check fills them again
function get_update_status_path() {
    $temp_base_dir = get_temp_base_dir();
    return "{$temp_base_dir}update_status.json";
}

// ========================
// Background runs of Update All and Check for Updates
// ========================

// Update All and Check for Updates run in a process of their own (run_batch.php), so they go on when the tab is
// closed. Their state lives in RAM: id, mode, the tools, how far the run got, its results, whether it is to stop
// and the process id. Only one run exists at a time. Every change is pushed to the pages through Nchan.

function get_batch_status_path() {
    $temp_base_dir = get_temp_base_dir();
    return "{$temp_base_dir}batch_status.json";
}

// Returns the state of the last run, an empty array when there was none
function read_batch_status() {
    $status = json_decode((string)@file_get_contents(get_batch_status_path()), true);
    return is_array($status) ? $status : [];
}

// Changes the state in one locked step, the changer gets the current state and returns the new one.
// Returns the new state, an empty array when the file cannot be opened.
function change_batch_status($changer) {
    $current = open_locked_json(get_batch_status_path(), $handle);
    if ($current === null)
        return [];

    $changed = $changer($current);
    write_locked_json($handle, get_batch_status_path(), $changed, false);

    return $changed;
}

// A run counts as running while its process lives. A process that died (e.g. killed) leaves a run that is over.
// Right after the start the process may not have written its id yet, it gets a moment for that.
function is_batch_running($status) {
    if (($status['state'] ?? '') !== 'running')
        return false;

    $pid = (int)($status['pid'] ?? 0);

    if ($pid === 0)
        return time() - (int)($status['started_at'] ?? 0) < 30;

    return is_dir("/proc/{$pid}");
}

// The part of the state the pages need. A run whose process died is reported as over.
function get_batch_answer($status) {
    if (empty($status))
        return ['state' => 'none'];

    $state = (string)($status['state'] ?? 'none');

    if ($state === 'running' && !is_batch_running($status))
        $state = 'finished';

    // The step of the tool that is updated right now, e.g. its download progress
    $current_path = (string)($status['current_path'] ?? '');
    $step = '';

    if ($state === 'running' && $current_path !== '')
        $step = read_update_step($current_path);

    return [
        'id' => (string)($status['id'] ?? ''),
        'mode' => (string)($status['mode'] ?? 'check'),
        'state' => $state,
        'is_cancelling' => !empty($status['cancel']) && $state === 'running',
        // Every tool is done, the run only waits for post update scripts that still run
        'is_waiting_scripts' => !empty($status['is_waiting_scripts']) && $state === 'running',
        'done' => (int)($status['done'] ?? 0),
        'total' => count($status['targets'] ?? []),
        'current' => (string)($status['current'] ?? ''),
        'current_path' => $current_path,
        'step' => $step,
        'results' => $status['results'] ?? []
    ];
}

// Pushes the state of a run to the open pages.
// Returns how many pages listen, 0 also when Nchan is not available.
function publish_batch_status($status) {
    if (!function_exists('publish'))
        return 0;

    $answer = (string)json_encode(get_batch_answer($status), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $reply = json_decode((string)publish(batch_channel, $answer), true);

    return is_array($reply) ? (int)($reply['subscribers'] ?? 0) : 0;
}

// ========================
// Notifications
// ========================

// Sends an Unraid notification: the bell of the web interface plus mail, Discord and the other agents
// set up in Unraid. importance is "normal", "warning" or "alert".
function send_unraid_notification($subject, $description, $importance = 'normal') {
    $notify_script = '/usr/local/emhttp/webGui/scripts/notify';

    if (!is_executable($notify_script))
        return;

    $escaped_subject = quote_shell_arg($subject);
    $escaped_description = quote_shell_arg($description);
    $escaped_importance = quote_shell_arg($importance);
    $escaped_title = quote_shell_arg(plugin_title);

    $arguments = "-e {$escaped_title} -s {$escaped_subject} -d {$escaped_description} -i {$escaped_importance}";
    exec("{$notify_script} {$arguments} > /dev/null 2>&1");
}

// ========================
// Downloads
// ========================

// Loads a JSON answer like fetch_text(), data is the decoded answer (null when it is no JSON)
function fetch_json($url, $max_bytes, $accept = 'application/json') {
    $response = fetch_text($url, $max_bytes, $accept);

    if (isset($response['error']))
        return $response;

    return ['data' => json_decode($response['body'], true), 'http_code' => $response['http_code']];
}

// Loads a small answer of a https address, at most $max_bytes. $accept only comes from fixed strings in the code.
// Returns body, http_code and effective_url (where the answer finally came from), or an error.
function fetch_text($url, $max_bytes, $accept = '') {
    $escaped_accept = quote_shell_arg("Accept: {$accept}");
    $accept_option = $accept !== '' ? " -H {$escaped_accept}" : '';
    $temp_file = tempnam(get_temp_base_dir(), 'fetch_');
    $curl_options = "--max-time 60 --max-filesize {$max_bytes}{$accept_option}";
    $error = run_curl($url, $temp_file, $curl_options, '', $http_code, $effective_url);
    $body = $error === null ? (string)@file_get_contents($temp_file) : '';
    @unlink($temp_file);

    if ($error !== null)
        return ['error' => $error];

    return ['body' => $body, 'http_code' => $http_code, 'effective_url' => $effective_url];
}

// Runs curl for a https address, returns an error message or null.
// $step_path is the full path of the tool whose download this is, its progress is then pushed to the pages.
// $http_code and $effective_url receive the http status and the final address.
// $extra_options only comes from fixed strings in the code, never from a request.
function run_curl($url, $output_path, $extra_options, $step_path, &$http_code, &$effective_url = null) {
    $http_code = 0;
    $effective_url = $url;

    // Only plain https addresses without spaces, quotes, backticks or backslashes, on top of the quoting below
    if (preg_match('#^https://[^\s\'"`\\\\]+$#D', $url) !== 1)
        return 'The address is not a valid https url.';

    $curl_path = is_executable('/usr/bin/curl') ? '/usr/bin/curl' : 'curl';
    $escaped_output = quote_shell_arg($output_path);
    $escaped_url = quote_shell_arg($url);

    // https only, also across redirects. -sS hides the progress but keeps errors, -L follows redirects,
    // -A sets a user agent (the GitHub API refuses requests without one), -w prints status and final address.
    $options = "-sS -L --proto =https --proto-redir =https --max-redirs 5 --connect-timeout 15 -A custom-cli-tools";
    $write_out = "-w '%{http_code}|%{url_effective}'";
    $command = "{$curl_path} {$options} {$extra_options} -o {$escaped_output} {$write_out} {$escaped_url} 2>&1";

    $process = proc_open($command, [1 => ['pipe', 'w']], $pipes);
    if (!is_resource($process))
        return 'curl could not be started.';

    // curl only writes when it ends. Every half second without output pushes the download progress.
    // The end of the output wakes the wait at once, so a short request is not slowed down.
    $raw_output = '';

    while (!feof($pipes[1])) {
        $read = [$pipes[1]];
        $none = null;

        if (stream_select($read, $none, $none, 0, 500000) > 0)
            $raw_output .= (string)fread($pipes[1], 8192);
        elseif ($step_path !== '')
            publish_update_step($step_path);
    }

    fclose($pipes[1]);
    $exit_code = proc_close($process);
    $output = explode("\n", rtrim($raw_output, "\n"));

    // The -w part is the last line, error messages of -S come before it
    if (preg_match('/^(\d{3})\|(https:\/\/.+)$/D', (string)end($output), $matches) === 1) {
        $http_code = (int)$matches[1];
        $effective_url = $matches[2];
        array_pop($output);
    }

    if ($exit_code === 0)
        return null;

    // 22 comes from --fail, which downloads pass, so an error page is never saved as the file
    $curl_errors = [
        6 => 'The host could not be found.',
        7 => 'The connection was refused.',
        22 => "The server answered with HTTP {$http_code}.",
        28 => 'The connection timed out.',
        35 => 'The secure connection failed.',
        60 => 'The certificate of the server is not trusted.',
        63 => 'The file is larger than announced.'
    ];

    return $curl_errors[$exit_code] ?? (trim(implode(' ', $output)) ?: "curl failed with exit code {$exit_code}.");
}