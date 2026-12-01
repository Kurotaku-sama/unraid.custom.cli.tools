<?
// Safe extraction of tar and zip archives into a hidden work folder of the target folder,
// plus running helper programs without a shell

require_once __DIR__ . '/helper_basics.php';

// ========================
// Constants
// ========================

// Largest total unpacked size, protects the disk against archives that unpack to a huge size
const max_archive_unpacked_bytes = 17179869184;

// Most entries (files, folders, links) an archive may contain
const max_archive_entries = 200000;

// Free space (64 MB) that has to remain after an upload, extraction or update
const space_reserve_bytes = 67108864;

// Supported archive extensions and how each one is extracted, compared without case
const archive_extensions = [
    '.tar.gz' => 'tar', '.tgz' => 'tar',
    '.tar.xz' => 'tar', '.txz' => 'tar',
    '.tar.bz2' => 'tar', '.tbz2' => 'tar', '.tbz' => 'tar',
    '.tar.zst' => 'tar', '.tzst' => 'tar',
    '.tar' => 'tar',
    '.zip' => 'zip'
];

// ========================
// Archive names
// ========================

// Returns "tar" or "zip", null when the file is no supported archive
function get_archive_kind($filename) {
    $extension = get_archive_extension($filename);
    return $extension === null ? null : archive_extensions[$extension];
}

// Returns the archive extension of a file name (e.g. ".tar.xz"), null when it is no supported archive
function get_archive_extension($filename) {
    $lower_name = strtolower((string)$filename);

    foreach (archive_extensions as $extension => $kind)
        if (strlen($lower_name) > strlen($extension) && text_ends_with($lower_name, $extension))
            return $extension;

    return null;
}

// Returns the file name without its archive extension
function get_archive_base_name($filename) {
    $extension = get_archive_extension($filename);
    return $extension === null ? (string)$filename : substr($filename, 0, -strlen($extension));
}

// Hidden names are reserved for the plugin's own work folders
function is_valid_bundle_folder_name($name) {
    return is_safe_filename($name) && strpos($name, '.') !== 0;
}

// Checks one entry name of an archive: no absolute path, no .. segment, no backslash, no control characters.
// Returns the cleaned relative name, an empty string for the top entry ("./"), null when it is not allowed.
function get_safe_archive_member_name($name) {
    if (!is_string($name) || $name === '' || strpos($name, '/') === 0)
        return null;

    if (preg_match('/[\x00-\x1F\x7F\\\\]/', $name) === 1)
        return null;

    if (in_array('..', explode('/', $name), true))
        return null;

    return normalize_path($name);
}

// ========================
// Work folders
// ========================

// Removes leftovers of uploads, extractions and updates that stopped halfway, all start with ".ub_part_".
// One that is still in use keeps a fresh modification time.
function remove_stale_part_entries($target_dir, $max_age_seconds = 3600) {
    foreach (list_directory_entries($target_dir) as $entry)
        if (strpos($entry, '.ub_part_') === 0 && time() - (int)@filemtime("{$target_dir}/{$entry}") > $max_age_seconds)
            remove_tree("{$target_dir}/{$entry}");
}

// Returns a fresh hidden path inside the target folder for the plugin's work files
function get_part_path($target_dir, $suffix = '') {
    $part_id = bin2hex(random_bytes(6));
    return "{$target_dir}/.ub_part_{$part_id}{$suffix}";
}

// ========================
// Extraction
// ========================

