<?
// Everything the plugin puts into /usr/bin: the wrappers of tools and of custom commands.
// Creating, recognizing, checking and removing them.

require_once __DIR__ . '/helper_basics.php';

// ========================
// Constants
// ========================

// Second line of every tool wrapper, followed by the path the wrapper starts.
// It marks the wrapper as one of the plugin's own.
const tool_marker = '# ' . plugin_name . ':';

// Second line of every custom command wrapper, followed by the command name
const command_marker = '# ' . plugin_name . '-command:';

// Longest accepted custom command, in characters. The JS has the same limit.
const max_command_length = 20000;

// Custom command wrappers stay far below this size, larger files are skipped unread
const max_command_wrapper_bytes = 131072;

// ========================
// Tool wrappers
// ========================

// Rebuilds the wrappers of one entry from tools.json, returns the error messages
function sync_entry_links($path, $filename, $tool_data) {
    if (!isset($tool_data[$path][$filename]))
        return [];

    if (!is_safe_filename($filename) || !is_safe_dir_path($path))
        return ["Invalid file name or folder path: '{$path}/{$filename}'."];

    $meta = $tool_data[$path][$filename];
    remove_links_for_sources(["{$path}/{$filename}"]);

    if (!is_entry_enabled($meta['settings'] ?? []))
        return [];

    return create_links_for_entry($path, $filename, $meta, $tool_data);
}

// Rebuilds the wrappers of every given folder from tools.json, returns the error messages
function sync_dir_links($dirs, $tool_data) {
    $errors = [];
    $source_paths = [];

    foreach ($dirs as $dir)
        foreach (array_keys($tool_data[$dir] ?? []) as $filename)
            $source_paths[] = "{$dir}/{$filename}";

    // One cleanup pass for everything, then every enabled entry gets its wrappers
    remove_links_for_sources($source_paths);

    foreach ($dirs as $dir) {
        foreach ($tool_data[$dir] ?? [] as $filename => $meta) {
            // A file name that looks like a number is an integer key in PHP
            $filename = (string)$filename;

            if (!is_entry_enabled($meta['settings'] ?? []))
                continue;

            if (!is_safe_filename($filename) || !is_safe_dir_path($dir)) {
                $errors[] = "Invalid file name or folder path: '{$dir}/{$filename}'.";
                continue;
            }

            foreach (create_links_for_entry($dir, $filename, $meta, $tool_data) as $error)
                $errors[] = "{$filename}: {$error}";
        }
    }

    return $errors;
}

