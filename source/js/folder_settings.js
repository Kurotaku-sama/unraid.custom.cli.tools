// Loads the list of configured tool folders into the Settings page and syncs the upload target
// directories, the order matches the one the page gets on its initial load
async function load_folder_settings() {
    const list_el = document.getElementById('folder-settings-list');
    if (!list_el) return;

    try {
        const data = await post_action('web_folder_settings_actions', {
            action: 'get_folders'
        });

        if (!data.success) {
            render_folder_message(`Error: ${escape_html(data.error || 'Could not load folders.')}`);
            return;
        }

        cfg_cct['tools_directories'] = data.dirs;
        cfg_cct['reachable_directories'] = data.reachable_dirs;
        update_upload_availability();

        if (data.folders.length === 0) {
            render_folder_message('No tool folders configured yet.');
            return;
        }

        // One row per folder, with a note when the folder does not exist on disk yet
        const html = data.folders.map(folder => {
            const safe_path = escape_html(folder.path);
            const safe_path_js = escape_js_string(folder.path);
            let missing_note = '';

            if (!folder.reachable)
                missing_note = '<span class="folder-missing-note">(not reachable, start the array or mount its disk)</span>';
            else if (!folder.exists)
                missing_note = '<span class="folder-missing-note">(folder missing)</span>';
            // Files and tool bundles alike are tools of the folder
            const count_label = folder.count === 1 ? 'tool' : 'tools';

            return `
                <div class="folder-item">
                    <span class="folder-path">${safe_path} ${missing_note}</span>
                    <span class="folder-count">${folder.count} ${count_label}</span>
                    <div class="folder-buttons">
                        <input type="button" value="Change Directory" onclick="open_change_folder_modal('${safe_path_js}')">
                        <input type="button" value="Delete" onclick="delete_folder('${safe_path_js}')">
                    </div>
                </div>
            `;
        }).join('');

        replace_html(list_el, html);
    } catch (error) {
        console.error(`[${plugin_name}] Error loading folder settings:`, error);
        render_folder_message(`Error: ${escape_html(get_error_message(error))}`);
    }
}

// Replaces the folder list content with a single message, expects an already html safe string
function render_folder_message(message) {
    const list_el = document.getElementById('folder-settings-list');
    if (!list_el) return;

    replace_html(list_el, `<div class="no-folders">${message}</div>`);
}

// Opens the input prompt for adding a new folder and calls the backend
async function open_add_folder_modal() {
    const answer = await swal2.fire({
        title: "Add Tool Folder",
        text: "Enter the full path of the new tool folder:",
        input: "text",
        // The recommended folder is only filled in for the very first tool folder
        inputValue: (cfg_cct['tools_directories'] || []).length === 0 ? "/mnt/cache/system/custom_cli_tools" : "",
        inputPlaceholder: "/mnt/cache/system/custom_cli_tools",
        showCancelButton: true,
        confirmButtonText: "Add",
        didOpen: attach_boot_path_warning,
        // The dialog stays open until the server accepted the path, problems show inside of it
        preConfirm: async input_value => {
            const path = input_value.trim();

            if (path === "") {
                swal2.showValidationMessage("Path cannot be empty!");
                return false;
            }

            try {
                const data = await post_action('web_folder_settings_actions', { action: 'add_folder', path: path });

                if (!data.success) {
                    swal2.showValidationMessage(data.error || "Could not add folder.");
                    return false;
                }

                return data;
            } catch (error) {
                swal2.showValidationMessage(`Request failed: ${get_error_message(error)}`);
                return false;
            }
        }
    });

    if (!answer.isConfirmed)
        return;

    await refresh_folder_dependent_views();

    // A folder that is not on disk yet is created with the first upload
    if (!answer.value.exists)
        swal2.fire({ title: "Folder Added", text: "This folder does not exist on disk yet. It will be created automatically as soon as you upload a file into it, or you can create it manually and copy files in.", icon: "info" });
    else
        toast2.fire({ title: "Folder Added", icon: "success" });
}

