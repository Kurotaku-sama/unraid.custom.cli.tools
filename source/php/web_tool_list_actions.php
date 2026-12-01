<?
// Endpoint of js/tool_list.js and js/tool_register.js: lists every tool of the configured folders, saves, deletes and
// updates one, and registers a file or folder copied into a tool folder by hand

require_once __DIR__ . '/helper_basics.php';
require_once __DIR__ . '/helper_links.php';
require_once __DIR__ . '/helper_bundles.php';
require_once __DIR__ . '/helper_releases.php';
require_once __DIR__ . '/helper_updates.php';
require_once __DIR__ . '/helper_appimages.php';
require_once __DIR__ . '/helper_update_scripts.php';

switch (get_post_text('action', 'get_tool_list')) {
    case 'get_tool_list':
        send_json(handle_get_tool_list());

    case 'save_tool_data':
        send_json(handle_save_tool_data());

    case 'delete_tool':
        send_json(handle_delete_tool());

    case 'update_single':
        send_json(handle_update_single());

    case 'get_register_options':
        send_json(handle_get_register_options());

    case 'register_tool':
        send_json(handle_register_tool());

    default:
        send_error('Unknown action.');
}

// Lists every file of the configured folders with its stored settings, plus every entry whose file is missing
function handle_get_tool_list() {
    $all_tools = [];
    $tool_data = load_json(tools_file);
    $configured_dirs = array_keys($tool_data);

    // The tools the last update check found a newer version for, by "folder/name"
    $update_status = json_decode((string)@file_get_contents(get_update_status_path()), true);
    if (!is_array($update_status))
        $update_status = [];

    // First pass: every file that is really in a configured folder
    foreach ($configured_dirs as $dir) {
        foreach (list_directory_entries($dir) as $file) {
            $meta = $tool_data[$dir][$file] ?? null;
            $full_path = "{$dir}/{$file}";
            $is_bundle = is_bundle_entry($meta);

            // Hidden files (e.g. .DS_Store) only show when they have an entry, so a registered one never vanishes.
            // Unsafe names and half moved uploads stay hidden as well.
            $is_hidden_unregistered = strpos($file, '.') === 0 && $meta === null;

            if (!is_safe_filename($file) || strpos($file, '.ub_part_') === 0 || $is_hidden_unregistered)
                continue;

            // A registered tool bundle whose folder is missing is listed by the second pass
            if ($is_bundle && !entry_source_exists($dir, $file, $meta))
                continue;

            // A folder without an entry was copied in by hand. It shows once it holds anything, a link is never one.
            $is_unregistered_folder = $meta === null && is_dir($full_path) && !is_link($full_path);

            if ($is_unregistered_folder && count(list_directory_entries($full_path)) === 0)
                continue;

            if (!$is_bundle && !$is_unregistered_folder && !is_file($full_path))
                continue;

            $size_bytes = $is_bundle ? (int)($meta['meta']['folder_size'] ?? 0) : (@filesize($full_path) ?: 0);

            // The size of an unregistered folder is only counted once it is registered
            if ($is_unregistered_folder)
                $size_bytes = 0;

            $mtime = @filemtime($full_path) ?: 0;

            $row = [
                'filename' => $file,
                'size' => format_file_size($size_bytes),
                'size_bytes' => $size_bytes,
                'date' => date("Y-m-d H:i:s", $mtime),
                'mtime' => $mtime,
                'timestamp_added' => $meta['meta']['timestamp_added'] ?? $mtime,
                'path' => $dir,
                'file_exists' => true,
                'has_entry' => $meta !== null,
                // A file that is not registered yet has no commands to check
                'link_problems' => $meta !== null ? get_entry_link_problems($dir, $file, $meta) : [],
                'update_available' => (string)($update_status["{$dir}/{$file}"]['latest'] ?? ''),
                // Filled into the release file field of a tool when a release source is chosen
                'suggested_asset' => $is_bundle ? '' : get_version_signature($file),
                // The Update button shows when the tool is enabled and its update source is set up completely
                'can_update' => $meta !== null && is_entry_enabled($meta['settings'] ?? [])
                    && get_update_method($file, $meta) !== null
            ];

            // The programs and folders inside an archive are offered in the dropdowns of its item
            if ($is_bundle) {
                $scan = scan_bundle_tree($full_path);
                $row['archive_file'] = (string)($meta['meta']['archive_file'] ?? '');
                $row['executables'] = $scan['executables'];
                $row['folders'] = $scan['folders'];
            }

            $row = array_merge($row, get_entry_list_fields($meta ?? []));

            // Without an entry a folder still is a tool bundle to be
            if ($is_unregistered_folder)
                $row['type'] = 'bundle';

            $all_tools[] = $row;
        }
    }

    // Second pass: every entry whose file is missing, shown red instead of hidden
    foreach ($tool_data as $dir => $files) {
        foreach ($files as $file => $meta) {
            // A file name that looks like a number is an integer key in PHP, the JS expects a string
            $file = (string)$file;

            if (entry_source_exists($dir, $file, $meta))
                continue;

            $all_tools[] = array_merge([
                'filename' => $file,
                'size' => null,
                'size_bytes' => null,
                'date' => null,
                'mtime' => null,
                'timestamp_added' => $meta['meta']['timestamp_added'] ?? null,
                'path' => $dir,
                'file_exists' => false,
                'has_entry' => true,
                'archive_file' => (string)($meta['meta']['archive_file'] ?? ''),
                'executables' => [],
                'folders' => [],
                'suggested_asset' => '',
                'can_update' => false
            ], get_entry_list_fields($meta));
        }
    }

    // Names sort the way the list shows them, by the display name where one is set.
    // Rows without a size or date count as 0.
    $cfg = parse_plugin_cfg(plugin_name);
    $sort_order = $cfg['tool_sort_order'] ?? 'name';
    $shown_name = fn($tool) => $tool['display_name'] !== '' ? $tool['display_name'] : $tool['filename'];

    usort($all_tools, function($a, $b) use ($sort_order, $shown_name) {
        if ($sort_order === 'path_name')
            return compare_names($a['path'], $b['path']) ?: compare_names($shown_name($a), $shown_name($b));

        if ($sort_order === 'date_added')
            return ($a['timestamp_added'] ?? 0) <=> ($b['timestamp_added'] ?? 0);

        if ($sort_order === 'size')
            return ($a['size_bytes'] ?? 0) <=> ($b['size_bytes'] ?? 0);

        if ($sort_order === 'modified')
            return ($a['mtime'] ?? 0) <=> ($b['mtime'] ?? 0);

        return compare_names($shown_name($a), $shown_name($b));
    });

    if (($cfg['tool_sort_direction'] ?? 'asc') === 'desc')
        $all_tools = array_reverse($all_tools);

    return ['success' => true, 'tools' => $all_tools];
}

