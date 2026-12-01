<?
// Endpoint of js/tool_upload.js: the chunked upload of tools, the decisions on uploads that wait for the person
// (failed file check, archive, another version of a tool) and the uploads still waiting after a reload

require_once __DIR__ . '/helper_basics.php';
require_once __DIR__ . '/helper_links.php';
require_once __DIR__ . '/helper_extraction.php';
require_once __DIR__ . '/helper_bundles.php';
require_once __DIR__ . '/helper_updates.php';
require_once __DIR__ . '/helper_appimages.php';

// Seconds without a new chunk after which an unfinished upload counts as abandoned
const upload_stale_seconds = 3600;

// The page names every upload "upload-item-<time>-<random>". Only such an id becomes a path in the temporary folder,
// so an id can never address another file there (e.g. batch_status.json)
const upload_id_pattern = '/^upload-item-[A-Za-z0-9\-]+$/D';

switch (get_post_text('action')) {
    case 'get_pending_uploads':
        send_json(handle_get_pending_uploads());

    case 'get_upload_limit':
        send_json(handle_get_upload_limit());

    case 'upload_chunk':
        send_json(handle_upload_chunk());

    case 'cancel_upload':
        $upload_id = get_post_text('upload_id');

        if (preg_match(upload_id_pattern, $upload_id) !== 1)
            send_error('Invalid upload request.');

        // The marker comes first, a request of this upload that is still on its way is rejected on arrival
        touch(get_cancel_marker_path($upload_id));

        // A session waiting for a decision is only removed through its own Delete button
        if (!is_waiting_for_decision(read_upload_meta($upload_id)))
            remove_upload_session($upload_id);

        send_json(['success' => true]);

    case 'confirm_mismatch':
        send_json(handle_confirm_mismatch());

    case 'confirm_version':
        send_json(handle_confirm_version());

    case 'confirm_archive':
        send_json(handle_confirm_archive());

    default:
        send_error('Unknown action.');
}

// Lists the uploads that wait for a decision, so they show again after a reload
function handle_get_pending_uploads() {
    remove_stale_uploads();

    $temp_base_dir = get_temp_base_dir();
    $tool_data = load_json(tools_file);
    $pending = [];

    // Each folder in the temporary folder is one upload session
    foreach (list_directory_entries($temp_base_dir) as $upload_id) {
        $upload_dir = "{$temp_base_dir}{$upload_id}/";
        $meta = read_upload_meta($upload_id);

        if (!is_dir($upload_dir) || !is_waiting_for_decision($meta))
            continue;

        foreach (list_directory_entries($upload_dir) as $file) {
            $temp_path = "{$upload_dir}{$file}";

            if (!is_file($temp_path) || !is_safe_filename($file) || strpos($file, '.claimed_') === 0)
                continue;

            // The candidates are looked up on every load, the tools may have changed since the upload
            $session_target = (string)($meta['target_path'] ?? '');
            $replace_candidates = [];
            $version_candidates = [];

            if ($meta['status'] === 'archive')
                $replace_candidates = list_bundle_replace_candidates($tool_data, $session_target, $file);
            elseif ($meta['status'] === 'version')
                $version_candidates = list_file_version_candidates($tool_data, $session_target, $file);

            $pending[] = [
                'status' => $meta['status'],
                'file_name' => $file,
                'temp_file' => $temp_path,
                'system_arch' => $meta['system_arch'] ?? get_system_arch(),
                'file_info' => $meta['file_info'] ?? 'unknown',
                'target_path' => $meta['target_path'] ?? null,
                'replace_candidates' => $replace_candidates,
                'version_candidates' => $version_candidates
            ];
        }
    }

    return ['success' => true, 'pending' => $pending];
}

