// The settings of a tool bundle inside the tool list: its commands, the library folder and the notes.
// The command rows are built by js/tool_commands.js, the update section by js/tool_updates.js.

// Builds the settings rows of a tool bundle
function build_bundle_settings_html(tool) {
    const executables = Array.isArray(tool.executables) ? tool.executables : [];
    const folders = Array.isArray(tool.folders) ? tool.folders : [];
    const commands = Array.isArray(tool.commands) ? tool.commands : [];

    // A stored library folder that is no longer there stays selectable and is marked
    const library_folder = tool.library_folder || '';
    let missing_folder_option = '';
    if (library_folder && !folders.includes(library_folder))
        missing_folder_option = `<option value="${escape_html(library_folder)}" selected>${escape_html(library_folder)} (not found)</option>`;

    return `
                        <div class="setting-row">
                            <div class="setting-label">Commands: ${build_help_icon_html('Each command is a name you type in the terminal and the program inside this folder it starts. Programs the dropdown does not list can be entered through "Custom path...", the path counts from the folder of this tool bundle, e.g. bin/tool.', 'bundle_commands')}</div>
                            <div class="setting-value">${build_tool_commands_html(commands, executables)}</div>
                        </div>

                        <div class="setting-row">
                            <div class="setting-label">Library Folder: ${build_help_icon_html('Only for programs that bring their own libraries (.so files) in a folder of their own, e.g. lib. The commands then look for libraries there first. Most archives do not need it, leave it at None.', 'bundle_library')}</div>
                            <div class="setting-value">
                                <select class="tool-input" data-key="library_folder">
                                    <option value="" ${library_folder ? '' : 'selected'}>None</option>
                                    ${missing_folder_option}
                                    ${build_folder_tree_options(folders, library_folder)}
                                </select>
                            </div>
                        </div>

                        ${build_notes_row_html(tool.notes || '')}

                            ${build_update_section_html(tool)}`;
}

// The options of the library folder dropdown, drawn like the tree command: every folder shows its name behind a
// branch (├ with more siblings below, └ for the last one) and a line (│) for every level above that continues.
// Folders at the top level stand without a branch.
function build_folder_tree_options(folders, selected_folder) {
    // Every folder comes right after its parent, folders on the same level by name
    // ("lib", "lib/Image", "lib/Image/ExifTool", "t", "t/images")
    const collator = new Intl.Collator(undefined, { sensitivity: 'base', numeric: true });
    const sorted_folders = [...folders].sort((first, second) => {
        const first_parts = first.split('/');
        const second_parts = second.split('/');

        // The first differing segment decides, a parent is the start of its child's path and comes first
        for (let index = 0; index < Math.min(first_parts.length, second_parts.length); index++) {
            const comparison = collator.compare(first_parts[index], second_parts[index]);
            if (comparison !== 0)
                return comparison;
        }

        return first_parts.length - second_parts.length;
    });

    // A folder at the top level has the empty parent
    const children_by_parent = new Map();

    for (const folder of sorted_folders) {
        const parent = folder.includes('/') ? folder.slice(0, folder.lastIndexOf('/')) : '';

        if (!children_by_parent.has(parent))
            children_by_parent.set(parent, []);

        children_by_parent.get(parent).push(folder);
    }

    const options = [];

    // Depth first, the prefix carries the lines of every level above. The top level gets no branch,
    // so the folders below it start without a line in front.
    const add_level = (parent, prefix) => {
        const children = children_by_parent.get(parent) || [];
        const is_top_level = parent === '';

        children.forEach((folder, index) => {
            const is_last = index === children.length - 1;
            const name = folder.split('/').pop();
            const branch = is_top_level ? '' : `${prefix}${is_last ? '└' : '├'}&nbsp;`;
            const child_prefix = is_top_level ? '' : `${prefix}${is_last ? '&nbsp;&nbsp;&nbsp;' : '│&nbsp;&nbsp;'}`;
            const selected = folder === selected_folder ? 'selected' : '';

            options.push(`<option value="${escape_html(folder)}" ${selected}>${branch}${escape_html(name)}</option>`);
            add_level(folder, child_prefix);
        });
    };

    add_level('', '');
    return options.join('');
}