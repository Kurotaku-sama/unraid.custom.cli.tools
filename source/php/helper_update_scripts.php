<?
// The update of a tool with everything around it: skipping a tool whose program runs right now, the pre and post
// update scripts with their settings, and running a script with a time limit.
// A pre update script runs right before an update is installed, a post update script right after it.
// Update All and the scheduled runs let a post update script run in the background while the next tool updates.

require_once __DIR__ . '/helper_basics.php';
require_once __DIR__ . '/helper_updates.php';

// ========================
// Constants
// ========================

// What a failed pre update script does: the update is cancelled, or it runs anyway
const pre_script_failure_options = ['cancel', 'continue'];

// When the post update script runs: always, only when the update was not cancelled, or only after a successful update
const post_script_conditions = ['always', 'ran', 'success'];

// The time limits of a script in minutes, 0 means no limit. The same list exists in js/tool_updates.js.
const script_timeout_choices = [0, 1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 15, 20, 25, 30, 40, 50, 60];
const default_script_timeout = 5;

// A longer output keeps only its end, the results of a run are stored as JSON in RAM
const max_script_output_bytes = 65536;

// Leftover script files of a run that died are removed after a day, a script without a time limit may run that long
const script_stale_seconds = 86400;

// ========================
// Settings
// ========================

// The script settings of a tool with defaults for anything missing or invalid
function get_update_script_settings($settings) {
    $failure = is_string($settings['pre_update_failure'] ?? null) ? $settings['pre_update_failure'] : '';
    $condition = is_string($settings['post_update_condition'] ?? null) ? $settings['post_update_condition'] : '';
    $timeout = $settings['update_script_timeout'] ?? default_script_timeout;

    $pre_script = $settings['pre_update_script'] ?? '';
    $post_script = $settings['post_update_script'] ?? '';

    return [
        'pre_update_script' => is_string($pre_script) ? $pre_script : '',
        'pre_update_failure' => in_array($failure, pre_script_failure_options, true) ? $failure : 'cancel',
        'post_update_script' => is_string($post_script) ? $post_script : '',
        'post_update_condition' => in_array($condition, post_script_conditions, true) ? $condition : 'always',
        'update_script_timeout' => in_array($timeout, script_timeout_choices, true) ? $timeout : default_script_timeout
    ];
}

// Whether the update of a tool waits until its program no longer runs. Without a choice of the person it is on for
// tool bundles only. A single file is swapped by a rename, a running program keeps its old file until it ends.
// A tool bundle swaps its whole folder, a running program that loads more of its files later would find them gone.
function is_skip_running_enabled($settings, $is_bundle) {
    return filter_var($settings['update_skip_running'] ?? $is_bundle, FILTER_VALIDATE_BOOLEAN);
}

// ========================
// Updates with scripts
// ========================

