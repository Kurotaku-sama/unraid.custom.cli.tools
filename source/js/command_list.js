// Item key of a command that was added in the page but not saved yet
const command_draft_key = 'new';

// Counts every started list load, only the newest one may render, so a slower older response can never overwrite a newer state
let command_list_request_id = 0;

// Loads and renders the list of custom commands
async function load_command_list() {
    const command_list_el = document.getElementById('command-list');
    if (!command_list_el) return;

    const request_id = ++command_list_request_id;
    show_list_loading(command_list_el, 'Loading commands...');

    try {
        const data = await post_action('web_command_list_actions', {
            action: 'get_command_list'
        });

        // A newer load was started in the meantime, its response is the one to render
        if (request_id !== command_list_request_id) return;

        if (!data.success || !Array.isArray(data.commands)) {
            replace_html(command_list_el, `<div class="no-tools">Error: ${escape_html(data.error || 'Could not load commands')}</div>`);
            return;
        }

        // Open items, unsaved input and a command that is being added are kept, the draft element itself is moved
        // back after the rebuild, so everything typed into it stays exactly as it is
        const expanded_keys = get_expanded_item_keys(command_list_el);
        const unsaved_edits = get_unsaved_item_edits(command_list_el);
        const draft_el = find_command_item(command_list_el, command_draft_key);

        // A list that only waits for its draft shows no placeholder
        if (data.commands.length > 0)
            replace_html(command_list_el, data.commands.map(build_command_item_html).join(''));
        else
            replace_html(command_list_el, draft_el ? '' : '<div class="no-tools">No custom commands yet, add one with "Add Command".</div>');

        restore_expanded_items(command_list_el, expanded_keys);
        restore_unsaved_item_edits(command_list_el, unsaved_edits);

        if (draft_el)
            command_list_el.insertAdjacentElement('afterbegin', draft_el);

        attach_command_editors(command_list_el);

        // Re-render replaces every item, active filters need to be re-applied to the new dom
        apply_combined_filters('commands');
    } catch (error) {
        if (request_id !== command_list_request_id) return;

        console.error(`[${plugin_name}] Error loading command list:`, error);
        replace_html(command_list_el, `<div class="no-tools">Error: ${escape_html(get_error_message(error))}</div>`);
    }
}

// Finds the rendered item of one command by its item key
function find_command_item(command_list_el, item_key) {
    const items = Array.from(command_list_el.querySelectorAll('.tool-item'));
    return items.find(item => item.dataset.itemKey === item_key) || null;
}

// Builds the markup of one command item, a command without id is a draft that was not saved yet
function build_command_item_html(command) {
    const is_draft = !command.id;
    const is_enabled = command.enabled !== false;
    const item_key = is_draft ? command_draft_key : command.id;

    // Status priority: draft, then disabled, then a wrapper that could not be created, then active
    let status_class = 'tool-enabled';
    if (is_draft)
        status_class = 'tool-unregistered';
    else if (!is_enabled)
        status_class = 'tool-disabled';
    else if (!command.is_active)
        status_class = 'tool-error';

    // Snapshot of the entry, sent back unchanged on save so the backend can detect other tabs' changes
    const original_entry_snapshot = encode_snapshot({
        enabled: is_enabled,
        name: command.name || '',
        command: command.command || '',
        notes: command.notes || '',
        tags: command.tags || []
    });

    const safe_name = escape_html(command.name || '');

    // The header shows the alias on the left and, unless the Settings hide it, the first line of the executed command
    // on the right
    const command_preview = (command.command || '').split('\n')[0].trim();
    let command_preview_html = '';

    if (!is_draft && cfg_cct['show_command_preview'] !== 'no')
        command_preview_html = `<span class="tool-meta command-preview-meta">${escape_html(command_preview)}</span>`;
    const safe_name_js = escape_js_string(command.name || '');
    const safe_id_js = escape_js_string(command.id || '');
    const safe_tags = escape_html((command.tags || []).join(';'));

    // A draft has no tags and no date yet, the Tags button only works for a stored command
    const tags_button_html = is_draft ? '' : `
                            <input type="button" value="Tags" onclick="open_assign_tags_modal('commands', this, '${safe_name_js}', { command_id: '${safe_id_js}' })">`;

    return `
            <div class="collapsible collapsible-fade tool-item ${is_draft ? 'expanded' : ''}" data-tags="${safe_tags}" data-item-key="${escape_html(item_key)}" data-command-id="${escape_html(command.id || '')}" data-search-display="${safe_name}" data-search-commands="${safe_name}">
                <div class="collapsible-header tool-header" onclick="toggle_command_item(this)" title="${safe_name}">
                    <i class="fa fa-chevron-right collapsible-arrow"></i>
                    <span class="tool-name ${status_class}">${is_draft ? 'New Command' : safe_name}</span>
                    ${command_preview_html}
                </div>
                <div class="collapsible-body tool-details">
                    <div class="collapsible-content tool-details-inner">
                        <input type="hidden" class="tool-original-entry" value="${original_entry_snapshot}">

                        ${is_draft ? '' : build_item_tags_html('commands', command.tags)}

                        <div class="setting-row">
                            <div class="setting-label">Alias Command: ${build_help_icon_html('The short name you type in the terminal, e.g. myserver. Letters, numbers, _ and - are allowed.', 'command_create')}</div>
                            <div class="setting-value"><input type="text" class="tool-input" data-key="name" value="${safe_name}" oninput="filter_command_name_input(this)"></div>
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

                        <div class="setting-row">
                            <div class="setting-label">Executed Command: ${build_help_icon_html('What runs when the alias is typed, e.g. ssh root@192.168.1.10. A single line gets the words typed after the alias added at the end, several lines work like a small script with $1, $2 and $@.', 'command_create')}</div>
                            <div class="setting-value"><textarea class="tool-input command-textarea" data-key="command" maxlength="${command_max_length}" spellcheck="false" placeholder="e.g. ssh root@192.168.1.10">${escape_html(command.command || '')}</textarea></div>
                        </div>

                        ${build_notes_row_html(command.notes || '')}

                        ${is_draft ? '' : build_date_added_html(command.timestamp_added)}

                        <div class="tool-buttons">
                            <div class="tool-button-pair">
                                <input type="button" value="Save" class="btn-save" onclick="save_command(this)">
                                ${tags_button_html}
                            </div>
                            <div class="tool-button-pair">
                                <input type="button" value="${is_draft ? 'Discard' : 'Delete'}" onclick="delete_command(this)">
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        `;
}

