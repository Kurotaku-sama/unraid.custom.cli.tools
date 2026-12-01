<?
// Tool bundles: programs that come as a whole folder (e.g. ffmpeg, Java, ExifTool).
// Other versions of a tool, installing an extracted folder, finding and checking the programs inside.

require_once __DIR__ . '/helper_basics.php';
require_once __DIR__ . '/helper_links.php';
require_once __DIR__ . '/helper_extraction.php';
require_once __DIR__ . '/helper_releases.php';

// ========================
// Constants
// ========================

// How deep the program scan goes and how many entries it looks at in total
const bundle_scan_max_depth = 6;
const bundle_scan_max_visits = 20000;

// Most programs and folders offered in the dropdowns of one tool bundle
const bundle_scan_max_results = 300;

// Deepest folder offered as library folder, counted from the top of the archive
const bundle_folder_max_depth = 3;

// Names of systems in file names (x86_64, x64, amd64, aarch64, linux64, ...). Their digits are no version.
// They only count as a whole word, a letter or digit right next to one makes it part of another word.
const architecture_names_pattern = 'x86[_-]64|x86|x64|amd64|aarch64|arm64|armv\d+l?|armhf|i[3-6]86|ppc64le|s390x|riscv64|linux(?:32|64)|win(?:32|64)';

// ========================
// Other versions of a tool
// ========================

// Lists every tool bundle of a folder as possible target of an uploaded archive, most similar names first.
// Each comes with its archive file, both versions, whether the upload is newer (1), older (-1) or the same (0),
// a similarity from 0 to 100 and whether the names match exactly without their version numbers.
function list_bundle_replace_candidates($tool_data, $target_dir, $archive_name) {
    $new_base = get_archive_base_name($archive_name);
    $new_signature = get_version_signature($new_base);
    $new_version = get_version_text($new_base);
    $candidates = [];

    foreach ($tool_data[$target_dir] ?? [] as $name => $meta) {
        // A folder name that looks like a number is an integer key in PHP
        $name = (string)$name;

        if (!is_bundle_entry($meta))
            continue;

        // The archive file names the version best, an entry without one falls back to its folder name
        $archive_file = (string)($meta['meta']['archive_file'] ?? '');
        $old_base = $archive_file !== '' ? get_archive_base_name($archive_file) : $name;
        $old_version = get_version_text($old_base);
        [$old_display, $new_display] = get_version_display_texts($old_base, $new_base);

        // Names are compared without version numbers and case, the better of archive and folder name counts
        similar_text(strtolower(get_version_signature($old_base)), strtolower($new_signature), $archive_similarity);
        similar_text(strtolower(get_version_signature($name)), strtolower($new_signature), $folder_similarity);

        $comparison = 0;
        if ($new_version !== '' && $old_version !== '')
            $comparison = version_compare($new_version, $old_version);

        $is_match = get_version_signature($old_base) === $new_signature || get_version_signature($name) === $new_signature;

        $candidates[] = [
            'name' => $name,
            'archive_file' => $archive_file,
            'old_version' => $old_display,
            'new_version' => $new_display,
            'comparison' => $comparison,
            'similarity' => (int)round(max($archive_similarity, $folder_similarity)),
            'is_match' => $is_match
        ];
    }

    usort($candidates, fn($a, $b) => ($b['similarity'] <=> $a['similarity']) ?: compare_names($a['name'], $b['name']));
    return $candidates;
}

// Lists the tools of a folder that are another version of an uploaded file, compared by their names
// without version numbers ("ocrmypdf-17.13.0-...AppImage" and "ocrmypdf-17.12.1-...AppImage").
// A file of exactly the same name is not listed, the upload replaces it in place anyway.
function list_file_version_candidates($tool_data, $target_dir, $file_name) {
    $new_signature = get_version_signature($file_name);
    $new_version = get_version_text($file_name);
    $candidates = [];

    // A name without any number has no other versions
    if ($new_signature === $file_name)
        return [];

    foreach ($tool_data[$target_dir] ?? [] as $name => $meta) {
        // A file name that looks like a number is an integer key in PHP
        $name = (string)$name;

        if ($name === $file_name || is_bundle_entry($meta) || !is_file("{$target_dir}/{$name}"))
            continue;

        if (get_version_signature($name) !== $new_signature)
            continue;

        $old_version = get_version_text($name);
        [$old_display, $new_display] = get_version_display_texts($name, $file_name);

        $comparison = 0;
        if ($new_version !== '' && $old_version !== '')
            $comparison = version_compare($new_version, $old_version);

        $candidates[] = ['name' => $name, 'old_version' => $old_display, 'new_version' => $new_display, 'comparison' => $comparison];
    }

    usort($candidates, fn($a, $b) => compare_names($a['name'], $b['name']));
    return $candidates;
}