// Runs the update of one tool with its pre and post update scripts around it.
// A tool whose program runs right now is skipped, unless its setting Skip While Running is off.
// Release and AppImage updates check for a newer version first, the scripts only run when one gets installed.
// An update command only finds out by running, so its scripts always run.
// $check_batch_cancel (Update All) cancels the update when the run was stopped while the pre update script ran.
// The post update script is only started, the result carries it under post_script.
// The caller finishes it with finish_post_script(), right away or while other tools update.
// A skipped tool has skipped set, an update cancelled after its pre update script ran has pre_script_only set.
function execute_update_with_scripts($target_path, $filename, $meta, $check_batch_cancel = false) {
    // A file name that looks like a number is an integer key in PHP
    $filename = (string)$filename;
    $settings = $meta['settings'] ?? [];
    $scripts = get_update_script_settings($settings);
    $has_pre = $scripts['pre_update_script'] !== '';
    $has_post = $scripts['post_update_script'] !== '';

    // The answer of every update that ends before a script ran, post_script is always part of the result
    $no_script = ['post_script' => null];

    if (!is_safe_filename($filename) || !is_safe_dir_path($target_path))
        return array_merge(get_update_result(false, 'Error: Invalid file name or folder path.'), $no_script);

    // A program that runs right now is not replaced. Before the tool counts as skipped, release and AppImage
    // updates find out whether there is anything to install at all, a tool that is up to date says so.
    $full_tool_path = "{$target_path}/{$filename}";

    $is_bundle = is_bundle_entry($meta);

    if (is_skip_running_enabled($settings, $is_bundle) && is_tool_running($full_tool_path, $is_bundle)) {
        if (get_update_method($filename, $meta) !== 'command') {
            $check = check_entry_update($target_path, $filename, $meta);

            if ($check['state'] === 'current')
                return array_merge(get_update_result(true, 'Already up to date.'), $no_script);

            if ($check['state'] === 'error')
                return array_merge(get_update_result(false, "Error: {$check['message']}"), $no_script);
        }

        $shown_name = get_tool_shown_name($filename, $meta);
        $hint_text = 'The next update tries again. Close the program first, or set "Skip While Running" to No.';
        $skipped_text = "Skipped: {$shown_name} is running right now, so it was not updated. {$hint_text}";

        return array_merge(get_update_result(false, $skipped_text), ['post_script' => null, 'skipped' => true]);
    }

    if (!$has_pre && !$has_post)
        return array_merge(execute_entry_update($target_path, $filename, $meta), $no_script);

    // A missing tool cannot be updated, its scripts are not run for nothing
    if (!entry_source_exists($target_path, $filename, $meta))
        return array_merge(get_update_result(false, "Error: {$target_path}/{$filename} was not found."), $no_script);

    // Neither the time limit nor a closed browser tab may cut the scripts off halfway
    set_time_limit(0);
    ignore_user_abort(true);

    // One update with scripts per tool at a time. The lock is held until the post update script has ended,
    // so a second update cannot start while the first one still restarts something.
    $script_lock = acquire_update_lock($full_tool_path, $lock_error, 'scripts');

    if ($script_lock === null) {
        $busy_text = 'Error: An update or an update script of this tool is still running.';
        return array_merge(get_update_result(false, $busy_text), $no_script);
    }

    // Without a newer version nothing is installed, so no script runs
    if (get_update_method($filename, $meta) !== 'command') {
        set_script_step($full_tool_path, 'Looking for a newer version...');
        $check = check_entry_update($target_path, $filename, $meta);

        if ($check['state'] !== 'available') {
            release_update_lock($script_lock);
            $is_current = $check['state'] === 'current';
            $check_text = $is_current ? 'Already up to date.' : "Error: {$check['message']}";

            return array_merge(get_update_result($is_current, $check_text), $no_script);
        }
    }

    // The scripts learn which tool they run for, the shown name stays the same when an update renames the file
    $env = ['CCT_TOOL_FOLDER' => $target_path, 'CCT_TOOL_NAME' => get_tool_shown_name($filename, $meta)];
    $timeout = $scripts['update_script_timeout'];
    $sections = [];
    $is_cancelled = false;
    $is_stopped = false;

    if ($has_pre) {
        set_script_step($full_tool_path, 'Running the pre update script...');
        $pre = finish_script(start_script($scripts['pre_update_script'], $target_path, $env, $timeout), true);
        $sections[] = get_script_section_text('Pre update script', $pre);
        $is_cancelled = !$pre['success'] && $scripts['pre_update_failure'] === 'cancel';

        if (!$pre['success'] && !$is_cancelled)
            $sections[] = 'The update ran anyway, "If Pre Script Fails" is set to "Run the update anyway".';

        // Stop was pressed in Update All while the pre update script ran, the update does not start anymore
        $is_stopped = !$is_cancelled && $check_batch_cancel && !empty(read_batch_status()['cancel']);
    }

    if ($is_cancelled)
        $result = get_update_result(false, 'Cancelled: the pre update script failed, so the update was not run.');
    elseif ($is_stopped) {
        $stopped_text = 'Cancelled: the run was stopped while the pre update script ran.';
        $result = get_update_result(false, "{$stopped_text} The pre update script already ran, the update did not.");
    } else
        $result = execute_entry_update($target_path, $filename, $meta);

    // A stopped run counts like a cancelled update for the post update script
    $result['pre_script_only'] = $is_stopped;
    $is_cancelled = $is_cancelled || $is_stopped;

    // The output of the update comes first, the callers recognize "Already up to date" at its start
    $result['output'] = implode("\n\n", array_merge([(string)$result['output']], $sections));
    $result['post_script'] = null;

    $condition = $scripts['post_update_condition'];
    $runs_post = $has_post && (
        $condition === 'always'
        || ($condition === 'ran' && !$is_cancelled)
        || ($condition === 'success' && $result['success'])
    );

    if (!$runs_post) {
        release_update_lock($script_lock);
        return $result;
    }

    // The post update script learns how the update went: success, failed or cancelled
    $update_state = $result['success'] ? 'success' : 'failed';

    if ($is_cancelled)
        $update_state = 'cancelled';

    set_script_step($full_tool_path, 'Running the post update script...');
    $post_env = array_merge($env, ['CCT_UPDATE_RESULT' => $update_state]);
    $result['post_script'] = start_script($scripts['post_update_script'], $target_path, $post_env, $timeout);
    $result['post_script']['lock'] = $script_lock;

    return $result;
}

