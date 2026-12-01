// The tag dialogs of the tool list and the custom command list: creating, renaming, deleting and assigning tags.
// They share the endpoint of search_function.js.

// Modal 1: create a new tag (max 30 characters, the server strips special characters)
async function open_create_tag_modal(scope) {
    const answer = await swal2.fire({
        title: "Create New Tag",
        text: "Enter tag name (Max 30 characters, special characters will be stripped):",
        input: "text",
        inputPlaceholder: "e.g. Database",
        showCancelButton: true,
        confirmButtonText: "Create",
        // The dialog stays open until the server accepted the name, problems show inside of it
        preConfirm: async input_value => {
            const clean_name = input_value.trim();

            if (clean_name === "") {
                swal2.showValidationMessage("Tag name cannot be empty!");
                return false;
            }

            // Spread into an array, so a character outside the basic plane still counts once
            if ([...clean_name].length > 30) {
                swal2.showValidationMessage("Tag name must be max 30 characters!");
                return false;
            }

            try {
                const data = await post_action('web_search_function_actions', {
                    action: 'create_tag',
                    scope: scope,
                    tag_name: clean_name
                });

                if (!data.success) {
                    swal2.showValidationMessage(data.error || "An error occurred.");
                    return false;
                }

                // The server strips disallowed characters, so the stored name is the one to show
                return data.name;
            } catch (error) {
                swal2.showValidationMessage(`Request failed: ${get_error_message(error)}`);
                return false;
            }
        }
    });

    if (!answer.isConfirmed)
        return;

    toast2.fire({ title: "Tag created", text: `"${answer.value}"`, icon: "success" });
    load_tag_list(scope);
}

// Modal 2: rename a tag, the name field only appears once a tag is selected
async function open_rename_tag_modal(scope) {
    const tags_data = await load_tags_for_dialog(scope, "There are no tags to rename.");
    if (!tags_data)
        return;

    // The disabled placeholder is shown until a tag was chosen
    const options_html = tags_data.map(tag => `<option value="${escape_html(tag.id)}">${escape_html(tag.name)}</option>`).join('');

    const answer = await swal2.fire({
        title: "Rename Tag",
        html: `
            <select class="swal-tag-rename-select" onchange="select_tag_for_rename(this)">
                <option value="" selected disabled>Select a tag...</option>
                ${options_html}
            </select>
            <label class="swal-tag-rename-label" style="display: none;">New Tag Name:</label>
            <input type="text" class="swal-tag-rename-input" maxlength="30" autocomplete="off" placeholder="New tag name (max 30 characters)" style="display: none;">`,
        showCancelButton: true,
        confirmButtonText: "Rename",
        cancelButtonText: "Cancel",
        // The dialog stays open until the rename worked, so problems show inside of it and the selection is kept
        preConfirm: async () => {
            const rename_select = document.querySelector('.swal-tag-rename-select');
            const new_name = document.querySelector('.swal-tag-rename-input').value.trim();

            if (rename_select.value === '') {
                swal2.showValidationMessage("Please select a tag first.");
                return false;
            }

            if (new_name === "") {
                swal2.showValidationMessage("Tag name cannot be empty!");
                return false;
            }

            if ([...new_name].length > 30) {
                swal2.showValidationMessage("Tag name must be max 30 characters!");
                return false;
            }

            try {
                const data = await post_action('web_search_function_actions', {
                    action: 'rename_tag',
                    scope: scope,
                    tag_id: rename_select.value,
                    // The option's text is the name the dialog was built with, the server compares it with the current one
                    expected_name: rename_select.selectedOptions[0].textContent,
                    tag_name: new_name
                });

                // A conflict closes this dialog, the conflict dialog follows it
                if (data.conflict)
                    return { conflict: data.error };

                if (!data.success) {
                    swal2.showValidationMessage(data.error || "An error occurred.");
                    return false;
                }

                return { name: data.name };
            } catch (error) {
                swal2.showValidationMessage(`Request failed: ${get_error_message(error)}`);
                return false;
            }
        }
    });

    if (!answer.isConfirmed)
        return;

    if (answer.value.conflict) {
        show_conflict_dialog(answer.value.conflict);
        return;
    }

    toast2.fire({ title: "Tag renamed", text: `The tag is now called "${answer.value.name}".`, icon: "success" });

    // The tag bar and the list both show the tag's name
    load_tag_list(scope);
    tag_scopes[scope].reload_items();
}

// Fetches the tags fresh for a dialog, null when they could not be loaded or there are none (the person is told why)
async function load_tags_for_dialog(scope, empty_message) {
    let tags_data = [];

    try {
        tags_data = await fetch_tags_data(scope);
    } catch (error) {
        swal2.fire({ title: "Error", text: `Could not load tags: ${get_error_message(error)}`, icon: "error" });
        return null;
    }

    if (tags_data.length === 0) {
        swal2.fire({ title: "Notice", text: empty_message, icon: "info" });
        return null;
    }

    return tags_data;
}