// Turns every version number into "#": "Image-ExifTool-13.59" and "Image-ExifTool-13.61" both become "Image-ExifTool-#".
// Digits that are no version stay: architecture names (x86_64, x64, amd64, aarch64, linux64, ...)
// and digits at the start of the name that belong to the program ("7z2606-linux-x64" becomes "7z#-linux-x64").
function get_version_signature($name) {
    $architecture = architecture_names_pattern;

    // Whatever the group "keep" matches stays as it is, every other number becomes "#"
    $pattern = "/(?<keep>(?<![a-z0-9])(?:{$architecture})(?![a-z0-9])|^\d+(?=[a-z]))|\d+(?:\.\d+)*/i";

    return (string)preg_replace_callback($pattern, function ($match) {
        return ($match['keep'] ?? '') !== '' ? $match[0] : '#';
    }, (string)$name);
}

// Joins every number of a name into one version text ("13.61"), empty when the name has none
function get_version_text($name) {
    preg_match_all('/\d+(?:\.\d+)*/', (string)$name, $matches);
    return implode('.', $matches[0]);
}

// Returns the versions in which two names differ, for display: "ImageMagick-7.1.2-35-..." and "ImageMagick-7.1.2-36-..."
// give "7.1.2-35" and "7.1.2-36". Numbers joined by one of . - _ + form one version, a letter in between separates
// them. Names with a different count of versions are shown with all of them.
function get_version_display_texts($old_name, $new_name) {
    $architecture = architecture_names_pattern;
    $versions = [];

    // Architecture names are taken out first, "x86_64" would otherwise count as the version "86_64"
    foreach ([$old_name, $new_name] as $name) {
        $without_architecture = (string)preg_replace("/(?<![a-z0-9])(?:{$architecture})(?![a-z0-9])/i", ' ', (string)$name);
        preg_match_all('/\d+(?:[._+-]\d+)*/', $without_architecture, $matches);
        $versions[] = $matches[0];
    }

    [$old_numbers, $new_numbers] = $versions;

    if (count($old_numbers) !== count($new_numbers))
        return [implode('.', $old_numbers), implode('.', $new_numbers)];

    $old_parts = [];
    $new_parts = [];

    foreach ($old_numbers as $index => $old_number) {
        if ($old_number === $new_numbers[$index])
            continue;

        $old_parts[] = $old_number;
        $new_parts[] = $new_numbers[$index];
    }

    return [implode(', ', $old_parts), implode(', ', $new_parts)];
}

// ========================
// Installing an extracted archive
// ========================