// Returns the largest request body that reaches this endpoint intact: the smallest of nginx's client_max_body_size,
// PHP's post_max_size and a quarter of memory_limit (raw body, parsed field, remapped copy and decoded chunk
// are all held at once). 0 or -1 means no limit and is skipped.
function handle_get_upload_limit() {
    $limits = [
        size_setting_to_bytes(ini_get('post_max_size')),
        intdiv(max(0, size_setting_to_bytes(ini_get('memory_limit'))), 4)
    ];

    $nginx_config = @file_get_contents('/etc/nginx/nginx.conf');
    $body_size_pattern = '/^\s*client_max_body_size\s+(\d+[kKmMgG]?)\s*;/m';

    if ($nginx_config !== false && preg_match($body_size_pattern, $nginx_config, $match))
        $limits[] = size_setting_to_bytes($match[1]);

    $limits = array_filter($limits, fn($limit) => $limit > 0);

    // Without any limit a fixed cap keeps a single request at a sane size
    return ['success' => true, 'limit' => $limits ? min($limits) : 32 * 1048576];
}

// Converts a size setting like "8M", "20m" or "1G" into bytes, 0 means no limit
function size_setting_to_bytes($value) {
    $value = trim((string)$value);
    $units = ['K' => 1024, 'M' => 1048576, 'G' => 1073741824];

    return (int)$value * ($units[strtoupper(substr($value, -1))] ?? 1);
}

