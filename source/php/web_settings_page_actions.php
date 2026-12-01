<?
// Endpoint of js/settings_page.js: starting Update All and Check for Updates in the background, their progress,
// stopping them, and applying the update schedule to Unraid's cron table.
// A run goes on in its own process (run_batch.php) when the tab is closed, see the background runs in helper_updates.php.
// The pages get every change of a run pushed through Nchan, batch_status only gives the state when a page opens.

require_once __DIR__ . '/helper_basics.php';
require_once __DIR__ . '/helper_updates.php';
require_once __DIR__ . '/helper_settings.php';

switch (get_post_text('action')) {
    case 'start_batch':
        send_json(handle_start_batch());

    case 'batch_status':
        send_json(handle_batch_status());

    case 'cancel_batch':
        // A run stops before its next tool, the one running right now finishes. Every open page shows the cancel.
        $status = change_batch_status(function ($status) {
            if (is_batch_running($status))
                $status['cancel'] = true;

            return $status;
        });

        publish_batch_status($status);
        send_json(handle_batch_status());

    case 'apply_schedule':
        // The schedule arrives as frequency, custom and mode, apply_update_schedule() checks everything
        $error = apply_update_schedule([
            'frequency' => get_post_text('frequency'),
            'custom' => get_post_text('custom'),
            'mode' => get_post_text('mode')
        ]);

        if ($error !== null)
            send_error($error);

        send_json(['success' => true]);

    default:
        send_error('Unknown action.');
}

// Starts Update All (mode "update") or Check for Updates (mode "check") in a process of its own.
// Update All takes every enabled tool set to Automatic Updates: Yes, Check for Updates every enabled tool,
// both only tools whose update source is set up. Only one run exists at a time, a running one is reported instead.
// "only" (a JSON list of path and filename) limits an update to these tools, the result of a check sends the tools
// it found. They still have to be enabled and set to Automatic Updates: Yes.
function handle_start_batch() {
    $is_update = get_post_text('mode') === 'update';
    $only_list = json_decode(get_post_text('only'), true);
    $only_keys = [];
    $targets = [];

    foreach (is_array($only_list) ? $only_list : [] as $only_entry)
        if (is_array($only_entry))
            $only_keys["{$only_entry['path']}/{$only_entry['filename']}"] = true;

    foreach (list_tool_entries() as $entry) {
        $meta = load_json(tools_file)[$entry['path']][$entry['filename']] ?? null;
        $settings = is_array($meta) ? ($meta['settings'] ?? []) : [];

        if (!is_array($meta) || !is_entry_enabled($settings) || get_update_method($entry['filename'], $meta) === null)
            continue;

        if ($is_update && !is_update_automatic_enabled($settings))
            continue;

        if (!empty($only_keys) && !isset($only_keys["{$entry['path']}/{$entry['filename']}"]))
            continue;

        $targets[] = array_merge($entry, ['name' => get_tool_shown_name($entry['filename'], $meta)]);
    }

    if (empty($targets))
        return ['success' => false, 'nothing' => true];

    // The new state is written under the lock, so two clicks at the same time never start two runs
    $run_id = bin2hex(random_bytes(8));
    $is_started = false;

    $status = change_batch_status(function ($status) use ($is_update, $targets, $run_id, &$is_started) {
        if (is_batch_running($status))
            return $status;

        $is_started = true;

        return [
            'id' => $run_id,
            'mode' => $is_update ? 'update' : 'check',
            'state' => 'running',
            'pid' => 0,
            'started_at' => time(),
            'targets' => $targets,
            'done' => 0,
            'current' => '',
            'results' => [],
            'cancel' => false
        ];
    });

    if (!$is_started)
        return ['success' => false, 'running' => true, 'status' => get_batch_answer($status)];

    // Other open pages show that a run started
    publish_batch_status($status);

    // The run gets a process of its own that outlives this request and a closed tab
    $batch_script = quote_shell_arg(emhttp_dir . '/php/run_batch.php');
    exec("nohup /usr/bin/php {$batch_script} > /dev/null 2>&1 &");

    return ['success' => true, 'status' => get_batch_answer($status)];
}

// Returns the state of the last run, asked once when a page opens.
// A run whose process died was never pushed as over, the corrected state is pushed here.
function handle_batch_status() {
    $status = read_batch_status();

    if (($status['state'] ?? '') === 'running' && !is_batch_running($status))
        publish_batch_status($status);

    return ['success' => true, 'status' => get_batch_answer($status)];
}