// Moves an extracted tree into place as the folder of a tool bundle and registers it, under the lock of tools.json.
// $replace_name is the tool bundle whose folder is replaced. Without it a new tool is created under a free name,
// an existing tool is only replaced when it was chosen explicitly. A replaced tool keeps every setting and takes
// the new folder name, unless that name is taken. Commands whose program is missing in the new folder are removed.
// $allow_create is false for updates, whose entry must still exist.
// $meta_updates are the archive's own fields (archive_file, folder_size, release_marker), they go into meta.
// Returns error (or null), name, replaced, renamed_from, removed_commands, sync_errors and warnings.
function install_bundle_tree($target_dir, $name, $extracted, $meta_updates, $allow_create, $replace_name = null) {
    $empty_result = ['name' => null, 'replaced' => false, 'removed_commands' => [], 'sync_errors' => [], 'warnings' => []];

    $failure = function($message) use ($extracted, $empty_result) {
        remove_tree($extracted['staging']);
        return array_merge($empty_result, ['error' => $message]);
    };

    $data = open_locked_json(tools_file, $handle);
    if ($data === null) {
        $reason = error_get_last()['message'] ?? 'unknown reason';
        return $failure("Could not open the configuration for writing: {$reason}");
    }

    // The folder could have been removed from the configuration in the meantime
    if (!array_key_exists($target_dir, $data)) {
        release_lock($handle);
        return $failure('Invalid target directory.');
    }

    // A new tool bundle never takes the name of something that exists. It tries the extracted name, the archive's
    // own name, then the extracted name with a number ("bin-2"), and gets null when none is free.
    if ($replace_name === null) {
        $candidates = [$name, get_archive_base_name((string)($meta_updates['archive_file'] ?? ''))];

        for ($number = 2; $number <= 99; $number++)
            $candidates[] = "{$name}-{$number}";

        $name = null;

        foreach ($candidates as $candidate) {
            $candidate_path = "{$target_dir}/{$candidate}";
            $is_taken = isset($data[$target_dir][$candidate]) || file_exists($candidate_path) || is_link($candidate_path);

            if ($candidate !== '' && is_valid_bundle_folder_name($candidate) && !$is_taken) {
                $name = $candidate;
                break;
            }
        }
    }

    $old_name = $replace_name ?? $name;
    $existing_entry = $replace_name !== null ? ($data[$target_dir][$replace_name] ?? null) : null;
    $entry_error = null;

    if ($name === null)
        $entry_error = 'No free folder name was found for the tool bundle.';
    elseif ($replace_name === null && !$allow_create)
        $entry_error = 'The tool was removed while the update was loading.';
    elseif ($replace_name !== null && $existing_entry === null)
        $entry_error = "The tool bundle '{$replace_name}' no longer exists.";
    elseif ($existing_entry !== null && !is_bundle_entry($existing_entry))
        $entry_error = "'{$replace_name}' is a single file, an archive cannot replace it.";

    if ($entry_error !== null) {
        release_lock($handle);
        return $failure($entry_error);
    }

    // A replaced tool takes the new folder name, unless another entry or file already uses it
    $new_folder_path = "{$target_dir}/{$name}";
    $new_name_in_use = isset($data[$target_dir][$name]) || file_exists($new_folder_path) || is_link($new_folder_path);

    if ($existing_entry !== null && $name !== $old_name && $new_name_in_use)
        $name = $old_name;

    $old_path = "{$target_dir}/{$old_name}";
    $final_path = "{$target_dir}/{$name}";

    // The old folder is moved aside and the new one takes its place, both are instant renames in the same folder.
    // A running program keeps its files open and is not disturbed.
    $backup_path = null;

    if ($existing_entry !== null && (file_exists($old_path) || is_link($old_path))) {
        $backup_path = get_part_path($target_dir, '_old');

        if (!@rename($old_path, $backup_path)) {
            release_lock($handle);
            return $failure('Could not move the old version aside.');
        }

        // rename keeps the old modification time, often the date of the archive. The backup gets the current one,
        // the stale cleanup of a parallel upload would remove it at once otherwise
        @touch($backup_path);
    }

    if (!@rename($extracted['root'], $final_path)) {
        if ($backup_path !== null)
            @rename($backup_path, $old_path);

        release_lock($handle);
        return $failure('Could not place the extracted folder.');
    }

    // The hidden extraction folder stays behind empty when the archive had a single top folder
    if ($extracted['root'] !== $extracted['staging'])
        @rmdir($extracted['staging']);

    @chmod($final_path, 0777);
    $removed_commands = [];

    // Lock order is tools.json first, then commands.json, every handler follows it
    if ($existing_entry === null)
        $meta = build_new_bundle_entry($data, load_json(commands_file), $target_dir, $name, $meta_updates);
    else {
        // The archive's own fields (file name, size, marker) and the time of the update change, every setting stays
        $meta = $existing_entry;
        $meta['meta'] = array_merge($existing_entry['meta'] ?? [], $meta_updates);
        $meta['meta']['timestamp_updated'] = time();

        // Commands whose program no longer exists are removed, e.g. after a new version renamed a file.
        // A command set to Unset has no program to lose and stays for later.
        $kept_commands = [];

        foreach (get_tool_commands($meta) as $command) {
            if ($command['path'] === '' || is_file("{$final_path}/{$command['path']}"))
                $kept_commands[] = $command;
            elseif ($command['name'] !== '')
                $removed_commands[] = "{$command['name']} ({$command['path']})";
            else
                $removed_commands[] = $command['path'];
        }

        $meta['settings']['commands'] = $kept_commands;
    }

    if ($old_name !== $name)
        unset($data[$target_dir][$old_name]);

    $data[$target_dir][$name] = $meta;

    // A new folder name changes the shown name of a tool without display name, two enabled tools never share one
    $name_warning = null;
    $shown_name = get_tool_shown_name($name, $meta);
    $is_renamed = $existing_entry !== null && $old_name !== $name;
    $collision = find_shown_name_collision($shown_name, $data, $target_dir, $name);

    if ($is_renamed && is_entry_enabled($meta['settings']) && $collision !== null) {
        $data[$target_dir][$name]['settings']['enabled'] = false;
        $name_warning = "The tool was disabled, another enabled tool is already shown as '{$shown_name}'.";
    }

    if (!write_json(tools_file, $data)) {
        // The configuration stays as it was, so the folder goes back as well
        $rejected_path = get_part_path($target_dir, '_rejected');
        @rename($final_path, $rejected_path);

        if ($backup_path !== null)
            @rename($backup_path, $old_path);

        release_lock($handle);
        remove_tree($rejected_path);

        return array_merge($empty_result, ['error' => 'Could not write the configuration, nothing was changed.']);
    }

    // The old commands go first, the new ones use the same names and would count as taken
    if ($existing_entry !== null)
        remove_links_for_sources([$old_path]);

    $sync_errors = sync_entry_links($target_dir, $name, $data);
    release_lock($handle);

    if ($name_warning !== null)
        $sync_errors[] = $name_warning;

    // The old version goes once nothing points to it. A failed removal is caught by the stale cleanup later.
    if ($backup_path !== null)
        remove_tree($backup_path);

    $library_folder = (string)($meta['settings']['library_folder'] ?? '');

    return [
        'error' => null,
        'name' => $name,
        'replaced' => $existing_entry !== null,
        'renamed_from' => $existing_entry !== null && $old_name !== $name ? $old_name : null,
        'removed_commands' => $removed_commands,
        'sync_errors' => $sync_errors,
        'warnings' => check_bundle_commands($final_path, get_tool_commands($meta), $library_folder)
    ];
}