// Writes the step the scripts of an update are at into their lock file and pushes it to the pages
function set_script_step($full_tool_path, $text) {
    @file_put_contents(get_update_lock_path($full_tool_path, 'scripts'), json_encode(['text' => $text]));
    publish_update_step($full_tool_path);
}

// Finishes the post update script of an update result and adds its output. With $wait it waits for the script,
// without it only a script that has ended (or ran past its time limit) is finished, a running one stays as it is.
// Returns the result, post_script stays set while the script runs and is null once it is finished.
function finish_post_script($result, $wait) {
    $post_script = $result['post_script'] ?? null;

    if ($post_script === null)
        return $result;

    $finished = finish_script($post_script, $wait);

    if ($finished === null)
        return $result;

    release_update_lock($post_script['lock']);
    $section = get_script_section_text('Post update script', $finished);
    $result['output'] = "{$result['output']}\n\n{$section}";
    $result['post_script'] = null;

    // A failed post update script counts as a failed update, e.g. a service that did not start again
    if (!$finished['success'])
        $result['success'] = false;

    return $result;
}

// Looks at the running post update scripts of a run. Without $wait only the ended ones are finished,
// with $wait every one is waited for. The keys of $pending stay as the caller set them.
// Returns the scripts still running under "pending" and the finished results under "finished".
function collect_post_scripts($pending, $wait) {
    $finished = [];

    foreach ($pending as $key => $result) {
        $result = finish_post_script($result, $wait);

        if ($result['post_script'] !== null) {
            $pending[$key] = $result;
            continue;
        }

        $finished[$key] = $result;
        unset($pending[$key]);
    }

    return ['pending' => $pending, 'finished' => $finished];
}

// Tells whether a program of a tool runs right now: a process whose program file is the tool, for a tool bundle
// any program inside its folder. An AppImage keeps a process of its own file while it runs.
// Only the links in /proc are read, nothing is started.
function is_tool_running($source_path, $is_bundle) {
    $sources = [$source_path];
    $real_source = realpath($source_path);

    if ($real_source !== false && $real_source !== $source_path)
        $sources[] = $real_source;

    foreach (glob('/proc/[0-9]*/exe', GLOB_NOSORT) ?: [] as $exe_link) {
        $program = @readlink($exe_link);

        if ($program === false)
            continue;

        // A program whose file was replaced while it runs shows " (deleted)" behind its path
        $program = preg_replace('/ \(deleted\)$/D', '', $program);

        foreach ($sources as $source)
            if ($program === $source || ($is_bundle && strpos($program, "{$source}/") === 0))
                return true;
    }

    return false;
}

// ========================
// Running a script
// ========================

// Starts a script in the background with its output in a file. A first line starting with #! picks the
// interpreter, the kernel reads it when the file is started. Any other script runs in bash.
// $cwd is the folder the script starts in, $env holds variables on top of the usual environment.
// Returns the running script for finish_script(). One that could not start carries its error instead.
function start_script($script, $cwd, $env, $timeout_minutes) {
    $temp_base_dir = get_temp_base_dir();

    // Script files of a run that died are removed after a day
    foreach (list_directory_entries($temp_base_dir) as $entry) {
        $is_script_file = preg_match('/^script_[0-9a-f]{16}(\.log)?$/D', $entry) === 1;

        if ($is_script_file && time() - (int)@filemtime("{$temp_base_dir}{$entry}") > script_stale_seconds)
            @unlink("{$temp_base_dir}{$entry}");
    }

    $script_id = bin2hex(random_bytes(8));
    $script_path = "{$temp_base_dir}script_{$script_id}";
    $output_path = "{$script_path}.log";
    $failed = ['process' => null, 'error' => 'The script could not be started.', 'timeout' => $timeout_minutes];

    // Mode "x" refuses a path that already exists, a link placed there is never written through
    $script_handle = @fopen($script_path, 'x');

    if (!$script_handle)
        return $failed;

    $is_written = fwrite($script_handle, "{$script}\n") !== false;
    fclose($script_handle);
    $output_handle = $is_written ? @fopen($output_path, 'x') : false;

    // Only root may read the script and what it prints, it may hold passwords
    if (!$output_handle || !@chmod($script_path, 0700) || !@chmod($output_path, 0600)) {
        if ($output_handle)
            fclose($output_handle);

        @unlink($script_path);
        @unlink($output_path);
        return $failed;
    }

    // setsid gives the script a process group of its own, so the time limit also ends everything it started.
    // -w keeps the exit code of the script in case setsid has to start it as a child.
    // Output and errors share one file, so their lines stay in order.
    $command = strpos($script, '#!') === 0 ? ['setsid', '-w', $script_path] : ['setsid', '-w', 'bash', $script_path];
    $descriptors = [0 => ['file', '/dev/null', 'r'], 1 => $output_handle, 2 => $output_handle];
    $path = getenv('PATH') ?: '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin';
    $environment = array_merge(getenv(), ['PATH' => $path, 'HOME' => '/root'], $env);
    $process = @proc_open($command, $descriptors, $pipes, is_dir($cwd) ? $cwd : null, $environment);

    // The script has its own copy of the output file
    fclose($output_handle);

    if (!is_resource($process)) {
        @unlink($script_path);
        @unlink($output_path);
        return $failed;
    }

    return [
        'process' => $process,
        'pid' => (int)proc_get_status($process)['pid'],
        'deadline' => $timeout_minutes > 0 ? time() + $timeout_minutes * 60 : 0,
        'timeout' => $timeout_minutes,
        'script_path' => $script_path,
        'output_path' => $output_path
    ];
}