// Extracts an archive into a hidden folder of the target folder and finds the folder that becomes the tool.
// Returns staging (the hidden folder), root (the future tool folder), name (its suggested name) and size,
// or an error. The caller removes staging when it does not use it.
function extract_archive($archive_path, $archive_name, $target_dir) {
    $kind = get_archive_kind($archive_name);

    if ($kind === null)
        return ['error' => 'This file is no supported archive (.zip, .tar.gz, .tgz, .tar.xz, .txz, .tar.bz2, .tbz, .tar.zst or .tar).'];

    remove_stale_part_entries($target_dir);

    // The hidden folder only becomes the tool folder once it is complete and checked, so a failed extraction
    // never leaves half a tool behind. On the same file system it is later moved into place with a rename.
    $staging_dir = get_part_path($target_dir);

    if (!@mkdir($staging_dir, 0777))
        return ['error' => 'Could not create a temporary folder in the target folder.'];

    if ($kind === 'tar') {
        // A tar archive is listed and checked completely before anything is written
        $listing = inspect_tar_archive($archive_path);
        $unpacked_size = $listing['size'] ?? 0;
        $extract_error = $listing['error'] ?? null;
        $free_space = @disk_free_space($target_dir);

        if ($extract_error === null && $free_space !== false && $free_space < $unpacked_size + space_reserve_bytes)
            $extract_error = 'Not enough free space in the folder to extract the archive.';

        // Ownership never comes from the archive, everything belongs to the user running the extraction
        if ($extract_error === null) {
            $tar_command = ['tar', '-xf', $archive_path, '-C', $staging_dir, '--no-same-owner', '--no-overwrite-dir'];
            $result = run_process($tar_command, null, get_process_env());

            if ($result['exit_code'] !== 0) {
                $details = $result['stderr'] !== '' ? " {$result['stderr']}" : '';
                $extract_error = "The archive could not be extracted.{$details}";
            }
        }
    } else {
        $extracted = extract_zip_archive($archive_path, $staging_dir);
        $extract_error = $extracted['error'] ?? null;
        $unpacked_size = $extracted['size'] ?? 0;
    }

    if ($extract_error !== null) {
        remove_tree($staging_dir);
        return ['error' => $extract_error];
    }

    sanitize_extracted_tree($staging_dir);

    // The cleanup above may have removed everything
    $top_entries = list_directory_entries($staging_dir);

    if (empty($top_entries)) {
        remove_tree($staging_dir);
        return ['error' => 'The archive contains no usable files.'];
    }

    // An archive with exactly one top folder (the usual case) uses that folder.
    // Otherwise everything stays together in a folder named after the archive.
    $single_entry = count($top_entries) === 1 ? $top_entries[0] : null;
    $single_path = "{$staging_dir}/{$single_entry}";
    $has_single_folder = $single_entry !== null && is_dir($single_path) && !is_link($single_path);

    $root = $has_single_folder ? $single_path : $staging_dir;
    $name = get_archive_base_name($archive_name);

    if ($has_single_folder && is_valid_bundle_folder_name($single_entry))
        $name = $single_entry;

    if (!is_valid_bundle_folder_name($name)) {
        remove_tree($staging_dir);
        return ['error' => 'The archive has no usable folder name.'];
    }

    return ['staging' => $staging_dir, 'root' => $root, 'name' => $name, 'size' => $unpacked_size];
}

// Lists a tar archive without extracting it, returns the entry count and the unpacked size or an error.
// Absolute paths, .. segments and device files make the whole archive count as unsafe.
// tar prints one line per entry while it reads, the listing stops at the first problem.
function inspect_tar_archive($archive_path) {
    $entry_count = 0;
    $total_size = 0;
    $error = null;

    // GNU tar prints "<mode> <uid>/<gid> <size> <date> <time> <name>", a device file shows "major,minor" as size
    $line_pattern = '/^([-dlhbcps])\S{9}\S*\s+\S+\s+(\d+|\d+,\s*\d+)\s+\d{4}-\d{2}-\d{2}\s+\d{2}:\d{2}(?::\d{2})?\s(.*)$/D';

    // literal quoting prints names as they are, the default would escape every non ASCII character
    $tar_command = ['tar', '-tvf', $archive_path, '--numeric-owner', '--quoting-style=literal'];

    $check_line = function($line) use (&$entry_count, &$total_size, &$error, $line_pattern) {
        if (preg_match($line_pattern, $line, $matches) !== 1) {
            $error = 'The archive listing could not be read.';
            return false;
        }

        // The first mode character is the kind: - file, d folder, l symlink, h hard link,
        // b, c, p, s block device, character device, pipe, socket
        [, $type, $size, $name] = $matches;

        if (in_array($type, ['b', 'c', 'p', 's'], true)) {
            $error = 'The archive contains device files, which are not allowed.';
            return false;
        }

        // The link target follows the name, only the name itself is checked here
        if ($type === 'l')
            $name = explode(' -> ', $name, 2)[0];
        elseif ($type === 'h')
            $name = explode(' link to ', $name, 2)[0];

        if (get_safe_archive_member_name($name) === null) {
            $error = "The archive contains the unsafe entry '{$name}'.";
            return false;
        }

        // The listed sizes are unpacked sizes, their sum is what extracting writes to the disk
        $entry_count++;
        $total_size += (int)$size;

        if ($entry_count > max_archive_entries) {
            $error = 'The archive contains too many files.';
            return false;
        }

        if ($total_size > max_archive_unpacked_bytes) {
            $error = 'The archive unpacks to more than the allowed size.';
            return false;
        }

        return true;
    };

    $result = run_process($tar_command, $check_line, get_process_env());

    // A refused entry stops tar early, its reason tells more than the exit code
    if ($error !== null)
        return ['error' => $error];

    if ($result['exit_code'] !== 0) {
        $details = $result['stderr'] !== '' ? " {$result['stderr']}" : '';
        return ['error' => "The archive could not be read, it may be damaged or use an unsupported compression.{$details}"];
    }

    if ($entry_count === 0)
        return ['error' => 'The archive is empty.'];

    return ['entry_count' => $entry_count, 'size' => $total_size];
}