// Reveals the name field once a tag is chosen in the rename dialog and fills it with the tag's current name
function select_tag_for_rename(select_el) {
    const name_input = document.querySelector('.swal-tag-rename-input');

    // The option's text is the tag's current name
    name_input.value = select_el.selectedOptions[0].textContent;
    name_input.style.display = '';
    document.querySelector('.swal-tag-rename-label').style.display = '';
    swal2.resetValidationMessage();

    name_input.focus();
    name_input.select();
}

// Modal 3: delete tags via a checkbox list
async function open_delete_tag_modal(scope) {
    const tags_data = await load_tags_for_dialog(scope, "There are no tags to delete.");
    if (!tags_data) return;

    // Lets the result dialog name the deleted tags, the ids are all the request sends back
    const tag_names_by_id = Object.fromEntries(tags_data.map(tag => [String(tag.id), tag.name]));

    // Build the checkbox list including the current usage count, the count is its own element so the search only matches names
    const items_html = tags_data.map(tag => `
            <div class="swal-tag-delete-item" onclick="toggle_swal_tag_checkbox(event, this)">
                <input type="checkbox" class="swal-delete-tag-cb" value="${escape_html(tag.id)}">
                <span class="swal-tag-name">${escape_html(tag.name)}</span>
                <span class="swal-tag-usage">(${escape_html(tag.count)})</span>
            </div>`).join('');

    const answer = await swal2.fire({
        title: "Delete Tags",
        html: build_swal_tag_list_html('swal-tag-delete-list', items_html, tags_data.length),
        showCancelButton: true,
        confirmButtonText: "Delete Selected",
        cancelButtonText: "Cancel",
        didOpen: focus_swal_tag_dialog,
        // Every ticked tag counts, also those the search currently hides. Read before the dialog leaves the page.
        preConfirm: () => Array.from(document.querySelectorAll(".swal-delete-tag-cb:checked"), checkbox => checkbox.value)
    });

    if (!answer.isConfirmed)
        return;

    const selected_ids = answer.value;

    if (selected_ids.length === 0) {
        swal2.fire({ title: "Info", text: "No tags selected for deletion.", icon: "info" });
        return;
    }

    try {
        const data = await post_action('web_search_function_actions', {
            action: 'delete_tags',
            scope: scope,
            // Every tag comes with the name the dialog showed, the server refuses the deletion when one changed meanwhile
            tags: selected_ids.map(id => ({ id: id, name: tag_names_by_id[String(id)] }))
        });

        if (data.conflict) {
            show_conflict_dialog(data.error);
            return;
        }

        if (!data.success) {
            swal2.fire({ title: "Error", text: data.error || "Could not delete tags.", icon: "error" });
            return;
        }

        const remaining_filters = tag_scopes[scope].active_tag_filters.filter(id => !selected_ids.includes(id));
        tag_scopes[scope].active_tag_filters = remaining_filters;

        // The names come from the list this dialog was built from, sorted so the result is easy to read
        const deleted_names = selected_ids
            .map(id => tag_names_by_id[String(id)])
            .filter(Boolean)
            .sort((a, b) => a.localeCompare(b));

        toast2.fire({
            title: `Deleted ${deleted_names.length} tag${deleted_names.length === 1 ? '' : 's'}`,
            text: deleted_names.join(', '),
            icon: "success"
        });

        load_tag_list(scope);
        tag_scopes[scope].reload_items();
    } catch (error) {
        show_request_error(error);
    }
}

// Toggles the checkbox inside a swal tag list row when the row itself is clicked,
// shared by both the assign and delete tag modals
function toggle_swal_tag_checkbox(event, row_el) {
    const checkbox = row_el.querySelector('input[type="checkbox"]');
    checkbox.checked = !checkbox.checked;
}

// Builds the search field and the tag list of the assign and delete dialogs, the list is halved over two columns above the threshold
function build_swal_tag_list_html(list_class, items_html, tag_count) {
    const { use_two_columns, rows } = get_swal_tag_columns(tag_count);
    const class_names = use_two_columns ? `${list_class} swal-tag-two-columns` : list_class;
    const list_style = use_two_columns ? `style="--tag-rows: ${rows};"` : '';

    // Enter inside the search field must not confirm the dialog, so it never reaches the dialog's own key handler
    return `
            <div class="search-wrapper swal-tag-search-wrapper">
                <b class="icon-u-search system search-icon"></b>
                <input type="text" class="swal-tag-search" placeholder="Search tags..." autocomplete="off" oninput="filter_swal_tag_list(this)" onkeydown="if (event.key === 'Enter') event.stopPropagation();">
            </div>
            <div class="${class_names}" ${list_style}>${items_html}</div>`;
}

// Number of tags above which the assign dialog splits its list over two columns
const swal_tag_two_column_threshold = 10;

// Whether a tag list with this many visible rows is split over two columns, and how many rows each column holds then
function get_swal_tag_columns(visible_count) {
    return {
        use_two_columns: visible_count > swal_tag_two_column_threshold,
        rows: Math.ceil(visible_count / 2)
    };
}

