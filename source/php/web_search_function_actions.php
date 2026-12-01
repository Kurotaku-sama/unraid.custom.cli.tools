<?
// Endpoint of js/search_function.js: lists, creates, renames, deletes and assigns the tags of tools and custom commands.
// Lock order is always tags.json first, then tools.json, then commands.json.

require_once __DIR__ . '/helper_basics.php';
require_once __DIR__ . '/helper_appimages.php';

// Tools and custom commands have their own tags, each request names the section it works on
$scope = get_post_text('scope');

if (!in_array($scope, ['tools', 'commands'], true))
    send_error('Unknown tag section.');

switch (get_post_text('action')) {
    case 'get_tags':
        send_json(handle_get_tags($scope));

    case 'create_tag':
        send_json(handle_create_tag($scope));

    case 'rename_tag':
        send_json(handle_rename_tag($scope));

    case 'delete_tags':
        send_json(handle_delete_tags($scope));

    case 'assign_tags':
        send_json(handle_assign_tags($scope));

    default:
        send_error('Unknown action.');
}

// Lists the tags of a section with how many entries use each
function handle_get_tags($scope) {
    $tags = get_tag_section(load_json(tags_file), $scope);
    $data = load_json($scope === 'tools' ? tools_file : commands_file);

    // Tools are grouped by folder, commands already are a flat list. A tool's tag counts plugin wide.
    $entries = [];

    if ($scope === 'commands')
        $entries = array_filter($data, 'is_array');
    else
        foreach ($data as $files)
            foreach ((array)$files as $meta)
                if (is_array($meta))
                    $entries[] = $meta;

    $usage_counts = [];

    foreach ($entries as $entry)
        foreach (normalize_tag_ids($entry['tags'] ?? []) as $tag_id)
            $usage_counts[$tag_id] = ($usage_counts[$tag_id] ?? 0) + 1;

    $response = [];

    foreach ($tags as $id => $tag)
        $response[] = [
            'id' => (string)$id,
            'name' => $tag['name'],
            'timestamp_added' => $tag['timestamp_added'],
            'count' => $usage_counts[(string)$id] ?? 0
        ];

    return ['success' => true, 'tags' => $response];
}

function handle_create_tag($scope) {
    $tag_name = clean_tag_name($_POST['tag_name'] ?? '');
    $name_error = validate_tag_name($tag_name);

    if ($name_error !== null)
        send_error($name_error);

    // Locked for the whole cycle, two tabs creating a tag at once could compute the same free id otherwise
    $all_tags = open_locked_json(tags_file, $handle);
    if ($all_tags === null)
        send_error('Could not open tags file.');

    $tags = get_tag_section($all_tags, $scope);

    if (is_tag_name_taken($tags, $tag_name, ''))
        send_error('A tag with this name already exists!');

    // The first free id (1, 2, 3...), counted per section
    $new_id = 1;
    while (isset($tags[$new_id]))
        $new_id++;

    $tags[$new_id] = ['name' => $tag_name, 'timestamp_added' => time()];

    if (!write_locked_json($handle, tags_file, with_tag_section($all_tags, $scope, $tags)))
        send_error('Could not write the tags, nothing was changed.');

    return ['success' => true, 'name' => $tag_name];
}

function handle_rename_tag($scope) {
    $tag_id = is_scalar($_POST['tag_id'] ?? null) ? (string)$_POST['tag_id'] : '';
    $tag_name = clean_tag_name($_POST['tag_name'] ?? '');

    // The name the dialog showed, a different current name means another session renamed it meanwhile
    $expected_name = $_POST['expected_name'] ?? null;

    $name_error = validate_tag_name($tag_name);
    if ($name_error !== null)
        send_error($name_error);

    $all_tags = open_locked_json(tags_file, $handle);
    if ($all_tags === null)
        send_error('Could not open tags file.');

    $tags = get_tag_section($all_tags, $scope);

    if (!isset($tags[$tag_id]))
        send_json(['success' => false, 'conflict' => true, 'error' => 'This tag no longer exists, please reload the page.']);

    if (is_string($expected_name) && $tags[$tag_id]['name'] !== $expected_name)
        send_json(['success' => false, 'conflict' => true, 'error' => 'This tag was renamed by another session, please reload the page.']);

    // The tag itself is excluded, so changing only the capitalization is allowed
    if (is_tag_name_taken($tags, $tag_name, $tag_id))
        send_error('A tag with this name already exists!');

    // Entries reference tags by id, nothing else has to change
    $tags[$tag_id]['name'] = $tag_name;

    if (!write_locked_json($handle, tags_file, with_tag_section($all_tags, $scope, $tags)))
        send_error('Could not write the tags, nothing was changed.');

    return ['success' => true, 'name' => $tag_name];
}

