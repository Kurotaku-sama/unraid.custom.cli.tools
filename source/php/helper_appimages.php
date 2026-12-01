<?
// AppImage updates through the update information inside the file (zsync or GitHub releases)

require_once __DIR__ . '/helper_basics.php';
require_once __DIR__ . '/helper_links.php';
require_once __DIR__ . '/helper_updates.php';
require_once __DIR__ . '/helper_settings.php';

// ========================
// AppImage updates
// ========================

// Loads the newest file, verifies it and puts it in place of the old one
function execute_appimage_update($target_path, $filename, $meta) {
    // A file name that looks like a number is an integer key in PHP
    $filename = (string)$filename;
    $full_path = "{$target_path}/{$filename}";

    if (!is_safe_filename($filename) || !is_safe_dir_path($target_path))
        return get_update_result(false, 'Error: Invalid file name or folder path.');

    if (!is_file($full_path))
        return get_update_result(false, "Error: File not found at {$full_path}");

    $lock_handle = acquire_update_lock($full_path, $lock_error);
    if ($lock_handle === null)
        return get_update_result(false, "Error: {$lock_error}");

    // Every step below ends in a return, so the lock is released here for all of them
    $result = run_appimage_update($target_path, $filename, $full_path, $meta);
    release_update_lock($lock_handle);

    return $result;
}

// The steps of an AppImage update, the caller holds the update lock
function run_appimage_update($target_path, $filename, $full_path, $meta) {
    set_update_step($full_path, 'Looking for the newest version...');
    $target = resolve_appimage_update((string)($meta['meta']['update_info'] ?? ''));
    if (isset($target['error']))
        return get_update_result(false, "Error: {$target['error']}");

    // The same size and SHA-1 as the newest file means there is nothing to update
    if (filesize($full_path) === $target['length'] && strtolower((string)sha1_file($full_path)) === $target['sha1'])
        return get_update_result(true, 'Already up to date.');

    $temp_base_dir = get_temp_base_dir();

    // Downloads of updates that stopped long ago must not stay in RAM
    foreach (list_directory_entries($temp_base_dir) as $entry) {
        $is_download = preg_match('/^update_[0-9a-f]{32}\.download$/D', $entry) === 1;

        if ($is_download && time() - (int)@filemtime("{$temp_base_dir}{$entry}") > 3600)
            @unlink("{$temp_base_dir}{$entry}");
    }

    // The download waits in /tmp first, so a failed one never touches the array. The reserve covers file system overhead.
    $hash = md5($full_path);
    $download_path = "{$temp_base_dir}update_{$hash}.download";
    $needed_space = $target['length'] + 33554432;

    if (disk_free_space($temp_base_dir) < $needed_space)
        return get_update_result(false, 'Error: Not enough free temporary storage for the update.');

    if (disk_free_space($target_path) < $needed_space)
        return get_update_result(false, 'Error: Not enough free space in the folder for the update.');

    // The first address that works wins. A stalled transfer or one beyond the announced size is given up.
    $download_error = 'There is no download address.';
    $curl_options = "--fail --max-filesize {$target['length']} --speed-limit 10240 --speed-time 30";
    set_update_step($full_path, "Downloading {$target['file_name']}...", $download_path, $target['length']);

    foreach ($target['file_urls'] as $file_url) {
        $download_error = run_curl($file_url, $download_path, $curl_options, $full_path, $http_code);

        if ($download_error === null)
            break;

        @unlink($download_path);
    }

    if ($download_error !== null)
        return get_update_result(false, "Error: The download failed. {$download_error}");

    set_update_step($full_path, 'Verifying the download...');
    $is_expected_file = filesize($download_path) === $target['length']
        && strtolower((string)sha1_file($download_path)) === $target['sha1'];

    if (!$is_expected_file) {
        @unlink($download_path);
        return get_update_result(false, 'Error: The downloaded file does not match the size and checksum of the update source.');
    }

    // Only the header is checked (ELF of the right architecture), the file is never run
    $check = is_valid_file($download_path);
    if (!$check['ok']) {
        @unlink($download_path);
        return get_update_result(false, "Error: The downloaded file is not usable. {$check['error']}");
    }

    // The file takes the name of the update source, like every update of a tool.
    // A name that is not allowed keeps the current one.
    $new_name = is_safe_filename($target['file_name']) ? $target['file_name'] : $filename;

    set_update_step($full_path, 'Installing...');
    $installed = install_file_replacement($target_path, $filename, $new_name, $download_path);
    if ($installed['error'] !== null) {
        @unlink($download_path);
        return get_update_result(false, "Error: {$installed['error']}");
    }

    $size_text = format_file_size($target['length']);
    $lines = ["Updated to {$target['file_name']} ({$size_text}), size and checksum verified."];

    if ($new_name !== $filename)
        $lines[] = "The entry now uses the file name {$new_name}, the old file was removed.";

    if (!$installed['has_update_info'])
        $lines[] = 'The new version carries no update information, so the update button is gone.';

    return get_update_result(true, implode("\n", array_merge($lines, $installed['sync_errors'])));
}

