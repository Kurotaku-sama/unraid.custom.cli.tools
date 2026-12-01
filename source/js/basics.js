// Basics of the tool list and the custom command list: conflict snapshots, unsaved edits, notes, command editors,
// help placement and the column layout. The helpers of every plugin are in js/defaults/helpers.js

// Reads a file or blob and resolves with its content as plain base64, without the data uri header
function read_blob_as_base64(blob) {
    return new Promise((resolve, reject) => {
        const reader = new FileReader();

        // readAsDataURL prefixes a data uri header, only the part after the comma is the actual base64
        reader.onload = () => resolve(reader.result.slice(reader.result.indexOf(',') + 1));
        reader.onerror = () => reject(reader.error);
        reader.readAsDataURL(blob);
    });
}

// Unraid's Nchan pushes the step of every running update the moment it changes, e.g. its download progress.
// Subscribes to these steps, on_step gets the full path of the tool and its step. stop() on the result ends it.
function subscribe_update_steps(on_step) {
    const subscriber = new NchanSubscriber(`/sub/${plugin}_update_step`, { subscriber: 'websocket' });

    subscriber.on('message', message => {
        const data = JSON.parse(message);
        on_step(data.path, data.step);
    });

    subscriber.start();
    return subscriber;
}

// ========================
// Shared list helpers, used by the tool list and the command list
// ========================

// Longest note the backend accepts, keep in sync with max_notes_length in php/helper_basics.php
const notes_max_length = 2000;

// Longest custom command or update script the backend accepts.
// Keep in sync with max_command_length in php/helper_links.php.
const command_max_length = 20000;

// Encodes the state of an entry as a safe html attribute value, sent back unchanged on save
// so the backend can detect if another tab already changed or removed this exact entry
function encode_snapshot(snapshot) {
    return btoa(encodeURIComponent(JSON.stringify(snapshot)));
}

// Reverses encode_snapshot, returns the original JSON string ready to send in a POST body
function decode_snapshot(encoded) {
    if (!encoded)
        return '{}';

    return decodeURIComponent(atob(encoded));
}

// Builds a set of the keys of every currently open item of a list
function get_expanded_item_keys(list_el) {
    return new Set(Array.from(list_el.querySelectorAll('.tool-item.expanded'), item => item.dataset.itemKey));
}

// Opens again whichever items were open before the list got rebuilt
function restore_expanded_items(list_el, expanded_keys) {
    if (expanded_keys.size === 0) return;

    list_el.querySelectorAll('.tool-item').forEach(item => {
        if (expanded_keys.has(item.dataset.itemKey))
            item.classList.add('expanded');
    });
}

// Collects every value of a list that was changed but not saved yet, keyed by item, so a list reload does not throw it away
function get_unsaved_item_edits(list_el) {
    const edits = new Map();

    list_el.querySelectorAll('.tool-item').forEach(item => {
        const item_edits = {};

        // The rendered value is the one the input was built with, anything different was changed by the person.
        // A select keeps it in the option carrying the selected attribute.
        item.querySelectorAll('.tool-input').forEach(input => {
            let rendered_value = input.defaultValue;

            if (input.tagName === 'SELECT') {
                const rendered_option = Array.from(input.options).find(option => option.defaultSelected) || input.options[0];
                rendered_value = rendered_option ? rendered_option.value : '';
            }

            if (input.value !== rendered_value)
                item_edits[input.dataset.key] = input.value;
        });

        // The option carrying the selected attribute is the rendered state of the enabled select
        const enabled_select = item.querySelector('.tool-enabled-select');
        const enabled_options = enabled_select ? Array.from(enabled_select.options) : [];
        const rendered_option = enabled_options.find(option => option.defaultSelected);

        if (rendered_option && rendered_option.value !== enabled_select.value)
            item_edits.enabled = enabled_select.value;

        if (Object.keys(item_edits).length > 0)
            edits.set(item.dataset.itemKey, item_edits);
    });

    return edits;
}