// Stores one chunk at its byte offset. After the last one the file is checked and either added right away
// or kept waiting for the person's decision (archive, failed check, another version of a tool).
function handle_upload_chunk() {
    $temp_base_dir = get_temp_base_dir();
    $file_name = basename(get_post_text('file_name'));
    $chunk_index = (int)($_POST['chunk_index'] ?? 0);
    $total_chunks = (int)($_POST['total_chunks'] ?? 1);
    $chunk_offset = (int)($_POST['chunk_offset'] ?? 0);
    $total_size = (int)($_POST['total_size'] ?? 0);
    $target_dir = rtrim(get_post_text('target_path'), '/');

    // Each upload attempt has its own session folder, parallel uploads of the same file name never collide
    $upload_id = get_post_text('upload_id');

    // Only a folder from the Folder Settings, never an arbitrary path
    if (!is_configured_dir($target_dir, get_configured_dirs(tools_file)))
        send_error('Invalid target directory.');

    // An unmounted folder would be created in RAM and vanish at the next reboot
    if (!is_dir_reachable($target_dir))
        send_error("The folder {$target_dir} is not reachable, start the array or mount its disk.");

    // Checked before the first chunk creates anything on disk
    if (!is_safe_filename($file_name))
        send_error('Filename contains invalid characters.');

    // Hidden files are not uploaded. The tool list hides them and the plugin's own temporary files
    // (.ub_part_*, .claimed_*) start with a dot as well, an upload must never be taken for one of them
    if (strpos($file_name, '.') === 0)
        send_error('Hidden files (names starting with a dot) cannot be uploaded.');

    // The chunk arrives as url safe base64, "-" and "_" are mapped back before the strict decode
    $binary_chunk = false;
    if (is_string($_POST['binary_data'] ?? null))
        $binary_chunk = base64_decode(strtr($_POST['binary_data'], '-_', '+/'), true);

    $is_valid_id = preg_match(upload_id_pattern, $upload_id) === 1;

    if (!$is_valid_id || $binary_chunk === false || $chunk_index < 0 || $total_chunks < 1)
        send_error('Invalid upload request.');

    if ($chunk_offset < 0 || $total_size < 0)
        send_error('Invalid upload request.');

    // A request still queued in the browser when the upload was cancelled must not start a new session
    if (is_upload_cancelled($upload_id)) {
        remove_upload_session($upload_id);
        send_error('This upload was cancelled.');
    }

    $upload_dir = "{$temp_base_dir}{$upload_id}/";
    $temp_path = "{$upload_dir}{$file_name}";

    if ($chunk_index === 0) {
        remove_stale_uploads();

        // /tmp lives in RAM, so the upload leaves a reserve for the system
        $free_space = @disk_free_space($temp_base_dir);
        if ($free_space !== false && $total_size + space_reserve_bytes > $free_space)
            send_error('Not enough free temporary storage (RAM) for this file.');

        // The target folder is checked now, not after the whole file was sent
        $target_free_space = @disk_free_space($target_dir);
        if ($target_free_space !== false && $total_size + space_reserve_bytes > $target_free_space)
            send_error('Not enough free space in the target folder for this file.');

        if (!is_dir($upload_dir))
            mkdir($upload_dir, 0777, true);

        // The target folder is remembered, so a waiting upload still shows it after a reload
        write_upload_meta($upload_id, ['target_path' => $target_dir, 'file_name' => $file_name, 'status' => 'uploading']);
    } elseif (!is_dir($upload_dir))
        // Only the first chunk creates a session, a late chunk never revives a cancelled upload
        send_error('This upload was cancelled or has expired.');

    $file_handle = fopen($temp_path, 'c+b');
    if (!$file_handle)
        send_error('Could not write to the temporary storage.');

    flock($file_handle, LOCK_EX);

    if ($chunk_index === 0)
        ftruncate($file_handle, 0);

    // Every chunk goes to its exact byte offset, a repeated chunk simply overwrites itself
    $current_size = fstat($file_handle)['size'];

    if ($chunk_offset > $current_size || ($total_size > 0 && $chunk_offset + strlen($binary_chunk) > $total_size)) {
        release_lock($file_handle);
        send_error('The upload data is out of order, please try again.');
    }

    fseek($file_handle, $chunk_offset);
    $written = fwrite($file_handle, $binary_chunk);
    fflush($file_handle);
    release_lock($file_handle);

    if ($written !== strlen($binary_chunk)) {
        remove_upload_session($upload_id);
        send_error('Could not write the file, the temporary storage may be full.');
    }

    // Only an existing settings file is touched, a session removed by a cancel must not come back
    $meta_path = get_upload_meta_path($upload_id);
    if (file_exists($meta_path))
        touch($meta_path);

    if ($chunk_index < $total_chunks - 1)
        return ['success' => true, 'status' => 'uploading'];

    // The assembled file must have exactly the announced size, anything else is a lost or damaged chunk
    clearstatcache(true, $temp_path);

    if (filesize($temp_path) !== $total_size) {
        remove_upload_session($upload_id);
        send_error('The upload is incomplete or damaged, please try again.');
    }

    // A cancel during the final write still stops the upload here
    if (is_upload_cancelled($upload_id)) {
        remove_upload_session($upload_id);
        send_error('This upload was cancelled.');
    }

    chmod($temp_path, 0777);

    // An archive is never run as a command itself. The person decides whether it becomes a new tool bundle
    // or replaces an existing one.
    if (get_archive_kind($file_name) !== null) {
        write_upload_meta($upload_id, ['target_path' => $target_dir, 'file_name' => $file_name, 'status' => 'archive']);

        return [
            'success' => true,
            'status' => 'archive',
            'temp_file' => $temp_path,
            'file_name' => $file_name,
            'target_path' => $target_dir,
            'replace_candidates' => list_bundle_replace_candidates(load_json(tools_file), $target_dir, $file_name)
        ];
    }

    $check = is_valid_file($temp_path);

    // A failed check keeps the file waiting, the page shows the mismatch dialog
    if (!$check['ok']) {
        write_upload_meta($upload_id, [
            'target_path' => $target_dir,
            'file_name' => $file_name,
            'status' => 'mismatch',
            'system_arch' => $check['system_arch'],
            'file_info' => $check['error']
        ]);

        return [
            'success' => true,
            'status' => 'mismatch',
            'system_arch' => $check['system_arch'],
            'file_info' => $check['error'],
            'temp_file' => $temp_path,
            'file_name' => $file_name,
            'target_path' => $target_dir
        ];
    }

    // Another version of a tool in this folder (e.g. the same AppImage with another version number) may be meant
    // to replace it. A file of exactly the same name replaces that one anyway.
    $current_tools = load_json(tools_file);
    $version_candidates = [];

    if (!isset($current_tools[$target_dir][$file_name]))
        $version_candidates = list_file_version_candidates($current_tools, $target_dir, $file_name);

    if (!empty($version_candidates)) {
        write_upload_meta($upload_id, ['target_path' => $target_dir, 'file_name' => $file_name, 'status' => 'version']);

        return [
            'success' => true,
            'status' => 'version',
            'temp_file' => $temp_path,
            'file_name' => $file_name,
            'target_path' => $target_dir,
            'version_candidates' => $version_candidates
        ];
    }

    $finalize_error = finalize_uploaded_tool($temp_path, $file_name, $target_dir, '', $sync_errors);
    remove_upload_session($upload_id);

    if ($finalize_error !== null)
        send_error($finalize_error);

    return ['success' => true, 'status' => 'ok', 'file_name' => $file_name, 'target_path' => $target_dir, 'sync_errors' => $sync_errors];
}