// Turns stored update information into name, size, SHA-1 and download addresses of the newest file
function resolve_appimage_update($update_info) {
    $parts = explode('|', $update_info);

    if ($parts[0] === 'zsync')
        $zsync_url = $parts[1];
    else {
        $github = find_github_zsync_url($parts[1], $parts[2], $parts[3], $parts[4]);

        if (isset($github['error']))
            return $github;

        $zsync_url = $github['url'];
    }

    $response = fetch_text($zsync_url, 8388608);

    if (isset($response['error']))
        return $response;

    if ($response['http_code'] !== 200)
        return ['error' => "The update source answered with HTTP {$response['http_code']}."];

    // The text header (Filename, Length, URL, SHA-1 and more) ends at the first empty line and is far
    // shorter than 16 KiB. The block checksums behind it are binary and not needed.
    $header_text = explode("\n\n", substr($response['body'], 0, 16384), 2)[0];
    $header = [];

    foreach (explode("\n", $header_text) as $line) {
        if (strpos($line, ': ') === false)
            continue;

        [$key, $value] = explode(': ', $line, 2);
        $header[trim($key)] = trim($value);
    }

    $has_all_fields = isset($header['Filename'], $header['Length'], $header['URL'], $header['SHA-1']);

    $is_valid_header = $has_all_fields
        && preg_match('/^\d+$/D', $header['Length']) === 1
        && preg_match('/^[0-9a-fA-F]{40}$/D', $header['SHA-1']) === 1;

    if (!$is_valid_header)
        return ['error' => 'The update source is not a valid zsync file.'];

    $file_url = $header['URL'];

    if (stripos($file_url, 'http://') === 0)
        return ['error' => 'The update source offers the file over plain http, only https is accepted.'];

    // A relative address counts from where the zsync file came from. With redirects that is either the final
    // or the original address, so both are tried in this order.
    if (stripos($file_url, 'https://') === 0)
        $file_urls = [$file_url];
    else {
        $final_directory = get_url_directory($response['effective_url']);
        $original_directory = get_url_directory($zsync_url);
        $file_urls = array_values(array_unique(["{$final_directory}{$file_url}", "{$original_directory}{$file_url}"]));
    }

    return [
        'file_name' => basename($header['Filename']),
        'file_urls' => $file_urls,
        'length' => (int)$header['Length'],
        'sha1' => strtolower($header['SHA-1'])
    ];
}

// Returns everything of a url up to the last slash, without a query
function get_url_directory($url) {
    $clean_url = preg_replace('/[?#].*$/', '', $url);

    return substr($clean_url, 0, strrpos($clean_url, '/') + 1);
}

