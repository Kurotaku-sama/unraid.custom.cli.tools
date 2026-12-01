// The update settings of a tool inside the tool list, the same section for tools and tool bundles.
// The update source decides how a tool is updated, only the rows that belong to it are shown.

// Item keys of the tools whose update settings are open, so they stay open when the list is rebuilt
const open_update_sections = new Set();

// Item keys of the tools whose update scripts are open, kept the same way
const open_update_script_sections = new Set();

// The time limits a script can get in minutes, 0 means no limit.
// The same list as script_timeout_choices in php/helper_update_scripts.php.
const script_timeout_choices = [0, 1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 15, 20, 25, 30, 40, 50, 60];

// Release sources a tool can be updated from, by the name the server stores
const release_update_providers = { github: 'GitHub', gitlab: 'GitLab', forgejo: 'Forgejo', gitea: 'Gitea' };

// The public server of each source, the same as release_default_hosts in php/helper_releases.php.
// A repository there is shown without its domain, one on a self hosted server with it.
const release_default_hosts = { github: 'github.com', gitlab: 'gitlab.com', forgejo: 'codeberg.org', gitea: 'gitea.com' };

// Builds the update section of a tool: a header row with a summary and below it a section that slides open and closed.
// A tool can also update through an update parameter and, as an AppImage with update information,
// through AppImage Update. A tool bundle only updates from releases.
function build_update_section_html(tool) {
    const is_bundle = tool.type === 'bundle';
    const update_provider = tool.update_provider || '';
    const is_release = update_provider in release_update_providers;
    const allows_prerelease = tool.update_prerelease === true;
    const is_update_automatic = tool.update_automatic !== false;
    // The server always sends the choice, only a tool bundle is protected when it is missing
    const skips_running = tool.update_skip_running ?? is_bundle;

    // AppImage Update is only offered while the file brings update information, or when it is already chosen
    const update_sources = { '': 'None' };

    if (!is_bundle)
        update_sources.command = 'Update Parameter';

    if (!is_bundle && (tool.update_info || update_provider === 'appimage'))
        update_sources.appimage = 'AppImage Update';

    Object.assign(update_sources, release_update_providers);

    const source_options = build_select_options_html(update_sources, update_provider);

    // The section is closed by default, its header sums the settings up. A click on it opens the section,
    // only the repository is a link of its own, it opens the project page in a new tab and leaves the section as it is.
    const is_section_open = open_update_sections.has(`${tool.path}|${tool.filename}`);
    const update_source = tool.update_source || '';
    const update_automatic_text = is_update_automatic ? '' : ', automatic updates off';
    let update_summary_html = 'Off';

    // The stored address is "https://host/owner/repo", only owner/repo is the link text
    const source_match = /^https:\/\/([^/]+)\/(.+)$/.exec(update_source);

    if (is_release && source_match) {
        const [, host, repository] = source_match;
        const provider_label = escape_html(release_update_providers[update_provider]);
        const host_text = host !== release_default_hosts[update_provider] ? ` (${escape_html(host)})` : '';
        const repository_link = `<a href="${escape_html(update_source)}" target="_blank" rel="noopener noreferrer" onclick="event.stopPropagation();">${escape_html(repository)}</a>`;
        update_summary_html = `${provider_label}${host_text}: ${repository_link}${update_automatic_text}`;
    } else if (is_release)
        update_summary_html = `${escape_html(release_update_providers[update_provider])}: no repository set${update_automatic_text}`;
    else if (update_provider === 'command')
        update_summary_html = `Update Parameter: ${escape_html(tool.update_param || 'not set')}${update_automatic_text}`;
    else if (update_provider === 'appimage')
        update_summary_html = `AppImage Update${update_automatic_text}`;

    // The update parameter only exists for tools
    let param_rows_html = '';

    if (!is_bundle)
        param_rows_html = `
                        <div class="collapsible-body collapsible-fade update-param-rows ${update_provider === 'command' ? 'expanded' : ''}">
                            <div class="collapsible-content">
                        <div class="setting-row">
                            <div class="setting-label">Update Parameter: ${build_help_icon_html('Arguments that make the tool update itself, the plugin runs the file with them, e.g. --update for yt-dlp.', 'tool_updates')}</div>
                            <div class="setting-value"><input type="text" class="tool-input" data-key="update_param" value="${escape_html(tool.update_param || '')}" oninput="filter_update_param_input(this)"></div>
                        </div>
                            </div>
                        </div>`;

    return `
                        <div class="setting-row summary-row">
                            <div class="setting-label collapsible-header update-section-toggle ${is_section_open ? 'expanded' : ''}" onclick="toggle_update_section(this)">Updates: <i class="fa fa-chevron-right collapsible-arrow"></i></div>
                            <div class="setting-value update-section-summary" onclick="toggle_update_section(this)">${update_summary_html}</div>
                        </div>

                        <div class="collapsible-body collapsible-fade update-section ${is_section_open ? 'expanded' : ''}">
                            <div class="collapsible-content">
                        <div class="setting-row">
                            <div class="setting-label">Update Source: ${build_help_icon_html('How this tool gets new versions. Update Parameter runs the tool with its own update option, AppImage Update follows the update information inside an AppImage, GitHub, GitLab, Forgejo and Gitea download the newest release. None turns updates off.', 'tool_updates')}</div>
                            <div class="setting-value">
                                <select class="tool-input" data-key="update_provider" onchange="change_update_provider(this)">${source_options}</select>
                            </div>
                        </div>
                        ${param_rows_html}

                        <div class="collapsible-body collapsible-fade update-release-rows ${is_release ? 'expanded' : ''}">
                            <div class="collapsible-content">
                        <div class="setting-row">
                            <div class="setting-label">Repository: ${build_help_icon_html('owner/repo for the public server of the source (github.com, gitlab.com, codeberg.org, gitea.com), or the full address of a self hosted server, e.g. https://git.example.com/owner/repo.', 'update_releases')}</div>
                            <div class="setting-value"><input type="text" class="tool-input" data-key="update_source" value="${escape_html(tool.update_source || '')}" placeholder="owner/repo or address"></div>
                        </div>

                        <div class="setting-row">
                            <div class="setting-label">File Pattern: ${build_help_icon_html('Which file of a release is downloaded, a release usually holds files for many systems. # stands for a version number and is usually all you need. * (any text) and ? (one character) are only for special cases.', 'update_releases')}</div>
                            <div class="setting-value"><input type="text" class="tool-input" data-key="update_asset" data-suggested-asset="${escape_html(tool.suggested_asset || '')}" value="${escape_html(tool.update_asset || '')}" placeholder="e.g. tool-#.tar.gz"></div>
                        </div>

                        <div class="setting-row">
                            <div class="setting-label">Allow Pre-Releases: ${build_help_icon_html('Also takes releases marked as pre-release (test versions), on GitLab those with a release date in the future.', 'update_releases')}</div>
                            <div class="setting-value">
                                <select class="tool-input" data-key="update_prerelease">
                                    <option value="false" ${allows_prerelease ? '' : 'selected'}>No</option>
                                    <option value="true" ${allows_prerelease ? 'selected' : ''}>Yes</option>
                                </select>
                            </div>
                        </div>
                            </div>
                        </div>

                        <div class="collapsible-body collapsible-fade update-auto-rows ${update_provider ? 'expanded' : ''}">
                            <div class="collapsible-content">
                        <div class="setting-row">
                            <div class="setting-label">Automatic Updates: ${build_help_icon_html('Yes: the tool is updated by Update All and the scheduled runs. No: it stays on its version (e.g. after a downgrade on purpose), the scheduled runs only mark a newer version and its own Update button still works.', 'update_automatic')}</div>
                            <div class="setting-value">
                                <select class="tool-input" data-key="update_automatic">
                                    <option value="true" ${is_update_automatic ? 'selected' : ''}>Yes</option>
                                    <option value="false" ${is_update_automatic ? '' : 'selected'}>No</option>
                                </select>
                            </div>
                        </div>

                        <div class="setting-row">
                            <div class="setting-label">Skip While Running: ${build_help_icon_html('Yes: while the program of this tool is running, it is not updated, the update is reported as skipped and tried again next time. No: it is updated even while it runs. Yes is the default for tool bundles, whose running programs could miss files they load later. A single file is safe to update while it runs.', 'update_automatic')}</div>
                            <div class="setting-value">
                                <select class="tool-input" data-key="update_skip_running">
                                    <option value="true" ${skips_running ? 'selected' : ''}>Yes</option>
                                    <option value="false" ${skips_running ? '' : 'selected'}>No</option>
                                </select>
                            </div>
                        </div>
                        ${build_update_scripts_html(tool)}
                            </div>
                        </div>
                            </div>
                        </div>`;
}