// The stored settings of an entry with defaults, the part every list row has in common, flat as the page reads them.
// The fields of tool bundles are always there, a file has them empty.
function get_entry_list_fields($meta) {
    $settings = $meta['settings'] ?? [];

    return [
        'type' => is_bundle_entry($meta) ? 'bundle' : 'file',
        'display_name' => (string)($settings['display_name'] ?? ''),
        'enabled' => is_entry_enabled($settings),
        'commands' => get_tool_commands($meta),
        'library_folder' => (string)($settings['library_folder'] ?? ''),
        'environment' => (string)($settings['environment'] ?? ''),
        'notes' => (string)($settings['notes'] ?? ''),
        'update_provider' => (string)($settings['update_provider'] ?? ''),
        'update_param' => (string)($settings['update_param'] ?? ''),
        'update_source' => (string)($settings['update_source'] ?? ''),
        'update_asset' => (string)($settings['update_asset'] ?? ''),
        'update_prerelease' => filter_var($settings['update_prerelease'] ?? false, FILTER_VALIDATE_BOOLEAN),
        'update_automatic' => is_update_automatic_enabled($settings),
        'update_skip_running' => is_skip_running_enabled($settings, is_bundle_entry($meta)),
        'tags' => $meta['tags'] ?? [],
        'update_info' => (string)($meta['meta']['update_info'] ?? '')
    ] + get_update_script_settings($settings);
}

// Saves the settings of one tool. A save from a browser tab with outdated data is refused.
function handle_save_tool_data() {
    $file_name = basename(get_post_text('file_name'));
    $target_path = rtrim(get_post_text('target_path'), '/');
    $settings = $_POST['settings'] ?? null;
    $original_entry = json_decode(get_post_text('original_entry'), true);

    if (!is_array($original_entry))
        $original_entry = ['has_entry' => false];

    if (!is_safe_filename($file_name))
        send_error('Invalid file name.');

    if (!is_array($settings))
        send_error('Invalid settings.');

    // Every text field is stored without space around it. Anything that is no text is refused below.
    $notes = is_string($settings['notes'] ?? null) ? trim($settings['notes']) : ($settings['notes'] ?? '');
    $notes_error = validate_notes($notes);

    if ($notes_error !== null)
        send_error($notes_error);

    $display_name = is_string($settings['display_name'] ?? null) ? trim($settings['display_name']) : '';
    $display_name_error = validate_display_name($display_name);

    if ($display_name_error !== null)
        send_error($display_name_error);

    // Every line is checked, the whole save stops at the first one that is no NAME=value
    $environment = parse_environment(trim((string)($settings['environment'] ?? '')));

    if ($environment['error'] !== null)
        send_error($environment['error']);

    // The update scripts are checked before any lock is taken, bash takes a moment.
    // An error stops the whole save. The typed text stays in its field to be fixed, the stored settings stay.
    $script_labels = ['pre_update_script' => 'pre update script', 'post_update_script' => 'post update script'];

    foreach ($script_labels as $key => $label) {
        $script = is_string($settings[$key] ?? null) ? normalize_command_text($settings[$key]) : '';
        $script_error = $script !== '' ? validate_command_text($script) : null;

        // A script with its own shebang runs in another interpreter, bash cannot check it
        if ($script !== '' && $script_error === null && strpos($script, '#!') !== 0)
            $script_error = check_bash_syntax($script, 0);

        if ($script_error !== null)
            send_error("The {$label} has an error, nothing was saved:\n{$script_error}");
    }

    $tool_data = open_locked_json(tools_file, $handle);
    if ($tool_data === null)
        send_error('Could not open JSON file.');

    // Checked against the data read under the lock, so a folder removed in the meantime is always caught
    if (!array_key_exists($target_path, $tool_data))
        send_json(['success' => false, 'conflict' => true, 'error' => 'This folder was removed by another session, please reload the page.']);

    $existing_entry = $tool_data[$target_path][$file_name] ?? null;

    // Only registered tools are saved, a file or folder copied in by hand is registered with its Register button
    if ($existing_entry === null)
        send_json(['success' => false, 'conflict' => true, 'error' => 'This tool is not registered, please reload the page.']);

    // The browser sends the entry as it knew it, any difference means another tab changed it
    $original_has_entry = filter_var($original_entry['has_entry'] ?? false, FILTER_VALIDATE_BOOLEAN);
    $is_changed = $original_has_entry !== ($existing_entry !== null);

    // The browser knows the entry flat, as the list sends it, so it is brought into the stored form first
    $original_as_stored = [
        'type' => (string)($original_entry['type'] ?? 'file'),
        'settings' => $original_entry,
        'tags' => $original_entry['tags'] ?? []
    ];

    if (!$is_changed && $existing_entry !== null)
        $is_changed = get_entry_snapshot($original_as_stored) !== get_entry_snapshot($existing_entry);

    if ($is_changed)
        send_json(['success' => false, 'conflict' => true, 'error' => 'This tool was changed or removed by another session, please reload the page.']);

    // The shown name (display name, otherwise file name) tells the tools apart in the list, in notifications and in
    // run_updates.php, so two enabled tools never share one. A tool whose name is taken is saved anyway, but disabled.
    $problems = [];
    $shown_name = $display_name !== '' ? $display_name : $file_name;
    $collision = find_shown_name_collision($shown_name, $tool_data, $target_path, $file_name);

    if (is_entry_enabled($settings) && $collision !== null) {
        $settings['enabled'] = false;
        $problems[] = "Saved, but disabled: '{$shown_name}' is already the name of the enabled tool '{$collision['file']}' in '{$collision['path']}'. Give this one a display name to enable it.";
    }

    // Lock order is tools.json first, then commands.json, the command endpoint follows the same order
    $command_data = load_json(commands_file);

    // Everything both save steps need, the posted values next to the stored data
    $form = [
        'settings' => $settings,
        'notes' => $notes,
        'display_name' => $display_name,
        'environment' => $environment['text'],
        'problems' => $problems
    ];

    if (is_bundle_entry($existing_entry))
        return save_tool_bundle($handle, $tool_data, $command_data, $target_path, $file_name, $form);

    return save_file_tool($handle, $tool_data, $command_data, $target_path, $file_name, $form);
}