// Creates the wrappers of one enabled entry, returns the error messages.
// /usr/bin only ever gets wrappers, never symlinks. A program that writes to /usr/bin/<name> then replaces
// the wrapper instead of writing through into the tool file.
// Only stored paths are checked, the folder may not be mounted yet during the boot sync.
function create_links_for_entry($path, $filename, $meta, $tool_data) {
    $source_root = "{$path}/{$filename}";
    $errors = [];

    // Each command as name, program and the lines of its wrapper
    $commands = [];

    // The environment variables of the tool come first in every wrapper, taken literally.
    // A library folder set afterwards still comes first in LD_LIBRARY_PATH.
    $environment = parse_environment($meta['settings']['environment'] ?? '');

    if ($environment['error'] !== null)
        return ["Invalid environment variables: {$environment['error']}"];

    $environment_lines = [];

    foreach ($environment['variables'] as [$name, $value]) {
        $escaped_value = quote_shell_arg($value);
        $environment_lines[] = "export {$name}={$escaped_value}";
    }

    if (is_bundle_entry($meta)) {
        $library_folder = (string)($meta['settings']['library_folder'] ?? '');

        if ($library_folder !== '' && !is_valid_bundle_relative_path($library_folder))
            return ["Invalid library folder '{$library_folder}'."];

        // The library folder of the bundle is searched first, an LD_LIBRARY_PATH of the caller stays behind it
        $library_lines = [];

        if ($library_folder !== '') {
            $escaped_library = quote_shell_arg("{$source_root}/{$library_folder}");
            $library_lines[] = "LD_LIBRARY_PATH={$escaped_library}\${LD_LIBRARY_PATH:+\":\$LD_LIBRARY_PATH\"}";
            $library_lines[] = 'export LD_LIBRARY_PATH';
        }

        foreach (get_active_tool_commands($meta) as $command) {
            if (!is_valid_bundle_relative_path($command['path'])) {
                $errors[] = "Invalid path '{$command['path']}' for the command '{$command['name']}'.";
                continue;
            }

            // A program is always started by its absolute path, many programs find their files relative to it
            $program = "{$source_root}/{$command['path']}";
            $exec_line = get_program_exec_line($program, $command['name']);
            $lines = array_merge(['#!/bin/bash'], $environment_lines, $library_lines, [$exec_line]);
            $commands[] = ['name' => $command['name'], 'program' => $program, 'lines' => $lines];

            // Archives made on other systems often lack the executable bit
            if (is_file($program) && !is_executable($program))
                @chmod($program, 0777);
        }
    } else {
        $script_type = get_script_type($source_root);
        $escaped_source = quote_shell_arg($source_root);

        if (is_file($source_root) && !is_executable($source_root))
            @chmod($source_root, 0755);

        foreach (get_entry_call_names($meta) as $name) {
            // Python is looked up when the command runs, it may be installed after the boot sync
            if ($script_type === 'python') {
                $find_python = 'python_bin=$(command -v python3 || command -v python)';
                $lines = array_merge(['#!/bin/sh'], $environment_lines, [
                    "{$find_python} || { echo \"python is not installed\" >&2; exit 127; }",
                    "exec \"\$python_bin\" {$escaped_source} \"\$@\""
                ]);
            } elseif ($script_type === 'shell')
                $lines = array_merge(['#!/bin/sh'], $environment_lines, ["exec sh {$escaped_source} \"\$@\""]);
            else
                $lines = array_merge(['#!/bin/bash'], $environment_lines, [get_program_exec_line($source_root, $name)]);

            $commands[] = ['name' => $name, 'program' => $source_root, 'lines' => $lines];
        }
    }

    foreach ($commands as $command) {
        // The marker goes right below the shebang
        $lines = $command['lines'];
        array_splice($lines, 1, 0, [tool_marker . $command['program']]);
        $wrapper_lines = implode("\n", $lines);
        $wrapper = "{$wrapper_lines}\n";

        $error = create_command_link($command['name'], $command['program'], $wrapper, $tool_data, $path, $filename);

        if ($error !== null)
            $errors[] = $error;
    }

    return $errors;
}

// Starts a program under the name it was called by, like a symlink would.
// Programs with several tools inside (MKVToolNix AppImage, busybox) pick the tool by argv[0].
// exec -a is a bash feature, so these wrappers run in bash.
function get_program_exec_line($source_path, $name) {
    $escaped_source = quote_shell_arg($source_path);
    $escaped_name = quote_shell_arg($name);

    return "exec -a {$escaped_name} {$escaped_source} \"\$@\"";
}

// Creates the wrapper of one command name, returns the error message or null
function create_command_link($name, $source_path, $wrapper, $tool_data, $current_path, $current_filename) {
    // Last line of defense, the name becomes a literal /usr/bin/<name> path
    if (!is_valid_call_param_name($name))
        return "Invalid command name: '{$name}' contains disallowed characters.";

    $link_path = "/usr/bin/{$name}";

    if (file_exists($link_path) || is_link($link_path)) {
        if (get_wrapper_source_path($link_path) === $source_path)
            return null;

        if (get_command_wrapper_name($link_path) !== null)
            return "Collision: '{$name}' is already used by a custom command.";

        if (is_link_owned_by_plugin($link_path))
            return "Collision: '{$name}' is already used by another tool.";

        return "System collision: '{$name}' is a protected system command.";
    }

    // A command of the same name in another shell folder would shadow the wrapper or be shadowed by it
    if (find_system_command_path($name) !== null)
        return "System collision: '{$name}' is a protected system command.";

    $collision = find_tool_call_param_collision($name, $tool_data, $current_path, $current_filename);

    if ($collision !== null)
        return "Plugin collision: '{$name}' is already used by '{$collision['file']}' in '{$collision['path']}'.";

    if (!write_wrapper_file($link_path, $wrapper))
        return "Failed to create wrapper for '{$name}'.";

    return null;
}