// Puts the unsaved values collected before a rebuild back into the freshly rendered items
function restore_unsaved_item_edits(list_el, edits) {
    if (edits.size === 0) return;

    list_el.querySelectorAll('.tool-item').forEach(item => {
        const item_edits = edits.get(item.dataset.itemKey);
        if (!item_edits) return;

        for (const [key, value] of Object.entries(item_edits)) {
            if (key === 'enabled') {
                const enabled_select = item.querySelector('.tool-enabled-select');
                if (enabled_select)
                    enabled_select.value = value;

                continue;
            }

            const input = item.querySelector(`.tool-input[data-key="${key}"]`);
            if (!input) continue;

            input.value = value;

            // The notes text shown outside of the edit mode has to match the restored value
            if (key === 'notes')
                replace_html(item.querySelector('.notes-display'), linkify(escape_html(value)));

            // The command rows of a tool are drawn from their hidden field
            if (key === 'commands')
                restore_tool_command_rows(input);

            // The update rows follow the restored update source
            if (key === 'update_provider')
                toggle_update_rows(input);

            // The rows of a script's settings follow whether the restored script is empty
            if (key === 'pre_update_script' || key === 'post_update_script')
                toggle_update_script_rows(input);
        }
    });
}

// Shows the values the server stored in the inputs of one item and marks them as rendered, so the fields neither
// flash back to their old values nor count as unsaved edits while the list reloads
function apply_saved_entry(details_div, saved_entry) {
    details_div.querySelectorAll('.tool-input').forEach(input => {
        const key = input.getAttribute('data-key');

        if (key in saved_entry)
            input.value = saved_entry[key];

        mark_input_rendered(input);
    });

    const enabled_select = details_div.querySelector('.tool-enabled-select');
    if (!enabled_select) return;

    enabled_select.value = String(saved_entry.enabled);
    mark_input_rendered(enabled_select);
}

// Marks the current value of an input or a select as the rendered one, so it no longer counts as an unsaved edit
function mark_input_rendered(input) {
    if (input.tagName === 'SELECT')
        Array.from(input.options).forEach(option => option.defaultSelected = option.value === input.value);
    else
        input.defaultValue = input.value;
}

// Disables the freshly re-rendered Save button of one item for the remaining cooldown
function keep_save_button_disabled(list_el, item_key, remaining_ms) {
    const items = Array.from(list_el.querySelectorAll('.tool-item'));
    const item = items.find(element => element.dataset.itemKey === item_key);
    const save_button = item?.querySelector('.tool-buttons .btn-save');
    if (!save_button) return;

    save_button.disabled = true;
    setTimeout(() => { save_button.disabled = false; }, Math.max(remaining_ms, 0));
}

// Builds the notes row (display, pencil and textarea) of an item's details, shared by tools and commands
function build_notes_row_html(notes) {
    return `
                        <div class="setting-row">
                            <div class="setting-label">
                                Notes:
                                <i class="fa fa-pencil edit-note-icon" onclick="toggle_notes_edit(this)"></i>
                            </div>
                            <div class="setting-value">
                                <div class="notes-display">${linkify(escape_html(notes))}</div>
                                <textarea class="tool-input notes-textarea" data-key="notes" maxlength="${notes_max_length}" style="display: none;">${escape_html(notes)}</textarea>
                            </div>
                        </div>`;
}

// Toggles between the notes display view and the editable textarea
function toggle_notes_edit(icon_el) {
    // The value right after the label that holds the pencil icon contains both the display div and the textarea
    const notes_value = icon_el.closest('.setting-label').nextElementSibling;
    const display_div = notes_value.querySelector('.notes-display');
    const edit_textarea = notes_value.querySelector('.notes-textarea');

    if (edit_textarea.style.display === 'none') {
        // Switch to edit mode
        edit_textarea.style.display = 'block';
        display_div.style.display = 'none';
        icon_el.classList.replace('fa-pencil', 'fa-times');
        edit_textarea.focus();
    } else {
        // Switch back to display mode, re-render the notes with links applied
        edit_textarea.style.display = 'none';
        display_div.style.display = '';
        icon_el.classList.replace('fa-times', 'fa-pencil');
        replace_html(display_div, linkify(escape_html(edit_textarea.value)));
    }
}