// Shows only the rows whose tag name contains the search text, case insensitive
// rows that are hidden keep their checkbox state, the dialogs decide themselves what that means
function filter_swal_tag_list(input_el) {
    const search_query = input_el.value.toLowerCase().trim();

    document.querySelectorAll('.swal-tag-assign-item, .swal-tag-delete-item').forEach(item => {
        const tag_name = item.querySelector('.swal-tag-name').textContent.toLowerCase();
        item.style.display = tag_name.includes(search_query) ? '' : 'none';
    });

    // Two columns while more than the threshold of rows are visible, one otherwise. A search that matches
    // many tags keeps the two columns, one that matches a few does not leave a half empty column.
    document.querySelectorAll('.swal-tag-assign-list, .swal-tag-delete-list').forEach(list_el => {
        const visible_count = Array.from(list_el.children).filter(item => item.style.display !== 'none').length;
        const { use_two_columns, rows } = get_swal_tag_columns(visible_count);

        list_el.classList.toggle('swal-tag-two-columns', use_two_columns);

        if (use_two_columns)
            list_el.style.setProperty('--tag-rows', rows);
        else
            list_el.style.removeProperty('--tag-rows');
    });

    // The columns change the width of the rows, so the cut off names have to be measured again
    mark_overflowing_swal_tags();
}

// Adds the full tag name as tooltip to every row whose name is cut off with an ellipsis
function mark_overflowing_swal_tags() {
    const name_selector = '.swal-tag-assign-item .swal-tag-name, .swal-tag-delete-item .swal-tag-name';

    document.querySelectorAll(name_selector).forEach(name_el => {
        if (name_el.scrollWidth > name_el.clientWidth)
            name_el.title = name_el.textContent;
        else
            name_el.removeAttribute('title');
    });
}

// Measures the cut off names and focuses the search field once the dialog is open, only then layout exists
function focus_swal_tag_dialog() {
    mark_overflowing_swal_tags();
    document.querySelector('.swal-tag-search')?.focus();
}

// Assigns multiple tags to one tool or command, called from the "Tags" button of an item
// identity holds what the server needs to find the entry: filename and target_path of a tool, command_id of a command
async function open_assign_tags_modal(scope, button_element, display_name, identity) {
    const tag_scope = tag_scopes[scope];

    // Read the currently assigned tags directly from the data-tags attribute of the item
    const item_el = button_element.closest('.tool-item');
    const tags_attr = item_el ? (item_el.getAttribute('data-tags') || '') : '';

    // Splits on both ; and , since data-tags uses ; but a manual value could contain either
    const current_tags_array = tags_attr
        .split(/[;,]/)
        .map(tag => tag.trim())
        .filter(tag => tag !== '');

    // A tag created in another tab is missing from the cache, the dialog would not show it and saving would drop it from the entry
    await load_tag_list(scope);

    if (tag_scope.cached_tag_list.length === 0) {
        swal2.fire({ title: "Notice", text: "Please create tags first before assigning them.", icon: "info" });
        return;
    }

    const items_html = tag_scope.cached_tag_list.map(tag => {
        const is_checked = current_tags_array.includes(tag.id) ? "checked" : "";

        return `
                <div class="swal-tag-assign-item" onclick="toggle_swal_tag_checkbox(event, this)">
                    <input type="checkbox" class="swal-assign-tag-cb" value="${escape_html(tag.id)}" ${is_checked}>
                    <span class="swal-tag-name">${escape_html(tag.name)}</span>
                </div>`;
    }).join('');

    // The name comes from the person (a file or command name) and the title is html, so it is escaped
    const safe_display_name = escape_html(display_name);

    const answer = await swal2.fire({
        // The line break after "to" keeps long names on their own second line
        title: `Assign Tags to\n"${safe_display_name}":`,
        html: build_swal_tag_list_html('swal-tag-assign-list', items_html, tag_scope.cached_tag_list.length),
        showCancelButton: true,
        confirmButtonText: "Save Tags",
        cancelButtonText: "Cancel",
        didOpen: focus_swal_tag_dialog,
        // The ticked tags are read before the dialog leaves the page
        preConfirm: () => Array.from(document.querySelectorAll(".swal-assign-tag-cb:checked"), checkbox => checkbox.value)
    });

    if (!answer.isConfirmed)
        return;

    try {
        const data = await post_action('web_search_function_actions', {
            action: 'assign_tags',
            scope: scope,
            ...identity,
            tags: answer.value,
            original_tags: JSON.stringify(current_tags_array)
        });

        if (data.success) {
            // The list first, this also applies the active filters again, then the counts of the tag bar
            tag_scope.reload_items();
            load_tag_list(scope);
        } else if (data.conflict)
            show_conflict_dialog(data.error);
        else
            swal2.fire({ title: "Error", text: data.error || "Failed to save tags.", icon: "error" });
    } catch (error) {
        show_request_error(error);
    }
}