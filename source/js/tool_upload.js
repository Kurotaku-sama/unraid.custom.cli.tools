// The upload of tool files: choosing the target folder, the upload queue, the chunks and cancelling.
// What happens with an upload that waits for a decision is in tool_upload_decisions.js.

// Request body limit used when the server's own limit cannot be fetched, safely below php's default post_max_size
const upload_fallback_limit_bytes = 2 * 1024 * 1024;

// Largest request body the server accepts, fetched once before the first upload of this page, null until then
let upload_request_limit_bytes = null;

// How often a chunk is sent again after a lost connection before the upload is given up
const upload_chunk_max_attempts = 3;

// Every running upload by its list item id, the cancel button reaches the upload's state through it
const active_uploads = new Map();

// Uploads waiting for their turn, processed strictly one after another in the order they were added
const upload_queue = [];

// True while process_upload_queue() works through the queue, prevents a second parallel worker
let upload_queue_running = false;

// Files waiting for a folder choice by selector id, released as soon as the choice is made or dismissed
const pending_path_selections = new Map();

// Loads uploads still pending a decision (failed file check, archive choice or another version of a tool) from the temp
// dir and renders their ui
async function load_pending_uploads() {
    const upload_list = document.getElementById('upload-list');
    if (!upload_list) return;

    upload_list.textContent = '';

    try {
        const data = await post_action('web_tool_upload_actions', {
            action: 'get_pending_uploads'
        });

        if (!data.success || !data.pending?.length) return; // Nothing pending, leave the list empty

        data.pending.forEach((file, index) => {
            upload_list.insertAdjacentHTML('beforeend', `
                <div class="upload-item">
                    <span>${escape_html(file.file_name)}</span>
                    <span class="status upload-status" id="pending-status-${index}"></span>
                </div>
            `);

            const status_el = document.getElementById(`pending-status-${index}`);
            const target_path = file.target_path ?? cfg_cct['tools_directories'][0];

            if (file.status === 'archive')
                render_archive_choice_ui(status_el, file.temp_file, target_path, file.replace_candidates || []);
            else if (file.status === 'version')
                render_version_choice_ui(status_el, file.temp_file, target_path, file.version_candidates || []);
            else
                render_mismatch_ui(status_el, file.temp_file, target_path, file.system_arch, file.file_info);
        });

        toggle_list_title();
    } catch (error) {
        console.error(`[${plugin_name}] Error loading pending uploads:`, error);
    }
}

// Shows or hides the upload section title based on whether items are present
function toggle_list_title(show = false) {
    const upload_list = document.getElementById('upload-list');
    const title_el = document.getElementById('current-upload-title');

    if (!upload_list || !title_el) return;

    if (show || upload_list.children.length > 0)
        title_el.style.display = 'block';
    else
        title_el.style.display = 'none';
}

// Opens the hidden file input dialog
function trigger_file_input() {
    document.getElementById('file-input').click();
}

// Visual feedback when dragging over the drop zone
function handle_drag_over(event) {
    event.preventDefault();
    event.currentTarget.classList.add('dragover');
}

// Removes drag-over visual feedback when cursor leaves drop zone
function handle_drag_leave(event) {
    event.currentTarget.classList.remove('dragover');
}

// Handles file drop on the drop zone, folders are rejected since dataTransfer.files
// would otherwise pass them through as empty, broken file entries
function handle_drop(event) {
    event.preventDefault();
    event.currentTarget.classList.remove('dragover');

    const items = event.dataTransfer.items;
    const valid_files = [];

    if (items)
        for (let i = 0; i < items.length; i++) {
            // webkitGetAsEntry lets us check isDirectory before pulling out the actual file
            const entry = items[i].webkitGetAsEntry ? items[i].webkitGetAsEntry() : null;

            if (entry && entry.isDirectory)
                continue; // Skip folders entirely

            const file = items[i].getAsFile();
            if (file)
                valid_files.push(file);
        }
    else
        // Fallback for browsers without DataTransferItemList support
        for (let i = 0; i < event.dataTransfer.files.length; i++)
            valid_files.push(event.dataTransfer.files[i]);

    if (valid_files.length > 0)
        process_files(valid_files);
}

// Handles file selection via the file dialog
function handle_file_select(event) {
    // Copied first, resetting the input below empties the live file list
    const files = Array.from(event.target.files);

    // Reset so choosing the same file again fires the change event again
    event.target.value = '';

    process_files(files);
}

