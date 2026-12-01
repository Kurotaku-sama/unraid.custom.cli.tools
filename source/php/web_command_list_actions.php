<?
// Endpoint of js/command_list.js: lists, saves and deletes custom commands together with their /usr/bin wrappers

require_once __DIR__ . '/helper_basics.php';
require_once __DIR__ . '/helper_links.php';

switch (get_post_text('action')) {
    case 'get_command_list':
        send_json(handle_get_command_list());

    case 'save_command':
        send_json(handle_save_command());

    case 'delete_command':
        send_json(handle_delete_command());

    default:
        send_error('Unknown action.');
}

function handle_get_command_list() {
    $commands = [];

    foreach (load_json(commands_file) as $id => $entry) {
        if (!is_array($entry))
            continue;

        $name = (string)($entry['name'] ?? '');
        $is_enabled = is_entry_enabled($entry);

        // An enabled command without its wrapper could not be created, e.g. its name collides with something.
        // A command of the same name in another shell folder hides the wrapper just the same.
        $has_wrapper = is_valid_call_param_name($name) && get_command_wrapper_name("/usr/bin/{$name}") === $name;
        $is_active = $is_enabled && $has_wrapper && find_system_command_path($name) === null;

        $commands[] = [
            'id' => (string)$id,
            'enabled' => $is_enabled,
            'name' => $name,
            'command' => (string)($entry['command'] ?? ''),
            'notes' => (string)($entry['notes'] ?? ''),
            'timestamp_added' => $entry['timestamp_added'] ?? null,
            'tags' => normalize_tag_ids($entry['tags'] ?? []),
            'is_active' => $is_active
        ];
    }

    // Sorted by the alias, the name the list shows
    usort($commands, fn($a, $b) => compare_names($a['name'], $b['name']));

    return ['success' => true, 'commands' => $commands];
}

// Checks the posted command, then stores it under the locks of tools.json and commands.json
function handle_save_command() {
    $command_id = get_post_text('command_id');
    $settings = $_POST['settings'] ?? null;
    $original_entry = json_decode(get_post_text('original_entry'), true);

    if (!is_array($original_entry))
        $original_entry = [];

    if (!is_array($settings) || ($command_id !== '' && !ctype_digit($command_id)))
        send_error('Invalid settings.');

    $input = [
        'enabled' => is_entry_enabled($settings),
        'name' => trim(is_string($settings['name'] ?? null) ? $settings['name'] : ''),
        'command' => normalize_command_text(is_string($settings['command'] ?? null) ? $settings['command'] : ''),
        // Anything that is no text is refused below by validate_notes()
        'notes' => is_string($settings['notes'] ?? null) ? trim($settings['notes']) : ($settings['notes'] ?? '')
    ];

    if (!is_valid_call_param_name($input['name']))
        send_error('The name must not be empty and may only contain letters, numbers, underscores and hyphens.');

    $input_error = validate_command_text($input['command']) ?? validate_notes($input['notes']);

    if ($input_error !== null)
        send_error($input_error);

    // "bash -n" checks the syntax before any lock is taken, it takes a moment and needs no stored data.
    // The two wrapper lines above the command do not count in the line numbers.
    // A command with its own shebang runs in another interpreter, bash cannot check it.
    if (strpos($input['command'], '#!') !== 0) {
        $syntax_error = check_bash_syntax(get_command_wrapper_content($input['name'], $input['command']), 2);

        if ($syntax_error !== null)
            send_error("The command has a syntax error:\n{$syntax_error}");
    }

    // Lock order is tools.json first, then commands.json, the tool endpoints follow the same order
    // The lock of tools.json keeps a tool from claiming the same name while this command is saved
    $tools_handle = open_file_lock(tools_file);
    if (!$tools_handle)
        send_error('Could not open configuration files.');

    $tool_data = load_json(tools_file);

    $command_data = open_locked_json(commands_file, $commands_handle);
    if ($command_data === null)
        send_error('Could not open configuration files.');

    $response = save_command_entry($command_id, $input, $original_entry, $command_data, $commands_handle, $tool_data);

    release_lock($commands_handle);
    release_lock($tools_handle);

    return $response;
}

