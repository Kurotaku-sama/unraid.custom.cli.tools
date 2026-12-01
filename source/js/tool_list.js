// The tool list: loading and rendering every tool, saving, updating and deleting one.
// The settings of tool bundles are built in bundle_settings.js.

// Longest display name of a tool, the same limit as max_display_name_length in php/helper_basics.php
const display_name_max_length = 100;

// Counts every started list load. Only the newest one may render, a slower older response never overwrites a newer state.
let tool_list_request_id = 0;

// Loads and renders the tool list of every configured folder
async function load_tool_list() {
    const tool_list_el = document.getElementById('tool-list');
    if (!tool_list_el)
        return;

    const request_id = ++tool_list_request_id;
    show_list_loading(tool_list_el, 'Loading tools...');

    try {
        const data = await post_action('web_tool_list_actions', { action: 'get_tool_list' });

        // A newer load was started in the meantime, its response is the one to render
        if (request_id !== tool_list_request_id)
            return;

        if (!data.success || !data.tools) {
            replace_html(tool_list_el, `<div class="no-tools">Error: ${escape_html(data.error || 'Could not load tools')}</div>`);
            return;
        }

        // Open items and unsaved input are read right before the list is rebuilt, so nothing the person did
        // while the request ran is lost when the list refreshes after an upload, a tag change or a save elsewhere
        const expanded_keys = get_expanded_item_keys(tool_list_el);
        const unsaved_edits = get_unsaved_item_edits(tool_list_el);

        if (data.tools.length === 0)
            replace_html(tool_list_el, '<div class="no-tools">No tools found in configured directories.</div>');
        else
            replace_html(tool_list_el, data.tools.map(build_tool_item_html).join(''));

        restore_expanded_items(tool_list_el, expanded_keys);
        restore_unsaved_item_edits(tool_list_el, unsaved_edits);

        // The editors of the update scripts start from the restored values
        attach_command_editors(tool_list_el);

        // The rebuild replaced every item, the active filters are applied again
        apply_combined_filters('tools');
    } catch (error) {
        if (request_id !== tool_list_request_id)
            return;

        console.error(`[${plugin_name}] Error loading tool list:`, error);
        replace_html(tool_list_el, `<div class="no-tools">Error: ${escape_html(get_error_message(error))}</div>`);
    }
}