// Finds the zsync file in the GitHub release the update information points to, or returns an error
function find_github_zsync_url($owner, $repo, $tag, $pattern) {
    $release_path = $tag === 'latest' ? 'latest' : "tags/{$tag}";
    $api_url = "https://api.github.com/repos/{$owner}/{$repo}/releases/{$release_path}";
    $response = fetch_json($api_url, 8388608, 'application/vnd.github+json');

    if (isset($response['error']))
        return $response;

    $http_code = $response['http_code'];
    $release = $response['data'];

    // 403 and 429 mean the limit of anonymous API requests is used up for now
    if ($http_code === 403 || $http_code === 429)
        return ['error' => 'The GitHub API limit is reached, please try again later.'];

    if ($http_code !== 200 || !is_array($release))
        return ['error' => "GitHub knows no release '{$tag}' for {$owner}/{$repo} (HTTP {$http_code})."];

    // The file name pattern may use * and ? as wildcards
    $name_regex = str_replace(['\\*', '\\?'], ['.*', '.'], preg_quote($pattern, '#'));

    foreach ($release['assets'] ?? [] as $asset)
        if (preg_match("#^{$name_regex}$#D", (string)($asset['name'] ?? '')) === 1)
            return ['url' => (string)($asset['browser_download_url'] ?? '')];

    return ['error' => "The release has no file matching '{$pattern}'."];
}

// ========================
// Update information
// ========================

// A new tool entry, written by an upload and by the registration of a file through its first tag.
// An AppImage that brings its own update information starts with AppImage Update as its update source.
function create_file_entry($path, $commands, $notes) {
    $entry = with_update_info([
        'type' => 'file',
        'settings' => [
            'display_name' => '',
            'enabled' => true,
            'commands' => $commands,
            'environment' => '',
            'notes' => $notes,
            'update_provider' => '',
            'update_param' => ''
        ],
        'tags' => [],
        // timestamp_added is set once at the first registration, the sort by date added relies on it.
        // timestamp_updated stays null until the first update replaces the file.
        'meta' => ['timestamp_added' => time(), 'timestamp_updated' => null]
    ], $path);

    if (isset($entry['meta']['update_info']))
        $entry['settings']['update_provider'] = 'appimage';

    return $entry;
}

// The command a new tool gets: its file name without the extension, spaces become underscores and every character
// that is not allowed in a /usr/bin name is dropped. Empty when that name would collide: a real system file (not one
// of the plugin's own), a command in another shell folder, another enabled tool (e.g. "tool" and "tool.sh" added
// back to back) or a custom command.
function suggest_file_command_name($tool_data, $command_data, $target_path, $file_name) {
    $suggested_call = str_replace(' ', '_', pathinfo($file_name, PATHINFO_FILENAME));
    $suggested_call = (string)preg_replace('/[^\p{L}\p{M}\p{N}_-]/u', '', $suggested_call);
    $link_path = "/usr/bin/{$suggested_call}";

    $is_name_used = file_exists($link_path) || is_link($link_path);
    $is_system_file = $is_name_used && !is_link_owned_by_plugin($link_path);
    $is_taken = $is_system_file
        || find_system_command_path($suggested_call) !== null
        || find_tool_call_param_collision($suggested_call, $tool_data, $target_path, $file_name) !== null
        || find_command_name_collision($suggested_call, $command_data, '') !== null;

    if ($suggested_call === '' || $is_taken)
        return '';

    return $suggested_call;
}

// Returns the entry with the update information read from its file into its meta, the key goes when the file has
// none. A missing file leaves the entry as it is.
function with_update_info($meta, $path) {
    if (!is_file($path))
        return $meta;

    $handle = @fopen($path, 'rb');
    $update_info = null;

    if ($handle) {
        // A type 2 AppImage has the bytes A, I and 2 right behind the ELF identification at offset 8.
        // Its update information sits in the .upd_info section, padded with NUL bytes.
        $is_appimage = substr((string)fread($handle, 11), 8, 3) === "AI\x02";
        rewind($handle);

        $raw_info = $is_appimage ? read_elf_section($handle, '.upd_info', 4096) : null;
        fclose($handle);

        if ($raw_info !== null)
            $update_info = trim(explode("\0", (string)$raw_info)[0]);
    }

    if (is_supported_update_info($update_info))
        $meta['meta']['update_info'] = $update_info;
    else
        unset($meta['meta']['update_info']);

    return $meta;
}