// Brings an entry into the form that is compared. The snapshot of the browser and the stored entry take the same steps.
function get_entry_snapshot($entry) {
    $settings = $entry['settings'] ?? [];

    return [
        'type' => is_bundle_entry($entry) ? 'bundle' : 'file',
        'display_name' => (string)($settings['display_name'] ?? ''),
        'enabled' => is_entry_enabled($settings),
        'commands' => get_tool_commands($entry),
        'library_folder' => (string)($settings['library_folder'] ?? ''),
        'environment' => (string)($settings['environment'] ?? ''),
        'notes' => (string)($settings['notes'] ?? ''),
        'update_provider' => (string)($settings['update_provider'] ?? ''),
        'update_param' => trim((string)($settings['update_param'] ?? '')),
        'update_source' => (string)($settings['update_source'] ?? ''),
        'update_asset' => (string)($settings['update_asset'] ?? ''),
        'update_prerelease' => filter_var($settings['update_prerelease'] ?? false, FILTER_VALIDATE_BOOLEAN),
        'update_automatic' => is_update_automatic_enabled($settings),
        'update_skip_running' => is_skip_running_enabled($settings, is_bundle_entry($entry)),
        // Tag order does not matter for equality
        'tags' => normalize_tag_ids($entry['tags'] ?? [])
    ] + get_update_script_settings($settings);
}