// One tool as a collapsible item
function build_tool_item_html(tool) {
    const is_enabled = tool.enabled !== false;
    const is_bundle = tool.type === 'bundle';
    const tags = Array.isArray(tool.tags) ? tool.tags.join(';') : '';

    // The list shows the display name where one is set, the search finds the tool by both names
    const display_name = tool.display_name || '';
    const shown_name = display_name || tool.filename;
    const command_names = (tool.commands || []).map(command => command.name).join(' ');

    // Size and modified date go to the header, the details or both as chosen in the Settings.
    // A missing file says so in the header and has neither.
    const size_placement = get_meta_placement('show_file_size');
    const date_placement = get_meta_placement('show_modified_date');
    // A folder that is not registered yet has no size counted
    const is_unregistered = tool.has_entry === false;
    const shows_size = !(is_unregistered && is_bundle);
    const header_parts = [
        size_placement.header && shows_size ? escape_html(tool.size) : '',
        date_placement.header ? escape_html(tool.date) : ''
    ].filter(Boolean);
    let missing_text = is_bundle ? 'Folder not found' : 'File not found';

    // A tool on an unmounted disk is not gone, it only cannot be reached right now
    if (!cfg_cct['reachable_directories'].includes(tool.path))
        missing_text = 'Tool folder not reachable';
    const meta_text = tool.file_exists !== false ? header_parts.join(' | ') : missing_text;

    // Every value comes from the person and is escaped. The file name also needs the JS string variant inside onclick.
    const safe_filename = escape_html(tool.filename);
    const safe_filename_js = escape_js_string(tool.filename);
    const safe_path_js = escape_js_string(tool.path);
    const safe_path = escape_html(tool.path);

    // The same file name can exist in several folders, so the key of an item is its full path
    const safe_item_key = escape_html(`${tool.path}|${tool.filename}`);

    // The last update check found a newer version
    let update_icon_html = '';
    if (tool.update_available)
        update_icon_html = `<i class="fa fa-arrow-circle-up update-available-icon" title="Update available: ${escape_html(tool.update_available)}"></i>`;

    // Python and shell scripts only run through their wrapper, they never get an update command or button
    const is_script_type = !is_bundle && /\.(py|pyw|sh)$/i.test(tool.filename);

    // The server tells whether the chosen update source is set up completely
    let update_button_html = '';
    if (!is_script_type)
        update_button_html = `<input type="button" value="Update" onclick="execute_tool_update(this, '${safe_filename_js}')" class="btn-update" style="${tool.can_update ? '' : 'display: none;'}">`;

    // A file or folder copied in by hand only offers Register and Delete, settings and tags follow the registration
    let details_html = `
                        <input type="hidden" class="tool-origin-dir" value="${safe_path}">
                        <div class="unregistered-hint">${is_bundle ? 'This folder was copied into the tool folder by hand. Register it to use it as a tool bundle.' : 'This file was copied into the tool folder by hand. Register it to use it as a tool.'}</div>

                        ${build_tool_info_html(tool, size_placement, date_placement)}

                        <div class="tool-buttons">
                            <div class="tool-button-pair">
                                <input type="button" value="Register" onclick="register_tool(this, '${safe_filename_js}')">
                            </div>
                            <div class="tool-button-pair">
                                <input type="button" value="Delete" onclick="delete_tool(this, '${safe_filename_js}')">
                            </div>
                        </div>`;

    if (!is_unregistered)
        details_html = `
                        <input type="hidden" class="tool-origin-dir" value="${safe_path}">
                        <input type="hidden" class="tool-original-entry" value="${encode_original_entry(tool)}">

                        ${build_item_tags_html('tools', tool.tags)}

                        <div class="setting-row">
                            <div class="setting-label">Display Name: ${build_help_icon_html('A nicer name for the list, e.g. OCRmyPDF instead of ocrmypdf-17.12.1-1-anylinux-x86_64.AppImage. The file itself keeps its name, leave it empty to show the file name.', 'tool_list')}</div>
                            <div class="setting-value"><input type="text" class="tool-input" data-key="display_name" value="${escape_html(display_name)}" maxlength="${display_name_max_length}" placeholder="${safe_filename}"></div>
                        </div>

                        <div class="setting-row">
                            <div class="setting-label">Enabled:</div>
                            <div class="setting-value">
                                <select class="tool-enabled-select">
                                    <option value="true" ${is_enabled ? 'selected' : ''}>Yes</option>
                                    <option value="false" ${!is_enabled ? 'selected' : ''}>No</option>
                                </select>
                            </div>
                        </div>

                        ${is_bundle ? build_bundle_settings_html(tool) : build_file_settings_html(tool, is_script_type)}

                        ${build_tool_info_html(tool, size_placement, date_placement)}

                        <div class="tool-buttons">
                            <div class="tool-button-pair">
                                <input type="button" value="Save" class="btn-save" onclick="save_tool_settings(this, '${safe_filename_js}')">
                                <input type="button" value="Tags" onclick="open_assign_tags_modal('tools', this, '${safe_filename_js}', { filename: '${safe_filename_js}', target_path: '${safe_path_js}' })">
                            </div>
                            <div class="tool-button-pair">
                                ${update_button_html}
                                <input type="button" value="Delete" onclick="delete_tool(this, '${safe_filename_js}')">
                            </div>
                        </div>`;

    return `
            <div class="collapsible collapsible-fade tool-item" data-tags="${escape_html(tags)}" data-item-key="${safe_item_key}" data-filename="${safe_filename}" data-path="${safe_path}" data-type="${is_bundle ? 'bundle' : 'file'}" data-search-display="${escape_html(shown_name)}" data-search-commands="${escape_html(command_names)}" data-search-file="${safe_filename}">
                <div class="collapsible-header tool-header" onclick="toggle_tool_item(this)" title="${escape_html(`${tool.path}/${tool.filename}`)}">
                    <i class="fa fa-chevron-right collapsible-arrow"></i>
                    ${is_bundle ? '<i class="fa fa-archive bundle-icon" title="Tool bundle"></i>' : ''}
                    <span class="tool-name ${get_tool_status_class(tool)}">${escape_html(shown_name)}</span>
                    ${update_icon_html}
                    <span class="tool-meta">${meta_text}</span>
                </div>
                <div class="collapsible-body tool-details">
                    <div class="collapsible-content tool-details-inner">
                        ${details_html}
                    </div>
                </div>
            </div>
        `;
}

