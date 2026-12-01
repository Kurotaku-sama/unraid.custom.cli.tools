// Loads the list of orphaned tools (entries whose file or bundle folder no longer exists on disk)
async function load_orphaned_list() {
    const list_el = document.getElementById('orphaned-list');
    if (!list_el) return;

    show_list_loading(list_el, 'Loading orphaned entries...');

    try {
        const data = await post_action('web_orphaned_list_actions', {
            action: 'get_orphaned'
        });

        if (!data.success) {
            replace_html(list_el, `<div class="no-orphaned">Error: ${escape_html(data.error || 'Could not load orphaned entries.')}</div>`);
            return;
        }

        // Delete All and Delete Selected are hidden while nothing is orphaned
        const controls_el = document.querySelector('.orphaned-controls');

        if (controls_el)
            controls_el.style.display = data.orphaned.length === 0 ? 'none' : '';

        if (data.orphaned.length === 0) {
            replace_html(list_el, '<div class="no-orphaned">No orphaned entries found. Everything is clean!</div>');
            return;
        }

        // One clickable row with a checkbox per entry. The path is on row and checkbox, the same file name
        // can be orphaned in several folders.
        const html = data.orphaned.map(entry => {
            const safe_filename = escape_html(entry.filename);
            const safe_path = escape_html(entry.path);
            const call_text = entry.command_names ? ` | Call: ${escape_html(entry.command_names)}` : '';
            // A tool bundle keeps the icon of the tool list, its folder is gone but it stays a tool bundle
            const bundle_icon = entry.type === 'bundle' ? '<i class="fa fa-archive bundle-icon" title="Tool bundle"></i> ' : '';

            return `
                <div class="orphaned-item" data-file="${safe_filename}" data-path="${safe_path}" onclick="toggle_orphaned_checkbox(event, this)">
                    <input type="checkbox" class="orphaned-cb" value="${safe_filename}" data-path="${safe_path}">
                    <span class="orphaned-name">${bundle_icon}${safe_filename}</span>
                    <span class="orphaned-meta">${safe_path}${call_text}</span>
                </div>
            `;
        }).join('');

        replace_html(list_el, html);
    } catch (error) {
        console.error(`[${plugin_name}] Error loading orphaned list:`, error);
        replace_html(list_el, `<div class="no-orphaned">Error: ${escape_html(get_error_message(error))}</div>`);
    }
}

// Toggles the checkbox when the row is clicked (checkbox itself has pointer-events disabled, see css)
function toggle_orphaned_checkbox(event, row_el) {
    const checkbox = row_el.querySelector('.orphaned-cb');
    checkbox.checked = !checkbox.checked;
}

// Deletes the currently checked orphaned entries after confirmation
async function delete_selected_orphaned() {
    const checked = document.querySelectorAll('.orphaned-cb:checked');

    if (checked.length === 0) {
        swal2.fire({ title: "Info", text: "No entries selected.", icon: "info" });
        return;
    }

    // pair each filename with its directory since the same filename can be orphaned under several dirs at once
    const entries = Array.from(checked).map(cb => ({ filename: cb.value, path: cb.dataset.path }));

    const answer = await swal2.fire({
        title: "Delete Selected?",
        text: `Remove ${entries.length} orphaned entr${entries.length === 1 ? 'y' : 'ies'} from the configuration?\nThis does not affect any real files.`,
        icon: "warning",
        showCancelButton: true,
        confirmButtonText: "Yes, delete"
    });

    if (answer.isConfirmed)
        send_orphaned_delete({ action: 'delete_selected', entries: entries });
}

// Sends one delete request for orphaned entries and refreshes every view that shows them afterwards
async function send_orphaned_delete(payload) {
    try {
        const data = await post_action('web_orphaned_list_actions', payload);

        if (data.success) {
            toast2.fire({ title: "Deleted!", text: `${data.deleted.length} entr${data.deleted.length === 1 ? 'y' : 'ies'} removed.`, icon: "success" });

            // Folder counts and the tool list show these entries too
            refresh_folder_dependent_views();
        } else
            swal2.fire({ title: "Error", text: data.error || "Could not delete entries.", icon: "error" });
    } catch (error) {
        show_request_error(error);
    }
}

// Deletes all orphaned entries after confirmation, server recomputes the fresh list before deleting
async function delete_all_orphaned() {
    const answer = await swal2.fire({
        title: "Delete All?",
        text: "Remove ALL orphaned entries from the configuration?\nThis does not affect any real files.",
        icon: "warning",
        showCancelButton: true,
        confirmButtonText: "Yes, delete all"
    });

    if (answer.isConfirmed)
        send_orphaned_delete({ action: 'delete_all' });
}