// Adds a file whose check failed anyway, or deletes it
function handle_confirm_mismatch() {
    $session_file = claim_decision_upload();

    if (get_post_text('decision') !== 'keep') {
        remove_upload_session($session_file['upload_id']);
        return ['success' => true, 'msg' => 'Deleted'];
    }

    // The note tells later why the file was added despite the check
    $check = is_valid_file($session_file['path']);
    $note = $check['error'] !== null ? "Force-added: {$check['error']}" : "Force-added.";

    $file_name = $session_file['file_name'];
    $finalize_error = finalize_uploaded_tool($session_file['path'], $file_name, $session_file['target_dir'], $note, $sync_errors);
    remove_upload_session($session_file['upload_id']);

    if ($finalize_error !== null)
        send_error($finalize_error);

    return [
        'success' => true,
        'msg' => 'Added',
        'file_name' => $session_file['file_name'],
        'target_path' => $session_file['target_dir'],
        'sync_errors' => $sync_errors
    ];
}

// Decides on a file that is another version of a tool: delete it, add it as a tool of its own, or let it replace the tool
function handle_confirm_version() {
    $decision = get_post_text('decision');
    $replace_name = basename(get_post_text('replace_name'));

    // An invalid decision is refused before the upload is claimed, so it keeps waiting for a valid one
    $is_known_decision = in_array($decision, ['delete', 'new', 'replace'], true);

    if (!$is_known_decision || ($decision === 'replace' && !is_safe_filename($replace_name)))
        send_error('Unknown decision.');

    $session_file = claim_decision_upload();
    $file_name = $session_file['file_name'];
    $target_dir = $session_file['target_dir'];

    if ($decision === 'delete') {
        remove_upload_session($session_file['upload_id']);
        return ['success' => true, 'msg' => 'Deleted'];
    }

    if ($decision === 'new') {
        $finalize_error = finalize_uploaded_tool($session_file['path'], $file_name, $target_dir, '', $sync_errors);
        remove_upload_session($session_file['upload_id']);

        if ($finalize_error !== null)
            send_error($finalize_error);

        return ['success' => true, 'msg' => 'Added', 'file_name' => $file_name, 'sync_errors' => $sync_errors];
    }

    // The new file takes the place of the chosen tool, the entry with all its settings moves to the new file name
    $installed = install_file_replacement($target_dir, $replace_name, $file_name, $session_file['path']);
    remove_upload_session($session_file['upload_id']);

    if ($installed['error'] !== null)
        send_error($installed['error']);

    // A check result of the replaced version says nothing about the new one, under its old or its new name
    clear_update_status($target_dir, $replace_name);
    clear_update_status($target_dir, $file_name);

    return [
        'success' => true,
        'msg' => 'Replaced',
        'file_name' => $file_name,
        'replaced_name' => $replace_name,
        'sync_errors' => $installed['sync_errors']
    ];
}