// Shows the drop zone while at least one tool folder is reachable, otherwise a hint why nothing can be uploaded.
// Runs on page load and whenever the Folder Settings reload the configured folders.
function update_upload_availability() {
    const warning_el = document.getElementById('upload-warning');
    const container_el = document.getElementById('upload-container');
    if (!warning_el || !container_el) return;

    let warning_html = '';

    if (!cfg_cct['tools_directories'].length)
        warning_html = '<strong>No tool folders configured yet.</strong> Go to the <strong>Settings</strong> tab and click <strong>Add Tool Folder</strong> under <strong>Folder Settings</strong> to upload tools.';
    else if (!cfg_cct['reachable_directories'].length)
        warning_html = '<strong>Upload disabled:</strong> None of the tool folders is reachable right now. Start the array or mount the disk of a folder.';

    replace_html(document.getElementById('upload-warning-text'), warning_html);
    warning_el.hidden = warning_html === '';
    container_el.hidden = warning_html !== '';
}

// Decides the target folder of every file, an existing file always stays in the folder it already lives in
function process_files(files) {
    const upload_list = document.getElementById('upload-list');

    // Only folders whose disk is mounted right now take uploads
    const reachable_dirs = cfg_cct['reachable_directories'];

    for (const file of files) {
        // Every reachable folder that already holds a tool of exactly this file name, read from the list items.
        // A file that only exists in unreachable folders is refused, a new copy elsewhere would be a duplicate.
        const existing_dirs = [];
        let exists_unreachable = false;

        for (const item of document.querySelectorAll('#tool-list .tool-item')) {
            if (item.dataset.filename !== file.name)
                continue;

            if (!reachable_dirs.includes(item.dataset.path))
                exists_unreachable = true;
            else if (!existing_dirs.includes(item.dataset.path))
                existing_dirs.push(item.dataset.path);
        }

        // The file exists in one folder, the upload replaces it right there
        if (existing_dirs.length === 1)
            upload_tool(file, existing_dirs[0]);
        // Several folders hold it, only those are offered and the person picks the one to replace
        else if (existing_dirs.length > 1)
            show_path_selector([file], existing_dirs, 'exists in several folders, choose the one to replace');
        else if (exists_unreachable) {
            const html = `
                <div class="upload-item">
                    <span>${escape_html(file.name)}</span>
                    <span class="status status-error">⚠️ Exists in a tool folder that is not reachable right now, start the array or mount its disk.</span>
                </div>`;

            upload_list.insertAdjacentHTML('afterbegin', html);
            toggle_list_title(true);
        }
        // A new file with several reachable folders, the person picks one
        else if (reachable_dirs.length > 1)
            show_path_selector([file], reachable_dirs);
        else
            upload_tool(file, reachable_dirs[0]);
    }
}

// Shows a directory selector for a file, the first path is pre-selected
function show_path_selector(files, directories, hint_text = '') {
    const upload_list = document.getElementById('upload-list');
    if (!upload_list) return;

    const options_html = directories
        .map((dir, index) => `<option value="${escape_html(dir)}" ${index === 0 ? 'selected' : ''}>${escape_html(dir)}</option>`)
        .join('');

    const selector_id = `path-selector-${Date.now()}-${Math.random().toString(36).slice(2)}`;
    const hint_html = hint_text ? ` (${escape_html(hint_text)})` : '';

    upload_list.insertAdjacentHTML('afterbegin', `
        <div class="upload-item path-selector-item" id="${selector_id}">
            <div class="path-selector-warning">
                <i class="fa fa-exclamation-triangle"></i>
                ${escape_html(files[0].name)}${hint_html}
            </div>
            <div class="path-selector-controls">
                <select class="path-selector-select">
                    ${options_html}
                </select>
                <input type="button" value="Upload Here" onclick="confirm_path_selection('${selector_id}')">
                <input type="button" value="Cancel" onclick="cancel_path_selection('${selector_id}')">
            </div>
        </div>
    `);

    pending_path_selections.set(selector_id, files);
    toggle_list_title(true);
}

// Confirms the selected target path and starts the upload for all pending files
function confirm_path_selection(selector_id) {
    const selector_el = document.getElementById(selector_id);
    const files = pending_path_selections.get(selector_id);
    if (!selector_el || !files) return;

    const target = selector_el.querySelector('.path-selector-select').value;
    selector_el.remove();
    pending_path_selections.delete(selector_id);

    for (const file of files)
        upload_tool(file, target);

    toggle_list_title();
}

// Removes a path selector row without uploading, also releases its pending files
// so the discarded File objects can actually be garbage collected
function cancel_path_selection(selector_id) {
    document.getElementById(selector_id)?.remove();
    pending_path_selections.delete(selector_id);

    toggle_list_title();
}