// Stores one checked command inside the held locks and updates its wrapper, returns the response
function save_command_entry($command_id, $input, $original_entry, $command_data, $commands_handle, $tool_data) {
    // A new command arrives without an id
    $is_new = $command_id === '';
    $existing_entry = $is_new ? null : ($command_data[$command_id] ?? null);

    // Another tab may have deleted or changed the command. Saving anyway would bring it back or undo the other change.
    if (!$is_new && !is_array($existing_entry))
        return ['success' => false, 'conflict' => true, 'error' => 'This command was removed by another session, please reload the page.'];

    if (!$is_new && command_snapshot_changed($original_entry, $existing_entry))
        return ['success' => false, 'conflict' => true, 'error' => 'This command was changed by another session, please reload the page.'];

    $name_error = validate_command_name($input['name'], $command_id, $input['enabled'], $command_data, $tool_data);

    if ($name_error !== null)
        return ['success' => false, 'error' => $name_error];

    // The first free id (1, 2, 3...), the same scheme as the tag ids
    if ($is_new) {
        $new_id = 1;
        while (isset($command_data[$new_id]))
            $new_id++;

        $command_id = (string)$new_id;
    }

    // Entry keys are always written in this order
    $command_data[$command_id] = [
        'enabled' => $input['enabled'],
        'name' => $input['name'],
        'command' => $input['command'],
        'notes' => $input['notes'],
        'tags' => normalize_tag_ids($existing_entry['tags'] ?? []),
        'timestamp_added' => $existing_entry['timestamp_added'] ?? time()
    ];

    // Sorted by id, commands.json keeps the same order however the commands were created
    ksort($command_data);

    if (!write_json(commands_file, $command_data))
        return ['success' => false, 'error' => 'Could not write the configuration, nothing was changed.'];

    // The wrapper follows the saved settings inside the same lock. A renamed or disabled command loses its old one.
    // A wrapper that cannot be written is reported as sync error, the command stays stored.
    $sync_errors = [];
    $old_name = (string)($existing_entry['name'] ?? '');

    if ($old_name !== '' && ($old_name !== $input['name'] || !$input['enabled']))
        remove_command_wrapper($old_name);

    if ($input['enabled']) {
        $wrapper_error = create_command_wrapper($input['name'], $input['command'], $tool_data);

        if ($wrapper_error !== null)
            $sync_errors[] = $wrapper_error;
    } else
        remove_command_wrapper($input['name']);

    // The saved values become the new state of the row in the browser
    return [
        'success' => true,
        'id' => $command_id,
        'saved' => [
            'enabled' => $input['enabled'],
            'name' => $input['name'],
            'command' => $input['command'],
            'notes' => $input['notes']
        ],
        'sync_errors' => $sync_errors
    ];
}

// Returns why a command cannot take this name, null when the name is free
function validate_command_name($name, $command_id, $is_enabled, $command_data, $tool_data) {
    // Names are unique among all commands, a disabled one keeps its name reserved
    foreach ($command_data as $other_id => $entry)
        if ((string)$other_id !== $command_id && is_array($entry) && ($entry['name'] ?? null) === $name)
            return "A custom command named '{$name}' already exists.";

    // A disabled command has no wrapper, only the uniqueness among the commands matters for it
    if (!$is_enabled)
        return null;

    $collision = find_tool_call_param_collision($name, $tool_data, '', '');
    if ($collision !== null)
        return "'{$name}' is already used by '{$collision['file']}' in '{$collision['path']}'.";

    // The command's own wrapper is no collision, otherwise saving it again would clash with itself
    $link_path = "/usr/bin/{$name}";
    $is_taken = file_exists($link_path) || is_link($link_path);
    $is_taken_by_other = $is_taken && get_command_wrapper_name($link_path) !== $name;

    if ($is_taken_by_other || find_system_command_path($name) !== null)
        return "'{$name}' is a protected system command.";

    return null;
}

function handle_delete_command() {
    $command_id = get_post_text('command_id');
    $original_entry = json_decode(get_post_text('original_entry'), true);

    if (!ctype_digit($command_id) || !is_array($original_entry))
        send_error('Invalid command.');

    $command_data = open_locked_json(commands_file, $commands_handle);
    if ($command_data === null)
        send_error('Could not open configuration files.');

    $existing_entry = $command_data[$command_id] ?? null;

    if (!is_array($existing_entry) || command_snapshot_changed($original_entry, $existing_entry))
        send_json(['success' => false, 'conflict' => true, 'error' => 'This command was changed or removed by another session, please reload the page.']);

    unset($command_data[$command_id]);

    if (!write_json(commands_file, $command_data))
        send_error('Could not write the configuration, nothing was changed.');

    // The wrapper goes inside the same lock and after the save
    remove_command_wrapper((string)($existing_entry['name'] ?? ''));
    release_lock($commands_handle);

    return ['success' => true];
}

// Compares the entry the browser knew with the stored one, any difference means another tab changed it
function command_snapshot_changed($original, $current_entry) {
    $snapshot = fn($entry) => [
        'enabled' => is_entry_enabled($entry),
        'name' => (string)($entry['name'] ?? ''),
        'command' => normalize_command_text($entry['command'] ?? ''),
        'notes' => (string)($entry['notes'] ?? ''),
        'tags' => normalize_tag_ids($entry['tags'] ?? [])
    ];

    return $snapshot($original) !== $snapshot($current_entry);
}