// Builds the options of a dropdown from value and label pairs, the option of selected_value is selected
function build_select_options_html(options, selected_value) {
    let options_html = '';

    for (const [value, label] of Object.entries(options))
        options_html = `${options_html}<option value="${escape_html(value)}" ${value === selected_value ? 'selected' : ''}>${escape_html(label)}</option>`;

    return options_html;
}

// The pre and post update scripts of a tool, a section of its own inside the update settings, closed by default.
// Its header tells which scripts are set. The choices of a script only show while the script is filled in.
function build_update_scripts_html(tool) {
    const is_section_open = open_update_script_sections.has(`${tool.path}|${tool.filename}`);
    const pre_script = tool.pre_update_script || '';
    const post_script = tool.post_update_script || '';
    const timeout = script_timeout_choices.includes(tool.update_script_timeout) ? tool.update_script_timeout : 5;
    let summary_text = 'None';

    if (pre_script !== '' && post_script !== '')
        summary_text = 'Pre and post script set';
    else if (pre_script !== '')
        summary_text = 'Pre script set';
    else if (post_script !== '')
        summary_text = 'Post script set';

    const failure_options = build_select_options_html(
        { cancel: 'Cancel the update', continue: 'Run the update anyway' },
        tool.pre_update_failure || 'cancel'
    );
    const condition_options = build_select_options_html(
        { always: 'Always', ran: 'Only if the update ran', success: 'Only after a successful update' },
        tool.post_update_condition || 'always'
    );

    // The keys of the timeout options are text, like the value a dropdown sends
    const timeout_labels = {};

    for (const minutes of script_timeout_choices)
        timeout_labels[minutes] = minutes === 0 ? 'None' : `${minutes} ${minutes === 1 ? 'minute' : 'minutes'}`;

    const timeout_options = build_select_options_html(timeout_labels, String(timeout));

    return `
                        <div class="setting-row summary-row">
                            <div class="setting-label collapsible-header update-scripts-toggle ${is_section_open ? 'expanded' : ''}" onclick="toggle_update_scripts_section(this)">Pre/Post Update Scripts (Advanced): <i class="fa fa-chevron-right collapsible-arrow"></i></div>
                            <div class="setting-value update-section-summary" onclick="toggle_update_scripts_section(this)">${escape_html(summary_text)}</div>
                        </div>

                        <div class="collapsible-body collapsible-fade update-scripts-section ${is_section_open ? 'expanded' : ''}">
                            <div class="collapsible-content">
                        <div class="setting-row">
                            <div class="setting-label">Pre Update Script: ${build_help_icon_html('Advanced, most tools do not need it. Runs right before a new version is installed, e.g. to stop a program that uses this tool. One line or a whole script, in bash unless the first line picks another interpreter, e.g. #!/usr/bin/env python3.', 'update_scripts')}</div>
                            <div class="setting-value"><textarea class="tool-input command-textarea" data-key="pre_update_script" maxlength="${command_max_length}" spellcheck="false" placeholder="e.g. /etc/rc.d/rc.myservice stop" oninput="toggle_update_script_rows(this)">${escape_html(pre_script)}</textarea></div>
                        </div>

                        <div class="collapsible-body collapsible-fade pre-script-rows ${pre_script !== '' ? 'expanded' : ''}">
                            <div class="collapsible-content">
                        <div class="setting-row">
                            <div class="setting-label">If Pre Script Fails: ${build_help_icon_html('What happens when the pre update script fails, i.e. ends with an exit code other than 0 or is stopped by its time limit. Cancel the update: the update does not happen, the tool stays on its current version. Run the update anyway: the failure is ignored and the new version is installed.', 'update_scripts_settings')}</div>
                            <div class="setting-value"><select class="tool-input" data-key="pre_update_failure">${failure_options}</select></div>
                        </div>
                            </div>
                        </div>

                        <div class="setting-row">
                            <div class="setting-label">Post Update Script: ${build_help_icon_html('Advanced, most tools do not need it. Runs right after the update, e.g. to start a program again. In Update All and the scheduled runs the next tool already updates while it runs. $CCT_UPDATE_RESULT tells it success, failed or cancelled.', 'update_scripts')}</div>
                            <div class="setting-value"><textarea class="tool-input command-textarea" data-key="post_update_script" maxlength="${command_max_length}" spellcheck="false" placeholder="e.g. /etc/rc.d/rc.myservice start" oninput="toggle_update_script_rows(this)">${escape_html(post_script)}</textarea></div>
                        </div>

                        <div class="collapsible-body collapsible-fade post-script-rows ${post_script !== '' ? 'expanded' : ''}">
                            <div class="collapsible-content">
                        <div class="setting-row">
                            <div class="setting-label">Run Post Script: ${build_help_icon_html('Always: after every update, no matter how it went. Only if the update ran: also after a failed update, but not when the pre script failed and cancelled the update before it began. Only after a successful update: only when the new version is installed.', 'update_scripts_settings')}</div>
                            <div class="setting-value"><select class="tool-input" data-key="post_update_condition">${condition_options}</select></div>
                        </div>
                            </div>
                        </div>

                        <div class="collapsible-body collapsible-fade script-timeout-rows ${pre_script !== '' || post_script !== '' ? 'expanded' : ''}">
                            <div class="collapsible-content">
                        <div class="setting-row">
                            <div class="setting-label">Script Timeout: ${build_help_icon_html('How long each script may run. A script past its time is stopped and counts as failed. None lets a script run forever: a hanging pre update script then holds up every tool after it in Update All, a hanging post update script the end of the run.', 'update_scripts_settings')}</div>
                            <div class="setting-value"><select class="tool-input" data-key="update_script_timeout">${timeout_options}</select></div>
                        </div>
                            </div>
                        </div>
                            </div>
                        </div>`;
}