// Creates the upload list item and puts the file into the upload queue
function upload_tool(file, target_path) {
    const upload_list = document.getElementById('upload-list');
    if (!upload_list) return;

    // Doubles as the upload id, so every attempt gets its own temp folder on the server
    const item_id = `upload-item-${Date.now()}-${Math.random().toString(36).slice(2)}`;

    upload_list.insertAdjacentHTML('beforeend', `
        <div class="upload-item" id="${item_id}">
            <span>${escape_html(file.name)}</span>
            <span class="upload-controls">
                <span class="status upload-status status-pending">Queued</span>
                <button type="button" class="btn-action btn-cancel-upload" onclick="cancel_upload('${item_id}')">Cancel</button>
            </span>
        </div>
    `);

    active_uploads.set(item_id, { cancelled: false, started: false, request: null });
    upload_queue.push({ file, target_path, item_id });

    toggle_list_title(true);
    process_upload_queue();
}

// Works through the upload queue from top to bottom, the next upload starts once the previous one is done
async function process_upload_queue() {
    if (upload_queue_running) return;
    upload_queue_running = true;

    while (upload_queue.length > 0) {
        const { file, target_path, item_id } = upload_queue.shift();
        const upload_state = active_uploads.get(item_id);

        // Cancelled while it was still waiting in the queue
        if (!upload_state || upload_state.cancelled)
            continue;

        upload_state.started = true;
        await send_file_in_chunks(file, target_path, item_id);
    }

    upload_queue_running = false;
}

