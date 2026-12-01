<?
// Basics used by every PHP file: plugin paths, text and path helpers, checks of names and values,
// the stored JSON files, tools.json entries and system information

// parse_plugin_cfg() of Unraid reads a plugin's cfg file and fills in default.cfg.
// The web pages already have it, handlers and command line scripts load it here.
if (!function_exists('parse_plugin_cfg')) {
    $docroot = $docroot ?? '/usr/local/emhttp';
    require_once '/usr/local/emhttp/webGui/include/Wrappers.php';
}

// Locks, writing a file in one piece and JSON files, the same file in every plugin of the author.
// Every file of the plugin requires helper_basics.php and gets these functions with it.
require_once __DIR__ . '/defaults/helper_files.php';

// ========================
// Constants
// ========================

// Every path below is built from plugin_name. PHP cannot interpolate constants, so they are joined with a dot.
const plugin_name = 'custom.cli.tools';
const plugin_title = 'Custom CLI Tools';

// The flash drive folder is the only place of the plugin that survives a reboot
const config_dir = '/boot/config/plugins/' . plugin_name;
const tools_file = config_dir . '/tools.json';
const commands_file = config_dir . '/commands.json';
const tags_file = config_dir . '/tags.json';
const cfg_file = config_dir . '/' . plugin_name . '.cfg';
const cron_file = config_dir . '/update_schedule.cron';


// The installed plugin lives in RAM and is installed again at every boot
const emhttp_dir = '/usr/local/emhttp/plugins/' . plugin_name;

// RAM folder for upload sessions, update locks, check results and import archives
const temp_dir = '/tmp/' . plugin_name;

// Longest accepted note, display name and list of environment variables, in characters. The JS has the same limits.
const max_notes_length = 2000;
const max_display_name_length = 100;
const max_environment_length = 4000;

// ========================
// Plugin files
// ========================

// Returns the temporary folder with a trailing slash and creates it when needed
function get_temp_base_dir() {
    if (!is_dir(temp_dir)) {
        @mkdir(temp_dir, 0777, true);
        // umask masks the mode of mkdir, so it is set again
        @chmod(temp_dir, 0777);
    }

    return temp_dir . '/';
}

// ========================
// Text
// ========================

// str_ends_with() needs PHP 8, Unraid 6.9 runs PHP 7.4
function text_ends_with($text, $suffix) {
    return $suffix === '' || substr((string)$text, -strlen($suffix)) === $suffix;
}

// Counts the characters (not bytes) of a UTF-8 string without the mbstring extension
function count_characters($value) {
    return preg_match_all('/./us', $value);
}

// Compares names without case, the case sensitive result only breaks ties
function compare_names($a, $b) {
    return strcasecmp($a, $b) ?: strcmp($a, $b);
}

function format_file_size($bytes) {
    $bytes = (int)$bytes;

    if ($bytes >= 1073741824)
        return sprintf("%.2f GB", $bytes / 1073741824);

    if ($bytes >= 1048576)
        return sprintf("%.2f MB", $bytes / 1048576);

    if ($bytes >= 1024)
        return sprintf("%.2f KB", $bytes / 1024);

    return "{$bytes} B";
}

// ========================
// Requests and shell
// ========================

// Reads a posted value as text. An array from a crafted request counts as missing.
function get_post_text($key, $default = '') {
    $value = $_POST[$key] ?? $default;
    return is_scalar($value) ? (string)$value : $default;
}