// Deletes the selected tags and removes their ids from every entry of the section
function handle_delete_tags($scope) {
    $data_file = $scope === 'tools' ? tools_file : commands_file;

    // Every selected tag arrives as its id and the name the dialog showed for it
    $selected_tags = $_POST['tags'] ?? [];
    $expected_names = [];

    foreach ((array)$selected_tags as $selected_tag) {
        if (!is_array($selected_tag) || !is_scalar($selected_tag['id'] ?? null) || !is_string($selected_tag['name'] ?? null))
            continue;

        $expected_names[(string)$selected_tag['id']] = $selected_tag['name'];
    }

    if (empty($expected_names))
        send_error('No tags selected for deletion.');

    $ids_to_delete = array_map('strval', array_keys($expected_names));
    $tags_handle = open_file_lock(tags_file);
    $data_handle = open_file_lock($data_file);

    if (!$tags_handle || !$data_handle)
        send_error('Could not open configuration files.');

    $all_tags = load_json(tags_file);
    $tags = get_tag_section($all_tags, $scope);
    $data = load_json($data_file);

    // All or nothing, a tag that is gone or renamed since the dialog opened means the selection is outdated
    foreach ($expected_names as $id => $expected_name)
        if (!isset($tags[$id]) || $tags[$id]['name'] !== $expected_name)
            send_json(['success' => false, 'conflict' => true, 'error' => 'One or more of these tags were renamed or removed by another session, please reload the page.']);

    foreach ($ids_to_delete as $id)
        unset($tags[$id]);

    // Drops the deleted ids from an entry, every other field stays
    $strip_tags = function($entry) use ($ids_to_delete) {
        if (!is_array($entry) || !isset($entry['tags']))
            return $entry;

        return array_merge($entry, ['tags' => array_values(array_diff(normalize_tag_ids($entry['tags']), $ids_to_delete))]);
    };

    if ($scope === 'commands')
        $data = array_map($strip_tags, $data);
    else
        $data = array_map(fn($files) => is_array($files) ? array_map($strip_tags, $files) : $files, $data);

    // The entries go first, a failure in between never leaves entries pointing at a deleted tag id
    if (!write_locked_json($data_handle, $data_file, $data))
        send_error('Could not write the configuration, nothing was changed.');

    if (!write_locked_json($tags_handle, tags_file, with_tag_section($all_tags, $scope, $tags)))
        send_error('Could not write the tags, please try again.');

    return ['success' => true];
}