// Extracts an uploaded archive as a new tool bundle or as the new version of one, or deletes it
function handle_confirm_archive() {
    $decision = get_post_text('decision');

    // The tool bundle this upload is a new version of, empty for a new tool bundle
    $replace_name = get_post_text('replace_name');

    // Both are checked before the upload is claimed, so an invalid request leaves it waiting
    if ($replace_name !== '' && !is_valid_bundle_folder_name($replace_name))
        send_error('Invalid tool bundle to replace.');

    if ($decision !== 'delete' && $decision !== 'extract')
        send_error('Unknown decision.');

    $session_file = claim_decision_upload();
    $target_dir = $session_file['target_dir'];
    $archive_path = $session_file['path'];
    $archive_name = $session_file['file_name'];

    if ($decision === 'delete') {
        remove_upload_session($session_file['upload_id']);
        return ['success' => true, 'msg' => 'Deleted'];
    }

    // Neither the time limit nor a closed browser tab may cut a large extraction off halfway
    set_time_limit(0);
    ignore_user_abort(true);

    if (!is_dir($target_dir) && !@mkdir($target_dir, 0777, true)) {
        remove_upload_session($session_file['upload_id']);
        send_error('Could not create the target folder.');
    }

    // The checksum lets a later release update recognize that this exact file is installed
    $archive_hash = hash_file('sha256', $archive_path);
    $extracted = extract_archive($archive_path, $archive_name, $target_dir);

    if (isset($extracted['error'])) {
        remove_upload_session($session_file['upload_id']);
        send_error($extracted['error']);
    }

    // Without a tool to replace a new one is created and nothing existing is touched
    $installed = install_bundle_tree($target_dir, $extracted['name'], $extracted, [
        'archive_file' => $archive_name,
        'folder_size' => $extracted['size'],
        'release_marker' => $archive_hash !== false ? "sha256:{$archive_hash}" : ''
    ], $replace_name === '', $replace_name !== '' ? $replace_name : null);

    remove_upload_session($session_file['upload_id']);

    if ($installed['error'] !== null)
        send_error($installed['error']);

    // A check result of a replaced version says nothing about the new one, under its old or its new name
    if ($installed['replaced']) {
        clear_update_status($target_dir, $replace_name);
        clear_update_status($target_dir, $installed['name']);
    }

    return [
        'success' => true,
        'msg' => 'Extracted',
        'folder_name' => $installed['name'],
        'target_path' => $target_dir,
        'replaced' => $installed['replaced'],
        'renamed_from' => $installed['renamed_from'],
        'removed_commands' => $installed['removed_commands'],
        'sync_errors' => $installed['sync_errors'],
        'warnings' => $installed['warnings']
    ];
}

// ========================
// Upload sessions
// ========================

// The start of every decision on a waiting upload: the posted folder must still be configured, then the
// session file is found from the posted temp path and taken for this request alone. Ends the request on failure.
// Returns target_dir, upload_id, file_name and the path of the claimed file.
function claim_decision_upload() {
    $target_dir = rtrim(get_post_text('target_path'), '/');

    if (!is_configured_dir($target_dir, get_configured_dirs(tools_file)))
        send_error('Invalid target directory.');

    // An unmounted folder would be created in RAM and vanish at the next reboot
    if (!is_dir_reachable($target_dir))
        send_error("The folder {$target_dir} is not reachable, start the array or mount its disk.");

    // Only a file directly inside one of the plugin's own session folders, never an arbitrary path
    $real_temp_base = rtrim((string)realpath(get_temp_base_dir()), '/');
    $real_temp_file = realpath(get_post_text('temp_file'));

    if ($real_temp_file === false || $real_temp_base === '' || !is_file($real_temp_file))
        send_error('Invalid temp file.');

    if (dirname(dirname($real_temp_file)) !== $real_temp_base)
        send_error('Invalid temp file.');

    // Name and session come from the temp file itself, nothing the browser sends is trusted for them
    $file_name = basename($real_temp_file);
    $session_dir = dirname($real_temp_file);
    $upload_id = basename($session_dir);

    if (!is_safe_filename($file_name))
        send_error('Filename contains invalid characters.');

    // The file is renamed inside its session folder, which only one request can do. A second tab or click then
    // finds no file and is turned away, so an archive is never extracted twice. A claimed session counts as
    // unfinished, a request that dies halfway leaves nothing behind longer than the usual cleanup time.
    $claimed_path = "{$session_dir}/.claimed_{$file_name}";

    if (strpos($file_name, '.claimed_') === 0 || !@rename($real_temp_file, $claimed_path))
        send_error('This upload is already being processed.');

    $meta = read_upload_meta($upload_id);
    $meta['status'] = 'processing';
    write_upload_meta($upload_id, $meta);

    return ['target_dir' => $target_dir, 'upload_id' => $upload_id, 'file_name' => $file_name, 'path' => $claimed_path];
}