// Checks and extracts a zip archive entry by entry into an empty folder, returns the unpacked size or an error.
// extractTo() is never used: every name, size and type is checked, symlinks are only created at the end.
function extract_zip_archive($archive_path, $staging_dir) {
    // ZipArchive comes from PHP's zip extension, a PHP build may lack it
    if (!class_exists('ZipArchive'))
        return ['error' => 'This system cannot extract zip archives.'];

    $zip = new ZipArchive();

    if ($zip->open($archive_path) !== true)
        return ['error' => 'The zip archive could not be opened, it may be damaged.'];

    $entries = [];
    $total_size = 0;

    // First pass: every entry is checked before a single byte is written
    for ($index = 0; $index < $zip->numFiles; $index++) {
        $stat = $zip->statIndex($index);
        $name = get_safe_archive_member_name($stat['name'] ?? null);

        if ($name === null) {
            $zip->close();
            return ['error' => "The archive contains an unsafe entry."];
        }

        if ($name === '')
            continue;

        // Unix file type and permissions sit in the upper 16 bits of the external attributes.
        // Archives made on other systems have none, the mode then stays 0.
        $mode = 0;
        $opsys = 0;
        $attributes = 0;

        if ($zip->getExternalAttributesIndex($index, $opsys, $attributes) && $opsys === ZipArchive::OPSYS_UNIX)
            $mode = ($attributes >> 16) & 0xFFFF;

        // 0040000 folder, 0120000 symlink, 0100000 file. Without unix information a trailing slash marks a folder.
        $file_type = $mode & 0170000;

        if ($file_type === 0)
            $type = text_ends_with((string)$stat['name'], '/') ? 'dir' : 'file';
        elseif ($file_type === 0040000)
            $type = 'dir';
        elseif ($file_type === 0120000)
            $type = 'link';
        elseif ($file_type === 0100000)
            $type = 'file';
        else {
            $zip->close();
            return ['error' => 'The archive contains device files, which are not allowed.'];
        }

        // These are the stated sizes, the second pass makes sure every entry really has that size
        $total_size += (int)$stat['size'];
        $entries[] = [
            'index' => $index,
            'name' => $name,
            'raw_name' => (string)$stat['name'],
            'type' => $type,
            'mode' => $mode,
            'size' => (int)$stat['size']
        ];

        if (count($entries) > max_archive_entries || $total_size > max_archive_unpacked_bytes) {
            $zip->close();
            return ['error' => 'The archive contains too many files or unpacks to more than the allowed size.'];
        }
    }

    if (empty($entries)) {
        $zip->close();
        return ['error' => 'The archive is empty.'];
    }

    // A full disk is noticed now instead of halfway through
    $free_space = @disk_free_space($staging_dir);

    if ($free_space !== false && $free_space < $total_size + space_reserve_bytes) {
        $zip->close();
        return ['error' => 'Not enough free space in the folder to extract the archive.'];
    }

    // Second pass: folders and files are written, links are only collected, so nothing is written through a link
    $links = [];
    $written_size = 0;

    foreach ($entries as $entry) {
        $target_path = "{$staging_dir}/{$entry['name']}";

        if ($entry['type'] === 'dir') {
            if (!is_dir($target_path) && !@mkdir($target_path, 0777, true)) {
                $zip->close();
                return ['error' => "The folder '{$entry['name']}' could not be created."];
            }

            continue;
        }

        // Zip archives may leave out folder entries, the parents of a file are created on the way
        $parent_dir = dirname($target_path);

        if (!is_dir($parent_dir) && !@mkdir($parent_dir, 0777, true)) {
            $zip->close();
            return ['error' => "The folder for '{$entry['name']}' could not be created."];
        }

        if ($entry['type'] === 'link') {
            $links[] = ['path' => $target_path, 'target' => (string)$zip->getFromIndex($entry['index'], 4096)];
            continue;
        }

        // Opening by position keeps entries of the same name apart where PHP supports it.
        // Mode "x" fails on an existing file, an entry that appears twice cannot overwrite the first.
        if (method_exists($zip, 'getStreamIndex'))
            $input = $zip->getStreamIndex($entry['index']);
        else
            $input = $zip->getStream($entry['raw_name']);

        $output = $input ? @fopen($target_path, 'xb') : false;

        if (!$input || !$output) {
            if ($input)
                fclose($input);

            $zip->close();
            return ['error' => "The file '{$entry['name']}' could not be extracted."];
        }

        // One byte more than stated is let through, so a larger entry is noticed
        $copied = stream_copy_to_stream($input, $output, $entry['size'] + 1);
        fclose($input);
        fclose($output);

        $written_size += (int)$copied;

        if ($copied !== $entry['size'] || $written_size > max_archive_unpacked_bytes) {
            $zip->close();
            return ['error' => "The file '{$entry['name']}' does not match its size in the archive."];
        }

        // Only the executable bit survives
        @chmod($target_path, ($entry['mode'] & 0111) !== 0 ? 0777 : 0666);
    }

    $zip->close();

    // Links come last, once every file and folder is in place. A target with a null byte is skipped.
    // sanitize_extracted_tree() removes every link that leaves the folder afterwards.
    foreach ($links as $link)
        if ($link['target'] !== '' && strpos($link['target'], "\0") === false)
            @symlink($link['target'], $link['path']);

    return ['size' => $total_size];
}

