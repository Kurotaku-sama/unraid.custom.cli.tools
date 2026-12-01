<?
// Endpoint of js/folder_settings.js: the configured tool folders. The top level keys of tools.json are the only list of them.

require_once __DIR__ . '/helper_basics.php';
require_once __DIR__ . '/helper_links.php';

if (!is_dir(config_dir))
    mkdir(config_dir, 0777, true);

switch (get_post_text('action')) {
    case 'get_folders':
        send_json(handle_get_folders());

    case 'add_folder':
        send_json(handle_add_folder());

    case 'change_folder':
        send_json(handle_change_folder());

    case 'delete_folder':
        send_json(handle_delete_folder());

    default:
        send_error('Unknown action.');
}

function handle_get_folders() {
    $tool_data = load_json(tools_file);
    $folders = [];
    $reachable_dirs = [];

    // A folder on an unmounted disk is only checked through the mount table, its disk is never touched
    foreach ($tool_data as $path => $files) {
        $path = (string)$path;
        $is_reachable = is_dir_reachable($path);
        $folders[] = [
            'path' => $path,
            'count' => count($files),
            'reachable' => $is_reachable,
            'exists' => $is_reachable && is_dir($path)
        ];

        if ($is_reachable)
            $reachable_dirs[] = $path;
    }

    // Sorted without case, the list stays the same whatever order the folders were added in
    usort($folders, fn($a, $b) => compare_names($a['path'], $b['path']));

    // dirs keeps the stored order, the same the page gets on its first load, for the upload target dropdown
    return [
        'success' => true,
        'folders' => $folders,
        'dirs' => array_keys($tool_data),
        'reachable_dirs' => $reachable_dirs
    ];
}

function handle_add_folder() {
    // Normalized before the check and the storage, so a "../" can never pass the check and resolve elsewhere
    $path = normalize_path(rtrim(trim(get_post_text('path')), '/'));
    stop_on_folder_path_error($path);

    $tool_data = open_locked_json(tools_file, $handle);
    if ($tool_data === null)
        send_error('Could not open JSON file.');

    if (isset($tool_data[$path]))
        send_error('This folder is already in your list.');

    // Registers the folder without any tools yet
    $tool_data[$path] = [];

    if (!write_locked_json($handle, tools_file, $tool_data))
        send_error('Could not write the configuration, nothing was changed.');

    return ['success' => true, 'exists' => is_dir($path)];
}

// Points a folder entry to a new path. Only the configuration changes, the person moves the files.
function handle_change_folder() {
    $old_path = normalize_path(rtrim(trim(get_post_text('old_path')), '/'));
    $new_path = normalize_path(rtrim(trim(get_post_text('new_path')), '/'));
    stop_on_folder_path_error($new_path);

    $tool_data = open_locked_json(tools_file, $handle);
    if ($tool_data === null)
        send_error('Could not open JSON file.');

    if (!isset($tool_data[$old_path]))
        send_error('This folder is not configured.');

    if ($old_path === $new_path) {
        release_lock($handle);
        return ['success' => true];
    }

    if (isset($tool_data[$new_path]))
        send_error('The new path is already a configured folder, delete it first or pick a different path.');

    // The wrappers of the old path go first, after the change they would never be matched again
    $original_data = $tool_data;
    $source_paths = [];

    foreach (array_keys($tool_data[$old_path]) as $filename)
        $source_paths[] = "{$old_path}/{$filename}";

    remove_links_for_sources($source_paths);

    $tool_data[$new_path] = $tool_data[$old_path];
    unset($tool_data[$old_path]);

    if (!write_json(tools_file, $tool_data)) {
        // The configuration stays as it was, so the wrappers of the old path come back as well
        sync_dir_links([$old_path], $original_data);
        send_error('Could not write the configuration, nothing was changed.');
    }

    // Wrappers are created before the files are moved, they work as soon as the files arrive
    $sync_errors = sync_dir_links([$new_path], $tool_data);
    release_lock($handle);

    return ['success' => true, 'sync_errors' => $sync_errors];
}

// Removes a folder entry and the wrappers of its tools, the tool files themselves are never touched
function handle_delete_folder() {
    $path = normalize_path(rtrim(trim(get_post_text('path')), '/'));

    $tool_data = open_locked_json(tools_file, $handle);
    if ($tool_data === null)
        send_error('Could not open JSON file.');

    if (!isset($tool_data[$path]))
        send_error('This folder is not configured.');

    $source_paths = [];
    foreach (array_keys($tool_data[$path]) as $filename)
        $source_paths[] = "{$path}/{$filename}";

    unset($tool_data[$path]);

    if (!write_json(tools_file, $tool_data))
        send_error('Could not write the configuration, nothing was changed.');

    // Inside the same lock, so a parallel request cannot register the same files again in between
    remove_links_for_sources($source_paths);
    release_lock($handle);

    return ['success' => true];
}

// Ends the request when a normalized folder path cannot be used
function stop_on_folder_path_error($path) {
    if ($path === '')
        send_error('Path cannot be empty.');

    if (!is_safe_dir_path($path))
        send_error('The path contains invalid characters.');

    if (!is_allowed_tools_path($path))
        send_error('Only folders inside /boot/, /mnt/user/, /mnt/user0/, /mnt/cache/, /mnt/diskX/ or /mnt/disks/NAME/ are allowed, never the location itself or the configuration folder of this plugin.');
}