// Moves a finished upload into its folder and registers it. Returns an error message or null when the file is in place.
// The wrappers are rebuilt inside the same lock, their problems come back through $sync_errors.
function finalize_uploaded_tool($temp_path, $file_name, $target_path, $note, &$sync_errors) {
    $sync_errors = [];

    if (!is_dir(config_dir))
        mkdir(config_dir, 0777, true);

    if (!is_dir($target_path) && !@mkdir($target_path, 0777, true))
        return 'Could not create the target folder.';

    remove_stale_part_entries($target_path, upload_stale_seconds);

    // The slow copy out of /tmp happens outside of the lock, into a hidden file of the target folder.
    // Inside the lock only an instant rename within that folder is left.
    $part_path = get_part_path($target_path);

    if (!@rename($temp_path, $part_path)) {
        @unlink($part_path);
        return 'Could not move the file into the target folder, check the free space.';
    }

    @chmod($part_path, 0777);

    $data = open_locked_json(tools_file, $handle);
    if ($data === null) {
        $reason = error_get_last()['message'] ?? 'unknown reason';
        unlink($part_path);
        return "Could not open the configuration for writing, please upload again: {$reason}";
    }

    // The folder could have been removed while the file was copied
    if (!array_key_exists($target_path, $data)) {
        release_lock($handle);
        unlink($part_path);
        return 'Invalid target directory.';
    }

    // The folder of a tool bundle must never be replaced by a single file
    if (is_bundle_entry($data[$target_path][$file_name] ?? null)) {
        release_lock($handle);
        @unlink($part_path);
        return "A tool bundle named '{$file_name}' already exists in this folder.";
    }

    $final_path = "{$target_path}/{$file_name}";

    if (!@rename($part_path, $final_path)) {
        release_lock($handle);
        @unlink($part_path);
        return 'Could not place the file in the target folder.';
    }

    @chmod($final_path, 0777);

    // The upload replaced a registered file in place, which counts as an update. Its settings stay, only the update
    // information is read again. The marker of the installed release file no longer fits the new file, the next
    // check looks at the file itself
    if (isset($data[$target_path][$file_name])) {
        $updated_entry = with_update_info($data[$target_path][$file_name], $final_path);
        unset($updated_entry['meta']['release_marker']);
        $updated_entry['meta']['timestamp_updated'] = time();
        $data[$target_path][$file_name] = $updated_entry;

        if (!write_json(tools_file, $data)) {
            release_lock($handle);
            return 'The file was saved but its update information could not be stored.';
        }

        // The file behind the wrappers just changed, they are rebuilt inside the lock as well
        $sync_errors = sync_entry_links($target_path, $file_name, $data);
        release_lock($handle);

        // A check result of the replaced file says nothing about the new one
        clear_update_status($target_path, $file_name);
        return null;
    }

    // The suggested command name is the file name without extension, spaces become underscores and every
    // character that is not allowed in a /usr/bin name is dropped
    $suggested_call = str_replace(' ', '_', pathinfo($file_name, PATHINFO_FILENAME));
    $suggested_call = (string)preg_replace('/[^\p{L}\p{M}\p{N}_-]/u', '', $suggested_call);
    $link_path = "/usr/bin/{$suggested_call}";

    // No suggestion that would collide: a real system file (not one of the plugin's own), a command in another
    // shell folder, another enabled tool (e.g. "tool" and "tool.sh" uploaded back to back) or a custom command.
    // Lock order is tools.json first, then commands.json.
    $is_name_used = file_exists($link_path) || is_link($link_path);
    $is_system_file = $is_name_used && !is_link_owned_by_plugin($link_path);
    $is_taken = $is_system_file
        || find_system_command_path($suggested_call) !== null
        || find_tool_call_param_collision($suggested_call, $data, $target_path, $file_name) !== null
        || find_command_name_collision($suggested_call, load_json(commands_file), '') !== null;

    if ($suggested_call === '' || $is_taken)
        $suggested_call = '';

    $commands = $suggested_call !== '' ? [['name' => $suggested_call]] : [];
    $data[$target_path][$file_name] = create_file_entry($final_path, $commands, $note);

    // Two enabled tools never share a shown name, a new file named like an enabled tool starts disabled
    if (find_shown_name_collision($file_name, $data, $target_path, $file_name) !== null)
        $data[$target_path][$file_name]['settings']['enabled'] = false;

    if (!write_json(tools_file, $data)) {
        release_lock($handle);
        return 'The file was saved but could not be registered, it shows up as unregistered file.';
    }

    // The wrappers follow the new entry inside the same lock, no other request can come in between
    $sync_errors = sync_entry_links($target_path, $file_name, $data);
    release_lock($handle);

    return null;
}