// Finishes a script of start_script(). With $wait it waits until the script ends, without it a running script
// gives null. A script past its time limit is stopped in both cases.
// Returns success, exit_code (null when it never ran), timed_out, timeout and the output.
function finish_script($script, $wait) {
    if ($script['process'] === null) {
        return [
            'success' => false,
            'exit_code' => null,
            'timed_out' => false,
            'timeout' => $script['timeout'],
            'output' => $script['error']
        ];
    }

    $timed_out = false;
    $exit_code = -1;

    while (true) {
        $status = proc_get_status($script['process']);

        // The exit code is only reported by the first call after the script ended
        if (!$status['running']) {
            $exit_code = (int)$status['exitcode'];
            break;
        }

        if ($script['deadline'] > 0 && time() >= $script['deadline'] && !$timed_out) {
            // The whole group gets a moment to end cleanly, what still runs after five seconds is killed
            $timed_out = true;
            signal_process_group($script['pid'], 15);
            $kill_at = time() + 5;

            while (proc_get_status($script['process'])['running'] && time() < $kill_at)
                usleep(200000);

            signal_process_group($script['pid'], 9);
            continue;
        }

        if (!$wait)
            return null;

        usleep(250000);
    }

    proc_close($script['process']);

    // Only the end of a long output is kept
    $output_size = (int)@filesize($script['output_path']);
    $output_handle = @fopen($script['output_path'], 'rb');
    $output = '';

    if ($output_handle) {
        if ($output_size > max_script_output_bytes)
            fseek($output_handle, -max_script_output_bytes, SEEK_END);

        $output = (string)stream_get_contents($output_handle);
        fclose($output_handle);
    }

    if ($output_size > max_script_output_bytes)
        $output = "(only the last 64 KB of the output)\n{$output}";

    // Messages of setsid or the shell name the temporary file, the person only knows it as the script.
    // A missing interpreter in the first line shows up as "No such file or directory" with exit code 127.
    $output = str_replace($script['script_path'], 'the script', $output);

    @unlink($script['script_path']);
    @unlink($script['output_path']);

    return [
        'success' => !$timed_out && $exit_code === 0,
        'exit_code' => $exit_code,
        'timed_out' => $timed_out,
        'timeout' => $script['timeout'],
        'output' => $output
    ];
}

// Sends a signal to every process of a group, the group id of a script started through setsid is its process id
function signal_process_group($pid, $signal) {
    if ($pid <= 1)
        return;

    if (function_exists('posix_kill'))
        @posix_kill(-$pid, $signal);
    else
        exec("kill -{$signal} -- -{$pid} 2>/dev/null");
}

// The part of an update's output that belongs to one script: a heading with how it ended, then what it printed
function get_script_section_text($title, $finished) {
    $minute_word = $finished['timeout'] === 1 ? 'minute' : 'minutes';

    if ($finished['timed_out'])
        $heading = "{$title} was stopped after {$finished['timeout']} {$minute_word}:";
    elseif ($finished['exit_code'] === null)
        $heading = "{$title} could not be started:";
    elseif ($finished['success'])
        $heading = "{$title} (exit code 0):";
    else
        $heading = "{$title} failed (exit code {$finished['exit_code']}):";

    $output = trim($finished['output']);
    $output_text = $output !== '' ? $output : '(no output)';

    return "{$heading}\n{$output_text}";
}