// Writes a wrapper through a hidden temporary file that is then renamed into place. Returns whether it worked.
// The rename swaps the file in one step: a running shell keeps reading the old file instead of a half written one,
// and a symlink of that name is replaced instead of being written through.
function write_wrapper_file($link_path, $content) {
    $link_dir = dirname($link_path);
    $temp_id = bin2hex(random_bytes(6));
    $temp_path = "{$link_dir}/." . plugin_name . ".{$temp_id}";

    if (file_put_contents($temp_path, $content) === false) {
        @unlink($temp_path);
        return false;
    }

    if (!@chmod($temp_path, 0755) || !@rename($temp_path, $link_path)) {
        @unlink($temp_path);
        return false;
    }

    return true;
}

// Returns one short line per command of an enabled entry that does not run this entry.
// Reasons: the program is missing in the archive, something else took the name,
// the name exists in another shell folder, or the wrapper was never created.
function get_entry_link_problems($path, $filename, $meta) {
    if (!is_entry_enabled($meta['settings'] ?? []) || !entry_source_exists($path, $filename, $meta))
        return [];

    $source_path = "{$path}/{$filename}";
    $problems = [];

    // A tool bundle names a program per command, a file runs itself under each name
    foreach (get_active_tool_commands($meta) as $command) {
        $name = $command['name'];
        $link_path = "/usr/bin/{$name}";

        if (!is_valid_call_param_name($name)) {
            $problems[] = "{$name}: not a valid command name";
            continue;
        }

        if (isset($command['path']) && !is_file("{$source_path}/{$command['path']}")) {
            $problems[] = "{$name}: file not found ({$command['path']})";
            continue;
        }

        $system_path = find_system_command_path($name);

        if ($system_path !== null) {
            $problems[] = "{$name}: already in use by the system ({$system_path})";
            continue;
        }

        if (is_link_owned_by_entry($link_path, $source_path))
            continue;

        if (!file_exists($link_path) && !is_link($link_path))
            $problems[] = "{$name}: not created yet, save the tool to create it";
        elseif (get_command_wrapper_name($link_path) !== null)
            $problems[] = "{$name}: already in use by a custom command";
        elseif (is_link_owned_by_plugin($link_path))
            $problems[] = "{$name}: already in use by another tool";
        else
            $problems[] = "{$name}: already in use by the system or another plugin";
    }

    return $problems;
}

// Removes every wrapper of the given sources.
// A bundle folder as source also removes every command that points inside of it.
function remove_links_for_sources($source_paths) {
    if (empty($source_paths))
        return;

    $wanted_sources = array_flip($source_paths);

    remove_links_where(function($source_path) use ($wanted_sources) {
        // Walks up the parent folders, dirname() ends at "/"
        $current = (string)$source_path;

        while (!isset($wanted_sources[$current])) {
            $parent = dirname($current);

            if ($parent === $current)
                return false;

            $current = $parent;
        }

        return true;
    });
}

// Removes every wrapper in /usr/bin whose source the check accepts, in one pass
function remove_links_where($is_wanted_source) {
    foreach (list_directory_entries('/usr/bin') as $entry) {
        $path = "/usr/bin/{$entry}";
        $source = get_wrapper_source_path($path);

        if ($source !== null && $is_wanted_source($source))
            unlink($path);
    }
}

// True for a /usr/bin entry the plugin created for any tool
function is_link_owned_by_plugin($link_path) {
    return get_wrapper_source_path($link_path) !== null;
}

// True for a /usr/bin entry of the given source. For a bundle folder any program inside of it counts.
function is_link_owned_by_entry($link_path, $source_path) {
    $wrapper_source = get_wrapper_source_path($link_path);

    if ($wrapper_source === null)
        return false;

    return $wrapper_source === $source_path || strpos($wrapper_source, "{$source_path}/") === 0;
}

