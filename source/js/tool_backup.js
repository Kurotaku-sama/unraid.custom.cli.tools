// Triggers a direct browser download of the tools.json + tags.json + commands.json backup zip
function export_tools_backup() {
    window.location.href = `/plugins/${plugin}/php/web_tool_backup_actions.php?action=export`;
}

// Opens the hidden file input used to pick a backup zip for import
function trigger_backup_import() {
    document.getElementById('backup-import-input').click();
}

// Asks for confirmation before the selected backup overwrites the current configuration
async function import_tools_backup(event) {
    const file = event.target.files[0];

    // Reset the input so selecting the same file again still triggers a change event
    event.target.value = '';

    if (!file) return;

    const answer = await swal2.fire({
        title: "Import Backup?",
        text: `"${file.name}" replaces your current tools, custom commands and tags. The backup is checked first, an invalid backup is rejected and changes nothing. Export a backup of the current state first if you are unsure.`,
        icon: "warning",
        showCancelButton: true,
        confirmButtonText: "Yes, import"
    });

    if (!answer.isConfirmed)
        return;

    // The backup goes as base64 in a normal form field, at most 5 MB fit into a single request
    try {
        const base64_data = await read_blob_as_base64(file);

        const data = await post_action('web_tool_backup_actions', {
            action: 'import',
            file_name: file.name,
            binary_data: base64_data
        });

        if (!data.success) {
            swal2.fire({ title: "Import Failed", text: data.error || "Could not import the backup.", icon: "error" });
            return;
        }

        // The links in /usr/bin are already rebuilt by the server, only problems with them are worth a warning
        const sync_errors = data.sync_errors || [];
        const restored_text = `Restored: ${data.restored.join(', ')}.`;

        await swal2.fire({
            title: sync_errors.length > 0 ? "Imported With Warnings" : "Import Successful",
            text: sync_errors.length > 0
                ? `${restored_text}\n\n${sync_errors.join("\n")}\n\nThe page will now reload.`
                : `${restored_text} The page will now reload.`,
            icon: sync_errors.length > 0 ? "warning" : "success"
        });

        location.reload();
    } catch (error) {
        show_request_error(error);
    }
}