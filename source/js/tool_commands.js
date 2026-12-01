// The command rows of a tool inside the tool list, shared by tools and tool bundles.
// A tool runs itself under every name, so its rows only hold a name.
// A tool bundle also names the program inside its folder that each command starts.

// The command list with its rows, the Add Command button and the hidden field that holds the rows as JSON.
// executables is the list of programs found in a bundle folder, null for a tool.
function build_tool_commands_html(commands, executables) {
    const rows_html = commands.map(command => build_tool_command_row_html(command, executables)).join('');
    const executables_attribute = executables ? `data-executables="${escape_html(JSON.stringify(executables))}"` : '';

    return `
                                <div class="tool-commands" ${executables_attribute}>
                                    <div class="tool-command-rows">${rows_html}</div>
                                    <input type="button" value="Add Command" onclick="add_tool_command_row(this)">
                                    <textarea class="tool-input tool-commands-value" data-key="commands" hidden>${escape_html(JSON.stringify(commands))}</textarea>
                                </div>`;
}

// One row of the command list: its name, for a tool bundle the program it starts, and a remove icon.
// The dropdown offers Unset, the custom entry and every program found in the folder. A path that is not in the list
// (deeper than the search goes, or no program the search recognizes) selects the custom entry and its text field.
function build_tool_command_row_html(command, executables) {
    const name_html = `<input type="text" class="tool-command-name" value="${escape_html(command.name)}" placeholder="Command" oninput="filter_tool_command_name(this)">`;
    const remove_html = '<i class="fa fa-times tool-command-remove" title="Remove command" onclick="remove_tool_command_row(this)"></i>';

    if (!executables)
        return `
                                    <div class="tool-command-row">
                                        ${name_html}
                                        ${remove_html}
                                    </div>`;

    const is_custom = !!command.path && !executables.some(executable => executable.path === command.path);
    let program_options = '';

    for (const executable of executables) {
        // The hints tell scripts and files without the executable bit apart from plain programs
        const hints = [
            executable.kind === 'script' ? 'script' : '',
            executable.executable ? '' : 'not executable'
        ].filter(Boolean).join(', ');
        const label = hints ? `${executable.path} (${hints})` : executable.path;
        const selected = executable.path === command.path ? 'selected' : '';

        program_options = `${program_options}<option value="${escape_html(executable.path)}" ${selected}>${escape_html(label)}</option>`;
    }

    return `
                                    <div class="tool-command-row">
                                        ${name_html}
                                        <select class="tool-command-path" onchange="change_tool_command_path(this)">
                                            <option value="" ${command.path ? '' : 'selected'}>Unset</option>
                                            <option value="" data-custom="true" ${is_custom ? 'selected' : ''}>Custom path...</option>
                                            ${program_options}
                                        </select>
                                        <input type="text" class="tool-command-custom" value="${is_custom ? escape_html(command.path) : ''}" placeholder="Path inside the folder, e.g. bin/tool" oninput="sync_tool_commands(this)" style="${is_custom ? '' : 'display: none;'}">
                                        ${remove_html}
                                    </div>`;
}

// Reads the programs of a bundle folder from the list, null for a tool
function get_container_executables(container) {
    if (container.dataset.executables === undefined)
        return null;

    return JSON.parse(container.dataset.executables || '[]');
}

function add_tool_command_row(button) {
    const container = button.closest('.tool-commands');
    const executables = get_container_executables(container);
    const html = build_tool_command_row_html({ name: '', path: '' }, executables);

    container.querySelector('.tool-command-rows').insertAdjacentHTML('beforeend', html);
    sync_tool_commands(container);
    container.querySelector('.tool-command-row:last-child .tool-command-name').focus();
}

function remove_tool_command_row(icon_el) {
    const container = icon_el.closest('.tool-commands');

    icon_el.closest('.tool-command-row').remove();
    sync_tool_commands(container);
}

// Keeps only the characters a command name may contain, then stores the rows
function filter_tool_command_name(input_el) {
    // The u flag makes the \p{...} classes work: L letters, M combining marks, N numbers
    strip_input_characters(input_el, /[^\p{L}\p{M}\p{N}_\-]/gu);
    sync_tool_commands(input_el);
}

// Shows the text field of a row while its dropdown is set to the custom entry, then stores the rows
function change_tool_command_path(select_el) {
    const custom_input = select_el.closest('.tool-command-row').querySelector('.tool-command-custom');
    const is_custom = is_custom_path_selected(select_el);

    custom_input.style.display = is_custom ? '' : 'none';

    if (is_custom)
        custom_input.focus();

    sync_tool_commands(select_el);
}

function is_custom_path_selected(select_el) {
    return select_el.selectedOptions[0]?.dataset.custom === 'true';
}

// Writes the command rows into their hidden field as JSON. Incomplete rows are kept as well,
// so a list reload restores exactly what the person typed.
function sync_tool_commands(element) {
    const container = element.closest('.tool-commands');
    if (!container)
        return;

    // A row without a dropdown belongs to a tool and has only a name.
    // A row set to the custom entry takes its path from its own text field.
    const commands = Array.from(container.querySelectorAll('.tool-command-row'), row => {
        const name = row.querySelector('.tool-command-name').value.trim();
        const path_select = row.querySelector('.tool-command-path');

        if (!path_select)
            return { name: name };

        const custom_path = row.querySelector('.tool-command-custom').value.trim();
        const path = is_custom_path_selected(path_select) ? custom_path : path_select.value;

        return { name: name, path: path };
    });

    container.querySelector('.tool-commands-value').value = JSON.stringify(commands);
}

// Rebuilds the command rows from their hidden field, used after a list reload restored unsaved rows
function restore_tool_command_rows(value_input) {
    const container = value_input.closest('.tool-commands');
    if (!container)
        return;

    let commands = [];

    try {
        commands = JSON.parse(value_input.value);
    } catch (error) {
        return;
    }

    const executables = get_container_executables(container);
    const rows_html = (Array.isArray(commands) ? commands : []).map(command => build_tool_command_row_html(command, executables));

    replace_html(container.querySelector('.tool-command-rows'), rows_html.join(''));
}