// Sends the file chunk by chunk, once the final chunk finished the server creates the commands of the tool by itself
async function send_file_in_chunks(file, target_path, upload_id) {
    const upload_state = active_uploads.get(upload_id);
    const item_el = document.getElementById(upload_id);
    const status_el = item_el.querySelector('.status');
    const chunk_size = await get_upload_chunk_size();

    // An empty file still needs one (empty) chunk, so the server creates and validates it
    const total_chunks = Math.max(1, Math.ceil(file.size / chunk_size));

    set_upload_status(status_el, 'pending', '0%');

    try {
        let data = null;

        for (let index = 0; index < total_chunks; index++) {
            if (upload_state.cancelled) return;

            // Byte range for this chunk, capped at the file's actual end
            const start = index * chunk_size;
            const chunk_blob = file.slice(start, Math.min(start + chunk_size, file.size));
            const is_last_chunk = index === total_chunks - 1;

            // Url safe base64 ("-" and "_" instead of "+" and "/"), the form encoding then leaves it untouched
            const base64_data = (await read_blob_as_base64(chunk_blob)).replace(/\+/g, '-').replace(/\//g, '_');

            if (upload_state.cancelled) return;

            // Maps the sent share of the running request onto the whole file, once everything is out
            // the server only validates and moves the file
            const on_progress = share => {
                const sent = Math.min(file.size, start + Math.round(share * chunk_blob.size));

                if (is_last_chunk && share >= 1)
                    status_el.textContent = 'Processing...';
                else
                    status_el.textContent = `${Math.floor((sent / Math.max(1, file.size)) * 100)}%`;
            };

            data = await post_upload_chunk({
                action: 'upload_chunk',
                file_name: file.name,
                chunk_index: index,
                total_chunks: total_chunks,
                chunk_offset: start,
                total_size: file.size,
                target_path: target_path,
                upload_id: upload_id,
                binary_data: base64_data
            }, upload_state, is_last_chunk ? 1 : upload_chunk_max_attempts, on_progress);

            // Request itself was rejected server side, stop chunking and show the reason
            if (!data.success) {
                set_upload_status(status_el, 'error', data.error || 'Upload failed.');
                return;
            }
        }

        // Last chunk finished, the server already validated it and either moved the file or asks for a decision
        // Every other status waits for the person: a failed file check, another version of an installed tool
        // (replace it or keep both) or an archive (a new tool bundle or the update of one)
        if (data.status === 'ok') {
            set_upload_status(status_el, 'ok', '✅ Finished!');
            show_sync_warnings(data.sync_errors);
            load_tool_list();
        } else if (data.status === 'mismatch')
            render_mismatch_ui(status_el, data.temp_file, target_path, data.system_arch, data.file_info);
        else if (data.status === 'version')
            render_version_choice_ui(status_el, data.temp_file, target_path, data.version_candidates || []);
        else if (data.status === 'archive')
            render_archive_choice_ui(status_el, data.temp_file, target_path, data.replace_candidates || []);
    } catch (error) {
        // The abort of a cancelled upload ends up here as well, that one is already displayed as cancelled
        if (upload_state.cancelled) return;

        console.error(`[${plugin_name}] Chunk upload error:`, error);
        set_upload_status(status_el, 'error', `Upload failed: ${get_error_message(error)}`);
    } finally {
        // The upload stays cancellable until the server answered its last request, a request still waiting
        // in the browser's connection queue (e.g. a small single chunk file) can therefore be cancelled as well
        item_el.querySelector('.btn-cancel-upload')?.remove();
        active_uploads.delete(upload_id);
    }
}

// Returns the raw chunk size for the server's request limit, the limit is fetched only once per page,
// 10% of it (at most 1 MB) stay reserved for the form fields, the rest carries the base64 encoded chunk
async function get_upload_chunk_size() {
    let limit = upload_request_limit_bytes;

    if (limit === null)
        try {
            const data = await post_action('web_tool_upload_actions', { action: 'get_upload_limit' });
            limit = data.success && data.limit > 0 ? data.limit : upload_fallback_limit_bytes;
            upload_request_limit_bytes = limit;
        } catch (error) {
            // Not cached, the next upload asks the server again
            console.error(`[${plugin_name}] Could not fetch the upload limit:`, error);
            limit = upload_fallback_limit_bytes;
        }

    const reserve = Math.min(limit * 0.1, 1024 * 1024);

    // Base64 turns every 3 bytes into 4 characters, so only three quarters of the usable space is file data
    return Math.max(64 * 1024, Math.floor(((limit - reserve) * 3) / 4));
}

// Posts one chunk as a urlencoded form through a plain XMLHttpRequest. Unraid's nginx auth subrequest hangs on
// multipart bodies and jQuery's CSRF prefilter offers no upload progress. The request is kept in upload_state,
// so a cancel can abort it. on_progress receives the share of the request body sent so far (0 to 1).
// A lost connection is retried, the server writes every chunk at its exact offset and a repeat only overwrites itself.
async function post_upload_chunk(fields, upload_state, max_attempts, on_progress) {
    // Unraid rejects every post without its CSRF token, it travels as a normal form field
    const body = new URLSearchParams({ ...fields, csrf_token: csrf_token }).toString();

    for (let attempt = 1; ; attempt++)
        try {
            const response_text = await new Promise((resolve, reject) => {
                const xhr = new XMLHttpRequest();

                xhr.open('POST', `/plugins/${plugin}/php/web_tool_upload_actions.php`);
                xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');

                xhr.upload.onprogress = event => {
                    if (event.lengthComputable)
                        on_progress(event.loaded / Math.max(1, event.total));
                };
                xhr.onload = () => {
                    if (xhr.status >= 200 && xhr.status < 300)
                        resolve(xhr.responseText);
                    else
                        reject(new Error(`HTTP ${xhr.status} ${xhr.statusText}`.trim()));
                };
                xhr.onerror = () => reject(new Error('The server could not be reached.'));
                xhr.onabort = () => reject(new Error('Upload aborted.'));

                upload_state.request = xhr;
                xhr.send(body);
            });

            return JSON.parse(response_text);
        } catch (error) {
            // A cancelled upload and an unreadable answer are final, only a failed request is worth another try
            if (upload_state.cancelled || attempt >= max_attempts || error instanceof SyntaxError)
                throw error;

            await new Promise(resolve => setTimeout(resolve, attempt * 1000));
        }
}

// Sets the color and text of an upload status element, status_type is pending, ok, error or neutral
function set_upload_status(status_el, status_type, text) {
    status_el.classList.remove('status-pending', 'status-ok', 'status-error', 'status-neutral');
    status_el.classList.add(`status-${status_type}`);
    status_el.textContent = text;
}

// Aborts a running upload and removes what the server already received of it
async function cancel_upload(item_id) {
    const upload_state = active_uploads.get(item_id);
    if (!upload_state) return;

    upload_state.cancelled = true;
    upload_state.request?.abort();

    const item_el = document.getElementById(item_id);
    if (item_el) {
        item_el.querySelector('.btn-cancel-upload')?.remove();
        set_upload_status(item_el.querySelector('.status'), 'neutral', '🚫 Cancelled');
    }

    // A queued upload never reached the server, dropping it from the queue is all that is left to do
    if (!upload_state.started) {
        const queue_index = upload_queue.findIndex(entry => entry.item_id === item_id);
        if (queue_index !== -1)
            upload_queue.splice(queue_index, 1);

        active_uploads.delete(item_id);
        return;
    }

    try {
        await post_action('web_tool_upload_actions', {
            action: 'cancel_upload',
            upload_id: item_id
        });
    } catch (error) {
        console.error(`[${plugin_name}] Error cancelling upload:`, error);
    }

    // A cancel that arrives while the server already finalizes can come too late, the reloaded list shows the real result
    load_tool_list();
}