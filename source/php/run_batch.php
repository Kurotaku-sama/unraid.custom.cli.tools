<?
// Runs Update All or Check for Updates in a process of its own, started by web_settings_page_actions.php.
// It goes through the tools of the state file one at a time and writes how far it got after every tool.
// A post update script runs in the background while the next tool updates, the run waits for all of them at the end.
// Every change is pushed to the pages through Nchan, the run goes on when the tab is closed. CLI only.

// Reachable through the web server, a plain request would start every update, so it only runs on the command line
if (PHP_SAPI !== 'cli')
    exit(1);

require_once __DIR__ . '/helper_basics.php';
require_once __DIR__ . '/helper_updates.php';
require_once __DIR__ . '/helper_update_scripts.php';

set_time_limit(0);

// The process id tells the page that the run is alive, a run without a living process is over
$pid = getmypid();
$status = change_batch_status(function ($status) use ($pid) {
    $status['pid'] = $pid;
    return $status;
});

if (($status['state'] ?? '') !== 'running')
    exit(1);

publish_batch_status($status);

$is_update = $status['mode'] === 'update';
$is_cancelled = false;

// Post update scripts that still run in the background, by the position of their tool in the results
$pending_posts = [];

foreach ($status['targets'] as $target) {
    // Cancel stops before the next tool, never in the middle of one
    if (read_batch_status()['cancel'] ?? false) {
        $is_cancelled = true;
        break;
    }

    // Scripts that ended in the meantime show their output right away, one past its time limit is stopped
    $pending_posts = store_finished_post_scripts($pending_posts, false);

    // The path of the tool lets the page read the step its update is at
    $name = $target['name'];
    $path = $target['path'];
    $filename = $target['filename'];
    $current_path = "{$path}/{$filename}";

    $status = change_batch_status(function ($status) use ($name, $current_path) {
        $status['current'] = $name;
        $status['current_path'] = $current_path;
        return $status;
    });
    publish_batch_status($status);

    // Each tool is read again right before it is handled. One that was removed, disabled or lost its update source
    // since the start is reported instead of handled.
    $meta = load_json(tools_file)[$path][$filename] ?? null;
    $is_usable = is_array($meta) && is_entry_enabled($meta['settings'] ?? []) && get_update_method($filename, $meta) !== null;
    $gone_text = 'It was removed, disabled or has no update source anymore.';
    $post_script = null;

    if (!$is_usable && $is_update)
        $result = ['success' => false, 'output' => $gone_text];
    elseif (!$is_usable)
        $result = ['state' => 'error', 'latest' => '', 'message' => $gone_text];
    elseif ($is_update) {
        $update = execute_update_with_scripts($path, $filename, $meta, true);
        $post_script = $update['post_script'];

        // A tool that was updated has no pending update anymore
        if ($update['success'])
            clear_update_status($path, $filename);

        // Only a new version counts as changed. An update command does not tell whether it changed anything.
        $is_unchanged = strpos((string)$update['output'], 'Already up to date') === 0;
        $is_changed = $update['success'] && !$is_unchanged && get_update_method($filename, $meta) !== 'command';
        $result = [
            'success' => $update['success'],
            'changed' => $is_changed,
            'skipped' => !empty($update['skipped']),
            'pre_script_only' => !empty($update['pre_script_only']),
            'output' => $update['output']
        ];
    } else {
        // The result marks the tool in the list, like the check of a schedule. Whether the tool is set to Automatic
        // Updates: Yes decides whether the result offers to update it right away.
        $result = check_entry_update($path, $filename, $meta);
        store_update_check_results([array_merge(['path' => $path, 'filename' => $filename], $result)], false);
        $result['filename'] = $filename;
        $result['update_automatic'] = is_update_automatic_enabled($meta['settings'] ?? []);
    }

    $result = array_merge($result, ['name' => $name, 'path' => $path]);
    $status = change_batch_status(function ($status) use ($result) {
        $status['results'][] = $result;
        $status['done'] = count($status['results']);
        return $status;
    });
    publish_batch_status($status);

    // The next tool starts while the post update script runs, its output is added to this result once it ends
    if ($post_script !== null)
        $pending_posts[count($status['results']) - 1] = array_merge($result, ['post_script' => $post_script]);
}

// The run only ends once every post update script has ended, each one at most until its time limit
if (!empty($pending_posts)) {
    $status = change_batch_status(function ($status) {
        $status['current'] = '';
        $status['current_path'] = '';
        $status['is_waiting_scripts'] = true;
        return $status;
    });
    publish_batch_status($status);
    store_finished_post_scripts($pending_posts, true);
}

$status = change_batch_status(function ($status) use ($is_cancelled) {
    $status['state'] = $is_cancelled ? 'cancelled' : 'finished';
    $status['current'] = '';
    $status['current_path'] = '';
    $status['is_waiting_scripts'] = false;
    $status['finished_at'] = time();
    return $status;
});

// An open page shows the result. When no page listens, an Unraid notification sums the run up.
if (publish_batch_status($status) > 0)
    exit(0);

$done_names = [];
$failed_names = [];
$skipped_names = [];
$pre_only_names = [];

foreach ($status['results'] as $result) {
    $is_failed = $is_update ? !$result['success'] : $result['state'] === 'error';
    $is_done = $is_update ? ($result['changed'] ?? false) : $result['state'] === 'available';

    // A tool whose program was running and one whose update was stopped after its pre update script are no failures
    if (!empty($result['skipped']))
        $skipped_names[] = $result['name'];
    elseif (!empty($result['pre_script_only']))
        $pre_only_names[] = $result['name'];
    elseif ($is_failed)
        $failed_names[] = $result['name'];
    elseif ($is_done)
        $done_names[] = $result['name'];
}

$run_title = $is_update ? 'Update All' : 'Check for Updates';
$run_state = $is_cancelled ? 'stopped' : 'finished';
$done_title = $is_update ? 'Updated' : 'Updates available';
$lines = [];

if (!empty($done_names)) {
    $done_text = implode(', ', $done_names);
    $lines[] = "{$done_title}: {$done_text}";
}

if (!empty($failed_names)) {
    $failed_text = implode(', ', $failed_names);
    $lines[] = "Failed: {$failed_text}";
}

if (!empty($skipped_names)) {
    $skipped_text = implode(', ', $skipped_names);
    $lines[] = "Skipped, the program was running: {$skipped_text}";
}

if (!empty($pre_only_names)) {
    $pre_only_text = implode(', ', $pre_only_names);
    $lines[] = "Pre update script ran, but the update was stopped: {$pre_only_text}";
}

if (empty($lines))
    $lines[] = $is_update ? 'Nothing failed.' : 'Every tool is up to date.';

$importance = empty($failed_names) && empty($pre_only_names) ? 'normal' : 'warning';
send_unraid_notification("{$run_title} {$run_state}", implode("\n", $lines), $importance);

// Finishes the post update scripts that have ended, with $wait every one of them, and writes their output into the
// results of their tools. A failed script turns its result into a failure. Returns the scripts that still run.
function store_finished_post_scripts($pending_posts, $wait) {
    $collected = collect_post_scripts($pending_posts, $wait);

    if (empty($collected['finished']))
        return $collected['pending'];

    $status = change_batch_status(function ($status) use ($collected) {
        foreach ($collected['finished'] as $index => $finished) {
            $status['results'][$index]['success'] = $finished['success'];
            $status['results'][$index]['output'] = $finished['output'];
        }

        return $status;
    });
    publish_batch_status($status);

    return $collected['pending'];
}