// The color of a tool's name. Order: file missing, unregistered, a command that does not work, then enabled
// without a command, enabled and disabled. Every error is red, the details list the reason of each failing command.
function get_tool_status_class(tool) {
    const link_problems = Array.isArray(tool.link_problems) ? tool.link_problems : [];

    if (tool.file_exists === false || (tool.has_entry !== false && link_problems.length > 0))
        return 'tool-error';

    if (tool.has_entry === false)
        return 'tool-unregistered';

    if (tool.enabled === false)
        return 'tool-disabled';

    // A command of a tool bundle also needs its program, a tool runs itself under every name
    const is_bundle = tool.type === 'bundle';
    const has_command = (tool.commands || []).some(command => command.name && (!is_bundle || command.path));

    return has_command ? 'tool-enabled' : 'tool-no-call-param';
}

// The settings rows of a tool: its command names, the notes, the update section (not for scripts) and the
// advanced settings
function build_file_settings_html(tool, is_script_type) {
    const update_section_html = is_script_type ? '' : build_update_section_html(tool);

    return `
                        <div class="setting-row">
                            <div class="setting-label">Commands: ${build_help_icon_html('The command names you type in the terminal to run this file, one per row. An AppImage with several programs gets a row for each, e.g. mkvmerge and mkvinfo.', 'call_parameters')}</div>
                            <div class="setting-value">${build_tool_commands_html(Array.isArray(tool.commands) ? tool.commands : [], null)}</div>
                        </div>

                        ${build_notes_row_html(tool.notes || '')}
                        ${update_section_html}
                        ${build_advanced_section_html(tool)}`;
}

// The lines below the settings: real file name, size and date, archive file, a newer version and failing commands
function build_tool_info_html(tool, size_placement, date_placement) {
    const is_bundle = tool.type === 'bundle';
    const link_problems = Array.isArray(tool.link_problems) ? tool.link_problems : [];
    let html = '';

    if (tool.display_name)
        html = `${html}<div class="tool-meta real-name-meta">${is_bundle ? 'Folder' : 'File'}: ${escape_html(tool.filename)}</div>`;

    // A folder that is not registered yet has no size counted
    const shows_size = !(tool.has_entry === false && is_bundle);

    if (tool.file_exists !== false && size_placement.details && shows_size)
        html = `${html}<div class="tool-meta file-info-meta">Size: ${escape_html(tool.size)}</div>`;

    if (tool.file_exists !== false && date_placement.details)
        html = `${html}<div class="tool-meta file-info-meta">Modified: ${escape_html(tool.date)}</div>`;

    html = `${html}${build_date_added_html(tool.timestamp_added)}`;

    if (is_bundle && tool.archive_file)
        html = `${html}<div class="tool-meta archive-file-meta">Extracted from: ${escape_html(tool.archive_file)}</div>`;

    if (tool.update_available)
        html = `${html}<div class="tool-meta update-available-meta"><i class="fa fa-arrow-circle-up"></i> Update available: ${escape_html(tool.update_available)}</div>`;

    // Every command that does not work is listed with its reason
    if (link_problems.length > 0) {
        const problem_lines = link_problems.map(problem => `<div><i class="fa fa-exclamation-triangle"></i> ${escape_html(problem)}</div>`).join('');
        html = `${html}<div class="tool-meta link-problem-meta tool-error">${problem_lines}</div>`;
    }

    return html;
}