// Returns the source path of a tool wrapper, null if the file is not one
function get_wrapper_source_path($link_path) {
    // Only small plain files can be wrappers, real programs are skipped unread
    if (!is_file($link_path) || is_link($link_path) || !is_readable($link_path) || filesize($link_path) >= 8192)
        return null;

    $content = file_get_contents($link_path);

    // The marker only counts as the line right below the shebang. Matching the whole line keeps "tool.py"
    // apart from "tool.pyw". The marker of a custom command never matches here.
    $marker_pattern = preg_quote(tool_marker, '/');
    $wrapper_pattern = "/\\A#!\\/bin\\/(?:sh|bash)\\n{$marker_pattern}([^\\n]+)\\n/";

    if ($content !== false && preg_match($wrapper_pattern, $content, $matches) === 1)
        return $matches[1];

    return null;
}

// ========================
// Custom command wrappers
// ========================

// Unifies line breaks and trims the space around a command
function normalize_command_text($command) {
    return trim(str_replace(["\r\n", "\r"], "\n", (string)$command));
}

// Returns why a normalized command cannot be stored, null when it is fine
function validate_command_text($command) {
    if (!is_string($command) || $command === '')
        return 'The command must not be empty.';

    // Only valid UTF-8 can be stored as JSON, a null byte would cut the wrapper off
    if (preg_match('//u', $command) !== 1 || strpos($command, "\0") !== false)
        return 'The command contains invalid characters.';

    if (count_characters($command) > max_command_length) {
        $max_length = max_command_length;
        return "The command is too long, {$max_length} characters are allowed.";
    }

    // The kernel reads at most 255 characters of a shebang line.
    // A longer one would also push the marker of the wrapper out of the part that is read to recognize it.
    $first_line = explode("\n", $command, 2)[0];

    if (strpos($first_line, '#!') === 0 && strlen($first_line) > 255)
        return 'The first line (#!...) is too long, 255 characters are allowed.';

    return null;
}

// A command whose first line starts with #! keeps that line as the shebang of its wrapper, so the kernel runs the
// rest with that interpreter, e.g. #!/usr/bin/env python3. The marker below it is a comment there.
// Without a shebang the wrapper runs in bash. A single line command gets the arguments of the call appended
// like an alias, a multi line script reads them itself through $1, $2 or $@.
function get_command_wrapper_content($name, $command) {
    $marker_line = command_marker . $name;

    if (strpos($command, '#!') === 0) {
        $lines = explode("\n", $command, 2);
        $body = $lines[1] ?? '';

        return "{$lines[0]}\n{$marker_line}\n{$body}\n";
    }

    $body = strpos($command, "\n") === false ? "{$command} \"\$@\"" : $command;

    return "#!/bin/bash\n{$marker_line}\n{$body}\n";
}

// Checks shell code with "bash -n", which reads it without running it. Returns the messages of bash or null.
// The first $hidden_lines lines of $content are no part of what the person typed (the wrapper lines of a custom
// command), the line numbers of the messages count from the typed part.
function check_bash_syntax($content, $hidden_lines) {
    $temp_base_dir = get_temp_base_dir();
    $check_id = bin2hex(random_bytes(8));
    $check_path = "{$temp_base_dir}syntax_check_{$check_id}.sh";

    // Mode "x" refuses a path that already exists, a link placed there is never written through
    $check_handle = @fopen($check_path, 'x');

    if (!$check_handle)
        return 'The syntax could not be checked, the temporary storage is not writable.';

    $is_written = fwrite($check_handle, $content) !== false;
    fclose($check_handle);

    if (!$is_written) {
        @unlink($check_path);
        return 'The syntax could not be checked, the temporary storage is not writable.';
    }

    $quoted_path = quote_shell_arg($check_path);
    exec("bash -n {$quoted_path} 2>&1", $check_output, $check_exit_code);
    @unlink($check_path);

    if ($check_exit_code === 0)
        return null;

    // bash names the temporary file in front of every message, only what the person typed is shown
    $message = str_replace("{$check_path}: ", '', implode("\n", $check_output));

    return preg_replace_callback('/line (\d+):/', function($matches) use ($hidden_lines) {
        $line_number = max(1, (int)$matches[1] - $hidden_lines);
        return "line {$line_number}:";
    }, $message);
}

