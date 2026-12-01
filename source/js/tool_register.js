// Registering a file or folder that was copied into a tool folder by hand, the Register button of its item.
// It becomes a tool like an upload or an extracted archive, or the new version of a registered tool.

// Registers one file or folder. When its name matches a registered tool without the version numbers, a dialog
// asks whether it is a new tool or the new version of that one.
async function register_tool(button, filename) {
    const current_dir = button.closest('.tool-details').querySelector('.tool-origin-dir').value;
    button.disabled = true;

    try {
        const options = await post_action('web_tool_list_actions', {
            action: 'get_register_options',
            file_name: filename,
            target_path: current_dir
        });

        if (!options.success) {
            button.disabled = false;

            if (options.conflict)
                show_conflict_dialog(options.error);
            else
                swal2.fire({ title: "Error", text: options.error || "Could not register the tool.", icon: "error" });

            return;
        }

        // Without a matching tool it is registered as a new one right away
        let choice = { replace_name: '', delete_old: false };

        if (options.candidates.length > 0) {
            choice = await ask_register_choice(filename, options.is_folder, options.candidates);

            if (choice === null) {
                button.disabled = false;
                return;
            }
        }

        const data = await post_action('web_tool_list_actions', {
            action: 'register_tool',
            file_name: filename,
            target_path: current_dir,
            replace_name: choice.replace_name,
            delete_old: choice.delete_old ? 'true' : 'false'
        });

        if (!data.success) {
            button.disabled = false;

            if (data.conflict)
                show_conflict_dialog(data.error);
            else
                swal2.fire({ title: "Error", text: data.error || "Could not register the tool.", icon: "error" });

            return;
        }

        // Every issue goes into one dialog, a second one would replace it
        const removed_commands = data.removed_commands || [];
        const issues = [
            removed_commands.length > 0 ? `These commands were removed, their program is missing in the new version:\n${removed_commands.join("\n")}` : '',
            (data.problems || []).join("\n"),
            (data.sync_errors || []).join("\n"),
            (data.warnings || []).join("\n")
        ].filter(Boolean);

        if (issues.length > 0)
            swal2.fire({ title: "Registered With Issues", text: issues.join("\n\n"), icon: "warning" });
        else
            toast2.fire({ title: "Tool registered", icon: "success" });

        // The item now shows the settings of the registered tool, a kept old version appears as unregistered
        load_tool_list();
    } catch (error) {
        button.disabled = false;
        show_request_error(error);
    }
}

// Asks whether a file or folder is a new tool or the new version of one of the matching tools.
// Returns { replace_name, delete_old } or null when the dialog was cancelled.
async function ask_register_choice(filename, is_folder, candidates) {
    const kind = is_folder ? 'folder' : 'file';
    const comparison_texts = { '1': 'newer', '-1': 'older', '0': 'same version' };

    // The first matching tool is preselected, a new version is the usual reason to copy something in
    const candidate_options_html = candidates.map((candidate, index) => {
        const comparison_text = comparison_texts[String(candidate.comparison)] || '';
        const versions = candidate.old_version && candidate.new_version ? ` (${candidate.old_version} → ${candidate.new_version}, ${comparison_text})` : '';

        return `
            <label class="register-option">
                <input type="radio" name="register-choice" value="${escape_html(candidate.name)}" ${index === 0 ? 'checked' : ''}>
                New version of <strong>${escape_html(candidate.name)}</strong>${escape_html(versions)}
            </label>`;
    }).join('');

    const answer = await swal2.fire({
        title: "Register",
        html: `
            <div class="register-options">
                <p>The ${kind} <strong>${escape_html(filename)}</strong> looks like another version of a registered tool.</p>
                ${candidate_options_html}
                <label class="register-option">
                    <input type="radio" name="register-choice" value="">
                    Register as a new tool
                </label>
                <label class="register-option register-delete-old">
                    <input type="checkbox" class="register-delete-old-checkbox" checked>
                    Delete the old ${kind} (only for a new version, the tool keeps every setting)
                </label>
            </div>`,
        showCancelButton: true,
        confirmButtonText: "Register",
        preConfirm: () => {
            const container = swal2.getHtmlContainer();
            const selected = container.querySelector('input[name="register-choice"]:checked');

            return {
                replace_name: selected ? selected.value : '',
                delete_old: container.querySelector('.register-delete-old-checkbox').checked
            };
        }
    });

    return answer.isConfirmed ? answer.value : null;
}