// The entry of a new tool bundle in the folder $target_dir/$name, written by an extracted archive and by the
// registration of a folder copied in by hand. $meta_updates are the folder's own fields (archive_file, folder_size,
// release_marker). The caller holds the lock of tools.json.
function build_new_bundle_entry($data, $command_data, $target_dir, $name, $meta_updates) {
    $scan = scan_bundle_tree("{$target_dir}/{$name}");
    $suggested_commands = suggest_bundle_commands($scan['executables'], $data, $command_data, $target_dir, $name);

    // The first release file pattern comes from the uploaded archive name: every version number becomes "#",
    // the extension stays ("ffmpeg-n9.0-linux64-gpl-9.0.tar.xz" becomes "ffmpeg-n#-linux#-gpl-#.tar.xz").
    // Updates then follow new versions while other variants never match. The extension is kept out of the
    // replacement, ".tar.bz2" would turn into ".tar.bz#" otherwise. A folder without archive gets no pattern.
    $archive_file = (string)($meta_updates['archive_file'] ?? '');
    $archive_base = get_archive_base_name($archive_file);
    $base_pattern = get_version_signature($archive_base);
    $original_extension = substr($archive_file, strlen($archive_base));
    $asset_pattern = "{$base_pattern}{$original_extension}";

    if (get_archive_extension($archive_file) === null || !is_valid_asset_pattern($asset_pattern))
        $asset_pattern = '';

    // Two enabled tools never share a shown name, a new bundle named like an enabled tool starts disabled
    $is_name_free = find_shown_name_collision($name, $data, $target_dir, $name) === null;

    // Entry keys are always written in this order. timestamp_added is set once at the first registration,
    // the sort by date added relies on it. timestamp_updated stays null until the first update.
    return [
        'type' => 'bundle',
        'settings' => [
            'display_name' => '',
            'enabled' => $is_name_free,
            'commands' => $suggested_commands,
            'library_folder' => '',
            'environment' => '',
            'notes' => '',
            'update_provider' => '',
            'update_source' => '',
            'update_asset' => $asset_pattern,
            'update_prerelease' => false
        ],
        'tags' => [],
        'meta' => array_merge(['timestamp_added' => time(), 'timestamp_updated' => null], $meta_updates)
    ];
}