// The stored state of a tool, sent back unchanged on save so the server can detect changes of other tabs.
// Must hold the same fields as get_entry_snapshot() in php/web_tool_list_actions.php.
function encode_original_entry(tool) {
    return encode_snapshot({
        has_entry: tool.has_entry !== false,
        type: tool.type || 'file',
        display_name: tool.display_name || '',
        enabled: tool.enabled !== false,
        update_param: tool.update_param || '',
        notes: tool.notes || '',
        tags: tool.tags || [],
        commands: tool.commands || [],
        library_folder: tool.library_folder || '',
        environment: tool.environment || '',
        update_provider: tool.update_provider || '',
        update_source: tool.update_source || '',
        update_asset: tool.update_asset || '',
        update_prerelease: tool.update_prerelease === true,
        update_automatic: tool.update_automatic !== false,
        update_skip_running: tool.update_skip_running ?? tool.type === 'bundle',
        pre_update_script: tool.pre_update_script || '',
        pre_update_failure: tool.pre_update_failure || 'cancel',
        post_update_script: tool.post_update_script || '',
        post_update_condition: tool.post_update_condition || 'always',
        update_script_timeout: tool.update_script_timeout ?? 5
    });
}

// Opens or closes one tool, the editors of its update scripts are measured again once it is open
function toggle_tool_item(header_el) {
    if (toggle_collapsible(header_el))
        refresh_command_editors(header_el.closest('.tool-item'));
}

// Saves the settings of one tool, the server rebuilds its commands in /usr/bin in the same request
async function save_tool_settings(button, filename) {
    const details_div = button.closest('.tool-details');
    if (!details_div)
        return;

    button.disabled = true;

    const current_dir = details_div.querySelector('.tool-origin-dir').value;

    // The command rows are written into their hidden field right before it is read
    const tool_commands = details_div.querySelector('.tool-commands');
    if (tool_commands)
        sync_tool_commands(tool_commands);

    // Every input carries its settings key in data-key. Scripts have no update_param input, so it never ends up here.
    const settings = {};

    for (const input of details_div.querySelectorAll('.tool-input'))
        if (input.dataset.key)
            settings[input.dataset.key] = input.value;

    const enabled_select = details_div.querySelector('.tool-enabled-select');
    if (enabled_select)
        settings.enabled = enabled_select.value === 'true';

    // The snapshot taken on render lets the server detect changes made by another tab
    const original_entry_input = details_div.querySelector('.tool-original-entry');
    const original_entry = decode_snapshot(original_entry_input ? original_entry_input.value : '');

    // The cooldown counts from the click, so it never stacks on top of the request and render time
    const save_started_at = Date.now();
    const save_cooldown_ms = 3000;

    try {
        const data = await post_action('web_tool_list_actions', {
            action: 'save_tool_data',
            file_name: filename,
            settings: settings,
            target_path: current_dir,
            original_entry: original_entry
        });

        if (data.conflict) {
            button.disabled = false;
            show_conflict_dialog(data.error);
            return;
        }

        if (!data.success) {
            button.disabled = false;
            swal2.fire({ title: "Error", text: data.error || "Failed to save settings.", icon: "error" });
            return;
        }

        // Names that could not be used were left out. Every issue goes into one dialog, a second one would replace it.
        const rejected_names = data.rejected_names || [];
        const issues = [
            rejected_names.length > 0 ? `These commands were not saved:\n${rejected_names.join("\n")}` : '',
            (data.problems || []).join("\n"),
            (data.sync_errors || []).join("\n"),
            (data.warnings || []).join("\n")
        ].filter(Boolean);

        if (issues.length > 0)
            swal2.fire({ title: "Saved With Issues", text: issues.join("\n\n"), icon: "warning" });

        apply_saved_entry(details_div, data.saved);

        // The rebuilt item shows the saved state right away (status color, notes, commands, update button)
        await load_tool_list();
        keep_save_button_disabled(document.getElementById('tool-list'), `${current_dir}|${filename}`, save_cooldown_ms - (Date.now() - save_started_at));
    } catch (error) {
        button.disabled = false;
        console.error(`[${plugin_name}] Error saving tool settings:`, error);
        show_request_error(error);
    }
}

