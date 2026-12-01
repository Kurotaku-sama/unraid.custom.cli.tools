// The Settings page: the search field choice, Update All, the update check and applying the update schedules

// Every text area of the Settings form becomes an editor once the page is loaded
document.addEventListener('DOMContentLoaded', attach_settings_codemirror_editors);

// Writes the ticked search fields into the hidden field of the settings form, the last ticked one can not be unticked
// since the search needs at least one field
function update_search_fields(checkbox) {
    const checked = Array.from(document.querySelectorAll('.search-field-checkbox:checked'), box => box.value);

    if (checked.length === 0) {
        checkbox.checked = true;
        return;
    }

    document.getElementById('search-fields-value').value = checked.join(',');

    // The checkboxes carry no name, so Unraid's form may not notice the change on its own, Apply is unlocked here
    const apply_button = document.getElementById('btnApply');
    if (apply_button)
        apply_button.disabled = false;
}

// Update All and Check for Updates run on the server in a process of their own, so they go on when the tab is
// closed. Unraid's Nchan pushes every change of a run to the page the moment it happens, the page shows it in a
// progress dialog. Other tabs show a hint on the Settings page that a run is going on.
// At the end every open plugin tab shows the result, the tab that started the run also after a reload
// (its id is kept for this tab). Without any open tab an Unraid notification sums the run up.

// Key of the run id this tab started, kept in the session storage of the tab
const batch_storage_key = `${plugin}_batch_id`;

let is_batch_dialog_open = false;

// The run whose result this tab already showed, a result is shown once per tab
let shown_batch_id = '';

// The tool the open progress dialog shows, only its update steps are shown
let batch_current_path = '';

// The id of the run this tab started, empty when it started none. The storage can be blocked by the browser.
function get_own_batch_id() {
    try {
        return sessionStorage.getItem(batch_storage_key) || '';
    } catch (error) {
        return '';
    }
}

function set_own_batch_id(run_id) {
    try {
        if (run_id)
            sessionStorage.setItem(batch_storage_key, run_id);
        else
            sessionStorage.removeItem(batch_storage_key);
    } catch (error) {
        // Without the storage the result is shown as long as the tab is not reloaded
    }
}

// Updates every enabled tool set to Automatic Updates: Yes, the manual counterpart of the scheduled installs.
// It asks first.
async function execute_all_updates() {
    const answer = await swal2.fire({
        title: "Update All?",
        text: "Every enabled tool set to Automatic Updates: Yes is updated now, one after the other. This can take a while.",
        icon: "question",
        showCancelButton: true,
        confirmButtonText: "Update All",
        cancelButtonText: "Cancel"
    });

    if (answer.isConfirmed)
        start_batch('update');
}

// Looks for newer versions of every enabled tool without installing anything
function execute_update_check() {
    start_batch('check');
}

// Starts a run on the server and opens its progress dialog. A run that is already going is shown instead.
// only_tools limits an update to these tools (path and filename), the result of a check passes the tools it found.
async function start_batch(mode, only_tools = []) {
    try {
        const data = await post_action('web_settings_page_actions', {
            action: 'start_batch',
            mode: mode,
            only: JSON.stringify(only_tools)
        });

        if (data.nothing) {
            const nothing_text = mode === 'update'
                ? "No enabled tool set to Automatic Updates: Yes has an update source."
                : "No enabled tool has an update source.";
            swal2.fire({ title: "Nothing to Do", text: nothing_text, icon: "info" });
            return;
        }

        if (data.running) {
            await swal2.fire({ title: "Already Running", text: "Another run is going on, its progress is shown now.", icon: "info" });
            open_batch_dialog(data.status);
            return;
        }

        // A very short run can end before this answer arrives, its result is shown already
        if (shown_batch_id === data.status.id)
            return;

        set_own_batch_id(data.status.id);
        open_batch_dialog(data.status);
    } catch (error) {
        show_request_error(error);
    }
}