// Opens or closes the update settings and remembers the state for the next list rebuild
function toggle_update_section(element) {
    const item = element.closest('.tool-item');
    const section = item.querySelector('.update-section');
    const is_open = section.classList.toggle('expanded');

    item.querySelector('.update-section-toggle').classList.toggle('expanded', is_open);

    if (is_open)
        open_update_sections.add(item.dataset.itemKey);
    else
        open_update_sections.delete(item.dataset.itemKey);
}

// Shows the rows that belong to the chosen update source.
// A newly chosen release source starts with the release file suggested from the file name.
function change_update_provider(provider_select) {
    toggle_update_rows(provider_select);

    const asset_input = provider_select.closest('.tool-details-inner').querySelector('.tool-input[data-key="update_asset"]');
    const is_release = provider_select.value in release_update_providers;

    if (is_release && asset_input.value === '' && asset_input.dataset.suggestedAsset)
        asset_input.value = asset_input.dataset.suggestedAsset;
}

// Slides the rows of the chosen update source open and the others closed
function toggle_update_rows(provider_select) {
    const details_inner = provider_select.closest('.tool-details-inner');
    const provider = provider_select.value;
    const param_rows = details_inner.querySelector('.update-param-rows');

    if (param_rows)
        param_rows.classList.toggle('expanded', provider === 'command');

    const is_release = provider in release_update_providers;
    details_inner.querySelector('.update-release-rows').classList.toggle('expanded', is_release);
    details_inner.querySelector('.update-auto-rows').classList.toggle('expanded', provider !== '');
}