// Ends a web request with a JSON answer. Only for web_* files, other helpers return their errors.
function send_json($response) {
    echo json_encode($response, JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

// Ends a web request with a failure. A few actions report their error under another key than "error".
// Only for web_* files. A held lock needs no release, the end of the process frees it.
function send_error($message, $key = 'error') {
    send_json(['success' => false, $key => $message]);
}

// Quotes a value as one literal shell word.
// escapeshellarg() is not used because it drops non ASCII characters under PHP 8's default locale.
function quote_shell_arg($value) {
    $escaped_value = str_replace("'", "'\\''", $value);
    return "'{$escaped_value}'";
}

// ========================
// Paths and folders
// ========================

// Resolves . and .. segments without touching the disk
function normalize_path($path) {
    $is_absolute = strpos($path, '/') === 0;
    $resolved = [];

    foreach (explode('/', $path) as $segment) {
        if ($segment === '' || $segment === '.')
            continue;

        if ($segment === '..') {
            array_pop($resolved);
            continue;
        }

        $resolved[] = $segment;
    }

    $clean_path = implode('/', $resolved);
    return $is_absolute ? "/{$clean_path}" : $clean_path;
}

// Lists a folder without . and .., empty when it cannot be read
function list_directory_entries($directory) {
    $entries = is_dir($directory) ? @scandir($directory) : false;

    if ($entries === false)
        return [];

    return array_values(array_diff($entries, ['.', '..']));
}

function is_inside_dirs($path, $dirs) {
    foreach ($dirs as $dir) {
        $trimmed_dir = rtrim($dir, '/');

        if (strpos($path, "{$trimmed_dir}/") === 0)
            return true;
    }

    return false;
}

function is_path_inside_root($path, $root) {
    return $path === $root || strpos($path, "{$root}/") === 0;
}

// Removes a file, a link or a whole folder tree. Links are removed, never followed.
function remove_tree($path) {
    if (is_link($path) || !is_dir($path))
        return @unlink($path) || !file_exists($path);

    foreach (list_directory_entries($path) as $entry)
        remove_tree("{$path}/{$entry}");

    return @rmdir($path);
}

// ========================
// Safe names and paths
// ========================

// True for a non empty, valid UTF-8 string without control characters
function has_only_safe_characters($value) {
    // The empty pattern with the u modifier only matches valid UTF-8
    return is_string($value) && $value !== ''
        && preg_match('/[\x00-\x1F\x7F]/', $value) !== 1
        && preg_match('//u', $value) === 1;
}

// A file name ends up in tools.json and in the marker line of a wrapper.
// A newline in it would end the marker line and run the rest as a shell command.
function is_safe_filename($name) {
    return has_only_safe_characters($name)
        && $name !== '.'
        && $name !== '..'
        && strpos($name, '/') === false;
}

function is_safe_dir_path($path) {
    return has_only_safe_characters($path) && strpos($path, '/') === 0;
}

// A tool folder must lie inside /boot, a share, the cache or an array disk, never be the location itself.
// The tool list offers every file of a tool folder for deletion, and /boot holds the files Unraid boots from.
// An Unassigned Devices disk may be used as a whole.
function is_allowed_tools_path($path) {
    $normalized_path = normalize_path($path);
    $real_path = realpath($normalized_path);
    $check_path = $real_path !== false ? $real_path : $normalized_path;

    // The plugin's own config folder would show its JSON files as deletable tools.
    // The flash drive ignores case, so the comparison does too.
    if (is_path_inside_root(strtolower($check_path), config_dir))
        return false;

    // Every location needs at least one more folder name behind it
    $allowed_patterns = [
        '#^/boot/[^/]#',
        '#^/mnt/(?:user|user0|cache)/[^/]#',
        '#^/mnt/disk[0-9]+/[^/]#',
        '#^/mnt/disks/[^/]+#'
    ];

    foreach ($allowed_patterns as $allowed_pattern)
        if (preg_match($allowed_pattern, $check_path) === 1)
            return true;

    return false;
}

// Tells whether a tool folder can be reached right now.
// Only the mount table is read, the folder itself is never touched, so no sleeping disk spins up.
// /boot is always mounted. Shares, the cache and array disks are mounted while the array is started.
// An Unassigned Devices disk is mounted on its own.
function is_dir_reachable($path) {
    // The mount point the folder lies on: /boot, /mnt/disks/<device> or /mnt/<location>
    if (preg_match('#^(/boot|/mnt/disks/[^/]+|/mnt/[^/]+)(?:/|$)#', $path, $match) !== 1)
        return false;

    $mounts = @file('/proc/mounts', FILE_IGNORE_NEW_LINES);

    if ($mounts === false)
        return false;

    foreach ($mounts as $mount_line) {
        // The second field is the mount point, the kernel writes a space in it as \040
        $fields = explode(' ', $mount_line);

        if (isset($fields[1]) && stripcslashes($fields[1]) === $match[1])
            return true;
    }

    return false;
}

// ========================
// Command names, update arguments, notes
// ========================

// A command name becomes /usr/bin/<name>: letters (umlauts too), numbers, underscores and hyphens only.
// \p{M} keeps combining marks of decomposed umlauts. D stops $ from accepting a trailing line break.
function is_valid_call_param_name($name) {
    return preg_match('/^[\p{L}\p{M}\p{N}_-]+$/uD', $name) === 1;
}

// Update arguments go to exec(), so every shell metacharacter is blocked
function is_valid_update_param($value) {
    return preg_match('#^[a-zA-Z0-9 _\-./=:,]*$#D', $value) === 1;
}

// Returns why a note cannot be stored, null when it is fine
function validate_notes($notes) {
    if (!is_string($notes) || preg_match('//u', $notes) !== 1)
        return 'Invalid notes.';

    if (count_characters($notes) > max_notes_length) {
        $max_length = max_notes_length;
        return "Notes are too long, {$max_length} characters are allowed.";
    }

    return null;
}

// Returns why a display name cannot be stored, null when it is fine. Empty shows the file name instead.
function validate_display_name($display_name) {
    if (!is_string($display_name))
        return 'Invalid display name.';

    if ($display_name === '')
        return null;

    if (!has_only_safe_characters($display_name))
        return 'The display name contains invalid characters.';

    if (count_characters($display_name) > max_display_name_length) {
        $max_length = max_display_name_length;
        return "The display name is too long, {$max_length} characters are allowed.";
    }

    return null;
}

// Reads the environment variables of a tool, one "NAME=value" per line. The value is taken literally, a $ in it
// stays a $. A line that ends with a space and a \ goes on in the next line, the parts are joined with one space,
// like in a shell. A value that ends with a \ right after a character keeps it. Empty lines are left out, space
// around a line is removed.
// Returns the variables as [name, value] pairs, the text as it is stored (a continued line indented by four spaces)
// and the error (null when it is fine).
function parse_environment($text) {
    $result = ['variables' => [], 'text' => '', 'error' => null];

    if (!is_string($text) || preg_match('//u', $text) !== 1)
        return array_merge($result, ['error' => 'Invalid environment variables.']);

    if (count_characters($text) > max_environment_length) {
        $max_length = max_environment_length;
        $error = "The environment variables are too long, {$max_length} characters are allowed.";
        return array_merge($result, ['error' => $error]);
    }

    // The lines are joined into one per variable first, each as the list of its parts
    $variable_lines = [];
    $current_parts = null;

    foreach (preg_split('/\r\n|\r|\n/', $text) as $line) {
        $line = trim($line);
        $continues = preg_match('/\s\\\\$/D', $line) === 1;

        if ($continues)
            $line = rtrim(substr($line, 0, -1));

        // Empty lines between variables are left out. Like in a shell, an empty line also ends a continued variable.
        if ($line !== '')
            $current_parts[] = $line;

        if (!$continues && $current_parts !== null) {
            $variable_lines[] = $current_parts;
            $current_parts = null;
        }
    }

    if ($current_parts !== null)
        return array_merge($result, ['error' => 'The last line ends with \\ but no line follows.']);

    $stored_lines = [];
    $seen_names = [];

    foreach ($variable_lines as $parts) {
        $line = implode(' ', $parts);

        // The name ends at the first =, the value may hold more of them
        $separator = strpos($line, '=');

        if ($separator === false)
            return array_merge($result, ['error' => "'{$line}' is no environment variable, write NAME=value."]);

        $name = rtrim(substr($line, 0, $separator));
        $value = ltrim(substr($line, $separator + 1));

        // A shell variable name: letters, digits and _, never a digit first
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $name) !== 1)
            return array_merge($result, ['error' => "'{$line}' is no environment variable, write NAME=value."]);

        // Control characters would break the line of the wrapper, a tab is fine
        if (preg_match('/[\x00-\x08\x0A-\x1F\x7F]/', $value) === 1)
            return array_merge($result, ['error' => "The value of {$name} contains a control character."]);

        if (isset($seen_names[$name]))
            return array_merge($result, ['error' => "{$name} is set more than once."]);

        $seen_names[$name] = true;
        $result['variables'][] = [$name, $value];
        $stored_lines[] = implode(" \\\n    ", $parts);
    }

    $result['text'] = implode("\n", $stored_lines);
    return $result;
}

