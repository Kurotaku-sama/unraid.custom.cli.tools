// Uploads that wait for the person's decision: a failed file check, another version of an installed tool or an archive.
// They share the endpoint of tool_upload.js.

// Renders the file validation warning ui, lets the user force add the file or delete it
function render_mismatch_ui(element, temp_file, target_path, system_arch, file_info) {
    element.classList.remove('status-pending');
    element.classList.add('status-error');

    const html = `
        <div class="mismatch-warning">⚠️ Warning!</div>
        <div class="mismatch-details">
            System: ${escape_html(system_arch)}<br>
            File: ${escape_html(file_info)}
        </div>
        <div class="decision-buttons">
            <button class="btn-action btn-keep">Add anyway</button>
            <button class="btn-action btn-delete">Delete</button>
        </div>
    `;

    replace_html(element, html);

    element.querySelector('.btn-keep').onclick = () =>
        handle_mismatch_decision(temp_file, target_path, 'keep', element);

    element.querySelector('.btn-delete').onclick = () =>
        handle_mismatch_decision(temp_file, target_path, 'delete', element);
}

// Handles the mismatch decision, either force moves the file to the target path or deletes it
async function handle_mismatch_decision(temp_file, target_path, decision, el) {
    el.textContent = 'Processing...';

    try {
        const data = await post_action('web_tool_upload_actions', {
            action: 'confirm_mismatch',
            temp_file: temp_file,
            target_path: target_path,
            decision: decision
        });

        if (!data.success)
            el.textContent = data.error || 'Could not process the file.';
        else if (decision === 'keep') {
            el.classList.replace('status-error', 'status-ok');
            el.textContent = '✅ Added (forced)';
            show_sync_warnings(data.sync_errors);
            load_tool_list();
        } else {
            el.classList.replace('status-error', 'status-neutral');
            el.textContent = '🗑️ Deleted';
        }

        toggle_list_title();
    } catch (error) {
        el.textContent = `Error: ${get_error_message(error)}`;
    }
}

// Renders the choice for an uploaded file that is another version of an installed tool: replace that tool (an upgrade
// or a downgrade, the label tells which), add the file as a tool of its own next to it, or delete the upload
// The candidates are looked up again on a page reload, when the other version was removed in the meantime only adding
// and deleting are left
function render_version_choice_ui(element, temp_file, target_path, candidates) {
    element.classList.remove('status-pending', 'status-error');
    element.classList.add('status-neutral');

    const candidate_options = candidates
        .map(candidate => `<option value="${escape_html(candidate.name)}">${escape_html(get_replace_candidate_label(candidate))}</option>`)
        .join('');

    const replace_row_html = candidates.length === 0 ? '' : `
        <div class="archive-replace-row">
            <select class="version-replace-select">${candidate_options}</select>
            <button class="btn-action btn-replace-version">Replace</button>
        </div>
    `;

    const details_text = candidates.length === 0
        ? 'The other version of this tool is gone. Add this file as a tool?'
        : 'Another version of this tool is installed. Replace it (it keeps its settings), or add this file as a separate tool?';

    const html = `
        <div class="mismatch-warning">🔄 Another Version</div>
        <div class="mismatch-details">${escape_html(details_text)}</div>
        ${replace_row_html}
        <div class="decision-buttons">
            <button class="btn-action btn-add-version">Add as New Tool</button>
            <button class="btn-action btn-delete">Delete</button>
        </div>
    `;

    replace_html(element, html);

    const replace_button = element.querySelector('.btn-replace-version');
    if (replace_button)
        replace_button.onclick = () => {
            const replace_name = element.querySelector('.version-replace-select').value;
            handle_version_decision(temp_file, target_path, 'replace', element, replace_name);
        };

    element.querySelector('.btn-add-version').onclick = () =>
        handle_version_decision(temp_file, target_path, 'new', element);

    element.querySelector('.btn-delete').onclick = () =>
        handle_version_decision(temp_file, target_path, 'delete', element);
}

// Describes a tool bundle the upload could replace, with both versions and whether the upload is newer
function get_replace_candidate_label(candidate) {
    if (!candidate.old_version || !candidate.new_version)
        return candidate.name;

    const comparison_text = candidate.comparison > 0 ? 'newer' : (candidate.comparison < 0 ? 'older' : 'same version');
    return `${candidate.name} (${candidate.old_version} → ${candidate.new_version}, ${comparison_text})`;
}

// Sends the choice for an uploaded file that is another version of an installed tool
async function handle_version_decision(temp_file, target_path, decision, el, replace_name = '') {
    el.textContent = 'Processing...';

    try {
        const data = await post_action('web_tool_upload_actions', {
            action: 'confirm_version',
            temp_file: temp_file,
            target_path: target_path,
            decision: decision,
            replace_name: replace_name
        });

        if (!data.success)
            set_upload_status(el, 'error', data.error || 'Could not process the file.');
        else if (decision === 'replace') {
            set_upload_status(el, 'ok', `✅ Replaced ${data.replaced_name}`);
            show_sync_warnings(data.sync_errors);
            load_tool_list();
        } else if (decision === 'new') {
            set_upload_status(el, 'ok', '✅ Added as new tool');
            show_sync_warnings(data.sync_errors);
            load_tool_list();
        } else
            set_upload_status(el, 'neutral', '🗑️ Deleted');

        toggle_list_title();
    } catch (error) {
        set_upload_status(el, 'error', `Error: ${get_error_message(error)}`);
    }
}