// Stores the selected tags on one tool or command
function handle_assign_tags($scope) {
    $data_file = $scope === 'tools' ? tools_file : commands_file;
    $selected_tags = $_POST['tags'] ?? [];
    $original_tags = json_decode(get_post_text('original_tags', '[]'), true);

    if (!is_array($selected_tags) || !is_array($original_tags))
        send_error('Invalid tag data.');

    // tags.json stays locked while the entry is written, so a tag cannot be deleted in between
    $tags_handle = open_file_lock(tags_file);
    $data_handle = open_file_lock($data_file);

    if (!$tags_handle || !$data_handle)
        send_error('Could not open configuration files.');

    $tag_section = get_tag_section(load_json(tags_file), $scope);
    $known_tag_ids = array_map('strval', array_keys($tag_section));
    $data = load_json($data_file);

    if ($scope === 'tools') {
        // The same file name can exist in several folders, the folder is part of the identity
        $filename = basename(get_post_text('filename'));
        $target_path = rtrim(get_post_text('target_path'), '/');

        if (!is_safe_filename($filename) || $target_path === '')
            send_error('Filename or path missing.');

        if (!array_key_exists($target_path, $data))
            send_json(['success' => false, 'conflict' => true, 'error' => 'This folder was removed by another session, please reload the page.']);

        $existing_entry = $data[$target_path][$filename] ?? null;

        // An unregistered file can be tagged before it was ever saved, a made up name never
        if ($existing_entry === null && !is_file("{$target_path}/{$filename}"))
            send_json(['success' => false, 'conflict' => true, 'error' => 'This file no longer exists, please reload the page.']);
    } else {
        $command_id = get_post_text('command_id');
        $existing_entry = ctype_digit($command_id) ? ($data[$command_id] ?? null) : null;

        if (!is_array($existing_entry))
            send_json(['success' => false, 'conflict' => true, 'error' => 'This command was removed by another session, please reload the page.']);
    }

    if (normalize_tag_ids($existing_entry['tags'] ?? []) !== normalize_tag_ids($original_tags))
        send_json(['success' => false, 'conflict' => true, 'error' => 'The tags of this entry were changed by another session, please reload the page.']);

    // Only ids of the section's own tags are stored, each once and as a plain list
    $valid_tag_ids = [];

    foreach (normalize_tag_ids($selected_tags) as $tag_id)
        if (in_array($tag_id, $known_tag_ids, true) && !in_array($tag_id, $valid_tag_ids, true))
            $valid_tag_ids[] = $tag_id;

    if ($scope === 'commands')
        $data[$command_id]['tags'] = $valid_tag_ids;
    else {
        // A file registered by its first tag gets its entry like at an upload. When another enabled tool is already
        // shown under its file name it starts disabled, two enabled tools never share a name.
        if ($existing_entry === null) {
            $new_entry = create_file_entry("{$target_path}/{$filename}", [], '');

            if (find_shown_name_collision($filename, $data, $target_path, $filename) !== null)
                $new_entry['settings']['enabled'] = false;

            $data[$target_path][$filename] = $new_entry;
        }

        $data[$target_path][$filename]['tags'] = $valid_tag_ids;
    }

    if (!write_json($data_file, $data))
        send_error('Could not write the configuration, nothing was changed.');

    release_lock($data_handle);
    release_lock($tags_handle);

    return ['success' => true];
}

// ========================
// Tag names
// ========================

// Keeps only letters (umlauts too), numbers, spaces, hyphens and underscores and collapses repeated spaces
function clean_tag_name($raw_name) {
    $name = (string)preg_replace('/[^\p{L}\p{M}\p{N}_\- ]/u', '', trim(is_string($raw_name) ? $raw_name : ''));
    return trim((string)preg_replace('/\s+/u', ' ', $name));
}

// Returns why a cleaned tag name is not acceptable, null when it is fine
function validate_tag_name($tag_name) {
    if ($tag_name === '')
        return 'Tag name contains invalid characters or is empty.';

    if (count_characters($tag_name) > 30)
        return 'Tag name must be max 30 characters long.';

    return null;
}

// True when another tag of the section has this name, compared without case (umlauts too, without mbstring)
function is_tag_name_taken($tags, $tag_name, $exclude_id) {
    foreach ($tags as $existing_id => $existing_tag) {
        $quoted_name = preg_quote($existing_tag['name'] ?? '', '/');

        if ((string)$existing_id !== $exclude_id && preg_match("/^{$quoted_name}\z/iu", $tag_name) === 1)
            return true;
    }

    return false;
}

// Puts one section back into the whole tags.json, both sections always exist so the file keeps its shape
function with_tag_section($all_tags, $scope, $tags) {
    ksort($tags);

    return [
        'tools' => $scope === 'tools' ? $tags : get_tag_section($all_tags, 'tools'),
        'commands' => $scope === 'commands' ? $tags : get_tag_section($all_tags, 'commands')
    ];
}