// Suggests the commands of a fresh tool bundle: every program at the top or directly inside bin/, named
// after its file. Invalid or taken names are left out, so a suggestion never fails when it is saved.
function suggest_bundle_commands($executables, $tool_data, $command_data, $target_dir, $folder_name) {
    $suggestions = [];
    $used_names = [];

    foreach ($executables as $executable) {
        $path = $executable['path'];

        // Deeper programs are usually helpers, they can still be chosen in the dropdown
        $is_candidate = strpos($path, '/') === false || preg_match('#^bin/[^/]+$#D', $path) === 1;

        if (!$is_candidate || !$executable['executable'])
            continue;

        // Common script extensions are left out of the name, "tool.sh" is called as "tool"
        $name = preg_replace('/\.(sh|py|pl|rb)$/iD', '', basename($path));

        if (!is_valid_call_param_name($name) || isset($used_names[$name]))
            continue;

        $link_path = "/usr/bin/{$name}";
        $is_taken = file_exists($link_path) || is_link($link_path)
            || find_system_command_path($name) !== null
            || find_tool_call_param_collision($name, $tool_data, $target_dir, $folder_name) !== null
            || find_command_name_collision($name, $command_data, '') !== null;

        if ($is_taken)
            continue;

        $used_names[$name] = true;
        $suggestions[] = ['name' => $name, 'path' => $path];

        // Hundreds of programs should not end up as hundreds of commands, the rest can be added by hand
        if (count($suggestions) >= 40)
            break;
    }

    return $suggestions;
}

// ========================
// Programs inside an archive
// ========================

// Lists the programs and folders inside a bundle folder for the dropdowns of the tool list.
// Programs are ELF files and scripts with a shebang that carry the executable bit. When none has it
// (e.g. a zip without unix permissions or the FAT flash drive) every ELF file and script is offered.
function scan_bundle_tree($root) {
    $real_root = realpath($root);
    $executables = [];
    $non_executables = [];
    $folders = [];

    // Folders still to look at, as relative path and depth, the root comes first
    $pending = [['', 0]];
    $visits = 0;

    if ($real_root === false)
        return ['executables' => [], 'folders' => []];

    // Breadth first, so the top level and bin/ are always looked at before the limits are reached
    while (!empty($pending) && $visits < bundle_scan_max_visits) {
        [$relative_dir, $depth] = array_shift($pending);
        $entries = list_directory_entries($relative_dir === '' ? $root : "{$root}/{$relative_dir}");

        // A fixed order keeps the result the same on every scan
        sort($entries, SORT_STRING);

        foreach ($entries as $entry) {
            if (++$visits > bundle_scan_max_visits)
                break;

            $relative_path = $relative_dir === '' ? $entry : "{$relative_dir}/{$entry}";
            $path = "{$root}/{$relative_path}";

            // A path that could never be stored as a command path is skipped
            if (!is_valid_bundle_relative_path($relative_path))
                continue;

            if (is_dir($path) && !is_link($path)) {
                // Folders near the top are offered as library folder, deeper ones are only searched
                if ($depth < bundle_folder_max_depth && count($folders) < bundle_scan_max_results)
                    $folders[] = $relative_path;

                if ($depth + 1 < bundle_scan_max_depth)
                    $pending[] = [$relative_path, $depth + 1];

                continue;
            }

            // Shared libraries are ELF files too, but never called as a command
            if (!is_file($path) || preg_match('/\.so(\.\d+)*$/D', $entry) === 1)
                continue;

            // A link only counts when it ends at a file inside the archive
            if (is_link($path)) {
                $resolved_path = realpath($path);

                if ($resolved_path === false || !is_path_inside_root($resolved_path, $real_root))
                    continue;
            }

            $kind = get_executable_kind($path);
            if ($kind === null)
                continue;

            $item = ['path' => $relative_path, 'kind' => $kind, 'executable' => is_executable($path)];

            if ($item['executable'])
                $executables[] = $item;
            else
                $non_executables[] = $item;
        }
    }

    $offered = !empty($executables) ? $executables : $non_executables;

    // Files close to the top first, the same depth sorted the way a person reads names
    usort($offered, function($a, $b) {
        $depth_order = substr_count($a['path'], '/') <=> substr_count($b['path'], '/');
        return $depth_order ?: strnatcasecmp($a['path'], $b['path']);
    });

    return ['executables' => array_slice($offered, 0, bundle_scan_max_results), 'folders' => $folders];
}