// Saves a tool bundle: its commands, library folder and release source. The caller holds the lock of tools.json.
function save_tool_bundle($handle, $tool_data, $command_data, $target_path, $folder_name, $form) {
    $built = build_bundle_entry($tool_data, $command_data, $target_path, $folder_name, $form);
    $tool_data[$target_path][$folder_name] = $built['entry'];
    $saved_settings = $built['entry']['settings'];

    if (!write_json(tools_file, $tool_data))
        send_error('Could not write the configuration, nothing was changed.');

    $sync_errors = sync_entry_links($target_path, $folder_name, $tool_data);
    release_lock($handle);

    // The checks start the system's loader for every program, so they run after the lock is released
    $bundle_root = "{$target_path}/{$folder_name}";
    $warnings = [];

    if (is_dir($bundle_root))
        $warnings = check_bundle_commands($bundle_root, $saved_settings['commands'], $saved_settings['library_folder']);

    // The stored values go back in the form the inputs of the page use
    return [
        'success' => true,
        'saved' => [
            'display_name' => $saved_settings['display_name'],
            'enabled' => $saved_settings['enabled'],
            'commands' => json_encode($saved_settings['commands'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'library_folder' => $saved_settings['library_folder'],
            'environment' => $saved_settings['environment'],
            'notes' => $saved_settings['notes'],
            'update_provider' => $saved_settings['update_provider'],
            'update_source' => $saved_settings['update_source'],
            'update_asset' => $saved_settings['update_asset'],
            'update_prerelease' => $saved_settings['update_prerelease'] ? 'true' : 'false',
            'update_automatic' => $saved_settings['update_automatic'] ? 'true' : 'false',
            'update_skip_running' => $saved_settings['update_skip_running'] ? 'true' : 'false',
            'pre_update_script' => $saved_settings['pre_update_script'],
            'pre_update_failure' => $saved_settings['pre_update_failure'],
            'post_update_script' => $saved_settings['post_update_script'],
            'post_update_condition' => $saved_settings['post_update_condition'],
            'update_script_timeout' => (string)$saved_settings['update_script_timeout']
        ],
        'rejected_names' => $built['rejected'],
        'problems' => $built['problems'],
        'warnings' => $warnings,
        'sync_errors' => $sync_errors
    ];
}

// Builds the stored entry of a tool bundle from the posted settings, every value is checked on its own.
// An unusable value keeps its stored state and adds a problem, an unusable command is left out.
// Returns the entry, the problems and the rejected command names.
function build_bundle_entry($tool_data, $command_data, $target_path, $folder_name, $form) {
    $existing_entry = $tool_data[$target_path][$folder_name];
    $settings = $form['settings'];
    $bundle_root = "{$target_path}/{$folder_name}";
    $real_root = realpath($bundle_root);
    $is_enabled = is_entry_enabled($settings);
    $problems = $form['problems'];

    // The commands arrive as a JSON list of { name, path }, written by the rows of the tool list
    $posted_commands = json_decode((string)($settings['commands'] ?? '[]'), true);
    $commands = [];
    $seen_names = [];

    foreach (is_array($posted_commands) ? $posted_commands : [] as $command) {
        if (!is_array($command))
            continue;

        $name = trim((string)($command['name'] ?? ''));
        $path = trim((string)($command['path'] ?? ''));

        // A row the person added but left empty is ignored
        if ($name === '' && $path === '')
            continue;

        if ($name !== '' && isset($seen_names[$name])) {
            $problems[] = "'{$name}' is used by more than one command.";
            continue;
        }

        // A command without a name is named by its program in messages
        $label = $name !== '' ? "'{$name}'" : "The command of '{$path}'";

        // A command without a program (Unset) keeps its name for later, it claims no name and gets no wrapper
        if ($path === '') {
            if (!is_valid_call_param_name($name)) {
                $problems[] = "'{$name}' contains characters that are not allowed, only letters, numbers, underscores and hyphens are.";
                continue;
            }

            $seen_names[$name] = true;
            $commands[] = ['name' => $name, 'path' => ''];
            continue;
        }

        if (!is_valid_bundle_relative_path($path)) {
            $problems[] = "{$label}: the program path is not valid.";
            continue;
        }

        // While the folder is reachable the program must really lie inside, a link must not lead out
        if ($real_root !== false) {
            $real_path = realpath("{$bundle_root}/{$path}");

            if ($real_path === false || !is_file($real_path) || !is_path_inside_root($real_path, $real_root)) {
                $problems[] = "{$label}: the program '{$path}' does not exist in this folder.";
                continue;
            }
        }

        // A command without a name keeps its program for later and claims no name until it gets one
        if ($name !== '')
            $seen_names[$name] = true;

        $commands[] = ['name' => $name, 'path' => $path];
    }

    // Only active commands (name and program) claim a name, the waiting ones were checked above
    $is_active = fn($command) => $command['name'] !== '' && $command['path'] !== '';
    $active_names = array_column(array_filter($commands, $is_active), 'name');
    $name_check = check_call_params($target_path, $folder_name, $active_names, $is_enabled, $tool_data, $command_data);
    $accepted_names = array_flip($name_check['accepted']);

    // Keeps every waiting command and every active one whose name was accepted
    $commands = array_values(array_filter($commands, fn($command) => !$is_active($command) || isset($accepted_names[$command['name']])));

    $library_folder = trim((string)($settings['library_folder'] ?? ''));

    if ($library_folder !== '') {
        $is_valid_folder = is_valid_bundle_relative_path($library_folder);

        if ($is_valid_folder && $real_root !== false) {
            $real_library = realpath("{$bundle_root}/{$library_folder}");
            $is_valid_folder = $real_library !== false
                && is_dir($real_library)
                && is_path_inside_root($real_library, $real_root);
        }

        if (!$is_valid_folder) {
            $problems[] = "The library folder '{$library_folder}' does not exist in this folder.";
            $library_folder = (string)($existing_entry['settings']['library_folder'] ?? '');
        }
    }

    $updates = read_update_settings($settings, $existing_entry['settings'] ?? [], array_keys(release_update_providers), $problems);

    // The settings are written as a whole in their fixed order, type, tags and meta stay as they are
    $entry = [
        'type' => 'bundle',
        'settings' => [
            'display_name' => $form['display_name'],
            'enabled' => $is_enabled,
            'commands' => $commands,
            'library_folder' => $library_folder,
            'environment' => $form['environment'],
            'notes' => $form['notes'],
            'update_provider' => $updates['update_provider'],
            'update_source' => $updates['update_source'],
            'update_asset' => $updates['update_asset'],
            'update_prerelease' => $updates['update_prerelease'],
            'update_automatic' => is_update_automatic_enabled($settings),
            'update_skip_running' => is_skip_running_enabled($settings, true),
            'pre_update_script' => $updates['pre_update_script'],
            'pre_update_failure' => $updates['pre_update_failure'],
            'post_update_script' => $updates['post_update_script'],
            'post_update_condition' => $updates['post_update_condition'],
            'update_script_timeout' => $updates['update_script_timeout']
        ],
        'tags' => $existing_entry['tags'] ?? [],
        'meta' => $existing_entry['meta'] ?? []
    ];

    return ['entry' => $entry, 'problems' => $problems, 'rejected' => $name_check['rejected']];
}

// Saves a tool: its command names and update arguments. The caller holds the lock of tools.json.
function save_file_tool($handle, $tool_data, $command_data, $target_path, $file_name, $form) {
    $existing_entry = $tool_data[$target_path][$file_name] ?? null;
    $settings = $form['settings'];
    $notes = $form['notes'];
    $display_name = $form['display_name'];

    // The commands arrive as a JSON list of { name }, written by the rows of the tool list
    $posted_commands = json_decode((string)($settings['commands'] ?? '[]'), true);
    $requested_names = [];
    $problems = $form['problems'];

    foreach (is_array($posted_commands) ? $posted_commands : [] as $command) {
        $name = is_array($command) ? trim((string)($command['name'] ?? '')) : '';

        // A row the person added but left empty is ignored
        if ($name === '')
            continue;

        if (in_array($name, $requested_names, true)) {
            $problems[] = "'{$name}' is used by more than one command.";
            continue;
        }

        $requested_names[] = $name;
    }

    // Every save checks each name again. A name that became unusable is dropped instead of linked,
    // the entry keeps its enabled state and stores only the usable names.
    $is_enabled = is_entry_enabled($settings);
    $name_check = check_call_params($target_path, $file_name, $requested_names, $is_enabled, $tool_data, $command_data);
    $commands = [];

    foreach ($name_check['accepted'] as $name)
        $commands[] = ['name' => $name];

    // Python and shell scripts run through a wrapper and are never updated, they keep no update settings.
    // A file can update through an update command, a release source or, as an AppImage, its update information.
    $is_script = get_script_type($file_name) !== null;
    $update_sources = $is_script ? [] : array_merge(['command', 'appimage'], array_keys(release_update_providers));
    $updates = read_update_settings($settings, $existing_entry['settings'] ?? [], $update_sources, $problems);
    $update_param = $is_script ? '' : trim((string)($settings['update_param'] ?? ''));

    if ($update_param !== '' && !is_valid_update_param($update_param)) {
        $problems[] = 'Invalid update parameter: only letters, numbers, spaces and . - _ / = : , are allowed.';
        $update_param = trim($existing_entry['settings']['update_param'] ?? '');
    }

    // Entry keys are always written in this order.
    // The meta (update information, release marker) stays, the update information is read again below.
    $saved_entry = [
        'type' => 'file',
        'settings' => [
            'display_name' => $display_name,
            'enabled' => $is_enabled,
            'commands' => $commands,
            'environment' => $form['environment'],
            'notes' => $notes,
            'update_provider' => $updates['update_provider'],
            'update_param' => $update_param,
            'update_source' => $updates['update_source'],
            'update_asset' => $updates['update_asset'],
            'update_prerelease' => $updates['update_prerelease'],
            'update_automatic' => is_update_automatic_enabled($settings),
            'update_skip_running' => is_skip_running_enabled($settings, false),
            'pre_update_script' => $updates['pre_update_script'],
            'pre_update_failure' => $updates['pre_update_failure'],
            'post_update_script' => $updates['post_update_script'],
            'post_update_condition' => $updates['post_update_condition'],
            'update_script_timeout' => $updates['update_script_timeout']
        ],
        'tags' => $existing_entry['tags'] ?? [],
        'meta' => $existing_entry['meta'] ?? []
    ];

    // The update information is read from the file again on every save, so a file replaced by hand is never
    // out of date
    $saved_entry = with_update_info($saved_entry, "{$target_path}/{$file_name}");

    $tool_data[$target_path][$file_name] = $saved_entry;

    if (!write_json(tools_file, $tool_data))
        send_error('Could not write the configuration, nothing was changed.');

    // The wrappers follow the saved settings inside the same lock, no other request can come in between
    $sync_errors = sync_entry_links($target_path, $file_name, $tool_data);
    release_lock($handle);

    // The stored values go back to the page, the commands may differ from what was typed
    return [
        'success' => true,
        'saved' => [
            'display_name' => $display_name,
            'enabled' => $is_enabled,
            'commands' => json_encode($commands, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'update_provider' => $saved_entry['settings']['update_provider'],
            'update_param' => $update_param,
            'update_source' => $updates['update_source'],
            'update_asset' => $updates['update_asset'],
            'update_prerelease' => $updates['update_prerelease'] ? 'true' : 'false',
            'update_automatic' => $saved_entry['settings']['update_automatic'] ? 'true' : 'false',
            'update_skip_running' => $saved_entry['settings']['update_skip_running'] ? 'true' : 'false',
            'pre_update_script' => $updates['pre_update_script'],
            'pre_update_failure' => $updates['pre_update_failure'],
            'post_update_script' => $updates['post_update_script'],
            'post_update_condition' => $updates['post_update_condition'],
            'update_script_timeout' => (string)$updates['update_script_timeout'],
            'environment' => $form['environment'],
            'notes' => $notes
        ],
        'rejected_names' => $name_check['rejected'],
        'problems' => $problems,
        'sync_errors' => $sync_errors
    ];
}

// Reads the update source, the release settings and the update scripts of a tool from the posted settings.
// $allowed_sources are the update sources this kind of tool can use, "" (none) is always allowed.
// An unusable value keeps its stored state from $stored_settings and adds a problem to $problems.
function read_update_settings($settings, $stored_settings, $allowed_sources, &$problems) {
    $update_provider = trim((string)($settings['update_provider'] ?? ''));

    if ($update_provider !== '' && !in_array($update_provider, $allowed_sources, true)) {
        $problems[] = 'The update source is not supported for this tool.';
        $update_provider = (string)($stored_settings['update_provider'] ?? '');
    }

    // The repository is stored as "https://host/path", whichever accepted form was typed.
    // Another update source keeps the stored repository, so switching back finds every value again.
    // The other release settings are kept the same way below.
    $update_source_input = trim((string)($settings['update_source'] ?? ''));

    if (!is_valid_update_provider($update_provider))
        $update_source = (string)($stored_settings['update_source'] ?? '');
    elseif ($update_source_input === '')
        $update_source = '';
    else
        $update_source = normalize_update_source($update_provider, $update_source_input);

    if ($update_source === null) {
        $provider_name = release_update_providers[$update_provider];
        $problems[] = "The {$provider_name} repository must look like owner/repo or https://host/owner/repo.";
        $update_source = (string)($stored_settings['update_source'] ?? '');
    }

    $update_asset = trim((string)($settings['update_asset'] ?? ''));

    if ($update_asset !== '' && !is_valid_asset_pattern($update_asset)) {
        $problems[] = 'The file pattern must be a file name, # stands for a version number, * for any text and ? for one character.';
        $update_asset = (string)($stored_settings['update_asset'] ?? '');
    }

    // The update scripts were checked by handle_save_tool_data() before the lock was taken.
    // They only belong to tools that can update, scripts (.sh, .py) never get any.
    $scripts = [];

    foreach (['pre_update_script', 'post_update_script'] as $key) {
        $script = is_string($settings[$key] ?? null) ? normalize_command_text($settings[$key]) : '';
        $scripts[$key] = empty($allowed_sources) ? '' : $script;
    }

    // The time limit arrives as text from its dropdown, an unknown choice falls back to the default
    $timeout_text = is_string($settings['update_script_timeout'] ?? null) ? $settings['update_script_timeout'] : '';
    $choices = get_update_script_settings([
        'pre_update_failure' => $settings['pre_update_failure'] ?? '',
        'post_update_condition' => $settings['post_update_condition'] ?? '',
        'update_script_timeout' => ctype_digit($timeout_text) ? (int)$timeout_text : -1
    ]);

    return [
        'update_provider' => $update_provider,
        'update_source' => $update_source,
        'update_asset' => $update_asset,
        'update_prerelease' => filter_var($settings['update_prerelease'] ?? false, FILTER_VALIDATE_BOOLEAN),
        'pre_update_script' => $scripts['pre_update_script'],
        'pre_update_failure' => $choices['pre_update_failure'],
        'post_update_script' => $scripts['post_update_script'],
        'post_update_condition' => $choices['post_update_condition'],
        'update_script_timeout' => $choices['update_script_timeout']
    ];
}

// Splits the requested command names into the ones that can be stored and the reasons for the others.
// Names are only checked against other tools, custom commands and the system while the entry is enabled.
// The current path and file name may also name the folder of a tool bundle.
function check_call_params($current_path, $current_filename, $names, $is_enabled, $tool_data, $command_data) {
    $accepted = [];
    $rejected = [];
    $source_path = "{$current_path}/{$current_filename}";

    foreach ($names as $name) {
        if (!is_valid_call_param_name($name)) {
            $rejected[] = "'{$name}' contains characters that are not allowed, only letters, numbers, underscores and hyphens are.";
            continue;
        }

        // A disabled entry gets no wrapper, its names are checked again once it is enabled
        if (!$is_enabled) {
            $accepted[] = $name;
            continue;
        }

        $collision = find_tool_call_param_collision($name, $tool_data, $current_path, $current_filename);
        if ($collision !== null) {
            $rejected[] = "'{$name}' is already used by '{$collision['file']}' in '{$collision['path']}'.";
            continue;
        }

        if (find_command_name_collision($name, $command_data, '') !== null) {
            $rejected[] = "'{$name}' is already used by a custom command.";
            continue;
        }

        // The entry's own wrapper is no collision, otherwise keeping a name would clash with itself
        $link_path = "/usr/bin/{$name}";
        $is_taken = file_exists($link_path) || is_link($link_path);
        $is_taken_by_other = $is_taken && !is_link_owned_by_entry($link_path, $source_path);

        if ($is_taken_by_other || find_system_command_path($name) !== null) {
            $rejected[] = "'{$name}' is a protected system command.";
            continue;
        }

        $accepted[] = $name;
    }

    return ['accepted' => $accepted, 'rejected' => $rejected];
}

// Deletes a tool: its file or bundle folder, its wrappers and its entry
function handle_delete_tool() {
    $file_name = basename(get_post_text('file_name'));
    $target_path = rtrim(get_post_text('target_path'), '/');
    $full_path = "{$target_path}/{$file_name}";

    if (!is_safe_filename($file_name))
        send_error('Invalid file name.');

    $tool_data = open_locked_json(tools_file, $handle);
    if ($tool_data === null)
        send_error('Could not open JSON file.');

    // Only configured folders, this keeps the delete below confined even for files without an entry
    if (!array_key_exists($target_path, $tool_data))
        send_json(['success' => false, 'conflict' => true, 'error' => 'This folder was removed by another session, please reload the page.']);

    // Files and folders without an entry can be deleted as well, so a tool only counts as removed when neither is left
    $has_entry = isset($tool_data[$target_path][$file_name]);
    $is_unregistered_folder = !$has_entry && is_dir($full_path) && !is_link($full_path);

    if (!$has_entry && !$is_unregistered_folder && !is_file($full_path))
        send_json(['success' => false, 'conflict' => true, 'error' => 'This tool was already removed, please reload the page.']);

    // A bundle folder goes with everything inside, a link in its place is removed and never followed
    $is_bundle = $is_unregistered_folder || is_bundle_entry($tool_data[$target_path][$file_name] ?? null);

    if ($is_bundle && (file_exists($full_path) || is_link($full_path)) && !remove_tree($full_path))
        send_error('Could not delete the whole folder, check file permissions.');

    if (!$is_bundle && file_exists($full_path) && !unlink($full_path))
        send_error('Could not delete the physical file, check file permissions.');

    remove_links_for_sources([$full_path]);

    // The folder key stays even when empty, folders are managed in the Folder Settings
    unset($tool_data[$target_path][$file_name]);

    if (!write_locked_json($handle, tools_file, $tool_data))
        send_error('The file was deleted but the configuration could not be written, remove the leftover entry under Orphaned Entries.');

    // A check result of the deleted tool would mark a new tool of the same name
    clear_update_status($target_path, $file_name);

    return ['success' => true];
}

// Runs the update of one tool, its Update button
function handle_update_single() {
    // Neither the time limit nor a closed browser tab may cut an update off halfway
    set_time_limit(0);
    ignore_user_abort(true);

    $filename = basename(get_post_text('filename'));
    $target_path = rtrim(get_post_text('target_path'), '/');
    $meta = load_json(tools_file)[$target_path][$filename] ?? null;

    // The JS shows the text under "output" for this action
    if ($meta === null || get_update_method($filename, $meta) === null)
        send_error("Error: No update command, AppImage update information or release update source for '{$filename}'.", 'output');

    if (!is_entry_enabled($meta['settings'] ?? []))
        send_error("Error: '{$filename}' is disabled, updates are not run for disabled tools.", 'output');

    $result = execute_update_with_scripts($target_path, $filename, $meta);

    // A tool that was updated has no pending update anymore, whatever its post update script does afterwards
    if ($result['success'])
        clear_update_status($target_path, $filename);

    // The button shows the whole output, so it waits for the post update script
    $result = finish_post_script($result, true);

    return [
        'success' => $result['success'],
        'skipped' => !empty($result['skipped']),
        'output' => $result['output'],
        'command' => $result['command'],
        'exit_code' => $result['exit_code']
    ];
}

// Tells how a file or folder copied in by hand can be registered: whether it is a folder and which registered tools
// it could be another version of, compared by their names without version numbers
function handle_get_register_options() {
    $file_name = basename(get_post_text('file_name'));
    $target_path = rtrim(get_post_text('target_path'), '/');
    $tool_data = load_json(tools_file);
    $is_folder = stop_on_register_source_error($tool_data, $target_path, $file_name);

    // A folder is matched against the tool bundles, a file against the tools that are single files
    $candidates = [];

    if (!$is_folder)
        $candidates = list_file_version_candidates($tool_data, $target_path, $file_name);
    else
        foreach (list_bundle_replace_candidates($tool_data, $target_path, $file_name) as $candidate)
            if ($candidate['is_match'])
                $candidates[] = $candidate;

    return ['success' => true, 'is_folder' => $is_folder, 'candidates' => $candidates];
}

// Ends the request when the file or folder cannot be registered, returns whether it is a folder.
// It must lie in a configured folder, have no entry yet and still be there. A link to a folder is never registered.
function stop_on_register_source_error($tool_data, $target_path, $file_name) {
    $full_path = "{$target_path}/{$file_name}";

    if (!is_safe_filename($file_name) || strpos($file_name, '.') === 0)
        send_error('Invalid file name.');

    if (!array_key_exists($target_path, $tool_data))
        send_json(['success' => false, 'conflict' => true, 'error' => 'This folder was removed by another session, please reload the page.']);

    if (isset($tool_data[$target_path][$file_name]))
        send_json(['success' => false, 'conflict' => true, 'error' => 'This tool is already registered, please reload the page.']);

    $is_folder = is_dir($full_path) && !is_link($full_path);

    if (!$is_folder && !is_file($full_path))
        send_json(['success' => false, 'conflict' => true, 'error' => 'This file no longer exists, please reload the page.']);

    return $is_folder;
}

// Registers a file or folder copied in by hand, like an upload or an extracted archive would.
// With replace_name it becomes the new version of that registered tool instead: the entry with every setting moves
// to it, delete_old removes the old file or folder afterwards.
function handle_register_tool() {
    $file_name = basename(get_post_text('file_name'));
    $target_path = rtrim(get_post_text('target_path'), '/');
    $replace_name = basename(get_post_text('replace_name'));

    if ($replace_name !== '' && !is_safe_filename($replace_name))
        send_error('Invalid name of the tool to replace.');

    $tool_data = open_locked_json(tools_file, $handle);
    if ($tool_data === null)
        send_error('Could not open JSON file.');

    $is_folder = stop_on_register_source_error($tool_data, $target_path, $file_name);
    $full_path = "{$target_path}/{$file_name}";

    if ($replace_name !== '')
        return register_as_new_version($handle, $tool_data, $target_path, $file_name, $replace_name, $is_folder);

    // Lock order is tools.json first, then commands.json
    $command_data = load_json(commands_file);

    if ($is_folder)
        $entry = build_new_bundle_entry($tool_data, $command_data, $target_path, $file_name, [
            'folder_size' => get_folder_size($full_path)
        ]);
    else {
        $suggested_call = suggest_file_command_name($tool_data, $command_data, $target_path, $file_name);
        $commands = $suggested_call !== '' ? [['name' => $suggested_call]] : [];
        $entry = create_file_entry($full_path, $commands, '');

        // Two enabled tools never share a shown name, a new file named like an enabled tool starts disabled
        if (find_shown_name_collision($file_name, $tool_data, $target_path, $file_name) !== null)
            $entry['settings']['enabled'] = false;
    }

    $tool_data[$target_path][$file_name] = $entry;

    if (!write_json(tools_file, $tool_data))
        send_error('Could not write the configuration, nothing was changed.');

    $sync_errors = sync_entry_links($target_path, $file_name, $tool_data);
    release_lock($handle);

    // The checks start the system's loader for every program, so they run after the lock is released
    $warnings = [];

    if ($is_folder)
        $warnings = check_bundle_commands($full_path, get_tool_commands($entry), '');

    return ['success' => true, 'sync_errors' => $sync_errors, 'warnings' => $warnings];
}

// Moves the entry of a registered tool to a file or folder copied in by hand, its new version. Every setting stays.
// A tool bundle loses the commands whose program is missing in the new folder. The caller holds the lock of tools.json.
function register_as_new_version($handle, $tool_data, $target_path, $file_name, $replace_name, $is_folder) {
    $old_entry = $tool_data[$target_path][$replace_name] ?? null;
    $old_path = "{$target_path}/{$replace_name}";
    $new_path = "{$target_path}/{$file_name}";

    if ($old_entry === null)
        send_json(['success' => false, 'conflict' => true, 'error' => "The tool '{$replace_name}' no longer exists, please reload the page."]);

    if (is_bundle_entry($old_entry) !== $is_folder)
        send_error('A folder can only replace a tool bundle, a file only a tool that is a single file.');

    $entry = $old_entry;
    $removed_commands = [];

    // The marker of an installed release file no longer describes the new version, the next check looks at the
    // files themselves. A folder copied in by hand comes from no archive.
    unset($entry['meta']['release_marker']);

    if ($is_folder) {
        unset($entry['meta']['archive_file']);
        $entry['meta']['folder_size'] = get_folder_size($new_path);
        $kept_commands = [];

        // A command set to Unset has no program to lose and stays for later
        foreach (get_tool_commands($entry) as $command) {
            if ($command['path'] === '' || is_file("{$new_path}/{$command['path']}"))
                $kept_commands[] = $command;
            elseif ($command['name'] !== '')
                $removed_commands[] = "{$command['name']} ({$command['path']})";
            else
                $removed_commands[] = $command['path'];
        }

        $entry['settings']['commands'] = $kept_commands;
    } else
        $entry = with_update_info($entry, $new_path);

    $entry['meta']['timestamp_updated'] = time();
    unset($tool_data[$target_path][$replace_name]);
    $tool_data[$target_path][$file_name] = $entry;

    // The new name changes the shown name of a tool without display name, two enabled tools never share one
    $problems = [];
    $shown_name = get_tool_shown_name($file_name, $entry);
    $collision = find_shown_name_collision($shown_name, $tool_data, $target_path, $file_name);

    if (is_entry_enabled($entry['settings'] ?? []) && $collision !== null) {
        $tool_data[$target_path][$file_name]['settings']['enabled'] = false;
        $problems[] = "The tool was disabled, another enabled tool is already shown as '{$shown_name}'.";
    }

    if (!write_json(tools_file, $tool_data))
        send_error('Could not write the configuration, nothing was changed.');

    // The old commands go first, the new ones use the same names and would count as taken
    remove_links_for_sources([$old_path]);
    $sync_errors = sync_entry_links($target_path, $file_name, $tool_data);
    release_lock($handle);

    // A check result of the old version says nothing about the new one
    clear_update_status($target_path, $replace_name);
    clear_update_status($target_path, $file_name);

    // The old version is no tool anymore. Kept, it shows as unregistered in the list.
    if (get_post_text('delete_old') === 'true') {
        if ($is_folder)
            $is_removed = remove_tree($old_path);
        else
            $is_removed = !file_exists($old_path) || @unlink($old_path);

        if (!$is_removed)
            $problems[] = "The old version '{$replace_name}' could not be deleted, check file permissions.";
    }

    $warnings = [];

    if ($is_folder) {
        $library_folder = (string)($entry['settings']['library_folder'] ?? '');
        $warnings = check_bundle_commands($new_path, get_tool_commands($entry), $library_folder);
    }

    return [
        'success' => true,
        'removed_commands' => $removed_commands,
        'problems' => $problems,
        'sync_errors' => $sync_errors,
        'warnings' => $warnings
    ];
}

// Adds up the size of every file in a folder in bytes. Links are counted as themselves and never followed.
function get_folder_size($path) {
    $size = 0;

    try {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file)
            if (!$file->isLink())
                $size += $file->getSize();
    } catch (Exception $exception) {
        // An unreadable folder has no size to tell
    }

    return $size;
}