// ========================
// Stored JSON files
// ========================

// Returns the configured tool folders, the top level keys of tools.json
function get_configured_dirs($json_file) {
    return array_keys(load_json($json_file));
}

// Returns one section of tags.json ("tools" or "commands"), each section has its own ids
function get_tag_section($all_tags, $scope) {
    $section = $all_tags[$scope] ?? [];
    return is_array($section) ? $section : [];
}

// ========================
// Entries of tools.json
// ========================

// Sorts tag ids as strings, so two lists compare equal regardless of order and type
function normalize_tag_ids($tag_ids) {
    $normalized = [];

    foreach ((array)$tag_ids as $tag_id)
        if (is_scalar($tag_id))
            $normalized[] = (string)$tag_id;

    sort($normalized);

    return $normalized;
}

// A tool entry of tools.json has four parts:
//   type      "file" or "bundle"
//   settings  everything the person sets: display_name, enabled, commands, library_folder (archive), notes,
//             update_provider, update_param (file), update_source, update_asset, update_prerelease, update_automatic
//   tags      the ids of its tags
//   meta      what the plugin keeps by itself: timestamp_added, timestamp_updated, update_info, archive_file,
//             folder_size, release_marker
// A custom command of commands.json keeps its fields flat.

// Takes the settings of a tool, a custom command entry or posted settings. A missing enabled flag counts as enabled.
function is_entry_enabled($settings) {
    return isset($settings['enabled']) ? filter_var($settings['enabled'], FILTER_VALIDATE_BOOLEAN) : true;
}