// Update arguments allow more characters than names, they are a whole argument string
function filter_update_param_input(input_el) {
    strip_input_characters(input_el, /[^a-zA-Z0-9 _\-.\/=:,]/g);
}

// Opens or closes the update scripts of a tool and remembers the state for the next list rebuild
function toggle_update_scripts_section(element) {
    const item = element.closest('.tool-item');
    const section = item.querySelector('.update-scripts-section');
    const is_open = section.classList.toggle('expanded');

    item.querySelector('.update-scripts-toggle').classList.toggle('expanded', is_open);

    if (!is_open) {
        open_update_script_sections.delete(item.dataset.itemKey);
        return;
    }

    open_update_script_sections.add(item.dataset.itemKey);
    refresh_command_editors(section);
}

// Shows the choices of each script while it is filled in, the time limit while one of them is
function toggle_update_script_rows(textarea) {
    const section = textarea.closest('.update-scripts-section');
    const has_pre = section.querySelector('.tool-input[data-key="pre_update_script"]').value.trim() !== '';
    const has_post = section.querySelector('.tool-input[data-key="post_update_script"]').value.trim() !== '';

    section.querySelector('.pre-script-rows').classList.toggle('expanded', has_pre);
    section.querySelector('.post-script-rows').classList.toggle('expanded', has_post);
    section.querySelector('.script-timeout-rows').classList.toggle('expanded', has_pre || has_post);
}