// The settings of a tool bundle inside the tool list: its commands, the library folder and the notes.
// Also the advanced settings every tool has (library folder of a bundle, environment variables).
// The command rows are built by js/tool_commands.js, the update section by js/tool_updates.js.

// Longest list of environment variables of a tool, the same limit as max_environment_length in php/helper_basics.php
const environment_max_length = 4000;

// Item keys of the tools whose advanced settings are open, so they stay open when the list is rebuilt
const open_advanced_sections = new Set();

// Builds the settings rows of a tool bundle
function build_bundle_settings_html(tool) {
    const executables = Array.isArray(tool.executables) ? tool.executables : [];
    const commands = Array.isArray(tool.commands) ? tool.commands : [];

    return `
                        <div class="setting-row">
                            <div class="setting-label">Commands: ${build_help_icon_html('Each command is a name you type in the terminal and the program inside this folder it starts. Programs the dropdown does not list can be entered through "Custom path...", the path counts from the folder of this tool bundle, e.g. bin/tool.', 'bundle_commands')}</div>
                            <div class="setting-value">${build_tool_commands_html(commands, executables)}</div>
                        </div>

                        ${build_notes_row_html(tool.notes || '')}

                            ${build_update_section_html(tool)}
                            ${build_advanced_section_html(tool)}`;
}

// The advanced settings of a tool, a section of its own that is closed by default: the library folder of a tool
// bundle and the environment variables every command of the tool starts with. Its header tells what is set.
function build_advanced_section_html(tool) {
    const is_bundle = tool.type === 'bundle';
    const is_section_open = open_advanced_sections.has(`${tool.path}|${tool.filename}`);
    const environment = tool.environment || '';
    const summary_parts = [];

    // A line that ends with a space and a \ goes on in the next one, only the lines that start a variable count
    let variable_count = 0;
    let is_continued = false;

    for (const line of environment.split('\n')) {
        if (!is_continued && line.trim() !== '')
            variable_count++;

        is_continued = /\s\\$/.test(line.trim());
    }

    if (is_bundle && tool.library_folder)
        summary_parts.push(`Library folder ${tool.library_folder}`);

    if (variable_count > 0)
        summary_parts.push(`${variable_count} environment ${variable_count === 1 ? 'variable' : 'variables'}`);

    const summary_text = summary_parts.length > 0 ? summary_parts.join(', ') : 'None';

    return `
                        <div class="setting-row summary-row">
                            <div class="setting-label collapsible-header advanced-section-toggle ${is_section_open ? 'expanded' : ''}" onclick="toggle_advanced_section(this)">Advanced: <i class="fa fa-chevron-right collapsible-arrow"></i></div>
                            <div class="setting-value update-section-summary" onclick="toggle_advanced_section(this)">${escape_html(summary_text)}</div>
                        </div>

                        <div class="collapsible-body collapsible-fade advanced-section ${is_section_open ? 'expanded' : ''}">
                            <div class="collapsible-content">
                        ${is_bundle ? build_library_folder_row_html(tool) : ''}
                        <div class="setting-row">
                            <div class="setting-label">Environment Variables: ${build_help_icon_html('Advanced, most tools do not need it. One NAME=value per line, every command of this tool starts with them. The value is taken literally, a line ending with a space and \\ goes on in the next line. Useful to move settings and data of a program out of RAM or out of its own folder, e.g. XDG_CONFIG_HOME=/mnt/cache/system/custom_cli_tools_btop.', 'tool_environment')}</div>
                            <div class="setting-value"><textarea class="tool-input command-textarea environment-textarea" data-key="environment" maxlength="${environment_max_length}" spellcheck="false" placeholder="e.g. XDG_CONFIG_HOME=/mnt/cache/system/custom_cli_tools_btop">${escape_html(environment)}</textarea></div>
                        </div>
                            </div>
                        </div>`;
}

// Opens or closes the advanced settings of a tool and remembers the state for the next list rebuild
function toggle_advanced_section(element) {
    const item = element.closest('.tool-item');
    const section = item.querySelector('.advanced-section');
    const is_open = section.classList.toggle('expanded');

    item.querySelector('.advanced-section-toggle').classList.toggle('expanded', is_open);

    if (!is_open) {
        open_advanced_sections.delete(item.dataset.itemKey);
        return;
    }

    // The editor of the environment variables cannot size itself while the section is closed
    open_advanced_sections.add(item.dataset.itemKey);
    refresh_command_editors(section);
}

// The library folder row of a tool bundle, inside its advanced settings.
// A stored library folder that is no longer there stays selectable and is marked.
function build_library_folder_row_html(tool) {
    const folders = Array.isArray(tool.folders) ? tool.folders : [];
    const library_folder = tool.library_folder || '';
    let missing_folder_option = '';
    if (library_folder && !folders.includes(library_folder))
        missing_folder_option = `<option value="${escape_html(library_folder)}" selected>${escape_html(library_folder)} (not found)</option>`;

    return `
                        <div class="setting-row">
                            <div class="setting-label">Library Folder: ${build_help_icon_html('Only for programs that bring their own libraries (.so files) in a folder of their own, e.g. lib. The commands then look for libraries there first. Most archives do not need it, leave it at None.', 'bundle_library')}</div>
                            <div class="setting-value">
                                <select class="tool-input" data-key="library_folder">
                                    <option value="" ${library_folder ? '' : 'selected'}>None</option>
                                    ${missing_folder_option}
                                    ${build_folder_tree_options(folders, library_folder)}
                                </select>
                            </div>
                        </div>`;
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