// Opens the progress dialog: the tool being handled, its update step, the overall percentage and a bar with the
// tools done. Run in Background only closes the dialog, Cancel stops the run after the tool that runs right now.
function open_batch_dialog(status) {
    let step_subscriber = null;

    swal2.fire({
        title: status.mode === 'update' ? "Updating Tools" : "Checking for Updates",
        html: `
            <div class="batch-progress">
                <div class="batch-progress-item">Starting...</div>
                <div class="batch-progress-step"></div>
                <div class="batch-progress-overall">Overall Progress: 0%</div>
                <progress class="batch-progress-bar" value="0" max="${status.total}"></progress>
                <div class="batch-progress-value">0 / ${status.total}</div>
            </div>`,
        allowOutsideClick: false,
        confirmButtonText: "Run in Background",
        showDenyButton: true,
        denyButtonText: "Cancel",
        // The dialog stays open, the tool that runs right now finishes first
        preDeny: async () => {
            const deny_button = swal2.getDenyButton();
            deny_button.disabled = true;
            deny_button.textContent = "Stopping after this tool...";

            try {
                await post_action('web_settings_page_actions', { action: 'cancel_batch' });
            } catch (error) {
                deny_button.disabled = false;
                deny_button.textContent = "Cancel";
            }

            return false;
        },
        didOpen: () => {
            is_batch_dialog_open = true;
            render_batch_progress(status);

            // A step of another tool may still arrive from the tool before, it is not shown
            step_subscriber = subscribe_update_steps((path, step) => {
                const step_el = swal2.getHtmlContainer()?.querySelector('.batch-progress-step');

                if (path === batch_current_path && step_el)
                    step_el.textContent = step;
            });
        },
        // didDestroy also runs when another dialog replaces this one (the result), willClose does not
        didDestroy: () => {
            is_batch_dialog_open = false;
            step_subscriber?.stop();
        }
    });
}

// Shows the state of a run in the open progress dialog
function render_batch_progress(status) {
    if (!is_batch_dialog_open)
        return;

    const container = swal2.getHtmlContainer();
    const progress_bar = container.querySelector('.batch-progress-bar');
    const verb = status.mode === 'update' ? 'Updating' : 'Checking';
    const percent = status.total > 0 ? Math.round(status.done / status.total * 100) : 0;
    batch_current_path = status.current_path || '';

    let item_text = status.current ? `${verb} ${status.current}` : 'Starting...';

    // Every tool is done, the run waits for post update scripts that still run in the background
    if (status.is_waiting_scripts)
        item_text = 'Waiting for post update scripts...';

    container.querySelector('.batch-progress-item').textContent = item_text;
    container.querySelector('.batch-progress-step').textContent = status.step || '';
    container.querySelector('.batch-progress-overall').textContent = `Overall Progress: ${percent}%`;
    container.querySelector('.batch-progress-value').textContent = `${status.done} / ${status.total}`;
    progress_bar.max = status.total;
    progress_bar.value = status.done;

    // A cancel started in another tab shows here as well
    if (status.is_cancelling) {
        const deny_button = swal2.getDenyButton();
        deny_button.disabled = true;
        deny_button.textContent = "Stopping after this tool...";
    }
}

// Opens the progress dialog of the run that is going on, the button of the hint on the Settings page
async function show_batch_progress() {
    try {
        const data = await post_action('web_settings_page_actions', { action: 'batch_status', watch_id: get_own_batch_id() });

        if (data.status.state === 'running')
            open_batch_dialog(data.status);
    } catch (error) {
        show_request_error(error);
    }
}