// Whether Update All and the scheduled runs (run_updates.php --scheduled) install updates of a tool, read from its
// settings. Without its own choice the tool follows "Automatic Updates by Default", only an explicit "no" turns that off.
function is_update_automatic_enabled($settings) {
    if (isset($settings['update_automatic']))
        return filter_var($settings['update_automatic'], FILTER_VALIDATE_BOOLEAN);

    return (parse_plugin_cfg(plugin_name)['auto_update_default'] ?? 'yes') !== 'no';
}

// True for an entry that is a tool bundle, an extracted folder instead of a single file
function is_bundle_entry($meta) {
    return is_array($meta) && ($meta['type'] ?? '') === 'bundle';
}

// Returns the commands of a tool, malformed ones are left out.
// A tool's command is only a name, it runs the file itself.
// A tool bundle's command is a name and the path of its program inside the folder.
function get_tool_commands($meta) {
    $is_bundle = is_bundle_entry($meta);
    $commands = [];

    foreach ((array)($meta['settings']['commands'] ?? []) as $command) {
        if (!is_array($command) || !is_string($command['name'] ?? null))
            continue;

        if (!$is_bundle)
            $commands[] = ['name' => $command['name']];
        elseif (is_string($command['path'] ?? null))
            $commands[] = ['name' => $command['name'], 'path' => $command['path']];
    }

    return $commands;
}

// Active commands have a name and, in a tool bundle, a program. The others are kept for later but get no wrapper.
function get_active_tool_commands($meta) {
    $active_commands = [];

    foreach (get_tool_commands($meta) as $command)
        if ($command['name'] !== '' && ($command['path'] ?? null) !== '')
            $active_commands[] = $command;

    return $active_commands;
}

// Returns every /usr/bin name an entry claims
function get_entry_call_names($meta) {
    $names = array_column(get_active_tool_commands($meta), 'name');
    return array_values(array_unique($names));
}

// A path inside a bundle folder: no leading slash, no . or .. or empty segments, no control characters
function is_valid_bundle_relative_path($path) {
    return has_only_safe_characters($path)
        && strlen($path) <= 1024
        && strpos($path, '/') !== 0
        && normalize_path($path) === $path;
}

// A bundle folder must be a real folder, not a symlink
function entry_source_exists($path, $filename, $meta) {
    $source_path = "{$path}/{$filename}";

    if (is_bundle_entry($meta))
        return is_dir($source_path) && !is_link($source_path);

    // A folder where a file tool was expected is no source, the entry shows as orphaned
    return is_file($source_path);
}

// The name a tool is shown and called by in run_updates.php: its display name, otherwise its file name
function get_tool_shown_name($filename, $meta) {
    $display_name = (string)($meta['settings']['display_name'] ?? '');
    return $display_name !== '' ? $display_name : (string)$filename;
}

// Returns the folder and file of another enabled tool that is already shown under this name, null if none.
// Case does not count. A disabled tool may share a name, it only has to be unique once it is enabled.
function find_shown_name_collision($name, $tool_data, $exclude_path, $exclude_file) {
    $wanted_name = mb_strtolower($name);

    foreach ($tool_data as $other_path => $files) {
        foreach ($files as $other_file => $meta) {
            // A file name that looks like a number is an integer key in PHP
            $other_file = (string)$other_file;
            $is_self = $other_path === $exclude_path && $other_file === $exclude_file;

            if ($is_self || !is_entry_enabled($meta['settings'] ?? []))
                continue;

            if (mb_strtolower(get_tool_shown_name($other_file, $meta)) === $wanted_name)
                return ['path' => $other_path, 'file' => $other_file];
        }
    }

    return null;
}

// Returns the folder and file of another enabled tool that already uses this command name, null if none
function find_tool_call_param_collision($name, $tool_data, $exclude_path, $exclude_file) {
    foreach ($tool_data as $other_path => $files) {
        foreach ($files as $other_file => $meta) {
            // A file name that looks like a number is an integer key in PHP
            $other_file = (string)$other_file;

            if ($other_path === $exclude_path && $other_file === $exclude_file)
                continue;

            if (is_entry_enabled($meta['settings'] ?? []) && in_array($name, get_entry_call_names($meta), true))
                return ['path' => $other_path, 'file' => $other_file];
        }
    }

    return null;
}