// Shows a warning when a command could not be created, the server rebuilds them inside the save or upload request
function show_sync_warnings(sync_errors) {
    if (sync_errors && sync_errors.length > 0)
        swal2.fire({ title: "Command Warning", text: sync_errors.join("\n"), icon: "warning" });
}

// Runs the update of one tool and shows its output.
// While it runs, the dialog shows the step the update is at, e.g. the download progress.
async function execute_tool_update(button, filename) {
    const current_dir = button.closest('.tool-details').querySelector('.tool-origin-dir').value;

    swal2.fire({
        title: "Updating...",
        html: `
            <div class="update-progress-tool"></div>
            <div class="update-progress-step"></div>`,
        allowOutsideClick: false,
        showConfirmButton: false,
        didOpen: () => {
            swal2.getHtmlContainer().querySelector('.update-progress-tool').textContent = `Executing update for ${filename}`;
        }
    });

    // Every step of this tool's update is pushed the moment it changes, e.g. the download progress
    const tool_path = `${current_dir}/${filename}`;
    const step_subscriber = subscribe_update_steps((path, step) => {
        const step_el = swal2.getHtmlContainer()?.querySelector('.update-progress-step');

        if (path === tool_path && step_el)
            step_el.textContent = step;
    });

    try {
        const data = await post_action('web_tool_list_actions', {
            action: 'update_single',
            filename: filename,
            target_path: current_dir
        });

        step_subscriber.stop();
        let title = data.success ? "Update Successful" : "Update Failed";
        let icon = data.success ? "success" : "error";
        let panel_class = `update-${icon}`;

        // A tool whose program runs right now was left alone on purpose, that is no failure
        if (data.skipped) {
            title = "Update Skipped";
            icon = "warning";
            panel_class = "tool-disabled";
        }

        // Failures before anything ran (missing file, disabled) have no command to show
        const command_html = data.command ? `<label>Command: ${escape_html(data.command)}</label>` : '';

        swal2.fire({
            title: title,
            html: `<div class="update-command-panel ${panel_class}">${command_html}<pre>${escape_html(data.output || "No output received.")}</pre></div>`,
            icon: icon,
            confirmButtonText: "Close"
        });

        // An update changes the file itself (size, date, sometimes its name)
        load_tool_list();
    } catch (error) {
        step_subscriber.stop();
        show_request_error(error);
    }
}

// Deletes a tool, the server also removes its wrappers
async function delete_tool(button, filename) {
    const details_div = button.closest('.tool-details');
    const current_dir = details_div.querySelector('.tool-origin-dir').value;
    const is_bundle = details_div.closest('.tool-item').dataset.type === 'bundle';
    let delete_hint = 'This will delete the physical file from disk!';
    if (is_bundle)
        delete_hint = 'This will delete the whole folder and everything inside it from disk!';

    const answer = await swal2.fire({
        title: "Delete?",
        text: `Remove ${filename}?\n${delete_hint}`,
        icon: "warning",
        showCancelButton: true,
        confirmButtonText: "Yes"
    });

    if (!answer.isConfirmed)
        return;

    try {
        const data = await post_action('web_tool_list_actions', {
            action: 'delete_tool',
            target_path: current_dir,
            file_name: filename
        });

        if (data.success) {
            toast2.fire({ title: "Tool deleted", icon: "success" });

            // The tag counts drop with the tool
            load_tool_list();
            load_tag_list('tools');
        } else if (data.conflict)
            show_conflict_dialog(data.error);
        else
            swal2.fire({ title: "Error", text: data.error || "Could not delete file.", icon: "error" });
    } catch (error) {
        show_request_error(error);
    }
}