// Shows the state of the last run when the Settings page opens and subscribes to every later change of it
async function watch_batch_status() {
    let is_state_known = false;

    try {
        const data = await post_action('web_settings_page_actions', { action: 'batch_status' });

        // Nchan sends its last message again to every new subscriber.
        // A run that ended before the page opened counts as shown, its replayed end must not show the result again
        if (data.status.state !== 'running' && data.status.id !== get_own_batch_id())
            shown_batch_id = data.status.id || '';

        show_batch_status(data.status);
        is_state_known = true;
    } catch (error) {
        // The pushed changes still arrive, the next one shows the state
    }

    // Without the state of the page start the first message may be the replayed end of an old run, it is not live
    let is_first_message = true;
    const batch_subscriber = new NchanSubscriber(`/sub/${plugin}_batch`, { subscriber: 'websocket' });

    batch_subscriber.on('message', message => {
        const is_live = is_state_known || !is_first_message;
        is_first_message = false;
        show_batch_status(JSON.parse(message), is_live);
    });

    batch_subscriber.start();
}

// Shows the state of the last run: the hint on the Settings page, the progress dialog, and the result at the end.
// A pushed end ($is_live) shows the result in every open tab. The state read when the page opens only shows it in
// the tab that started the run, an old result does not come back on every visit
function show_batch_status(status, is_live = false) {
    const own_batch_id = get_own_batch_id();
    const is_running = status.state === 'running';
    const hint_el = document.getElementById('batch-running-hint');

    if (hint_el) {
        const run_title = status.mode === 'update' ? 'Update All' : 'Check for Updates';
        hint_el.querySelector('.batch-running-text').textContent = `${run_title} is running (${status.done} / ${status.total}).`;
        hint_el.hidden = !is_running;
    }

    if (is_running) {
        render_batch_progress(status);
        return;
    }

    // Another open dialog (e.g. a tag form) is not replaced by the result, it waits until that one is closed.
    // A progress dialog opened through Show Progress closes with the end of the run
    const is_other_dialog_open = swal2.isVisible() && !is_batch_dialog_open;

    if (is_batch_dialog_open)
        swal2.close();

    const is_own_run = own_batch_id !== '' && status.id === own_batch_id;

    // No run yet (state none) has no result
    if (!status.id || (!is_own_run && !is_live) || status.id === shown_batch_id)
        return;

    shown_batch_id = status.id;

    if (is_own_run)
        set_own_batch_id('');

    if (is_other_dialog_open)
        show_batch_results_when_free(status);
    else
        show_batch_results(status);

    // Updates change the files themselves (size, date, often their names), a check marks the tools with a newer version
    load_tool_list();
}

// Shows the result once no other dialog is open anymore, checked every second
function show_batch_results_when_free(status) {
    if (swal2.isVisible()) {
        setTimeout(() => show_batch_results_when_free(status), 1000);
        return;
    }

    show_batch_results(status);
}