// Returns "elf" for a program, "script" for a script with a shebang, null for anything else
function get_executable_kind($path) {
    $handle = @fopen($path, 'rb');
    if (!$handle)
        return null;

    $header = (string)fread($handle, 20);
    fclose($handle);

    if (strpos($header, '#!') === 0)
        return 'script';

    if (strlen($header) < 18 || substr($header, 0, 4) !== "\x7fELF")
        return null;

    // Bytes 16 and 17 hold the ELF type: 2 is a program, 3 a position independent program or a library.
    // Byte 5 tells the byte order, 2 is big endian.
    $type_bytes = substr($header, 16, 2);
    $elf_type = $header[5] === "\x02" ? unpack('n', $type_bytes)[1] : unpack('v', $type_bytes)[1];

    return in_array($elf_type, [2, 3], true) ? 'elf' : null;
}

// ========================
// Checks of the chosen commands
// ========================

// Returns warnings for every chosen command that will not run on this system: missing files, no executable bit,
// the wrong architecture, missing libraries or a missing interpreter
function check_bundle_commands($bundle_root, $commands, $library_folder) {
    $warnings = [];
    $checked_paths = [];
    $library_path = $library_folder !== '' ? "{$bundle_root}/{$library_folder}" : null;

    // The system's own loader lists the libraries, the program itself is never started
    $loader = null;
    $known_loaders = [
        '/lib64/ld-linux-x86-64.so.2',
        '/lib/ld-linux-aarch64.so.1',
        '/lib/ld-linux-armhf.so.3',
        '/lib/ld-linux.so.2'
    ];

    foreach ($known_loaders as $known_loader)
        if ($loader === null && is_file($known_loader))
            $loader = $known_loader;

    foreach ($commands as $command) {
        // Only active commands are checked
        if ($command['name'] === '' || $command['path'] === '')
            continue;

        $label = "'{$command['name']}'";
        $path = "{$bundle_root}/{$command['path']}";

        if (!is_file($path)) {
            $warnings[] = "{$label}: the file '{$command['path']}' does not exist.";
            continue;
        }

        // Several names can call the same program, it is only checked once
        if (isset($checked_paths[$path]))
            continue;

        $checked_paths[$path] = true;

        if (!is_executable($path))
            $warnings[] = "{$label}: '{$command['path']}' is not executable, the file system of this folder may not allow programs to run (e.g. the USB flash drive).";

        $kind = get_executable_kind($path);

        if ($kind === 'script') {
            $interpreter = get_missing_interpreter($path);

            if ($interpreter !== null)
                $warnings[] = "{$label}: needs '{$interpreter}', which is not installed on this system.";

            continue;
        }

        if ($kind !== 'elf') {
            $warnings[] = "{$label}: '{$command['path']}' is neither a program nor a script.";
            continue;
        }

        $check = is_valid_file($path);

        if (!$check['ok']) {
            $warnings[] = "{$label}: {$check['error']}";
            continue;
        }

        if ($loader === null || elf_needs_libraries($path) !== true)
            continue;

        // Lines of "ld.so --list" for a library that is missing look like "libfoo.so.1 => not found"
        $missing_libraries = [];
        $env = get_process_env($library_path !== null ? ['LD_LIBRARY_PATH' => $library_path] : []);

        run_process([$loader, '--list', $path], function($line) use (&$missing_libraries) {
            if (preg_match('/^\s*(\S+) => not found/', $line, $matches) === 1)
                $missing_libraries[] = $matches[1];

            return count($missing_libraries) < 50;
        }, $env);

        if (empty($missing_libraries))
            continue;

        $library_list = implode(', ', array_unique($missing_libraries));

        // Many archives keep their libraries in lib/, the hint only shows while no library folder is chosen
        $library_hint = '';
        if ($library_folder === '' && is_dir("{$bundle_root}/lib"))
            $library_hint = " Setting the Library Folder to 'lib' may help.";

        $warnings[] = "{$label}: these libraries are missing on this system: {$library_list}.{$library_hint}";
    }

    return $warnings;
}