// Adds an empty, already opened command at the top of the list, only one draft exists at a time
function add_command_draft() {
    const command_list_el = document.getElementById('command-list');
    if (!command_list_el) return;

    let draft_el = find_command_item(command_list_el, command_draft_key);

    if (!draft_el) {
        // The placeholder text of an empty list makes room for the draft
        command_list_el.querySelector('.no-tools')?.remove();
        command_list_el.insertAdjacentHTML('afterbegin', build_command_item_html({ enabled: true }));
        draft_el = find_command_item(command_list_el, command_draft_key);
        attach_command_editors(command_list_el);
        layout_list_columns(command_list_el);
    }

    set_collapsible_open(draft_el, true);
    refresh_command_editors(draft_el);
    draft_el.querySelector('.tool-input[data-key="name"]').focus();
}

// Opens or closes one command, an editor drawn while its item was closed has no size yet and is measured again
function toggle_command_item(header_el) {
    if (toggle_collapsible(header_el))
        refresh_command_editors(header_el.closest('.tool-item'));
}

// Keeps only the characters a command name may contain: letters (umlauts included), numbers, _ and -
function filter_command_name_input(input_el) {
    // The u flag makes the \p{...} unicode classes work, L is letters, M combining marks, N numbers
    strip_input_characters(input_el, /[^\p{L}\p{M}\p{N}_\-]/gu);
}

// Saves one command, the server checks its name and syntax and rebuilds its wrapper within the same request
async function save_command(button) {
    const item_el = button.closest('.tool-item');
    const details_div = item_el.querySelector('.tool-details');
    const command_list_el = document.getElementById('command-list');

    button.disabled = true;

    // Every input carries its own settings key in data-key, collect them into one object
    const settings = {};
    details_div.querySelectorAll('.tool-input').forEach(input => {
        settings[input.dataset.key] = input.value;
    });

    settings.enabled = details_div.querySelector('.tool-enabled-select').value === 'true';

    // Cooldown is measured from the click itself, the list reload afterwards is part of it
    const save_started_at = Date.now();
    const save_cooldown_ms = 3000;

    try {
        const data = await post_action('web_command_list_actions', {
            action: 'save_command',
            command_id: item_el.dataset.commandId,
            settings: settings,
            original_entry: decode_snapshot(details_div.querySelector('.tool-original-entry').value)
        });

        if (data.conflict) {
            button.disabled = false;
            show_conflict_dialog(data.error);
            return;
        }

        if (!data.success) {
            button.disabled = false;
            swal2.fire({ title: "Error", text: data.error || "Failed to save the command.", icon: "error" });
            return;
        }

        if ((data.sync_errors || []).length > 0)
            swal2.fire({ title: "Saved With Issues", text: data.sync_errors.join("\n"), icon: "warning" });

        apply_saved_entry(details_div, data.saved);

        // A saved draft becomes the stored command, it stays open under its new id when the list is rebuilt
        item_el.dataset.itemKey = data.id;
        item_el.dataset.commandId = data.id;

        await load_command_list();
        keep_save_button_disabled(command_list_el, data.id, save_cooldown_ms - (Date.now() - save_started_at));
    } catch (error) {
        button.disabled = false;
        console.error(`[${plugin_name}] Error saving command:`, error);
        show_request_error(error);
    }
}

// Deletes a stored command together with its wrapper, a draft is simply discarded
async function delete_command(button) {
    const item_el = button.closest('.tool-item');
    const command_id = item_el.dataset.commandId;

    if (!command_id) {
        item_el.remove();

        // An empty list shows its placeholder again
        load_command_list();
        return;
    }

    const command_name = item_el.querySelector('.tool-input[data-key="name"]').defaultValue;

    const answer = await swal2.fire({
        title: "Delete?",
        text: `Remove the custom command "${command_name}"?`,
        icon: "warning",
        showCancelButton: true,
        confirmButtonText: "Yes"
    });

    if (!answer.isConfirmed)
        return;

    try {
        const data = await post_action('web_command_list_actions', {
            action: 'delete_command',
            command_id: command_id,
            original_entry: decode_snapshot(item_el.querySelector('.tool-original-entry').value)
        });

        if (data.success) {
            toast2.fire({ title: "Command deleted", icon: "success" });

            // The tag counts drop with the command
            load_command_list();
            load_tag_list('commands');
        } else if (data.conflict)
            show_conflict_dialog(data.error);
        else
            swal2.fire({ title: "Error", text: data.error || "Could not delete the command.", icon: "error" });
    } catch (error) {
        show_request_error(error);
    }
}