// Returns an existing command of this name in a shell folder other than /usr/bin, null if none.
// /usr/bin itself is covered by the ownership checks of the links.
function find_system_command_path($name) {
    $usr_bin_real_path = realpath('/usr/bin');

    foreach (['/usr/local/sbin', '/usr/local/bin', '/usr/sbin', '/sbin', '/bin'] as $command_dir) {
        // With a merged /usr layout the folder is /usr/bin and would report the plugin's own links
        if (realpath($command_dir) === $usr_bin_real_path)
            continue;

        if (file_exists("{$command_dir}/{$name}") || is_link("{$command_dir}/{$name}"))
            return "{$command_dir}/{$name}";
    }

    return null;
}

// Returns "python" or "shell" by extension, null for programs that are started directly
function get_script_type($filename) {
    $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));

    if (in_array($ext, ['py', 'pyw'], true))
        return 'python';

    if ($ext === 'sh')
        return 'shell';

    return null;
}

// ========================
// File checks and system
// ========================

// Checks a file by its header and extension. Returns ok, file_type, system_arch and error.
// A failed check never blocks an upload, the person decides.
function is_valid_file($path) {
    $system_arch = get_system_arch();
    $result = fn($ok, $file_type, $error) => [
        'ok' => $ok,
        'file_type' => $file_type,
        'system_arch' => $system_arch,
        'error' => $error
    ];

    $handle = fopen($path, 'rb');
    if (!$handle)
        return $result(false, 'unknown', 'Could not read file.');

    // Enough for any shebang line or ELF header
    $header = fread($handle, 512);
    fclose($handle);

    $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));

    // Windows programs start with "MZ"
    if (substr($header, 0, 2) === 'MZ')
        return $result(false, 'windows', 'Windows executable, not compatible with Linux.');

    // Only the first line counts as shebang
    $shebang_line = '';
    if (substr($header, 0, 2) === '#!')
        $shebang_line = strtolower(substr($header, 0, strpos($header, "\n") ?: 512));

    if (strpos($shebang_line, 'python') !== false || in_array($ext, ['py', 'pyw'], true)) {
        // Python is optional at upload time, the wrapper looks for python3 or python when the command runs
        $search_dirs = array_merge(explode(':', (string)getenv('PATH')), ['/usr/bin', '/usr/local/bin', '/bin']);

        foreach (['python3', 'python'] as $python_name)
            foreach ($search_dirs as $search_dir)
                if ($search_dir !== '' && is_executable("{$search_dir}/{$python_name}"))
                    return $result(true, 'python', null);

        return $result(false, 'python', 'Python is not installed. Install it e.g. with the Python Toolkit plugin from Community Apps.');
    }

    $is_shell_shebang = strpos($shebang_line, 'bash') !== false || strpos($shebang_line, '/sh') !== false;

    if ($is_shell_shebang || $ext === 'sh')
        return $result(true, 'shell', null);

    // ELF programs start with 0x7F "ELF", bytes 18 and 19 hold the architecture (little endian)
    if (strlen($header) >= 20 && substr($header, 0, 4) === "\x7fELF") {
        $machine = unpack('v', substr($header, 18, 2))[1];
        $arch_map = [0x03 => 'x86', 0x3E => 'x86_64', 0x28 => 'arm', 0xB7 => 'aarch64', 0xF3 => 'riscv'];
        $file_arch = $arch_map[$machine] ?? 'unknown_elf';

        if ($file_arch === $system_arch)
            return $result(true, $file_arch, null);

        return $result(false, $file_arch, "Architecture mismatch: file is {$file_arch}, system is {$system_arch}.");
    }

    return $result(false, 'unknown', 'Unrecognized file format.');
}

// Returns the architecture of this system in the names of the ELF map above, worked out once per request
function get_system_arch() {
    static $system_arch = null;

    if ($system_arch !== null)
        return $system_arch;

    $raw_arch = strtolower(trim(php_uname('m')));

    if (strpos($raw_arch, 'x86_64') === 0)
        $system_arch = 'x86_64';
    elseif (in_array($raw_arch, ['i386', 'i486', 'i586', 'i686'], true))
        $system_arch = 'x86';
    elseif (strpos($raw_arch, 'aarch64') === 0)
        $system_arch = 'aarch64';
    elseif (strpos($raw_arch, 'arm') === 0)
        $system_arch = 'arm';
    elseif (strpos($raw_arch, 'riscv') === 0)
        $system_arch = 'riscv';
    else
        $system_arch = $raw_arch;

    return $system_arch;
}