// Turns plain URLs in an already html-escaped text into clickable links
function linkify(text) {
    // Matches http, https, ftp and file urls, case insensitive
    const url_pattern = /(\b(https?|ftp|file):\/\/[-A-Z0-9+&@#\/%?=~_|!:,.;]*[-A-Z0-9+&@#\/%=~_|])/ig;

    // noopener keeps the opened page from reaching back into this tab through window.opener
    return text.replace(url_pattern, '<a href="$1" target="_blank" rel="noopener noreferrer" class="tool-link">$1</a>');
}

// Turns every command field of a list that has no editor yet into a CodeMirror editor with shell highlighting.
// Used by the commands of the command list, the update scripts and the environment variables of the tool list.
// The textarea stays the field that holds the value: every edit is written back into it at once, so saving, the
// check for unsaved edits and the restore after a list reload keep reading it like before.
// Each edit also fires an input event on the textarea, so rows that depend on its content can follow.
function attach_command_editors(list_el) {
    list_el.querySelectorAll('.command-textarea').forEach(textarea => {
        // CodeMirror puts its editor right after the textarea it replaces
        if (textarea.nextElementSibling?.classList.contains('CodeMirror')) return;

        const editor = CodeMirror.fromTextArea(textarea, {
            lineNumbers: true,
            mode: 'shell',
            theme: is_dark_theme ? 'dracula' : 'default',
            indentUnit: 4,
            // Every line is drawn, so the editor grows with its content instead of scrolling inside a fixed height
            viewportMargin: Infinity
        });

        // The editor has no maxlength of its own, a change that would make the text longer than the maxlength of
        // its textarea is refused
        const max_length = textarea.maxLength > 0 ? textarea.maxLength : command_max_length;

        editor.on('beforeChange', (cm, change) => {
            if (!change.update) return;

            const removed_length = cm.indexFromPos(change.to) - cm.indexFromPos(change.from);
            const inserted_length = change.text.join('\n').length;

            if (cm.getValue().length - removed_length + inserted_length > max_length)
                change.cancel();
        });

        editor.on('change', () => {
            editor.save();
            textarea.dispatchEvent(new Event('input'));
        });
    });

    // Items that are open right after the rebuild show their editors at once
    list_el.querySelectorAll('.tool-item.expanded').forEach(refresh_command_editors);
}

// Measures the editors inside an element again, CodeMirror cannot size itself while it is hidden
function refresh_command_editors(container_el) {
    container_el.querySelectorAll('.CodeMirror').forEach(editor_el => editor_el.CodeMirror.refresh());
}

// Tells where a meta value (show_file_size, show_modified_date) is shown as chosen in the Settings: in the header next
// to the name, in the details above the buttons, both or none. "yes" and "no" are values of the earlier on and off setting
function get_meta_placement(setting_key) {
    const value = cfg_cct[setting_key];

    if (value === 'no' || value === 'hidden')
        return { header: false, details: false };

    if (value === 'details')
        return { header: false, details: true };

    if (value === 'both')
        return { header: true, details: true };

    return { header: true, details: false };
}

// Builds the "Date Added" line of an item's details, empty while the setting hides it
function build_date_added_html(timestamp) {
    if (cfg_cct['show_date_added'] !== 'yes')
        return '';

    // A unix timestamp in the local date and time format
    const date_text = timestamp ? new Date(timestamp * 1000).toLocaleString() : 'Unknown';
    return `<div class="tool-meta added-date-meta">Added: ${escape_html(date_text)}</div>`;
}

// ========================
// Masonry layout of the tool list and the command list
// ========================

// State of every list in the masonry layout: its items in list order and the column count of the last layout
const masonry_states = new WeakMap();

// Spreads the items of a list over columns, item 1 to column 1, item 2 to column 2 and so on, hidden items stay
// behind the visible item before them. An opened item then only pushes down the items below it in its column.
// Items already in a column slide from their old place to the new one.
function layout_list_columns(list_el) {
    if (!list_el || cfg_cct['list_layout'] === 'grid') return;

    let state = masonry_states.get(list_el);
    if (!state) {
        state = { order: [], column_count: 0 };
        masonry_states.set(list_el, state);

        // The observer also fires while an item opens, only a new column count fills the columns again
        new ResizeObserver(() => {
            if (get_list_column_count(list_el) !== state.column_count)
                layout_list_columns(list_el);
        }).observe(list_el);
    }

    const column_count = get_list_column_count(list_el);
    state.column_count = column_count;

    // A hidden list (another tab is open) has no columns yet, the observer lays it out once it is shown
    if (column_count === 0) return;

    // Items directly inside the list were just rendered or added at its top, the others keep their order
    const new_items = Array.from(list_el.querySelectorAll(':scope > .tool-item'));
    const kept_items = state.order.filter(item => item.parentElement?.parentElement === list_el);
    state.order = [...new_items, ...kept_items];

    const columns = Array.from(list_el.querySelectorAll(':scope > .list-column'));
    if (state.order.length === 0) {
        columns.forEach(column => column.remove());
        return;
    }

    while (columns.length < column_count) {
        list_el.insertAdjacentHTML('beforeend', '<div class="list-column"></div>');
        columns.push(list_el.lastElementChild);
    }

    // The items of every column, a hidden item goes to the column of the visible item before it
    const column_items = [];
    for (let index = 0; index < column_count; index++)
        column_items.push([]);

    let visible_count = 0;
    let column_index = 0;
    for (const item of state.order) {
        if (item.style.display !== 'none') {
            column_index = visible_count % column_count;
            visible_count++;
        }
        column_items[column_index].push(item);
    }

    // Visible items that already stand in a column slide from where they are now
    const can_slide = !matchMedia('(prefers-reduced-motion: reduce)').matches;
    const old_rects = new Map();
    for (const item of kept_items)
        if (can_slide && item.style.display !== 'none')
            old_rects.set(item, item.getBoundingClientRect());

    // Moving an element takes the focus away from the field inside it, the field gets it back afterwards
    const focused_el = list_el.contains(document.activeElement) ? document.activeElement : null;
    const selection = focused_el && typeof focused_el.selectionStart === 'number'
        ? [focused_el.selectionStart, focused_el.selectionEnd]
        : null;

    // Only an item that is not at its place yet is moved
    column_items.forEach((items, index) => {
        const column = columns[index];

        items.forEach((item, position) => {
            if (column.children[position] !== item)
                column.insertBefore(item, column.children[position] || null);
        });
    });

    // Columns beyond the column count are empty now
    columns.slice(column_count).forEach(column => column.remove());

    if (focused_el && document.activeElement !== focused_el) {
        focused_el.focus({ preventScroll: true });
        if (selection)
            focused_el.setSelectionRange(selection[0], selection[1]);
    }

    // Every moved item is put back at its old place without a transition, after one reflow it slides to the new one
    const sliding_items = [];
    for (const [item, old_rect] of old_rects) {
        const new_rect = item.getBoundingClientRect();
        const offset_x = old_rect.left - new_rect.left;
        const offset_y = old_rect.top - new_rect.top;
        if (offset_x === 0 && offset_y === 0) continue;

        item.classList.add('no-slide');
        item.style.transform = `translate(${offset_x}px, ${offset_y}px)`;
        sliding_items.push(item);
    }

    if (sliding_items.length === 0) return;

    // Reading a layout value makes the browser apply the old places before the transition starts
    void list_el.offsetHeight;

    for (const item of sliding_items) {
        item.classList.remove('no-slide');
        item.style.transform = '';
    }
}

// Number of columns the browser made for the list, 0 while the list is hidden.
// The computed value of a shown grid lists every column width, that of a hidden one is the written template.
function get_list_column_count(list_el) {
    const columns = getComputedStyle(list_el).gridTemplateColumns;
    if (columns === 'none' || columns.includes('('))
        return 0;

    return columns.split(' ').length;
}