// The topics of the Help dialog. The dialog itself is js/defaults/swal_help.js, the same file in every plugin.

// Note above the search field, the first thing every reader sees, also after jumping to a topic through a help icon
const help_intro = 'This plugin has many features, most people only need a small part of them. Start with Quick Start, try things out and look things up here when needed. The <i class="fa fa-question-circle"></i> next to a setting jumps straight to its topic.';

// Every info block shown inside the Help dialog as a tree of at most three levels, related topics sit below a
// common parent. A block has a title, an optional content, optional children and an id. The id is what the help icons
// next to the settings open (see build_help_icon_html()), so a title can change without breaking them. A reference to
// another topic inside a content is written as <a class="help-link" data-help-link="ID">Title</a>, a click jumps there
const help_blocks = [
    {
        id: 'quick_start',
        title: "Quick Start",
        content: `
            <p>Custom CLI Tools brings Linux programs and scripts to the command line of your server. Upload a Linux program, an AppImage, a shell or Python script, or a program that comes as an archive with several files (e.g. ffmpeg or Java, they need their own libraries), and its commands work in every terminal and in your scripts. Unraid forgets anything you install by hand at the next reboot, these commands come back every time. No more installing a separate plugin for every small program, any of them can be added here and updated at any time. Python scripts need Python on the server, e.g. from the Python Toolkit plugin.</p>
            <p>The plugin also keeps your tools up to date with a click or on a schedule. Commands that are too long or hard to remember get a short name of your own as a Custom Command (basically an alias), e.g. <strong>myserver</strong> for <strong>ssh root@192.168.1.10</strong> or <strong>bigfiles</strong> for <strong>find /mnt/user -type f -size +10G -mtime -30 -exec ls -lh {} +</strong>.</p>
        `,
        children: [
            {
                id: 'quick_first_tool',
                title: "Your First Program, Step by Step",
                content: `
                    <ol>
                        <li>On the <strong>Settings</strong> tab click <strong>Add Tool Folder</strong>. Your uploaded programs are stored there. <strong>/mnt/cache/system/custom_cli_tools</strong> is already filled in and is created with the first upload. A folder on the cache pool is recommended rather than on the array, so a command never has to spin up the disks.</li>
                        <li>Download the Linux version of a program, e.g. from the website of the project or from its releases on GitHub and similar sites. Take the file with <strong>linux</strong> and <strong>x86_64</strong> in its name (also called <strong>amd64</strong> or <strong>x64</strong>). If there is a choice, <strong>musl</strong> or <strong>static</strong> works best. Not arm or aarch64, no .deb, .rpm, Windows or macOS files. An archive (.zip, .tar.gz, ...) is uploaded as it is, do not unpack it.</li>
                        <li>Drop the file onto the upload area of the <strong>Tools</strong> tab. It is shown once a tool folder is set up and its disk is mounted (array started), see <a class="help-link" data-help-link="folder_settings">Tool Folders</a>.</li>
                    </ol>
                    <p><strong>A single file</strong>, e.g. <strong>ctop-0.7.7-linux-amd64</strong>:</p>
                    <ol>
                        <li>It becomes a tool right away, its command is the full file name.</li>
                        <li>Give it a short name under <strong>Commands</strong> in the details of the tool, e.g. <strong>ctop</strong>, and click <strong>Save</strong>.</li>
                        <li>Type <strong>ctop</strong> in a terminal.</li>
                    </ol>
                    <p><strong>An archive</strong>, e.g. <strong>btop-x86_64-unknown-linux-musl.tar.gz</strong>:</p>
                    <ol>
                        <li>Click <strong>Extract as New Tool Bundle</strong>, the command is filled in, click <strong>Save</strong>.</li>
                        <li>Type <strong>btop</strong> in a terminal.</li>
                    </ol>
                `
            },
            {
                id: 'quick_tips',
                title: "Tips",
                content: `
                    <ul>
                        <li>The <i class="fa fa-question-circle"></i> next to a setting explains it, a click opens the matching part of this help. The one at the right of a title opens the help about that whole section.</li>
                        <li>While you search, the <i class="fa fa-map-marker"></i> at the right of a found topic shows it in context: it ends the search and shows every topic again, this one stays open.</li>
                    </ul>
                `
            }
        ]
    },
    {
        id: 'tools',
        title: "Tools",
        content: `
            <p>The programs and scripts you upload on the <strong>Tools</strong> tab: programs for Linux, AppImages (a program packed into one file with everything it needs), shell scripts (.sh) and Python scripts (.py, .pyw). Python scripts need Python on the server, e.g. from the Python Toolkit plugin.</p>
            <ul>
                <li>The plugin is made for programs that run in a terminal. A program with a window (e.g. MKVToolNix) works when it also has commands for the terminal.</li>
                <li>Packages of Linux distributions (.deb, .rpm) and Windows or macOS programs (.exe, .dmg) do not work.</li>
                <li>The commands work on the server itself, in its terminal and in its scripts. Inside a Docker container they do not exist.</li>
            </ul>
        `,
        children: [
            {
                id: 'uploading',
                title: "Uploading Files",
                content: `
                    <p>Drag a file onto the upload area, or click the area to choose one. Uploads only go to tool folders that are reachable right now. Without any tool folder, or when none is reachable, a hint is shown instead of the upload area.</p>
                    <ul>
                        <li>With several reachable tool folders you choose where the file goes.</li>
                        <li>A file that already exists in a folder that is not reachable right now is refused, so no second copy is created elsewhere.</li>
                        <li>Uploading a file with the name of an existing tool <strong>replaces</strong> it, all of its settings stay.</li>
                        <li>Hidden files (names starting with a dot) cannot be uploaded.</li>
                        <li>Files are best added through the upload area, it checks them right away. A file or a whole folder can also be copied into a tool folder by hand (e.g. over the network share), see <a class="help-link" data-help-link="register_copied">Copied by Hand</a>. An archive copied by hand is not extracted, upload it instead.</li>
                        <li>Uploading <strong>another version</strong> of an installed tool (e.g. <strong>ocrmypdf-17.12.1...AppImage</strong> while <strong>17.13.0</strong> is installed) asks first and shows whether it is newer or older. <strong>Replace</strong> swaps the old file for the new one and the tool keeps its settings. <strong>Add as New Tool</strong> keeps both.</li>
                        <li>Archives (.zip, .tar.gz, ...) are extracted as a whole folder, see <a class="help-link" data-help-link="tool_bundles">Tool Bundles</a>.</li>
                        <li>If a file does not look right for this server (e.g. a Windows program), it waits under <strong>Current Uploads / Pending Actions</strong> with a warning and the buttons <strong>Add anyway</strong> and <strong>Delete</strong>. It stays there until you choose, even after a page reload.</li>
                        <li>An upload is first stored in the server's memory (RAM) and then moved to the tool folder. Too little free memory or too little free space in the target folder stops the upload right at the start, before the rest of the file is sent.</li>
                    </ul>
                `
            },
            {
                id: 'tool_list',
                title: "Tool List",
                content: `
                    <p>Click a tool to open its settings, change what you need and click <strong>Save</strong>.</p>
                    <ul>
                        <li><strong>Display Name</strong>: a nicer name for the list, e.g. <strong>OCRmyPDF</strong> instead of a long file name with version numbers. The file itself is not renamed. A tool without one is shown under its file name. Two enabled tools can never be shown under the same name: a tool whose name is already taken is saved, but switched off, until it gets its own display name.</li>
                        <li><strong>Enabled</strong>: <strong>No</strong> switches the commands of the tool off without removing it.</li>
                        <li><strong>Commands</strong>: the name you type in the terminal, see <a class="help-link" data-help-link="call_parameters">Command Names</a>.</li>
                        <li><strong>Updates</strong>: how the tool gets new versions, click it to open it, see <a class="help-link" data-help-link="tool_updates">Updates</a>.</li>
                        <li><strong>Advanced</strong>: settings most tools do not need, the <a class="help-link" data-help-link="bundle_library">Library Folder</a> of a tool bundle and the <a class="help-link" data-help-link="tool_environment">Environment Variables</a>.</li>
                        <li><strong>Notes</strong>: your own notes, links in them can be clicked. The pencil switches to editing.</li>
                        <li><strong>Tags</strong>: groups your tools, see <a class="help-link" data-help-link="tags">Tags</a>.</li>
                        <li><strong>Update</strong>: only shown when the tool can be updated, see <a class="help-link" data-help-link="tool_updates">Updates</a>.</li>
                        <li><strong>Delete</strong>: removes the tool from the disk, for a tool bundle its whole folder. This cannot be undone.</li>
                        <li>The search field and the tags above the list filter what is shown. What the search looks at (display name, file name, commands) is set under <strong>Search Behaviour</strong> in the <strong>Settings</strong>.</li>
                    </ul>
                `
            },
            {
                id: 'call_parameters',
                title: "Command Names",
                content: `
                    <p>The <strong>Commands</strong> of a tool are the <strong>names you type in the terminal</strong> to start it, one per row. <strong>Add Command</strong> adds a row, the <strong>✖</strong> removes one. Tool bundles also choose the program of each command, see <a class="help-link" data-help-link="tool_bundles">Tool Bundles</a>.</p>
                    <ul>
                        <li>A new upload gets its file name without the extension as command, e.g. <strong>backup</strong> for <strong>backup.sh</strong> or <strong>ocrmypdf</strong> for <strong>ocrmypdf.AppImage</strong>. Spaces become <strong>_</strong>. When the name is already used, the tool starts without a command.</li>
                        <li>Several names are possible, each in its own row, e.g. <strong>7zip</strong> and <strong>7z</strong>.</li>
                        <li>Allowed are letters, numbers, <strong>_</strong> and <strong>-</strong>. Other characters are removed while you type.</li>
                        <li>A name that is already used (by Unraid, another tool or a custom command) is not saved. A message tells you why, the other names are saved anyway.</li>
                        <li>When you run a command, everything you type after its name is passed on to the tool, e.g. <strong>btop --help</strong> starts btop with <strong>--help</strong>.</li>
                        <li>Some AppImages contain several tools and pick the one to run by the name they are called with. Add a row for each of their names, e.g. <strong>mkvmerge</strong>, <strong>mkvinfo</strong>, <strong>mkvextract</strong> and <strong>mkvpropedit</strong> for MKVToolNix or <strong>magick</strong>, <strong>identify</strong>, <strong>mogrify</strong>, <strong>composite</strong>, <strong>montage</strong> and <strong>compare</strong> for ImageMagick. Whether this works depends on the AppImage, both of these support it.</li>
                    </ul>
                `
            },
            {
                id: 'register_copied',
                title: "Copied by Hand",
                content: `
                    <p>A file or a folder copied into a tool folder by hand (e.g. over the network share) shows in the list in <span class="tool-unregistered">purple</span>. It is not used yet, open it and click <strong>Register</strong>.</p>
                    <ul>
                        <li>A <strong>file</strong> becomes a tool like an upload, its file name without the extension is suggested as command.</li>
                        <li>A <strong>folder</strong> becomes a tool bundle like an extracted archive: the usual programs are filled in as commands and checked, see <a class="help-link" data-help-link="tool_bundles">Tool Bundles</a>. An empty folder is not listed.</li>
                        <li>If the name matches an installed tool without its version numbers (e.g. <strong>FileBot_5.4.0-portable</strong> next to <strong>FileBot_5.3.0-portable</strong>), <strong>Register</strong> asks whether it is a <strong>new version</strong> of it. The tool then moves to the new file or folder with all of its settings. <strong>Delete the old</strong> removes the old version, unticked it stays and shows up in purple.</li>
                        <li>Until it is registered, a purple item only offers <strong>Register</strong> and <strong>Delete</strong>. Settings and tags come with the registration.</li>
                    </ul>
                `
            },
            {
                id: 'tool_environment',
                title: "Environment Variables (Advanced)",
                content: `
                    <p>Most tools do not need this. Under <strong>Advanced</strong> every tool can get <strong>Environment Variables</strong>, one <strong>NAME=value</strong> per line. Every command of the tool starts with them. The value is taken exactly as written, a <strong>$</strong> stays a <strong>$</strong>. A long value can go on over several lines: end a line with a space and <strong>\\</strong>, like in a shell. The lines are joined with one space.</p>
                    <p>This is mostly useful to keep the settings and data of a program in a safe place:</p>
                    <ul>
                        <li><strong>Settings in the home folder</strong>: many programs keep their settings in <strong>/root/.config</strong>, e.g. <strong>btop</strong>. On Unraid <strong>/root</strong> lives in RAM, so these settings are gone after every reboot. <strong>XDG_CONFIG_HOME=/mnt/cache/system/custom_cli_tools_btop</strong> moves them to the cache, where they stay.</li>
                        <li><strong>Data in the folder of the program</strong>: <strong>FileBot</strong> as a tool bundle writes its license, settings, cache and history into the <strong>data</strong> folder inside its own folder. Updating the tool bundle replaces that folder, so all of it would be gone. FileBot reads the variable <strong>FILEBOT_OPTS</strong>, which can point everything somewhere else. Each of the first five settings starting with <strong>-D</strong> moves one part of the data, its start script sets every part on its own, so all five are needed. The last line is for MediaInfo, see below:
                            <ul>
                                <li><pre>FILEBOT_OPTS=-Dapplication.dir=/mnt/cache/system/custom_cli_tools_FileBot \\
    -Dapplication.cache=/mnt/cache/system/custom_cli_tools_FileBot/cache \\
    -Duser.home=/mnt/cache/system/custom_cli_tools_FileBot \\
    -Dnet.filebot.util.prefs.file=/mnt/cache/system/custom_cli_tools_FileBot/prefs.properties \\
    -Dnet.filebot.license=/mnt/cache/system/custom_cli_tools_FileBot/.license \\
    -Djna.library.path=/mnt/cache/system/custom_cli_tools_FileBot/lib</pre></li>
                                <li>Then import the license once more with <strong>filebot --license /path/to/license.psm</strong>, it is now stored in <strong>/mnt/cache/system/custom_cli_tools_FileBot</strong> and survives every update.</li>
                                <li><strong>FileBot needs MediaInfo</strong> for the resolution, codecs and audio tracks in file names (e.g. <strong>{vf} {vc} {ac}</strong>). The <strong>libmediainfo</strong> that comes with FileBot needs libraries Unraid does not have. The last line above points FileBot to a working copy instead. One way to get it is the <strong>Python Toolkit</strong> plugin: the Python package <strong>pymediainfo</strong> brings a complete <strong>libmediainfo</strong> along. Add <strong>pymediainfo</strong> to the package list of an instance and click <strong>Save &amp; Apply</strong>. The file <strong>libmediainfo.so.0</strong> of that package is then copied into the folder once:
                                    <pre>mkdir -p /mnt/cache/system/custom_cli_tools_FileBot/lib
cp "$(find /opt/python.toolkit -name libmediainfo.so.0 | head -n 1)" /mnt/cache/system/custom_cli_tools_FileBot/lib/libmediainfo.so
ln -s libmediainfo.so /mnt/cache/system/custom_cli_tools_FileBot/lib/libzen.so</pre>
                                    The copy works on its own, also without the package. <strong>filebot -script fn:sysinfo</strong> then shows <strong>MediaInfo</strong> with its version.</li>
                            </ul>
                        </li>
                        <li>Which variable a program reads is in its documentation. Many follow <strong>XDG_CONFIG_HOME</strong> and <strong>XDG_DATA_HOME</strong>, some only <strong>HOME</strong>.</li>
                        <li>Put such a folder next to the tool folder, e.g. <strong>/mnt/cache/system/custom_cli_tools_FileBot</strong> next to <strong>/mnt/cache/system/custom_cli_tools</strong>, not inside it. A folder inside the tool folder would show up in purple as a folder to register. Better avoid <strong>appdata</strong>: cleanup plugins list folders there that belong to no container as orphaned and offer to delete them.</li>
                        <li><strong>Missing libraries</strong>: a program that needs libraries Unraid does not have and that it does not bring along can get them from a folder of your own, e.g. <strong>LD_LIBRARY_PATH=/mnt/cache/system/custom_cli_tools_libs</strong>. This also works for a tool that is a single file. A tool bundle with a <a class="help-link" data-help-link="bundle_library">Library Folder</a> keeps that folder first, the variable comes behind it.</li>
                    </ul>
                `
            },
            {
                id: 'tool_status_colors',
                title: "Status Colors",
                content: `
                    <p>The color of a name in the tool list tells its state at a glance.</p>
                    <ul>
                        <li><strong class="tool-enabled">Green</strong>: ready, its commands work.</li>
                        <li><strong class="tool-no-call-param">Cyan</strong>: no command set yet, enter one under <strong>Commands</strong>.</li>
                        <li><strong class="tool-disabled">Orange</strong>: switched off (Enabled: No).</li>
                        <li><strong class="tool-unregistered">Purple</strong>: a file or folder you copied into the tool folder yourself. Open it and click <strong>Register</strong> to use it, see <a class="help-link" data-help-link="register_copied">Copied by Hand</a>.</li>
                        <li>A <span class="tool-enabled">green <i class="fa fa-arrow-circle-up"></i></span> behind the name: <strong>Check for Updates</strong> found a newer version, see <a class="help-link" data-help-link="update_all">Update All and Check for Updates</a>.</li>
                        <li><strong class="tool-error">Red</strong>: something is wrong. The details of the tool list every command that does not work and why, commands that work are not listed. For example:
                            <ul>
                                <li><strong>btop: already in use by the system or another plugin</strong>: something else already uses the name, choose another one.</li>
                                <li><strong>ffprobe: file not found</strong>: the program is missing in the folder of a tool bundle.</li>
                                <li><strong>File not found</strong> (or <strong>Folder not found</strong> for a tool bundle) instead of size and date: the whole file or folder is gone. Upload it again, or remove the entry on the <strong>Orphaned Entries</strong> tab.</li>
                                <li><strong>Tool folder not reachable</strong> instead of size and date: the disk of its tool folder is not mounted right now, e.g. while the array is stopped. Nothing is lost, the tool works again once the disk is mounted.</li>
                            </ul>
                        </li>
                    </ul>
                `
            },
            {
                id: 'missing_libraries',
                title: "Missing Libraries",
                content: `
                    <p>Some programs need extra parts (libraries) that Unraid does not have. They stop with <strong>"error while loading shared libraries"</strong>.</p>
                    <ul>
                        <li>If the project offers an <strong>AppImage</strong>, use that one, it brings everything along. An AppImage with several tools gets a command for each of their names, see <a class="help-link" data-help-link="call_parameters">Command Names</a>.</li>
                        <li>For tool bundles the plugin checks this by itself and warns you, see <a class="help-link" data-help-link="tool_bundles">Tool Bundles</a>.</li>
                    </ul>
                `
            },
            {
                id: 'orphaned',
                title: "Orphaned Entries",
                content: `<p>The <strong>Orphaned Entries</strong> tab lists tools whose file or folder is gone from the disk (shown <span class="tool-error">red</span> with <strong>File not found</strong>). Tick them and click <strong>Delete Selected</strong>, or <strong>Delete All</strong>. This only removes them from the plugin, nothing on the disk is touched. Tools in folders that are not reachable right now (array stopped, disk not mounted) are never listed here, they are not gone.</p>`
            }
        ]
    },
    {
        id: 'tool_bundles',
        title: "Tool Bundles",
        content: `<p>A <strong>tool bundle</strong> is a program that comes as a whole folder instead of a single file, because it brings its own libraries and helper files along, e.g. <strong>Java</strong>, <strong>ffmpeg</strong> or <strong>ExifTool</strong>. Upload the archive as you downloaded it (.zip, .tar.gz, .tgz, .tar.xz, .txz, .tar.bz2, .tbz, .tar.zst or .tar). The plugin extracts it into a folder of its own and shows it in the tool list with a <i class="fa fa-archive"></i>.</p>
                  <p>A tool bundle is also the way to keep a single program up to date when it has no update parameter of its own and its releases only come as archives, e.g. <strong>btop</strong>. A tool that is a single file only updates from a release file that is the program itself, an archive (.tar.gz, .zip, ...) is never unpacked for it. So upload the archive as it is: the plugin extracts it as a tool bundle, which can then be updated from the archives of new releases.</p>`,
        children: [
            {
                id: 'bundle_upload',
                title: "After the Upload",
                content: `
                    <ul>
                        <li><strong>Extract as New Tool Bundle</strong>: adds it as a new tool and never replaces anything. If its folder name is already taken, it gets another one (the archive's name or e.g. <strong>bin-2</strong>).</li>
                        <li><strong>Extract as Update</strong>: only shown when another version of it is already installed, see <a class="help-link" data-help-link="bundle_versions">New Versions</a>.</li>
                        <li><strong>Update Another Tool...</strong>: replaces an installed tool bundle you pick from a list, for archives whose name changed too much to be recognized.</li>
                    </ul>
                `
            },
            {
                id: 'bundle_commands',
                title: "Commands",
                content: `
                    <p>One tool bundle can have several commands, e.g. <strong>ffmpeg</strong> and <strong>ffprobe</strong>.</p>
                    <ul>
                        <li>Each line is a <strong>name</strong> (what you type in the terminal) and the <strong>program</strong> in the folder that it starts.</li>
                        <li>The usual programs are filled in for you. Remove what you do not need with <strong>✖</strong> and click <strong>Save</strong>.</li>
                        <li>A line can wait for later: without a name or set to <strong>Unset</strong> it stays saved but does nothing yet. It works as soon as it has both a name and a program.</li>
                        <li>The dropdown may also list files that are no real commands (e.g. test files), simply do not choose them.</li>
                        <li>Missing a program in the dropdown? Choose <strong>Custom path...</strong> and type where it is inside the folder of the tool bundle, e.g. <strong>bin/tool</strong>.</li>
                        <li>After extracting and saving the plugin checks that the commands can run and tells you if something is missing, e.g. <strong>perl</strong> for ExifTool.</li>
                    </ul>
                `
            },
            {
                id: 'bundle_library',
                title: "Library Folder (Advanced)",
                content: `
                    <p>Leave the <strong>Library Folder</strong> at <strong>None</strong>, most tool bundles do not need it. It is found under <strong>Advanced</strong> in the settings of the tool bundle.</p>
                    <ul>
                        <li>Some programs bring their own libraries (.so files) in a folder of their own, e.g. <strong>lib</strong>. If the server cannot find them, the check after saving warns about missing libraries.</li>
                        <li>If the tool bundle has such a folder, the warning suggests it. Choose it as <strong>Library Folder</strong> and click <strong>Save</strong>.</li>
                        <li>The commands of the tool bundle then look for libraries in that folder first.</li>
                    </ul>
                `
            },
            {
                id: 'bundle_versions',
                title: "New Versions",
                content: `
                    <ul>
                        <li>Upload the new archive and click <strong>Extract as Update</strong>. It shows whether the upload is newer or older (e.g. <strong>13.59 → 13.61, newer</strong>).</li>
                        <li>The old folder is replaced, the tool keeps its commands, tags and notes and takes the new folder name.</li>
                        <li>Commands whose program no longer exists in the new version are removed and listed.</li>
                        <li>If the name of the archive changed too much to be recognized, use <strong>Update Another Tool...</strong>, the most similar tools are listed first.</li>
                        <li>A new version can also be copied into the tool folder by hand as a folder, then click <strong>Register</strong> and choose it as new version, see <a class="help-link" data-help-link="register_copied">Copied by Hand</a>.</li>
                        <li>New versions can also be loaded automatically from GitHub and similar sites, see <a class="help-link" data-help-link="update_releases">Updating from GitHub, GitLab, Forgejo or Gitea</a>.</li>
                    </ul>
                `
            }
        ]
    },
    {
        id: 'tool_updates',
        title: "Updates",
        content: `
            <p>The plugin can install new versions of your tools for you. How a tool gets its new versions is set in the <strong>Updates</strong> section of the tool: click it to open it, choose the <strong>Update Source</strong> and click <strong>Save</strong>. The tool then shows an <strong>Update</strong> button.</p>
            <p>Which update source fits depends on where the program comes from:</p>
            <ul>
                <li><strong>AppImage Update</strong>: for AppImages that bring their own update information. It is already chosen after the upload, nothing to set up. Not every AppImage brings this information, for the others the option is missing.</li>
                <li><strong>Update Parameter</strong>: for programs that can update themselves. Their help names the option, e.g. <strong>yt-dlp --help</strong> shows <strong>--update</strong>. Enter it in the field that appears.</li>
                <li><strong>GitHub</strong>, <strong>GitLab</strong>, <strong>Forgejo</strong> (e.g. Codeberg) or <strong>Gitea</strong>: for programs that publish their new versions there as releases. Works for single programs, AppImages and tool bundles, see <a class="help-link" data-help-link="update_releases">Updating from GitHub, GitLab, Forgejo or Gitea</a>.</li>
                <li><strong>None</strong>: the tool is not updated. Python and shell scripts cannot be updated at all, they have no Updates section.</li>
            </ul>
            <p>
                <i class="fa fa-exclamation-triangle"></i>
                Every program publishes its updates in its own way. The plugin tries to cover as many of them as possible, but there are always special cases nobody can know in advance. See <a class="help-link" data-help-link="update_special_cases">Special Cases</a> for the ones that are known.
            </p>
        `,
        children: [
            {
                id: 'update_releases',
                title: "Updating from GitHub, GitLab, Forgejo or Gitea",
                content: `
                    <ol>
                        <li>Choose the <strong>Update Source</strong>, e.g. <strong>GitHub</strong>.</li>
                        <li>Enter the <strong>Repository</strong>, e.g. <strong>BtbN/FFmpeg-Builds</strong>. Copying the address from the browser works too.</li>
                        <li>Check the <strong>File Pattern</strong>, it is already filled in from the name of your file.</li>
                        <li>Click <strong>Save</strong>, then <strong>Update</strong>.</li>
                    </ol>
                    <ul>
                        <li><strong>File Pattern</strong>: a release usually offers many files, for other systems and other variants. This field says which one you want, it is filled in from the name of your file. Names of systems like <strong>x86_64</strong>, <strong>x64</strong> or <strong>amd64</strong> stay as they are, so a file for another system is never taken. These placeholders are supported:
                            <ul>
                                <li><strong>#</strong>: a version number, e.g. <strong>9.0</strong> or <strong>7.1.2</strong>. <strong>ffmpeg-n#-latest-linux64-gpl-#.tar.xz</strong> always gets the newest version of exactly your variant. Usually <strong>#</strong> is all you need, the filled in pattern only uses it.</li>
                                <li><strong>*</strong>: any text, also none. Only needed when a project changes a part of its file names that is no number. <strong>ImageMagick-#-#-*x86_64.AppImage</strong> finds the file with and without <strong>gcc-</strong> in its name. It can also catch other variants (another system, a shared build), so use it as little as possible.</li>
                                <li><strong>?</strong>: exactly one character. Never really needed.</li>
                            </ul>
                        </li>
                        <li><strong>Update</strong> takes the newest matching file. If it is already installed, nothing happens.</li>
                        <li>After an update the tool has the name of the new file, usually with the new version number in it. Its commands and all settings stay.</li>
                        <li>A single program or AppImage needs a release file that is the program itself. If a program is only offered packed (.tar.gz, .zip, ...), upload it once as a tool bundle, see <a class="help-link" data-help-link="tool_bundles">Tool Bundles</a>.</li>
                        <li><strong>Allow Pre-Releases</strong>: also take test versions.</li>
                        <li>Only public repositories work, a private one would need a login the plugin does not support.</li>
                        <li>A repository on a server of your own (e.g. your own Gitea or Forgejo) is entered with its full address, e.g. <strong>https://git.example.com/owner/repo</strong>. For github.com, gitlab.com, codeberg.org and gitea.com <strong>owner/repo</strong> is enough.</li>
                        <li>Once saved, the repository in the <strong>Updates</strong> line of the tool is a link that opens the project page in a new tab, e.g. to look at its releases.</li>
                    </ul>
                `
            },
            {
                id: 'update_all',
                title: "Update All and Check for Updates",
                content: `
                    <ul>
                        <li>Both buttons are on the <strong>Settings</strong> tab. <strong>Update All</strong> asks first, then updates every enabled tool set to <strong>Automatic Updates: Yes</strong>, one after the other. First the tools without <a class="help-link" data-help-link="update_scripts">update scripts</a>, then those with only a post update script, those with a pre update script come last. Within each group the tools go folder by folder, then by name. So no tool waits for the script of another one. The scheduled runs use the same order.</li>
                        <li><strong>Check for Updates</strong> only looks for newer versions. Tools with one get a <span class="tool-enabled">green <i class="fa fa-arrow-circle-up"></i></span> in the list. Its result offers to update the tools it found right away, only those set to <strong>Automatic Updates: Yes</strong>.</li>
                        <li>That button only updates what the check found. Tools with an <strong>Update Parameter</strong> cannot be checked, so they are never part of it, even if a newer version exists. <strong>Update All</strong> includes them, or their own Update button.</li>
                        <li>While they run, a window shows which tool is handled, what it is doing right now (e.g. how far the download is) and a progress bar. The <strong>Update</strong> button of a single tool shows these steps as well. <strong>Cancel</strong> stops after the tool that runs right now, an update is never cut off in the middle. If you stop while the pre update script of a tool runs, the script still finishes, but the update of that tool does not start anymore. The result then warns that its pre update script already ran, e.g. to check a service it stopped. At the end only tools where something happened are listed: Update All shows the updated and the failed ones with their output, Check for Updates the tools with a newer version and those whose check failed (e.g. the site was not reachable).</li>
                        <li><strong>Run in Background</strong> closes the window and the run goes on, even when you close the tab. The Settings tab then shows that it is running, <strong>Show Progress</strong> opens the window again. At the end the result appears in every open page of the plugin, the tab that started the run also shows it after a reload. When no page of the plugin is open at the end, you get an Unraid notification instead.</li>
                        <li>Updates can also run by themselves on a schedule, see <a class="help-link" data-help-link="scheduled_updates">Scheduled Updates</a>.</li>
                    </ul>
                `
            },
            {
                id: 'update_automatic',
                title: "Automatic Updates and Skip While Running",
                content: `
                    <ul>
                        <li><strong>Automatic Updates</strong>: <strong>Yes</strong> lets Update All and the scheduled runs install new versions of the tool. <strong>No</strong> keeps it on its version, e.g. after you went back to an older one on purpose. The scheduled runs then only mark a newer version, its own Update button still works. A tool that was never saved follows <strong>Automatic Updates by Default</strong> on the Settings tab.</li>
                        <li><strong>Skip While Running</strong>: while the program of a tool is running, it is not updated. The update is reported as <strong>Skipped</strong> in orange and the next update tries again. A <span class="tool-enabled">green <i class="fa fa-arrow-circle-up"></i></span> from an earlier check stays. A tool that is already up to date simply says so.
                            <ul>
                                <li><strong>Tool bundles: Yes</strong> unless you change it. A tool bundle gets a whole new folder, a running program that loads more of its files later (modules, plugins, libraries) would suddenly miss them and could crash. Every program inside the folder counts.</li>
                                <li><strong>Single programs and AppImages: No</strong> unless you change it. The new version is put in place as a new file, a running program keeps using its old file until it ends. It is safe to update them while they run, the new version is used from the next start on.</li>
                                <li>A tool with an <strong>Update Parameter</strong> replaces itself. If its program does not like that while it runs, set it to <strong>Yes</strong>.</li>
                            </ul>
                        </li>
                    </ul>
                `
            },
            {
                id: 'scheduled_updates',
                title: "Scheduled Updates",
                content: `
                    <p>Updates can also run by themselves. On the <strong>Settings</strong> tab set two things and click <strong>Apply</strong>. Nothing runs while one of them is <strong>Disabled</strong>.</p>
                    <ul>
                        <li><strong>Update Schedule</strong>: when it runs. <strong>Hourly</strong> (at minute 10), <strong>Daily</strong>, <strong>Weekly</strong> (Sunday) or <strong>Monthly</strong> (the 1st), the last three at 4:10 at night. Or <strong>At Startup of Array</strong>, <strong>At First Array Start Only</strong> (once per boot) or <strong>Custom</strong> with a cron time, e.g. <strong>0 4 * * *</strong> for every day at 4:00. It has five fields: minute, hour, day of month, month and day of week. Only numbers, <strong>*</strong>, ranges (<strong>1-5</strong>), lists (<strong>1,15</strong>) and steps (<strong>*/15</strong>) work, names like MON do not. A value that cannot exist, e.g. hour 30, is refused when you click Apply.</li>
                        <li><strong>Update Mode</strong>: what it does with the tools set to <strong>Automatic Updates: Yes</strong>.
                            <ul>
                                <li><strong>Notify only</strong>: looks for newer versions, marks them in the list and sends an Unraid notification. Nothing is installed.</li>
                                <li><strong>Install and notify</strong>: installs the newer versions and sends one notification about what was updated and what failed, e.g. <strong>ocrmypdf: 17.13.0 &gt; 17.14.2</strong>.</li>
                                <li><strong>Install silently</strong>: installs them and only sends a notification when something failed.</li>
                            </ul>
                        </li>
                        <li>Tools set to <strong>Automatic Updates: No</strong> are checked as well and get the <span class="tool-enabled">green <i class="fa fa-arrow-circle-up"></i></span> when there is a newer version. They are never installed and never named in a notification, update them yourself with their Update button.</li>
                        <li><strong>Automatic Updates by Default</strong>: Yes or No for every tool whose own <strong>Automatic Updates</strong> setting was never saved, new tools included. A tool keeps its own choice once it is saved.</li>
                    </ul>
                    <p>
                        <i class="fa fa-info-circle"></i>
                        A tool with an <strong>Update Parameter</strong> cannot be checked, the plugin would have to run its update to find out. So <strong>Notify only</strong> leaves it out and it never gets the arrow. The two install modes run its update when it is set to Yes, the program then checks for itself whether there is something new. It is only named in a notification when its update failed.
                    </p>
                `
            },
            {
                id: 'update_special_cases',
                title: "Special Cases",
                content: `
                    <p>Every program publishes its updates in its own way. The plugin tries to cover as many of them as possible, but there are always special cases nobody can know in advance. These are the known ones:</p>
                    <ul>
                        <li><strong>The file names change.</strong> A project may rename its release files from one version to the next. ImageMagick, for example, offered <strong>ImageMagick-7.1.2-35-gcc-x86_64.AppImage</strong> and then <strong>ImageMagick-7.1.2-36-x86_64.AppImage</strong> without the <strong>gcc</strong>. The update then reports that no file matches. Adjust the <strong>File Pattern</strong> to the new name.</li>
                        <li><strong>A new main version moves to a new repository.</strong> Java from Adoptium, for example, has its own repository for every main version (<strong>adoptium/temurin27-binaries</strong>, later <strong>temurin28-binaries</strong>). Updates stay within the version you entered, change the <strong>Repository</strong> for the next one.</li>
                        <li><strong>No release files at all.</strong> Some programs are only offered on their own website, e.g. RAR, Speedtest, MediaInfo or ExifTool. Their repository (if there is one) has no files to download. Download the new version yourself and upload it, the upload recognizes it as a new version of the tool and offers to replace it.</li>
                        <li><strong>The project is no longer updated.</strong> If a project stops publishing releases, there is simply nothing new to find. The update keeps saying the tool is up to date.</li>
                        <li><strong>The same name for every build.</strong> Some projects rebuild their files every day under the same name, e.g. the "latest" builds of ffmpeg. The plugin recognizes an installed file by its checksum, not by its name, so every new build counts as an update, even though the name stays the same. With a daily schedule such a tool is downloaded again every day. Set it to <strong>Automatic Updates: No</strong> if that is too much and update it by hand when you want.</li>
                        <li><strong>A program renames its own file when it updates.</strong> This can happen with an <strong>Update Parameter</strong>, e.g. when the file name holds a version number. The tool is no longer found under the old name: the old entry turns <span class="tool-error">red</span>, the new file shows up <span class="tool-unregistered">purple</span>. Save the new file once and delete the old entry. AppImage Update and release updates do not have this problem, they keep the tool together.</li>
                        <li><strong>Switched off tools</strong> (<strong>Enabled: No</strong>) are never updated by the buttons or the schedules. Only the update script with the option <strong>--force</strong> includes them, see <a class="help-link" data-help-link="update_script">Own Schedules</a>.</li>
                    </ul>
                `
            },
            {
                id: 'update_scripts',
                title: "Pre/Post Update Scripts (Advanced)",
                content: `
                    <p>Some programs must not be replaced while they run, or need a restart after an update. The section <strong>Pre/Post Update Scripts (Advanced)</strong> inside the Updates section of a tool runs your own commands around its update. Most tools do not need it, leave it empty when you are not sure.</p>
                    <ul>
                        <li><strong>Pre Update Script</strong>: runs right before the new version is installed, e.g. to stop a program or service that uses the tool.</li>
                        <li><strong>Post Update Script</strong>: runs right after the update, e.g. to start it again.</li>
                        <li>Each field takes one line or a whole script, in the same editor as the Executed Command of a custom command. It runs in bash. A first line like <strong>#!/usr/bin/env python3</strong> picks another interpreter instead, e.g. Python (it must be installed, e.g. through the Python Toolkit plugin). A script file you already have is started by its path, e.g. <strong>bash /mnt/user/scripts/stop_service.sh</strong>.</li>
                        <li>The plugin hands every script a few values you can use in it, like a variable you set yourself:
                            <ul>
                                <li><strong>$CCT_TOOL_NAME</strong>: the name of the tool as the list shows it, e.g. <strong>FFmpeg</strong>.</li>
                                <li><strong>$CCT_TOOL_FOLDER</strong>: the tool folder it lies in, e.g. <strong>/mnt/cache/system/custom_cli_tools</strong>. A script also starts in this folder.</li>
                                <li><strong>$CCT_UPDATE_RESULT</strong> (only the post update script): how the update went.
                                    <ul>
                                        <li><strong>success</strong>: the new version is installed.</li>
                                        <li><strong>failed</strong>: the update ran but did not work, the tool keeps its old version.</li>
                                        <li><strong>cancelled</strong>: the update never started, because the pre update script failed and <strong>If Pre Script Fails</strong> is set to <strong>Cancel the update</strong>.</li>
                                    </ul>
                                </li>
                            </ul>
                        </li>
                        <li>A script without a shebang is checked for syntax errors when you save, like a custom command. With an error nothing is saved: a message tells what is wrong, your text stays in the field to fix it, and the tool keeps the settings it had before.</li>
                        <li>The header of the section shows which scripts are set, e.g. <strong>Pre and post script set</strong>.</li>
                    </ul>
                    <p>
                        <i class="fa fa-exclamation-triangle"></i>
                        Scripts run with full permissions. An imported backup brings its scripts along, only import backups you trust.
                    </p>
                `,
                children: [
                    {
                        id: 'update_scripts_when',
                        title: "When the Scripts Run",
                        content: `
                            <ul>
                                <li>Only when there really is a new version to install. When the tool is already up to date, no script runs.</li>
                                <li>Exception: a tool with an <strong>Update Parameter</strong>. The plugin cannot know beforehand whether the program finds a new version, so its scripts run with <strong>every update</strong>.</li>
                                <li>With every kind of update: its own Update button, Update All, the scheduled runs and <a class="help-link" data-help-link="update_script">Own Schedules</a>.</li>
                                <li>A check (Check for Updates, the mode Notify only) never runs a script.</li>
                                <li>When <strong>Skip While Running</strong> is set to Yes and the program of the tool is running, the whole update is skipped and no script runs at all.</li>
                            </ul>
                        `
                    },
                    {
                        id: 'update_scripts_settings',
                        title: "The Settings",
                        content: `
                            <ul>
                                <li><strong>If Pre Script Fails</strong>: decides how the update goes on when the pre update script fails. A script fails when it ends with an error (an exit code other than 0) or is stopped by its time limit.
                                    <ul>
                                        <li><strong>Cancel the update</strong>: the update does not happen, the tool stays on its current version.</li>
                                        <li><strong>Run the update anyway</strong>: the failure is ignored and the new version is installed.</li>
                                    </ul>
                                </li>
                                <li>A pre update script can also cancel the update on purpose. With <strong>Cancel the update</strong> set, it only has to end with an exit code other than 0. E.g. <strong>pidof myprogram &gt;/dev/null &amp;&amp; exit 1</strong> as its last line cancels the update while myprogram still runs, handy for a program that does not stop when asked to.</li>
                                <li><strong>Run Post Script</strong>:
                                    <ul>
                                        <li><strong>Always</strong>: runs after every update, no matter how it went. For something that has to happen in any case.</li>
                                        <li><strong>Only if the update ran</strong>: runs when the update was really tried, even if it did not work. It does not run when the pre script failed and <strong>Cancel the update</strong> stopped the update before it began. Example: the pre script stops a service, the post script starts it again. If the pre script failed, the service most likely never stopped, so there is nothing to start.</li>
                                        <li><strong>Only after a successful update</strong>: runs only when the new version is installed. For things that only make sense with the new version.</li>
                                    </ul>
                                    <p>When the post script runs, by how the update went:</p>
                                    <table style="border-collapse: collapse;">
                                        <tr><th></th><th style="padding: 2px 10px; text-align: center;">New version installed</th><th style="padding: 2px 10px; text-align: center;">Update failed</th><th style="padding: 2px 10px; text-align: center;">Cancelled by the pre script</th></tr>
                                        <tr><td><strong>Always</strong></td><td style="padding: 2px 10px; text-align: center;"><i class="fa fa-check tool-enabled"></i></td><td style="padding: 2px 10px; text-align: center;"><i class="fa fa-check tool-enabled"></i></td><td style="padding: 2px 10px; text-align: center;"><i class="fa fa-check tool-enabled"></i></td></tr>
                                        <tr><td><strong>Only if the update ran</strong></td><td style="padding: 2px 10px; text-align: center;"><i class="fa fa-check tool-enabled"></i></td><td style="padding: 2px 10px; text-align: center;"><i class="fa fa-check tool-enabled"></i></td><td style="padding: 2px 10px; text-align: center;"><i class="fa fa-times tool-disabled"></i></td></tr>
                                        <tr><td><strong>Only after a successful update</strong></td><td style="padding: 2px 10px; text-align: center;"><i class="fa fa-check tool-enabled"></i></td><td style="padding: 2px 10px; text-align: center;"><i class="fa fa-times tool-disabled"></i></td><td style="padding: 2px 10px; text-align: center;"><i class="fa fa-times tool-disabled"></i></td></tr>
                                    </table>
                                    <p>Without a pre script, or with <strong>Run the update anyway</strong>, an update is never cancelled. <strong>Only if the update ran</strong> then works the same as <strong>Always</strong>.</p>
                                </li>
                                <li><strong>Script Timeout</strong>: how long each script may run, 5 minutes unless you change it. A script past its time is stopped together with everything it started and counts as failed. <strong>None</strong> lets a script run forever. A hanging script then blocks further updates of this tool. In Update All a hanging pre update script also holds up every tool after it, a hanging post update script the end of the run.</li>
                                <li>These settings only show while the script they belong to is filled in.</li>
                            </ul>
                        `
                    },
                    {
                        id: 'update_scripts_running',
                        title: "While a Script Runs and Results",
                        content: `
                            <ul>
                                <li>The Update button of a single tool waits for its post update script and then shows the whole result.</li>
                                <li>In Update All and the scheduled runs a post update script runs in the background: the next tool already updates while it runs. The run only ends once every post update script has finished. The progress window then shows <strong>Waiting for post update scripts...</strong>.</li>
                                <li>While the scripts of a tool run, its Update button reports that an update script of this tool is still running.</li>
                                <li>The output of the scripts is shown below the output of the update, with how each script ended.</li>
                                <li>A failed post update script marks the update as failed, e.g. when a service did not start again. The new version is still installed.</li>
                            </ul>
                        `
                    }
                ]
            },
            {
                id: 'update_script',
                title: "Own Schedules (Advanced)",
                content: `
                    <p>The schedules on the Settings tab cover most needs. If you want your own timing, e.g. in the <strong>User Scripts</strong> plugin, you can start the updates with a command. The plugin brings a small script for that, <strong>run_updates.php</strong>. You run it with <strong>php</strong> followed by its path and tell it what to update. Paste one of the lines below into a terminal, or into a new script of the User Scripts plugin and pick its schedule there.</p>
                    <p><strong>Update all tools:</strong></p>
                    <pre>php /usr/local/emhttp/plugins/${plugin}/php/run_updates.php --all</pre>
                    <p><strong>Do exactly what the schedule does</strong>, following the Automatic Updates setting on the Settings tab and of every tool:</p>
                    <pre>php /usr/local/emhttp/plugins/${plugin}/php/run_updates.php --all --scheduled</pre>
                    <p><strong>Only check for new versions</strong>, nothing is installed:</p>
                    <pre>php /usr/local/emhttp/plugins/${plugin}/php/run_updates.php --all --check</pre>
                    <p><strong>Update only some tools:</strong> write their names instead of <strong>--all</strong>, the names the tool list shows. That is the <strong>Display Name</strong>, or the file name for a tool without one. Upper and lower case do not matter. Use quotes when a name contains spaces:</p>
                    <pre>php /usr/local/emhttp/plugins/${plugin}/php/run_updates.php FFmpeg "Own Tool"</pre>
                    <p>
                        <i class="fa fa-exclamation-triangle"></i>
                        Give every tool you update this way a <strong>Display Name</strong>. A file name usually holds the version number and changes with every update, the script would no longer find the tool afterwards. The display name stays.
                    </p>
                    <p>Options you can add at the end:</p>
                    <ul>
                        <li><strong>--notify</strong>: send an Unraid notification with the result.</li>
                        <li><strong>--force</strong>: also update tools that are switched off (Enabled: No).</li>
                        <li><strong>--scheduled</strong> takes no other option, the Settings decide what it does.</li>
                    </ul>
                    <p>Without <strong>--all</strong> or a name the script only shows its help and updates nothing. Named tools are handled in the order you write them, <strong>--all</strong> follows the order of Update All.</p>
                `
            }
        ]
    },
    {
        id: 'commands',
        title: "Custom Commands",
        content: `
            <p>The <strong>Custom Commands</strong> tab can give a long command a short alias, no file needed. You type the short <strong>Alias Command</strong>, the plugin runs the <strong>Executed Command</strong> behind it.</p>
            <ul>
                <li>Example: the alias <strong>myserver</strong> with the executed command <strong>ssh root@192.168.1.10</strong>. Typing <strong>myserver</strong> then runs <strong>ssh root@192.168.1.10</strong>.</li>
                <li>Handy for commands whose options are hard to remember, e.g. <strong>find</strong>. The alias <strong>find-big-files</strong> with <strong>find /mnt/user -type f -size +10G</strong> lists every file larger than 10 GB on your shares, without looking up the options again.</li>
            </ul>
        `,
        children: [
            {
                id: 'command_create',
                title: "Creating a Command",
                content: `
                    <ul>
                        <li>Click <strong>Add Command</strong>, enter the <strong>Alias Command</strong> and the <strong>Executed Command</strong>, then <strong>Save</strong>. It works right away, also after a reboot and in bash scripts.</li>
                        <li>The list shows the alias on the left and the first line of the executed command on the right. <strong>Show Command Preview</strong> in the Settings hides that line.</li>
                        <li>What you type after the alias is added at the end: <strong>myserver ls</strong> runs <strong>ssh root@192.168.1.10 ls</strong>, and <strong>find-big-files -name "*.mkv"</strong> only lists the large .mkv files.</li>
                        <li>An executed command can have several lines, like a small script. Then nothing is added at the end, use <strong>$1</strong>, <strong>$2</strong>, ... for the words typed after the alias, or <strong>$@</strong> for all of them.</li>
                        <li>A command runs in bash. A first line like <strong>#!/usr/bin/env python3</strong> runs the whole command with that interpreter instead, e.g. as a Python script. The words typed after the alias then reach the script as its arguments (sys.argv in Python).</li>
                        <li>The <strong>Executed Command</strong> field is a small code editor: it shows commands, quoted text and variables in different colors and numbers the lines, which helps with longer scripts.</li>
                        <li>When you save, the executed command is checked for syntax errors without running it, e.g. a missing quote or a missing <strong>fi</strong>. Then it is not saved and you see what is wrong. A misspelled program name is no syntax error, it only shows up when the command runs. Only bash commands are checked. A command in another language, e.g. Python through a shebang line, is not checked.</li>
                        <li>Commands have their own tags, separate from the tags of the tools.</li>
                    </ul>
                `
            },
            {
                id: 'command_status_colors',
                title: "Status Colors",
                content: `
                    <ul>
                        <li><strong class="tool-enabled">Green</strong>: ready, the command works.</li>
                        <li><strong class="tool-disabled">Orange</strong>: switched off (Enabled: No).</li>
                        <li><strong class="tool-unregistered">Purple</strong>: new, not saved yet.</li>
                        <li><strong class="tool-error">Red</strong>: the command does not work right now. Since it was saved, something else took its alias, e.g. a program that came with an Unraid update or another plugin. Choose another alias.</li>
                    </ul>
                `
            }
        ]
    },
    {
        id: 'tags',
        title: "Tags",
        content: `
            <p>Tags group your tools, e.g. <strong>Media</strong> or <strong>Backup</strong>. Click a tag above the list to show only its tools.</p>
            <ul>
                <li>The <strong>+</strong> button next to <strong>Tags:</strong> creates a new tag, the <strong>Tags</strong> button of a tool assigns it.</li>
                <li>The pencil (rename) and trash (delete) buttons change a tag everywhere at once.</li>
                <li>With several tags selected, only tools that have <strong>all</strong> of them are shown.</li>
                <li>Tools and custom commands have separate tags.</li>
                <li>The order of the tags and how many rows are shown is set in the <strong>Settings</strong>.</li>
            </ul>
        `
    },
    {
        id: 'settings',
        title: "Settings",
        content: `<p>The <strong>Settings</strong> tab holds the tool folders, the appearance, Update All, Check for Updates, the update schedules (see <a class="help-link" data-help-link="scheduled_updates">Scheduled Updates</a>) and the backup.</p>`,
        children: [
            {
                id: 'folder_settings',
                title: "Tool Folders",
                content: `
                    <p>Tool folders are the folders where the plugin keeps your tools. You need at least one before you can upload anything. Add it on the <strong>Settings</strong> tab with <strong>Add Tool Folder</strong>, you can have several.</p>
                    <p><strong>Recommended</strong></p>
                    <ul>
                        <li><strong>/mnt/cache/system/custom_cli_tools</strong>: a folder in the <strong>system</strong> share on the cache, where Unraid keeps that share by default. It is already filled in when you add your first tool folder and stays there across reboots. Hardly anything else uses the system share, while cleanup tools for <strong>appdata</strong> may take unknown folders there for leftovers. The folder is created on the first upload if it does not exist yet.</li>
                    </ul>
                `,
                children: [
                    {
                        id: 'folder_locations',
                        title: "Where a Tool Folder Can Be",
                        content: `
                            <ul>
                                <li><strong>/mnt/cache/…</strong>: a folder directly on the pool named <strong>cache</strong>. The usual choice. For another pool use a share that lives on it, through /mnt/user/.</li>
                                <li><strong>/mnt/user/…</strong>: a folder in one of your shares. It works wherever Unraid keeps the share, also without a pool named cache.</li>
                                <li><strong>/mnt/diskX/…</strong>: a folder directly on one array disk, e.g. /mnt/disk1/tools.</li>
                                <li><strong>/mnt/user0/…</strong>: a share, but only its part on the array disks without the cache. Rarely needed.</li>
                                <li><strong>/mnt/disks/NAME/…</strong>: a disk of the Unassigned Devices plugin. Set the device to auto mount, otherwise its tools are missing after a reboot until the disk is mounted.</li>
                                <li><strong>/boot/…</strong>: the boot drive, only when Unraid runs from an internal drive, see the warning below.</li>
                            </ul>
                            <p>It is always a folder inside one of these places, never the place itself: <strong>/mnt/user/tools</strong> works, <strong>/mnt/user</strong> does not. The configuration folder of this plugin is refused as well.</p>
                            <p>
                                <i class="fa fa-exclamation-triangle"></i>
                                <strong>Do not use /boot/</strong> unless Unraid runs from an internal drive:
                            </p>
                            <ul>
                                <li>On a USB flash drive programs cannot run from /boot/ (only .sh, .py and .pyw scripts do), and the stick wears out faster.</li>
                                <li>/boot/ also holds the files Unraid needs to start. Only use a new, empty folder there, never one with other files in it.</li>
                                <li>The folder dialog warns you as soon as a path starts with /boot/.</li>
                            </ul>
                        `
                    },
                    {
                        id: 'folder_managing',
                        title: "Managing the Folders",
                        content: `
                            <ul>
                                <li><strong>Change Directory</strong> only changes the path in the plugin. Move the files to the new place yourself.</li>
                                <li><strong>Delete</strong> removes the folder from the plugin only, your files stay on the disk.</li>
                            </ul>
                        `
                    },
                    {
                        id: 'folder_reachable',
                        title: "Reachable Folders",
                        content: `
                            <ul>
                                <li>A folder can only be used while its disk is mounted: a share, the cache or an array disk while the array is started, a disk of Unassigned Devices while it is mounted, /boot/ always.</li>
                                <li>Checking this never wakes a sleeping disk.</li>
                                <li>Other folders are marked with <strong>(not reachable)</strong>, uploads only go to reachable ones and their tools show <strong>Tool folder not reachable</strong> until the disk is back.</li>
                            </ul>
                        `
                    },
                    {
                        id: 'folder_security',
                        title: "Keep Your Tool Folder Safe",
                        content: `
                            <ul>
                                <li>Every command runs as root, with full control over the server.</li>
                                <li>Example: your tool folder lies on a share that everybody in your network may write to. Someone swaps <strong>ffmpeg</strong> there for a harmful file with the same name. The next time you or a schedule runs ffmpeg, that file runs as root.</li>
                                <li>So only you should be able to change files in the tool folder. Using the share from your own PC is fine.</li>
                                <li>To check it, open the share on the <strong>Shares</strong> tab and look at <strong>SMB Security Settings</strong> and <strong>NFS Security Settings</strong>. Safe is <strong>Export: No</strong>, or <strong>Private</strong> with only your own user set to Read/Write.</li>
                                <li>A folder that is not shared at all, e.g. the default /mnt/cache/system/custom_cli_tools when system is not exported, is safe anyway.</li>
                            </ul>
                        `
                    }
                ]
            },
            {
                id: 'display_settings',
                title: "Appearance",
                content: `
                    <p>How the lists look, in the order of the <strong>Settings</strong> tab:</p>
                    <ul>
                        <li><strong>Tool Sorting</strong>: the order of the tool list: name, path and name (grouped by folder first), file size, date added or last modified. Tools with a display name are sorted by it, custom commands by their alias.</li>
                        <li><strong>Tool Sort Direction</strong>: ascending or descending.</li>
                        <li><strong>Tag Sorting</strong>: the order of the tags in the tag bar and the tag dialogs: most used first (then by name or by creation), by name or by creation date.</li>
                        <li><strong>Tag Sort Direction</strong>: ascending or descending. With a sorting by amount, descending shows the most used tags first.</li>
                        <li><strong>Collapse Tags After</strong>: how many rows of tags are shown before the tag bar folds up, the arrow below it opens the rest.</li>
                        <li><strong>List Layout</strong>: <strong>Masonry</strong> fills the columns one below the other, an opened entry only pushes down the entries below it. <strong>Grid</strong> keeps rows, an opened entry makes its whole row taller.</li>
                        <li><strong>Show Legend</strong>: the small explanation of the status colors below the tool list.</li>
                        <li><strong>Show File Size</strong>: where the size of a tool is shown: in the <strong>Header</strong> (the line with its name), in the <strong>Details</strong> (above its buttons), both or nowhere.</li>
                        <li><strong>Show Modified Date</strong>: the same for the date the file or folder of a tool was last changed, e.g. by an update.</li>
                        <li><strong>Show Date Added</strong>: the date a tool was added to the plugin, shown in its details.</li>
                        <li><strong>Show Command Preview</strong>: the first line of the executed command next to the alias of a custom command, or nothing for a calmer list.</li>
                        <li><strong>Search Behaviour</strong>: what the search fields look at, any mix of <strong>Display Name</strong> (the name shown in the list, for custom commands their alias), <strong>File Name</strong> (file or folder of a tool) and <strong>Commands</strong> (the command names and aliases). At least one stays ticked.</li>
                    </ul>
                `
            },
            {
                id: 'backup',
                title: "Backup",
                content: `
                    <ul>
                        <li><strong>Export Backup</strong> saves your setup as a ZIP file: tool folders, tool settings, tags and custom commands. The tool files themselves and the options of the Settings page are not part of it.</li>
                        <li><strong>Import Backup</strong> brings a saved ZIP back. It is fully checked first, if anything is wrong nothing is changed and you see why.</li>
                    </ul>
                    <p>
                        <i class="fa fa-exclamation-triangle"></i>
                        An import replaces your current settings. Uninstalling the plugin keeps them on the boot drive, installing it again brings them back.
                    </p>
                `
            }
        ]
    },
    {
        id: 'technical',
        title: "Technical Details (Advanced)",
        content: `<p>Background for the curious, not needed for normal use.</p>`,
        children: [
            {
                id: 'technical_commands',
                title: "How Commands Work",
                content: `
                    <ul>
                        <li>Unraid keeps /usr/bin in memory. At every boot the plugin writes a small wrapper script into /usr/bin for every command name, never a symlink, so another program writing a file of the same name there can never overwrite your tool.</li>
                        <li>Programs are started with <strong>exec -a &lt;name&gt;</strong>, so multi tool programs (AppImages, busybox) see the name they were called by. The files themselves are made executable automatically, .sh, .py and .pyw files need no shebang line.</li>
                        <li>A custom command needs no file of its own. Its text is written straight into the script in /usr/bin. That script runs in bash, or with the interpreter of a shebang line the command starts with. Its second line is a comment that marks the script as one the plugin created, so the plugin knows it may update or remove it.</li>
                        <li>Anything in /usr/bin or another command folder of the shell that the plugin did not create is never touched. Such a name is skipped and the tool turns <span class="tool-error">red</span>.</li>
                    </ul>
                `
            },
            {
                id: 'technical_uploads',
                title: "Uploads and File Checks",
                content: `
                    <ul>
                        <li>Binaries are checked against the processor architecture of the server, Python scripts against an installed Python (python3 or python is looked up again each time the command runs, e.g. from the Python Toolkit plugin), Windows programs are always flagged.</li>
                        <li>Files that wait for a decision stay in <strong>/tmp/${plugin}/</strong>, a restart of the server clears that folder.</li>
                        <li>Uploads are sent in pieces, a lost connection is retried. Unfinished uploads are removed after an hour.</li>
                        <li>Files starting with a dot (unless registered) and names with control characters or invalid UTF-8 are not shown and never linked.</li>
                        <li>New versions are recognized by their names with every number replaced by #: Image-ExifTool-13.59 and Image-ExifTool-13.61 both become Image-ExifTool-#. Update Another Tool... sorts by similarity of those names.</li>
                    </ul>
                `
            },
            {
                id: 'technical_archives',
                title: "Archive Safety",
                content: `
                    <ul>
                        <li>Entries pointing outside the folder (absolute paths, <strong>..</strong>, links leading out), device files and archives unpacking to more than 16 GB are refused, special permission bits are removed.</li>
                        <li>Extraction and downloads happen in hidden <strong>.ub_part_*</strong> entries of the tool folder and are only renamed into place when complete, leftovers are removed after an hour.</li>
                        <li>The libraries of a program are checked with the system's own loader, the program itself is never started for that.</li>
                    </ul>
                `
            },
            {
                id: 'technical_updates',
                title: "Updates in Detail",
                content: `
                    <ul>
                        <li>The progress windows of updates get every step pushed the moment it happens, through the Nchan service of Unraid that also feeds the Dashboard. The page never has to ask again and again.</li>
                        <li>Release updates look through the releases ordered by publishing time, drafts never count. With several matching files the highest version wins (n10.0 before n9.0).</li>
                        <li>The download is checked against the size and checksum the source states (GitHub both, Forgejo and Gitea the size, GitLab neither). An installed file is recognized by its SHA-256 checksum or its id on the source.</li>
                        <li>A release update of a single program or AppImage only takes a file that is no archive, checks its header (a Linux program of the right architecture) and replaces the tool under the name of the release file. A tool whose content already has the checksum the source states counts as up to date, even when it was uploaded by hand.</li>
                        <li>When the <strong>File Pattern</strong> is filled in from a file name, every version number becomes <strong>#</strong>. Names of systems (x86_64, x64, amd64, aarch64, linux64, ...) and digits at the start of a name (7z) stay as they are.</li>
                        <li>AppImage updates follow a zsync file or the GitHub variant over https. The new file is loaded into memory first (needs as much free RAM as the file is large) and checked by size, SHA-1 and architecture before it replaces the old one.</li>
                        <li>Only one update per tool runs at a time. A tool with update scripts stays locked until its post update script has ended.</li>
                        <li>Update scripts run from a file in <strong>/tmp/${plugin}/</strong> in a process group of their own, so the time limit also stops everything they started: first politely (SIGTERM), after five seconds by force (SIGKILL). The last 64 KB of their output are kept.</li>
                        <li>The result of the last check is kept in memory until the next check, an update of the tool or a restart of the server.</li>
                    </ul>
                `
            }
        ]
    }
];