// Makes an extracted tree safe: links that leave it and special files are removed,
// setuid, setgid and sticky bits are dropped and everything gets the usual permissions
function sanitize_extracted_tree($root) {
    $real_root = realpath($root);
    $links = [];
    $pending_dirs = [$root];

    while (!empty($pending_dirs)) {
        $current_dir = array_pop($pending_dirs);

        foreach (list_directory_entries($current_dir) as $entry) {
            $path = "{$current_dir}/{$entry}";

            if (is_link($path))
                $links[] = $path;
            elseif (is_dir($path)) {
                @chmod($path, 0777);
                $pending_dirs[] = $path;
            } elseif (!is_file($path))
                @unlink($path);
            else
                @chmod($path, (fileperms($path) & 0111) !== 0 ? 0777 : 0666);
        }
    }

    // A link is checked by its written target and by where it really ends up. The first catches links that
    // point outside directly, the second those that get outside through another link. Removing one link can
    // make another one dangle, which is harmless, so the check repeats until nothing changes.
    do {
        $removed_any = false;

        foreach ($links as $link_index => $link_path) {
            $target = (string)readlink($link_path);
            $link_dir = dirname($link_path);
            $written_target = normalize_path(strpos($target, '/') === 0 ? $target : "{$link_dir}/{$target}");
            $resolved_target = realpath($link_path);

            $is_resolvable = $resolved_target !== false && $real_root !== false;
            $is_outside = !is_path_inside_root($written_target, $root)
                || ($is_resolvable && !is_path_inside_root($resolved_target, $real_root));

            if ($is_outside) {
                @unlink($link_path);
                unset($links[$link_index]);
                $removed_any = true;
            }
        }
    } while ($removed_any);
}

// ========================
// Processes
// ========================

// Runs a program from an argument array without a shell. Every output line goes to $line_handler,
// which can return false to stop the program. Returns the exit code, the error output and whether it was stopped.
function run_process($command, $line_handler = null, $env = null) {
    $pipes = [];
    $descriptors = [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $process = @proc_open($command, $descriptors, $pipes, null, $env);

    if (!is_resource($process))
        return ['exit_code' => -1, 'stderr' => 'The program could not be started.', 'stopped' => false];

    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);

    $open_streams = [1 => $pipes[1], 2 => $pipes[2]];
    $line_buffer = '';
    $stderr = '';
    $stopped = false;

    // Both outputs are read side by side, a program that fills one while only the other is read would block
    while (!empty($open_streams)) {
        $readable = array_values($open_streams);
        $unused_write = null;
        $unused_except = null;

        if (@stream_select($readable, $unused_write, $unused_except, 5) === false)
            break;

        foreach ($readable as $stream) {
            $stream_index = array_search($stream, $open_streams, true);
            $chunk = fread($stream, 65536);

            if ($chunk === false || $chunk === '') {
                if (feof($stream)) {
                    fclose($stream);
                    unset($open_streams[$stream_index]);
                }

                continue;
            }

            // The error output is only kept up to a size that still fits a message
            if ($stream_index === 2) {
                if (strlen($stderr) < 16384)
                    $stderr .= $chunk;

                continue;
            }

            // A stopped program is only drained until it closes its output
            if ($stopped || $line_handler === null)
                continue;

            $line_buffer .= $chunk;

            while (!$stopped && ($line_end = strpos($line_buffer, "\n")) !== false) {
                $line = substr($line_buffer, 0, $line_end);
                $line_buffer = substr($line_buffer, $line_end + 1);

                if ($line_handler($line) === false) {
                    $stopped = true;
                    proc_terminate($process);
                }
            }
        }
    }

    // The last line has no line break behind it
    if (!$stopped && $line_handler !== null && $line_buffer !== '' && $line_handler($line_buffer) === false)
        $stopped = true;

    $exit_code = proc_close($process);

    return ['exit_code' => $exit_code, 'stderr' => trim($stderr), 'stopped' => $stopped];
}

// A fixed locale keeps the output of helper programs in the format the parsers expect
function get_process_env($extra = []) {
    $path = getenv('PATH') ?: '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin';
    return array_merge(['PATH' => $path, 'LC_ALL' => 'C'], $extra);
}