// Tells whether an ELF file asks for a dynamic loader, which means it needs shared libraries.
// Null when the file cannot be read.
function elf_needs_libraries($path) {
    $handle = @fopen($path, 'rb');
    if (!$handle)
        return null;

    $header = (string)fread($handle, 64);

    // Only little endian files are read, which x86 and arm use
    if (strlen($header) < 52 || $header[5] !== "\x01" || !in_array($header[4], ["\x01", "\x02"], true)) {
        fclose($handle);
        return null;
    }

    // Start, entry size and entry count of the program header table differ between 64 bit and 32 bit
    if ($header[4] === "\x02") {
        $table_offset = unpack('P', substr($header, 32, 8))[1];
        $entry_size = unpack('v', substr($header, 54, 2))[1];
        $entry_count = unpack('v', substr($header, 56, 2))[1];
    } else {
        $table_offset = unpack('V', substr($header, 28, 4))[1];
        $entry_size = unpack('v', substr($header, 42, 2))[1];
        $entry_count = unpack('v', substr($header, 44, 2))[1];
    }

    if ($entry_size < 4 || $entry_count < 1 || $entry_count > 256 || $table_offset < 0) {
        fclose($handle);
        return null;
    }

    fseek($handle, $table_offset);
    $table = (string)fread($handle, $entry_size * $entry_count);
    fclose($handle);

    // An entry of type 3 (PT_INTERP) names the loader, a statically linked program has none
    for ($index = 0; $index < $entry_count; $index++) {
        if (strlen($table) < ($index + 1) * $entry_size)
            break;

        if (unpack('V', substr($table, $index * $entry_size, 4))[1] === 3)
            return true;
    }

    return false;
}

// Returns the interpreter a script needs when it is missing, null when it exists.
// "#!/usr/bin/env perl" looks for perl in the command folders, "#!/usr/bin/perl" for exactly that file.
function get_missing_interpreter($path) {
    $handle = @fopen($path, 'rb');
    if (!$handle)
        return null;

    $first_line = (string)fgets($handle, 512);
    fclose($handle);

    $parts = preg_split('/\s+/', trim(substr($first_line, 2)), -1, PREG_SPLIT_NO_EMPTY);
    $program = $parts[0] ?? '';

    if ($program === '')
        return null;

    if (basename($program) !== 'env')
        return is_executable($program) ? null : $program;

    // The first word after env that is neither an option nor a variable assignment is the interpreter
    foreach (array_slice($parts, 1) as $part) {
        if (strpos($part, '-') === 0 || strpos($part, '=') !== false)
            continue;

        $usual_dirs = ['/usr/local/sbin', '/usr/local/bin', '/usr/sbin', '/usr/bin', '/sbin', '/bin'];
        $search_dirs = array_merge(explode(':', (string)getenv('PATH')), $usual_dirs);

        foreach (array_unique($search_dirs) as $search_dir)
            if ($search_dir !== '' && is_executable("{$search_dir}/{$part}"))
                return null;

        return $part;
    }

    return null;
}