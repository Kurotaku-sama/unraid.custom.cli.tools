<?
// Endpoint of js/orphaned_list.js: entries of tools.json whose file or folder no longer exists, listed and removed on request

require_once __DIR__ . '/helper_basics.php';
require_once __DIR__ . '/helper_links.php';

switch (get_post_text('action')) {
    case 'get_orphaned':
        send_json(handle_get_orphaned());

    case 'delete_selected':
        send_json(handle_delete_selected());

    case 'delete_all':
        send_json(handle_delete_all());

    default:
        send_error('Unknown action.');
}

function handle_get_orphaned() {
    $orphaned = [];

    foreach (load_json(tools_file) as $path => $files) {
        // A folder on an unmounted disk is not gone, its tools only cannot be reached right now
        if (!is_dir_reachable((string)$path))
            continue;

        foreach ($files as $filename => $meta) {
            // A file name that looks like a number is an integer key in PHP, the JS expects a string
            $filename = (string)$filename;

            if (entry_source_exists($path, $filename, $meta))
                continue;

            $orphaned[] = [
                'filename' => $filename,
                'path' => $path,
                'type' => $meta['type'] ?? 'file',
                'command_names' => implode(' ', get_entry_call_names($meta)),
                'notes' => $meta['settings']['notes'] ?? ''
            ];
        }
    }

    return ['success' => true, 'orphaned' => $orphaned];
}

// Removes the chosen entries. They arrive as { path, filename } pairs, the same file name can be orphaned in several folders.
function handle_delete_selected() {
    $entries = $_POST['entries'] ?? [];

    if (!is_array($entries) || empty($entries))
        send_error('No files selected.');

    $tool_data = open_locked_json(tools_file, $handle);
    if ($tool_data === null)
        send_error('Could not open JSON file.');

    $deleted = [];
    $source_paths = [];

    foreach ($entries as $entry) {
        if (!is_array($entry))
            continue;

        $path = rtrim((string)($entry['path'] ?? ''), '/');
        $filename = basename((string)($entry['filename'] ?? ''));

        // Checked again right before the removal: another tab may have removed the entry, the file may be back
        // or its disk may have been unmounted in the meantime
        if (!isset($tool_data[$path][$filename]) || !is_dir_reachable($path))
            continue;

        if (entry_source_exists($path, $filename, $tool_data[$path][$filename]))
            continue;

        // The folder key stays even when empty, folders are managed in the Folder Settings
        $source_paths[] = "{$path}/{$filename}";
        unset($tool_data[$path][$filename]);
        $deleted[] = $filename;
    }

    return finish_orphan_cleanup($handle, $tool_data, $source_paths, $deleted);
}

function handle_delete_all() {
    $tool_data = open_locked_json(tools_file, $handle);
    if ($tool_data === null)
        send_error('Could not open JSON file.');

    $deleted = [];
    $source_paths = [];

    foreach ($tool_data as $path => $files) {
        // A folder on an unmounted disk is not gone, its tools only cannot be reached right now
        if (!is_dir_reachable((string)$path))
            continue;

        foreach ($files as $filename => $meta) {
            // A file name that looks like a number is an integer key in PHP
            $filename = (string)$filename;

            if (entry_source_exists($path, $filename, $meta))
                continue;

            $source_paths[] = "{$path}/{$filename}";
            unset($tool_data[$path][$filename]);
            $deleted[] = $filename;
        }
    }

    return finish_orphan_cleanup($handle, $tool_data, $source_paths, $deleted);
}

// Saves the cleaned configuration and removes the leftover wrappers of the removed entries
function finish_orphan_cleanup($handle, $tool_data, $source_paths, $deleted) {
    if (!write_json(tools_file, $tool_data))
        send_error('Could not write the configuration, nothing was changed.');

    // The wrappers go inside the same lock and after the save, so a parallel request that registers
    // the same file again cannot lose its fresh wrapper to this cleanup
    remove_links_for_sources($source_paths);
    release_lock($handle);

    return ['success' => true, 'deleted' => $deleted];
}