// Only update information this plugin can follow: a zsync file over https or GitHub releases
function is_supported_update_info($info) {
    if (!is_string($info) || strlen($info) > 1024)
        return false;

    return preg_match('#^zsync\|https://[^\s|]+$#D', $info) === 1
        || preg_match('#^gh-releases-zsync\|[\w.-]+\|[\w.-]+\|[\w.-]+\|[^\s|/]+$#D', $info) === 1;
}

// Reads a section of a little endian ELF file by name, null when the file has none
function read_elf_section($handle, $section_name, $max_size) {
    $header = fread($handle, 64);

    // Byte 4 is the class (1 = 32 bit, 2 = 64 bit), byte 5 the byte order (1 = little endian, used by x86 and arm)
    if (strlen($header) < 64 || substr($header, 0, 4) !== "\x7fELF")
        return null;

    if (!in_array($header[4], ["\x01", "\x02"], true) || $header[5] !== "\x01")
        return null;

    // Start, entry size and entry count of the section header table, the index of the name table, and where
    // an entry keeps offset and size of its section. All of this differs between 64 bit and 32 bit.
    if ($header[4] === "\x02") {
        $table_offset = unpack('P', substr($header, 0x28, 8))[1];
        $entry_size = unpack('v', substr($header, 0x3A, 2))[1];
        $entry_count = unpack('v', substr($header, 0x3C, 2))[1];
        $names_index = unpack('v', substr($header, 0x3E, 2))[1];
        $field_format = 'P';
        $field_width = 8;
        $offset_position = 0x18;
    } else {
        $table_offset = unpack('V', substr($header, 0x20, 4))[1];
        $entry_size = unpack('v', substr($header, 0x2E, 2))[1];
        $entry_count = unpack('v', substr($header, 0x30, 2))[1];
        $names_index = unpack('v', substr($header, 0x32, 2))[1];
        $field_format = 'V';
        $field_width = 4;
        $offset_position = 0x10;
    }

    // The size field follows the offset field, an entry too small for both is no real table
    $size_position = $offset_position + $field_width;

    if ($entry_size < $size_position + $field_width || $entry_count < 1 || $entry_count > 512)
        return null;

    if ($names_index >= $entry_count || $table_offset < 0)
        return null;

    fseek($handle, $table_offset);
    $table = fread($handle, $entry_size * $entry_count);

    if (strlen($table) < $entry_size * $entry_count)
        return null;

    $sections = [];

    for ($index = 0; $index < $entry_count; $index++) {
        $entry = substr($table, $index * $entry_size, $entry_size);

        $sections[] = [
            'name_offset' => unpack('V', substr($entry, 0, 4))[1],
            'offset' => unpack($field_format, substr($entry, $offset_position, $field_width))[1],
            'size' => unpack($field_format, substr($entry, $size_position, $field_width))[1]
        ];
    }

    // All section names sit in one string table, each ends with a NUL byte.
    // Offsets and sizes come from the file itself, one that cannot be read ends the search.
    $names_size = min($sections[$names_index]['size'], 65536);

    if ($sections[$names_index]['offset'] < 0 || $names_size < 1)
        return null;

    fseek($handle, $sections[$names_index]['offset']);
    $names = fread($handle, $names_size);

    foreach ($sections as $section) {
        if (substr($names, $section['name_offset'], strlen($section_name) + 1) !== "{$section_name}\0")
            continue;

        $read_size = min($section['size'], $max_size);

        if ($section['offset'] < 0 || $read_size < 1)
            return null;

        fseek($handle, $section['offset']);
        return fread($handle, $read_size);
    }

    return null;
}