// Removes every unfinished session without a chunk for a long time, e.g. after a closed browser tab
function remove_stale_uploads() {
    $temp_base_dir = get_temp_base_dir();

    foreach (list_directory_entries($temp_base_dir) as $entry) {
        $entry_path = "{$temp_base_dir}{$entry}";

        // Cancel markers only have to outlive the requests that are still on their way
        if (text_ends_with($entry, '.cancelled') && time() - (int)@filemtime($entry_path) > upload_stale_seconds) {
            @unlink($entry_path);
            continue;
        }

        // A session waiting for a decision stays until the person decides
        if (!is_dir($entry_path) || is_waiting_for_decision(read_upload_meta($entry)))
            continue;

        // Every chunk touches the settings file, so its age is the time since the last activity
        $meta_path = get_upload_meta_path($entry);
        $last_activity = file_exists($meta_path) ? filemtime($meta_path) : filemtime($entry_path);

        if (time() - $last_activity > upload_stale_seconds)
            remove_upload_session($entry);
    }
}

// A failed file check, an archive or another version of a tool waits for the person's decision
function is_waiting_for_decision($meta) {
    return in_array($meta['status'] ?? '', ['mismatch', 'archive', 'version'], true);
}

// Reads the settings of a session (target_path, status, ...), empty when the session does not exist
function read_upload_meta($upload_id) {
    $meta = json_decode((string)@file_get_contents(get_upload_meta_path($upload_id)), true);
    return is_array($meta) ? $meta : [];
}

function write_upload_meta($upload_id, $meta) {
    file_put_contents(get_upload_meta_path($upload_id), json_encode($meta, JSON_INVALID_UTF8_SUBSTITUTE));
}

// Every session owns a folder named after its id, its settings live in a JSON file next to it
function get_upload_meta_path($upload_id) {
    $temp_base_dir = get_temp_base_dir();
    return "{$temp_base_dir}{$upload_id}.json";
}

// Removes the file, the folder and the settings of a session
function remove_upload_session($upload_id) {
    $temp_base_dir = get_temp_base_dir();
    $upload_dir = "{$temp_base_dir}{$upload_id}/";

    foreach (list_directory_entries($upload_dir) as $entry)
        @unlink("{$upload_dir}{$entry}");

    @rmdir($upload_dir);
    @unlink(get_upload_meta_path($upload_id));
}

// Only a folder from the Folder Settings may receive a file
function is_configured_dir($path, $configured_dirs) {
    return in_array($path, $configured_dirs, true);
}

function is_upload_cancelled($upload_id) {
    return file_exists(get_cancel_marker_path($upload_id));
}

// A cancelled upload leaves a marker, so its requests that arrive after the cancel are rejected
function get_cancel_marker_path($upload_id) {
    $temp_base_dir = get_temp_base_dir();
    return "{$temp_base_dir}{$upload_id}.cancelled";
}