// Adds the /boot/ warning below the path field of the folder dialog that just opened. Nothing is checked on the
// server, the person is told once and decides: /boot/ only works with Unraid on an internal boot drive, a USB flash
// drive cannot run programs, only .sh, .py and .pyw scripts. The boot drive also holds the files Unraid needs to
// start, and every file of a tool folder can be changed and deleted in the tool list, so only a new folder or one
// that holds nothing but tools is a safe choice there.
function attach_boot_path_warning() {
    const input = swal2.getInput();
    if (!input)
        return;

    input.insertAdjacentHTML('afterend', `
        <div class="boot-path-warning" style="display: none;">
            <p>
                <i class="fa fa-exclamation-triangle"></i>
                Tool folders on /boot/ only work when Unraid runs from an internal boot drive.<br>
                If Unraid is installed on a USB flash drive, programs cannot run from there, only .sh, .py and .pyw scripts do.
            </p>
            <p>
                <i class="fa fa-exclamation-triangle"></i>
                Choose the folder with great care: every file in it appears in the tool list and can be changed or deleted there.<br>
                Only use a folder that does not exist yet, or one that already holds nothing but the tools you want to manage here.
            </p>
        </div>
    `);

    input.addEventListener('input', update_boot_path_warning);
    update_boot_path_warning();
}

// Shows the warning below the path field of the open dialog while the typed path lies on /boot/
function update_boot_path_warning() {
    const input = swal2.getInput();
    const warning = document.querySelector('.swal2-popup .boot-path-warning');
    if (!input || !warning)
        return;

    const path = input.value.trim();
    warning.style.display = path === '/boot' || path.startsWith('/boot/') ? '' : 'none';
}

// Opens the input prompt for pointing a folder to a new path, filled with the current one.
// Only the configuration and its /usr/bin links change, the plugin never moves files.
async function open_change_folder_modal(old_path) {
    const answer = await swal2.fire({
        title: "Change Directory",
        text: `New path for "${old_path}":\nThis only updates the configuration, it does not move any files. Move the physical files yourself, before or after changing this.`,
        input: "text",
        inputValue: old_path,
        showCancelButton: true,
        confirmButtonText: "Change",
        didOpen: attach_boot_path_warning,
        // The dialog stays open until the server accepted the path, problems show inside of it
        preConfirm: async input_value => {
            const new_path = input_value.trim();

            if (new_path === "") {
                swal2.showValidationMessage("Path cannot be empty!");
                return false;
            }

            try {
                const data = await post_action('web_folder_settings_actions', {
                    action: 'change_folder',
                    old_path: old_path,
                    new_path: new_path
                });

                if (!data.success) {
                    swal2.showValidationMessage(data.error || "Could not change folder.");
                    return false;
                }

                return data;
            } catch (error) {
                swal2.showValidationMessage(`Request failed: ${get_error_message(error)}`);
                return false;
            }
        }
    });

    if (!answer.isConfirmed)
        return;

    await refresh_folder_dependent_views();

    // The links in /usr/bin already point to the new path, only problems with them are worth a warning
    const sync_errors = answer.value.sync_errors || [];

    if (sync_errors.length > 0)
        swal2.fire({ title: "Changed With Warnings", text: `${sync_errors.join("\n")}\n\nRemember to move the physical files to the new path yourself.`, icon: "warning" });
    else
        swal2.fire({ title: "Changed!", text: "Remember to move the physical files to the new path yourself.", icon: "success" });
}

// Deletes a configured folder and all its tool entries after confirmation, physical files stay untouched
async function delete_folder(path) {
    const answer = await swal2.fire({
        title: "Delete Folder?",
        text: `Remove "${path}" and all its tool entries from the configuration? The physical files on disk are not touched.`,
        icon: "warning",
        showCancelButton: true,
        confirmButtonText: "Yes, delete"
    });

    if (!answer.isConfirmed)
        return;

    try {
        const data = await post_action('web_folder_settings_actions', {
            action: 'delete_folder',
            path: path
        });

        if (!data.success) {
            swal2.fire({ title: "Error", text: data.error || "Could not delete folder.", icon: "error" });
            return;
        }

        await refresh_folder_dependent_views();
        toast2.fire({ title: "Folder deleted", icon: "success" });
    } catch (error) {
        show_request_error(error);
    }
}

// Reloads everything that depends on the configured folders: the folder list itself (which also
// syncs the upload target directories), the tool list and the orphaned list
async function refresh_folder_dependent_views() {
    await load_folder_settings();
    await Promise.all([load_tool_list(), load_orphaned_list()]);
}