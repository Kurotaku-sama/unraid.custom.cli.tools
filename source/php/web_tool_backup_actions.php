<?
// Endpoint of js/tool_backup.js: export and import of tools.json, tags.json and commands.json

require_once __DIR__ . '/helper_basics.php';
require_once __DIR__ . '/helper_links.php';
require_once __DIR__ . '/helper_extraction.php';
require_once __DIR__ . '/helper_releases.php';
require_once __DIR__ . '/helper_updates.php';
require_once __DIR__ . '/helper_appimages.php';
require_once __DIR__ . '/helper_update_scripts.php';

// Largest accepted backup archive and largest accepted file inside of it, in bytes
const max_backup_bytes = 5 * 1024 * 1024;

// The export is a plain link (GET), the import is posted
$action = get_post_text('action');
if ($action === '' && is_string($_GET['action'] ?? null))
    $action = $_GET['action'];

switch ($action) {
    case 'export':
        handle_export();

    case 'import':
        send_json(handle_import());

    default:
        send_error("Unknown action: '{$action}'.");
}

// Sends the three JSON files as a ZIP download
function handle_export() {
    if (!file_exists(tools_file) && !file_exists(tags_file) && !file_exists(commands_file)) {
        http_response_code(404);
        echo "Nothing to export yet.";
        exit;
    }

    // The temporary archive is removed even when the download is interrupted
    ignore_user_abort(true);

    $temp_base_dir = get_temp_base_dir();
    $timestamp = date("Y-m-d_H-i-s");
    $zip_name = "custom_cli_tools_backup_{$timestamp}.zip";
    $zip_path = "{$temp_base_dir}{$zip_name}";
    $zip = new ZipArchive();

    if ($zip->open($zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        http_response_code(500);
        echo "Could not create the export archive.";
        exit;
    }

    // Every write replaces a file in one piece, a parallel write can never be captured halfway
    foreach (['tools.json' => tools_file, 'tags.json' => tags_file, 'commands.json' => commands_file] as $entry_name => $file_path)
        if (file_exists($file_path))
            $zip->addFromString($entry_name, (string)@file_get_contents($file_path));

    $zip->close();
    $zip_size = filesize($zip_path);

    header("Content-Type: application/zip");
    header("Content-Disposition: attachment; filename=\"{$zip_name}\"");
    header("Content-Length: {$zip_size}");
    header("Cache-Control: no-cache, no-store, must-revalidate");

    readfile($zip_path);
    unlink($zip_path);
    exit;
}

// Restores a backup. Everything is decoded and checked before the current configuration is touched,
// then the commands are rebuilt from the restored files.
function handle_import() {
    $base64_data = $_POST['binary_data'] ?? '';

    if (!is_string($base64_data) || $base64_data === '')
        send_error('No file data received.');

    $zip_data = base64_decode($base64_data, true);

    if ($zip_data === false || strlen($zip_data) > max_backup_bytes)
        send_error('The uploaded file is damaged or larger than 5 MB.');

    // Unique per import, two imports at the same time never collide
    $temp_base_dir = get_temp_base_dir();
    $import_id = uniqid('import_', true);
    $zip_path = "{$temp_base_dir}{$import_id}.zip";

    if (file_put_contents($zip_path, $zip_data) === false)
        send_error('Could not store the uploaded file temporarily.');

    $zip = new ZipArchive();

    if ($zip->open($zip_path) !== true) {
        unlink($zip_path);
        send_error('Could not open the uploaded ZIP file.');
    }

    // Only these exact entry names are read, extractTo() is never used: a crafted name like ../ could write
    // outside the folder. A missing entry stays false, a too large one null.
    $contents = [];

    foreach (['tools.json', 'tags.json', 'commands.json'] as $entry_name) {
        $stat = $zip->statName($entry_name);

        if ($stat === false)
            $contents[$entry_name] = false;
        elseif ($stat['size'] > max_backup_bytes)
            $contents[$entry_name] = null;
        else
            $contents[$entry_name] = $zip->getFromName($entry_name);
    }

    $zip->close();
    unlink($zip_path);

    if (in_array(null, $contents, true))
        send_error('A file inside the ZIP is larger than allowed.');

    if (!array_filter($contents, fn($content) => $content !== false))
        send_error('The ZIP does not contain tools.json, tags.json or commands.json.');

    $problems = [];
    $restored_data = [];

    foreach ($contents as $entry_name => $content) {
        if ($content === false)
            continue;

        $decoded = json_decode($content, true);

        if (json_last_error() === JSON_ERROR_NONE) {
            $restored_data[$entry_name] = $decoded;
            continue;
        }

        $error_message = json_last_error_msg();
        $problems[] = "{$entry_name}: not valid JSON ({$error_message}).";
    }

    if (isset($restored_data['tools.json']))
        $problems = array_merge($problems, validate_tools_backup($restored_data['tools.json']));

    if (isset($restored_data['tags.json']))
        $problems = array_merge($problems, validate_tags_backup($restored_data['tags.json']));

    // Commands are checked against the tools in place after the import
    if (isset($restored_data['commands.json'])) {
        $final_tools = $restored_data['tools.json'] ?? load_json(tools_file);
        $problems = array_merge($problems, validate_commands_backup($restored_data['commands.json'], $final_tools));
    }

    if (!empty($problems)) {
        $shown_problems = array_slice($problems, 0, 8);
        $hidden_count = count($problems) - count($shown_problems);
        $problem_text = implode("\n", $shown_problems);

        if ($hidden_count > 0)
            $problem_text = "{$problem_text}\n(and {$hidden_count} more)";

        send_error("The backup is invalid and was not imported. Your current configuration is unchanged.\n\n{$problem_text}");
    }

    // Same lock order as everywhere else: tags.json, tools.json, commands.json
    $files = ['tags.json' => tags_file, 'tools.json' => tools_file, 'commands.json' => commands_file];
    $handles = [];

    foreach ($files as $entry_name => $file_path)
        $handles[$entry_name] = open_file_lock($file_path);

    if (in_array(null, $handles, true)) {
        $reason = error_get_last()['message'] ?? 'unknown reason';
        send_error("Could not open the configuration for writing, nothing was changed: {$reason}");
    }

    $current_data = [];

    foreach ($files as $entry_name => $file_path)
        $current_data[$entry_name] = load_json($file_path);

    // Tag ids that do not exist after the import are dropped from the entries instead of pointing at nothing.
    // Each entry checks against the tag section of its own kind.
    $final_tags = $restored_data['tags.json'] ?? $current_data['tags.json'];
    $known_tag_ids = [
        'tools' => array_map('strval', array_keys(get_tag_section($final_tags, 'tools'))),
        'commands' => array_map('strval', array_keys(get_tag_section($final_tags, 'commands')))
    ];

    if (isset($restored_data['tools.json']))
        foreach ($restored_data['tools.json'] as $dir => $tool_files)
            foreach ($tool_files as $filename => $meta) {
                $tag_ids = array_intersect(normalize_tag_ids($meta['tags'] ?? []), $known_tag_ids['tools']);
                $tag_ids = array_values($tag_ids);
                $restored_data['tools.json'][$dir][$filename] = array_merge($meta, ['tags' => $tag_ids]);
            }

    if (isset($restored_data['commands.json']))
        foreach ($restored_data['commands.json'] as $id => $entry) {
            $tag_ids = array_intersect(normalize_tag_ids($entry['tags'] ?? []), $known_tag_ids['commands']);
            $tag_ids = array_values($tag_ids);
            $restored_data['commands.json'][$id] = array_merge($entry, ['tags' => $tag_ids]);
        }

    // Written one after another. A failure puts back every file already written,
    // so the files never end up from different backups.
    $restored = [];
    $write_failed_for = null;

    foreach ($restored_data as $entry_name => $new_data) {
        if (!write_json($files[$entry_name], $new_data)) {
            $write_failed_for = $entry_name;
            break;
        }

        $restored[] = $entry_name;
    }

    if ($write_failed_for !== null) {
        foreach ($restored as $entry_name)
            write_json($files[$entry_name], $current_data[$entry_name]);

        send_error("Could not write {$write_failed_for}, nothing was changed.");
    }

    $final_tools = $restored_data['tools.json'] ?? $current_data['tools.json'];
    $final_commands = $restored_data['commands.json'] ?? $current_data['commands.json'];

    // The custom command wrappers go first so their names are free, then the old tool wrappers are replaced
    // by the new ones, the custom commands come last
    remove_all_command_wrappers();
    $sync_errors = [];

    if (isset($restored_data['tools.json'])) {
        $old_sources = [];

        foreach ($current_data['tools.json'] as $dir => $tool_files)
            foreach (array_keys((array)$tool_files) as $filename)
                $old_sources[] = "{$dir}/{$filename}";

        remove_links_for_sources($old_sources);
        $sync_errors = sync_dir_links(array_keys($final_tools), $final_tools);
    }

    $sync_errors = array_merge($sync_errors, sync_command_wrappers($final_commands, $final_tools));

    foreach (array_reverse($handles) as $handle)
        release_lock($handle);

    // Check results of the old tools would mark imported tools of the same name
    if (isset($restored_data['tools.json']))
        store_update_check_results([], true);

    return ['success' => true, 'restored' => $restored, 'sync_errors' => $sync_errors];
}

// ========================
// Checks of the backup files
// ========================
// A backup comes from outside, so every field is checked as if it was typed by hand. A field may be missing
// (its default then applies), a present one must pass the same checks as the tool list. All problems are
// collected, so the person sees every one at once.

// Returns every problem found in the decoded tools.json, an empty list means the structure is valid
function validate_tools_backup($data) {
    if (!is_array($data))
        return ["tools.json: the content is not an object."];

    // A json list has the keys 0, 1, 2..., an object with folder paths as keys never does
    if (!empty($data) && array_keys($data) === range(0, count($data) - 1))
        return ["tools.json: the content is a list, not an object of folders."];

    $problems = [];

    foreach ($data as $dir => $files) {
        $dir = (string)$dir;

        if (!is_safe_dir_path($dir) || !is_allowed_tools_path($dir)) {
            $problems[] = "tools.json: folder '{$dir}' is not an allowed persistent path.";
            continue;
        }

        // A folder key is used exactly as stored, so only the normalized form without a trailing slash is valid
        if ($dir !== rtrim(normalize_path($dir), '/')) {
            $problems[] = "tools.json: folder '{$dir}' must be written without a trailing slash and without . or .. segments.";
            continue;
        }

        if (!is_array($files)) {
            $problems[] = "tools.json: folder '{$dir}' does not contain a list of tools.";
            continue;
        }

        foreach ($files as $filename => $meta) {
            $filename = (string)$filename;

            if (!is_safe_filename($filename)) {
                $problems[] = "tools.json: '{$dir}' contains the invalid file name '{$filename}'.";
                continue;
            }

            if (is_bundle_entry($meta) && !is_valid_bundle_folder_name($filename)) {
                $problems[] = "tools.json: '{$dir}' contains the invalid bundle folder name '{$filename}'.";
                continue;
            }

            foreach (validate_tool_entry($meta, "tools.json: '{$dir}/{$filename}'") as $problem)
                $problems[] = $problem;
        }
    }

    // Two enabled tools must never claim the same command name or share a shown name (case does not count),
    // the plugin itself never saves such a state
    $claimed_names = [];
    $shown_names = [];

    foreach ($data as $dir => $files) {
        if (!is_array($files))
            continue;

        foreach ($files as $filename => $meta) {
            if (!is_array($meta) || !is_entry_enabled($meta['settings'] ?? []))
                continue;

            $filename = (string)$filename;
            $shown_name = mb_strtolower(get_tool_shown_name($filename, $meta));

            if (isset($shown_names[$shown_name]))
                $problems[] = "tools.json: the name '{$shown_name}' is shown for more than one enabled tool ('{$shown_names[$shown_name]}' and '{$dir}/{$filename}').";
            else
                $shown_names[$shown_name] = "{$dir}/{$filename}";

            foreach (get_entry_call_names($meta) as $name) {
                if (isset($claimed_names[$name]))
                    $problems[] = "tools.json: the command name '{$name}' is used by more than one enabled tool ('{$claimed_names[$name]}' and '{$dir}/{$filename}').";
                else
                    $claimed_names[$name] = "{$dir}/{$filename}";
            }
        }
    }

    return $problems;
}

// Returns every problem found in one tool entry, an empty list means the entry is valid.
// An entry has exactly the parts type, settings, tags and meta, see helper_basics.php.
function validate_tool_entry($meta, $label) {
    if (!is_array($meta))
        return ["{$label}: entry is not an object."];

    $unknown_parts = array_diff(array_keys($meta), ['type', 'settings', 'tags', 'meta']);
    if (!empty($unknown_parts)) {
        $unknown_text = implode(', ', $unknown_parts);
        return ["{$label}: unknown parts {$unknown_text}, an entry has type, settings, tags and meta."];
    }

    if (!in_array($meta['type'] ?? null, ['file', 'bundle'], true))
        return ["{$label}: 'type' must be 'file' or 'bundle'."];

    foreach (['settings', 'tags', 'meta'] as $part)
        if (!is_array($meta[$part] ?? null))
            return ["{$label}: '{$part}' must be an object or a list."];

    $is_bundle = is_bundle_entry($meta);
    $settings = $meta['settings'];
    $entry_meta = $meta['meta'];
    $problems = [];

    if (isset($settings['enabled']) && !is_bool($settings['enabled']))
        $problems[] = "{$label}: 'enabled' must be true or false.";

    if (isset($settings['display_name']) && validate_display_name($settings['display_name']) !== null)
        $problems[] = "{$label}: 'display_name' must be text without control characters and at most 100 characters.";

    $notes_error = isset($settings['notes']) ? validate_notes($settings['notes']) : null;

    if ($notes_error !== null)
        $problems[] = "{$label}: {$notes_error}";

    if (!is_array($settings['commands'] ?? []))
        $problems[] = "{$label}: 'commands' must be a list.";
    else
        foreach ($settings['commands'] ?? [] as $command) {
            $name = is_array($command) ? ($command['name'] ?? null) : null;
            $path = is_array($command) ? ($command['path'] ?? null) : null;

            // A tool's command is a name. A tool bundle's command may miss its name or its program
            // (it waits for it), never both.
            if (!$is_bundle && (!is_string($name) || !is_valid_call_param_name($name)))
                $problems[] = "{$label}: a command has an invalid name.";
            elseif ($is_bundle && (!is_string($name) || ($name !== '' && !is_valid_call_param_name($name))))
                $problems[] = "{$label}: a command has an invalid name.";
            elseif ($is_bundle && (!is_string($path) || ($path !== '' && !is_valid_bundle_relative_path($path))))
                $problems[] = "{$label}: the command '{$name}' has an invalid program path.";
            elseif ($is_bundle && $name === '' && $path === '')
                $problems[] = "{$label}: a command has neither a name nor a program.";
        }

    // Commands without a name are left out, several of them may wait for a name at the same time
    $named_commands = array_filter(get_tool_commands($meta), fn($command) => $command['name'] !== '');
    if (count($named_commands) !== count(array_unique(array_column($named_commands, 'name'))))
        $problems[] = "{$label}: a command name is used more than once.";

    $library_folder = $settings['library_folder'] ?? '';
    if (!is_string($library_folder) || ($library_folder !== '' && !is_valid_bundle_relative_path($library_folder)))
        $problems[] = "{$label}: 'library_folder' is not a valid folder path.";

    // A tool without environment variables has none, the field may be missing
    $environment = parse_environment($settings['environment'] ?? '');
    if ($environment['error'] !== null)
        $problems[] = "{$label}: 'environment': {$environment['error']}";

    // A tool bundle only updates from releases, a tool also through an update command or AppImage Update
    $update_provider = $settings['update_provider'] ?? '';
    $allowed_providers = array_keys(release_update_providers);

    if (!$is_bundle)
        $allowed_providers = array_merge(['command', 'appimage'], $allowed_providers);

    if ($update_provider !== '' && !in_array($update_provider, $allowed_providers, true)) {
        $allowed_text = implode(', ', $allowed_providers);
        $problems[] = "{$label}: 'update_provider' must be {$allowed_text} or empty.";
    }

    $update_param = $settings['update_param'] ?? null;
    if ($update_param !== null && (!is_string($update_param) || !is_valid_update_param($update_param)))
        $problems[] = "{$label}: 'update_param' contains disallowed characters.";

    // A repository is stored as "https://host/path" and must fit its provider. Without a provider (updates off,
    // the repository kept for later) it must fit one of them.
    $update_source = $settings['update_source'] ?? '';
    $source_providers = array_keys(release_update_providers);
    if (is_valid_update_provider($update_provider))
        $source_providers = [$update_provider];
    $is_valid_source = $update_source === '';

    // A stored address is valid when one of the possible providers writes it exactly the same way
    if (is_string($update_source) && $update_source !== '')
        foreach ($source_providers as $provider)
            if (normalize_update_source($provider, $update_source) === $update_source)
                $is_valid_source = true;

    if (!$is_valid_source)
        $problems[] = "{$label}: 'update_source' must be a repository address written as https://host/path that fits 'update_provider'.";

    $update_asset = $settings['update_asset'] ?? '';
    if (!is_string($update_asset) || ($update_asset !== '' && !is_valid_asset_pattern($update_asset)))
        $problems[] = "{$label}: 'update_asset' is not a valid file name pattern.";

    foreach (['update_prerelease', 'update_automatic', 'update_skip_running'] as $flag)
        if (isset($settings[$flag]) && !is_bool($settings[$flag]))
            $problems[] = "{$label}: '{$flag}' must be true or false.";

    // Update scripts are stored like the text of a custom command
    $max_script_length = max_command_length;

    foreach (['pre_update_script', 'post_update_script'] as $script_key) {
        $script = $settings[$script_key] ?? '';

        if (!is_string($script) || ($script !== '' && validate_command_text($script) !== null))
            $problems[] = "{$label}: '{$script_key}' must be valid text of at most {$max_script_length} characters.";
    }

    $script_choices = [
        'pre_update_failure' => pre_script_failure_options,
        'post_update_condition' => post_script_conditions,
        'update_script_timeout' => script_timeout_choices
    ];

    foreach ($script_choices as $choice_key => $choices) {
        if (isset($settings[$choice_key]) && !in_array($settings[$choice_key], $choices, true)) {
            $choices_text = implode(', ', $choices);
            $problems[] = "{$label}: '{$choice_key}' must be one of {$choices_text}.";
        }
    }

    if (isset($entry_meta['timestamp_added']) && !is_int($entry_meta['timestamp_added']))
        $problems[] = "{$label}: 'timestamp_added' must be a timestamp.";

    // null means the tool was never updated
    if (isset($entry_meta['timestamp_updated']) && !is_int($entry_meta['timestamp_updated']))
        $problems[] = "{$label}: 'timestamp_updated' must be a timestamp or null.";

    if (isset($entry_meta['update_info']) && !is_supported_update_info($entry_meta['update_info']))
        $problems[] = "{$label}: 'update_info' is not update information this plugin can follow.";

    if (isset($entry_meta['archive_file']) && (!is_string($entry_meta['archive_file']) || !is_safe_filename($entry_meta['archive_file'])))
        $problems[] = "{$label}: 'archive_file' is not a valid file name.";

    if (isset($entry_meta['folder_size']) && (!is_int($entry_meta['folder_size']) || $entry_meta['folder_size'] < 0))
        $problems[] = "{$label}: 'folder_size' must be a size in bytes.";

    // Only the marker forms of get_asset_marker() and of an upload: "sha256:<hex>" or "id:<id>:<time>"
    $marker_pattern = '/^(sha256:[0-9a-f]{64}|id:\d+:[0-9A-Za-z:.+\-]*)$/D';
    $release_marker = $entry_meta['release_marker'] ?? '';

    if ($release_marker !== '' && (!is_string($release_marker) || preg_match($marker_pattern, $release_marker) !== 1))
        $problems[] = "{$label}: 'release_marker' is not a valid file checksum.";

    return $problems;
}

// Returns every problem found in the decoded tags.json, an empty list means the structure is valid
function validate_tags_backup($data) {
    if (!is_array($data))
        return ["tags.json: the content is not an object."];

    $problems = [];

    foreach ($data as $scope => $tags) {
        // Tools and custom commands each have their own section, anything else is not a tags.json of this plugin
        if (!in_array($scope, ['tools', 'commands'], true)) {
            $problems[] = "tags.json: '{$scope}' is not a known section, only 'tools' and 'commands' are.";
            continue;
        }

        if (!is_array($tags)) {
            $problems[] = "tags.json: the section '{$scope}' is not an object.";
            continue;
        }

        foreach ($tags as $id => $entry) {
            $name = is_array($entry) ? ($entry['name'] ?? null) : null;

            if (!ctype_digit((string)$id))
                $problems[] = "tags.json ({$scope}): tag id '{$id}' is not a number.";
            // Same character set and length limit as the tag dialogs, D keeps a trailing line break from passing
            elseif (!is_string($name) || preg_match('/^[\p{L}\p{M}\p{N}_\- ]{1,30}$/uD', $name) !== 1)
                $problems[] = "tags.json ({$scope}): tag {$id} has an invalid name.";
            elseif (!isset($entry['timestamp_added']) || !is_int($entry['timestamp_added']) || $entry['timestamp_added'] <= 0)
                $problems[] = "tags.json ({$scope}): tag {$id} has an invalid creation time.";
        }
    }

    return $problems;
}

// Returns every problem found in the decoded commands.json, an empty list means the structure is valid.
// An enabled command and an enabled tool of the tools in place after the import must never share a name.
function validate_commands_backup($data, $tool_data) {
    if (!is_array($data))
        return ["commands.json: the content is not an object."];

    $problems = [];
    $used_names = [];

    foreach ($data as $id => $entry) {
        $label = "commands.json: command {$id}";

        if (!ctype_digit((string)$id)) {
            $problems[] = "commands.json: command id '{$id}' is not a number.";
            continue;
        }

        if (!is_array($entry)) {
            $problems[] = "{$label} is not an object.";
            continue;
        }

        $name = $entry['name'] ?? null;

        // Without a valid name the remaining checks cannot name the command, so they are skipped for it
        if (!is_string($name) || !is_valid_call_param_name($name)) {
            $problems[] = "{$label} has an invalid name.";
            continue;
        }

        if (isset($used_names[$name]))
            $problems[] = "commands.json: the name '{$name}' is used by more than one command.";

        $used_names[$name] = true;

        $command_text = $entry['command'] ?? null;
        if (!is_string($command_text) || validate_command_text(normalize_command_text($command_text)) !== null)
            $problems[] = "{$label} ('{$name}') has an empty or invalid command.";

        if (isset($entry['enabled']) && !is_bool($entry['enabled']))
            $problems[] = "{$label} ('{$name}'): 'enabled' must be true or false.";

        $notes_error = isset($entry['notes']) ? validate_notes($entry['notes']) : null;

        if ($notes_error !== null)
            $problems[] = "{$label} ('{$name}'): {$notes_error}";

        if (isset($entry['timestamp_added']) && !is_int($entry['timestamp_added']))
            $problems[] = "{$label} ('{$name}'): 'timestamp_added' must be a timestamp.";

        if (isset($entry['tags']) && !is_array($entry['tags']))
            $problems[] = "{$label} ('{$name}'): 'tags' must be a list.";

        $collision = is_entry_enabled($entry) ? find_tool_call_param_collision($name, $tool_data, '', '') : null;

        if ($collision !== null)
            $problems[] = "commands.json: the enabled command '{$name}' collides with a command of '{$collision['path']}/{$collision['file']}'.";
    }

    return $problems;
}