// Renders the choice for an uploaded archive: extract it as an update of an existing tool bundle, as a new tool bundle
// or delete it. Tool bundles whose name matches apart from the version numbers are offered directly, every archive
// tool of the folder can be chosen through the dialog of "Update Another Tool..."
function render_archive_choice_ui(element, temp_file, target_path, all_candidates) {
    element.classList.remove('status-pending', 'status-error');
    element.classList.add('status-neutral');

    const replace_candidates = all_candidates.filter(candidate => candidate.is_match);

    const candidate_options = replace_candidates
        .map(candidate => `<option value="${escape_html(candidate.name)}">${escape_html(get_replace_candidate_label(candidate))}</option>`)
        .join('');

    const replace_row_html = replace_candidates.length === 0 ? '' : `
        <div class="archive-replace-row">
            <select class="archive-replace-select">${candidate_options}</select>
            <button class="btn-action btn-extract-update">Extract as Update</button>
        </div>
    `;

    const details_text = replace_candidates.length === 0
        ? 'Extract it as a tool bundle?'
        : 'Another version of this tool bundle is installed. Replace it, or extract this one as a separate tool bundle?';

    const html = `
        <div class="mismatch-warning">📦 Archive</div>
        <div class="mismatch-details">${escape_html(details_text)}</div>
        ${replace_row_html}
        <div class="decision-buttons">
            <button class="btn-action btn-extract">Extract as New Tool Bundle</button>
            ${all_candidates.length > 0 ? '<button class="btn-action btn-extract-other">Update Another Tool...</button>' : ''}
            <button class="btn-action btn-delete">Delete</button>
        </div>
    `;

    replace_html(element, html);

    const update_button = element.querySelector('.btn-extract-update');
    if (update_button)
        update_button.onclick = () => {
            const replace_name = element.querySelector('.archive-replace-select').value;
            handle_archive_decision(temp_file, target_path, 'extract', element, replace_name);
        };

    element.querySelector('.btn-extract').onclick = () =>
        handle_archive_decision(temp_file, target_path, 'extract', element);

    const other_button = element.querySelector('.btn-extract-other');
    if (other_button)
        other_button.onclick = () => open_archive_replace_dialog(temp_file, target_path, all_candidates, element);

    element.querySelector('.btn-delete').onclick = () =>
        handle_archive_decision(temp_file, target_path, 'delete', element);
}

// Opens a dialog with every tool bundle of the target folder, the most similar names first, and extracts the archive
// as an update of the chosen one. Covers archives whose name changes beyond its version numbers between versions
async function open_archive_replace_dialog(temp_file, target_path, replace_candidates, status_el) {
    const items_html = replace_candidates.map((candidate, index) => {
        const archive_text = candidate.archive_file ? `<br><small>From: ${escape_html(candidate.archive_file)}</small>` : '';

        return `
                <label class="swal-archive-replace-item">
                    <input type="radio" name="swal-archive-replace" value="${escape_html(candidate.name)}" ${index === 0 ? 'checked' : ''}>
                    <span>${escape_html(get_replace_candidate_label(candidate))} <small>(${candidate.similarity}% similar)</small>${archive_text}</span>
                </label>`;
    }).join('');

    const answer = await swal2.fire({
        title: "Update Which Tool?",
        html: `<div class="swal-archive-replace-list">${items_html}</div>`,
        showCancelButton: true,
        confirmButtonText: "Extract as Update",
        cancelButtonText: "Cancel",
        // The chosen tool is read before the dialog leaves the page
        preConfirm: () => document.querySelector('.swal-archive-replace-list input[name="swal-archive-replace"]:checked')?.value
    });

    if (answer.isConfirmed && answer.value)
        handle_archive_decision(temp_file, target_path, 'extract', status_el, answer.value);
}

// Sends the choice for an uploaded archive, extracting a large archive can take a while
// replace_name names the tool bundle this archive is a new version of, empty for a new tool bundle
async function handle_archive_decision(temp_file, target_path, decision, el, replace_name = '') {
    el.textContent = decision === 'extract' ? 'Extracting...' : 'Processing...';

    try {
        const data = await post_action('web_tool_upload_actions', {
            action: 'confirm_archive',
            temp_file: temp_file,
            target_path: target_path,
            decision: decision,
            replace_name: replace_name
        });

        if (!data.success)
            set_upload_status(el, 'error', data.error || 'Could not process the archive.');
        else if (decision === 'extract') {
            const replaced_text = data.replaced ? ', the previous version was replaced' : '';
            set_upload_status(el, 'ok', `✅ Extracted as ${data.folder_name}${replaced_text}`);

            // Commands whose program is gone in the new version were removed, the person learns which ones
            const removed_notes = (data.removed_commands || []).map(command => `Removed the command ${command}, its program no longer exists in the new version.`);
            const issues = [...(data.sync_errors || []), ...removed_notes, ...(data.warnings || [])];

            // Commands that could not be linked and programs that will not run here (missing libraries or interpreters)
            if (issues.length > 0)
                swal2.fire({ title: "Tool Bundle Warnings", text: issues.join("\n\n"), icon: "warning" });
            load_tool_list();
        } else
            set_upload_status(el, 'neutral', '🗑️ Deleted');

        toggle_list_title();
    } catch (error) {
        set_upload_status(el, 'error', `Error: ${get_error_message(error)}`);
    }
}