// Shows the result of a finished run, only tools where something happened.
// Update All lists the updated and the failed tools with their output, a tool already up to date is left out.
// A check lists the tools with a newer version and the ones whose check failed, e.g. because the API was down.
async function show_batch_results(status) {
    const is_update = status.mode === 'update';
    let panels_html = '';

    // Tools whose pre update script already ran when the run was stopped, their update never started
    const pre_only_names = [];

    for (const result of status.results) {
        let status_class = '';
        let text = '';

        if (is_update) {
            // The server answers a tool that needed no update with this text
            if (result.success && String(result.output).startsWith('Already up to date'))
                continue;

            status_class = result.success ? 'update-success' : 'update-error';
            text = escape_html(result.output);

            // A tool whose program was running was left alone on purpose, that is no failure
            if (result.skipped)
                status_class = 'tool-disabled';

            if (result.pre_script_only)
                pre_only_names.push(result.name);
        } else if (result.state === 'available') {
            status_class = 'update-success';
            text = `Update available: ${escape_html(result.latest)}`;
        } else if (result.state === 'error') {
            status_class = 'update-error';
            text = `Check failed<br><small>${escape_html(result.message)}</small>`;
        } else {
            continue;
        }

        panels_html = `${panels_html}
            <div class="update-command-panel ${status_class}">
                <label>${escape_html(result.name)} (${escape_html(result.path)})</label>
                <pre>${text}</pre>
            </div>`;
    }

    const empty_text = is_update ? 'Every tool was already up to date.' : 'No updates found.';
    const html = panels_html !== '' ? `<div class="batch-results">${panels_html}</div>` : `<p class="batch-results-empty">${empty_text}</p>`;

    const is_cancelled = status.state === 'cancelled';
    let stopped_html = is_cancelled ? `<p>Stopped after ${status.done} of ${status.total} tools.</p>` : '';

    // A stop during a pre update script leaves a tool that may need attention, e.g. a service that was stopped
    for (const name of pre_only_names)
        stopped_html = `${stopped_html}<p class="tool-disabled"><i class="fa fa-exclamation-triangle"></i> The pre update script of ${escape_html(name)} already ran, but ${escape_html(name)} was not updated.</p>`;
    let title = is_update ? "All Updates Finished" : "Update Check";

    if (is_cancelled)
        title = is_update ? "Updates Stopped" : "Update Check Stopped";

    // A check offers to update the tools it found right away, only those set to Automatic Updates: Yes like Update All.
    // Tools with an update parameter are never found, they cannot be checked.
    const found_tools = [];

    if (!is_update)
        for (const result of status.results)
            if (result.state === 'available' && result.update_automatic)
                found_tools.push({ path: result.path, filename: result.filename });

    if (found_tools.length === 0) {
        swal2.fire({ title: title, html: `${stopped_html}${html}`, confirmButtonText: "Close" });
        return;
    }

    // The note stands right above the buttons, so nobody takes the button for a full update
    const tool_word = found_tools.length === 1 ? 'Tool' : 'Tools';
    const note_html = `
        <p class="batch-update-found-note">
            <i class="fa fa-info-circle"></i>
            This only updates the tools found above. Tools with an Update Parameter cannot be checked and are never part of it, Update All includes them.
        </p>`;
    const answer = await swal2.fire({
        title: title,
        html: `${stopped_html}${html}${note_html}`,
        showCancelButton: true,
        confirmButtonText: `Update ${found_tools.length} ${tool_word}`,
        cancelButtonText: "Close"
    });

    if (answer.isConfirmed)
        start_batch('update', found_tools);
}

// Shows the cron field of the schedule only while its dropdown is set to Custom
function toggle_schedule_custom() {
    const is_custom = document.getElementById('schedule-frequency').value === 'custom';
    const custom_input = document.getElementById('schedule-custom');

    custom_input.style.display = is_custom ? '' : 'none';

    if (is_custom)
        custom_input.focus();
}

// Sends the settings form: the update schedule is applied through the plugin first, it has to be checked and
// written into Unraid's cron table, then the form goes to Unraid's own handler, which stores every value in the cfg
// file. A schedule that cannot be applied stops the form, nothing is saved then
async function submit_settings_form(event, form) {
    event.preventDefault();

    const button = document.getElementById('btnApply');

    // Space around the cron time is removed and runs of spaces become one, like the server does
    const frequency = document.getElementById('schedule-frequency').value;
    const custom = document.getElementById('schedule-custom').value.trim().replace(/\s+/g, ' ');
    const mode = document.getElementById('update_mode').value;

    // A custom schedule with an invalid cron time is refused before anything is sent.
    // The server checks it again, this only saves the round trip.
    const cron_error = frequency === 'custom' ? validate_cron_expression(custom) : null;

    if (cron_error !== null) {
        swal2.fire({ title: "Invalid Schedule", text: cron_error, icon: "error" });
        return false;
    }

    button.disabled = true;

    try {
        const data = await post_action('web_settings_page_actions', {
            action: 'apply_schedule',
            frequency: frequency,
            custom: custom,
            mode: mode
        });

        if (!data.success) {
            button.disabled = false;
            swal2.fire({ title: "Error", text: data.error || "Could not apply the update schedule.", icon: "error" });
            return false;
        }
    } catch (error) {
        button.disabled = false;
        show_request_error(error);
        return false;
    }

    // The native submit skips this handler, so the form is sent exactly once
    form.submit();
    return false;
}