// Returns the id of another enabled custom command with this name, null if none
function find_command_name_collision($name, $command_data, $exclude_id) {
    foreach ($command_data as $id => $entry) {
        if ((string)$id === (string)$exclude_id || !is_array($entry) || !is_entry_enabled($entry))
            continue;

        if (($entry['name'] ?? null) === $name)
            return (string)$id;
    }

    return null;
}

// Creates or rewrites the wrapper of one custom command, returns the error message or null
function create_command_wrapper($name, $command, $tool_data) {
    // Last line of defense, the name becomes a literal /usr/bin/<name> path
    if (!is_valid_call_param_name($name))
        return "Invalid command name: '{$name}' contains disallowed characters.";

    $collision = find_tool_call_param_collision($name, $tool_data, '', '');
    if ($collision !== null)
        return "Plugin collision: '{$name}' is already used by '{$collision['file']}' in '{$collision['path']}'.";

    $link_path = "/usr/bin/{$name}";

    // The command's own wrapper is simply rewritten
    if ((file_exists($link_path) || is_link($link_path)) && get_command_wrapper_name($link_path) !== $name) {
        if (is_link_owned_by_plugin($link_path))
            return "Collision: '{$name}' is already used by a tool.";

        return "System collision: '{$name}' is a protected system command.";
    }

    if (find_system_command_path($name) !== null)
        return "System collision: '{$name}' is a protected system command.";

    // The rename in write_wrapper_file() lets a running terminal finish the old version
    if (!write_wrapper_file($link_path, get_command_wrapper_content($name, $command)))
        return "Failed to create the command '{$name}'.";

    return null;
}

// Returns the name of a custom command wrapper, null if the file is not one
function get_command_wrapper_name($link_path) {
    if (!is_file($link_path) || is_link($link_path) || !is_readable($link_path))
        return null;

    if (filesize($link_path) > max_command_wrapper_bytes)
        return null;

    $handle = @fopen($link_path, 'rb');
    if (!$handle)
        return null;

    // Shebang (at most 255 characters) and marker with a name (at most 255 bytes, the limit of a file name)
    // fit into the first kilobyte
    $header = (string)fread($handle, 1024);
    fclose($handle);

    // Only the line right below the shebang counts, a line of the command itself can never fake it
    $marker_pattern = preg_quote(command_marker, '/');

    // Any shebang counts, a command may pick its own interpreter
    if (preg_match('/\A#![^\n]*\n' . $marker_pattern . '([^\n]+)\n/', $header, $matches) === 1)
        return $matches[1];

    return null;
}

// Removes the wrapper of one custom command, any other file is never touched
function remove_command_wrapper($name) {
    $link_path = "/usr/bin/{$name}";

    if (is_valid_call_param_name($name) && get_command_wrapper_name($link_path) === $name)
        @unlink($link_path);
}

// Rebuilds the wrappers of every enabled custom command, returns the error messages
function sync_command_wrappers($command_data, $tool_data) {
    // Everything goes first, so a renamed or deleted command leaves nothing behind
    remove_all_command_wrappers();

    $errors = [];
    $created_names = [];

    foreach ($command_data as $entry) {
        if (!is_array($entry) || !is_entry_enabled($entry))
            continue;

        $name = (string)($entry['name'] ?? '');

        // Two enabled commands with the same name can only come from a hand edited commands.json, the first one wins
        if (isset($created_names[$name])) {
            $errors[] = "Collision: '{$name}' is already used by another custom command.";
            continue;
        }

        $error = create_command_wrapper($name, normalize_command_text($entry['command'] ?? ''), $tool_data);

        if ($error !== null)
            $errors[] = $error;
        else
            $created_names[$name] = true;
    }

    return $errors;
}

function remove_all_command_wrappers() {
    foreach (list_directory_entries('/usr/bin') as $entry)
        if (get_command_wrapper_name("/usr/bin/{$entry}") !== null)
            @unlink("/usr/bin/{$entry}");
}