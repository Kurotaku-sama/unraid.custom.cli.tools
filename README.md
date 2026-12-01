# <img src="images/icon.png" alt="Plugin Icon" height="48"> Custom CLI Tools Plugin for Unraid

**If you like my work feel free to support me on:**<br>
[![PayPal](https://img.shields.io/badge/PayPal-8A2BE2?style=for-the-badge&logo=paypal&labelColor=9370DB)](https://paypal.me/kurotaku1337)
[![Ko-fi](https://img.shields.io/badge/Kofi-8A2BE2?style=for-the-badge&logo=ko-fi&labelColor=9370DB)](https://ko-fi.com/kurotaku1337)

---

Custom CLI Tools brings Linux programs and scripts to the command line of your Unraid server. Upload a Linux program, an AppImage, a shell or Python script, or a program that comes as an archive with several files (e.g. ffmpeg or Java, they need their own libraries), and its commands work in every terminal and in your scripts. Unraid forgets anything you install by hand at the next reboot, these commands come back every time. No more installing a separate plugin for every small program, any of them can be added here and updated at any time. Python scripts need Python on the server, e.g. from the [Python Toolkit](https://github.com/Kurotaku-sama/unraid.python.toolkit) plugin.

The plugin also keeps your tools up to date with a click or on a schedule. Commands that are too long or hard to remember get a short name of your own as a Custom Command (basically an alias), e.g. `myserver` for `ssh root@192.168.1.10` or `find-bigfiles` for `find /mnt/user -type f -size +10G -mtime -30 -exec ls -lh {} +`.

<p align="center">
  <img src="images/screenshots/overview.png" alt="The Tools tab of Custom CLI Tools with the upload area and the tool list" width="900">
</p>

---

## Contents

- [Screenshots](#screenshots)
- [Installation](#installation)
- [Getting Started](#getting-started)
- [Features](#features)
- [Tool Examples](#tool-examples)
- [Support](#support)
- [Notes](#notes)
- [Disclaimer](#disclaimer)
- [Libraries Used](#libraries-used)

---

## Screenshots

<details>
<summary><strong>Help</strong>: a built in manual with search</summary>
<img src="images/screenshots/help.png" alt="The Help dialog">
</details>

<details>
<summary><strong>Tools</strong>: many tools are expanded here to show their settings, the <a href="#tool-examples">Tool Examples</a> below show each one in detail</summary>
<img src="images/screenshots/tools_page.png" alt="The tool list with many tools expanded" width="900">
</details>

<details>
<summary><strong>Custom Commands</strong>: short names for long commands or small scripts, usable in the terminal and in scripts</summary>
<img src="images/screenshots/custom_commands.png" alt="The Custom Commands tab with three custom commands" width="900">
</details>

<details>
<summary><strong>Uploading</strong>: files upload one after another, if another version is installed you choose to replace it or add it as a new tool</summary>
<img src="images/screenshots/upload.png" alt="The upload list with two tools that have another version installed" width="900">
</details>

<details>
<summary><strong>All uploads handled</strong>: every file shows whether it was added, replaced or extracted</summary>
<img src="images/screenshots/upload_done.png" alt="The upload list after every file was handled" width="900">
</details>

<details>
<summary><strong>Settings</strong>: tool folders, appearance, updates and backup</summary>
<img src="images/screenshots/settings.png" alt="The Settings tab" width="900">
</details>

<details>
<summary><strong>Update check</strong>: which tools have a newer version</summary>
<img src="images/screenshots/update_check.png" alt="The result of an update check">
</details>

<details>
<summary><strong>Orphaned Entries</strong>: commands whose file is gone, removed with one click</summary>
<img src="images/screenshots/orphaned_entries.png" alt="The Orphaned Entries tab" width="900">
</details>

---

## Installation

You can either install it from the Community Applications in your Unraid Server or manually.

1. Open **Plugins > Install Plugin**, paste this URL and click **Install**:
   ```
   https://raw.githubusercontent.com/Kurotaku-sama/unraid.custom.cli.tools/main/custom.cli.tools.plg
   ```

---

## Getting Started

1. On the **Settings** tab of **Utilities > Custom CLI Tools** click **Add Tool Folder**. Your uploaded programs are stored there. `/mnt/cache/system/custom_cli_tools` is already filled in and is created with the first upload. A folder on the cache pool is recommended rather than on the array, so a command never has to spin up the disks.
2. Download the Linux version of a program, e.g. from the website of the project or from its releases on GitHub and similar sites: the file with `linux` and `x86_64` in its name (also called `amd64` or `x64`), `musl` or `static` if there is a choice, no .deb or .rpm. Drop it onto the upload area of the **Tools** tab, an archive as it is.
3. **A single file** becomes a tool right away, its command is the full file name, e.g. `ctop-0.7.7-linux-amd64`. Give it a short name under **Commands** in the details of the tool, e.g. `ctop`, and click **Save**.<br>
   **An archive** (.zip, .tar.gz, ...) waits for **Extract as New Tool Bundle**, its commands are filled in, click **Save**.
4. Type the command in a terminal, e.g. `ctop` or `btop`.

The **Help/Manual** button explains every feature in great detail. It is very long, so learning by doing is usually quicker: the [Tool Examples](#tool-examples) below show how real tools are set up and are a good starting point. Whenever something is unclear, click the circled question mark next to it, it jumps straight to the matching part of the help.

---

## Features

- **Programs as Commands**: Upload a program, AppImage or shell or Python script and it works as a terminal command, nothing to install or set up (Python scripts need Python, e.g. from the [Python Toolkit](https://github.com/Kurotaku-sama/unraid.python.toolkit) plugin). Files and folders copied into the tool folder by hand are added with one click on Register
- **Survives Reboots**: Every command is back after a restart, nothing to set up again
- **Tool Bundles**: Programs that bring their own libraries along, like Java or ffmpeg, are added as a whole folder with all their commands
- **Checks**: Files that cannot run on your server are flagged before they are added
- **Environment Variables**: Optional per tool, e.g. to keep the settings and data of a program outside of RAM and safe from updates
- **Updates**: With one click or on a schedule, from GitHub and similar sites or the program itself. A tool whose program is running right now is skipped by default, the next update tries again
- **Update Scripts**: Optionally run your own script before and after the update of a tool, e.g. to stop and restart a service that uses it
- **Custom Commands**: A short name for a long command or a small script, in bash or, with a shebang line, e.g. in Python
- **Tags and Search**: Keep many tools organized with tags, notes and nicer names
- **Backup**: Export your setup and bring it back on the same or another server
- **And much more**

---

## Tool Examples

A few tools from a real server, each set up a bit differently. Click one to see its settings.

<details>
<summary><strong>ctop</strong>: a single program</summary>
<br>
The display name is set to <code>ctop</code>, so the list does not show the version and architecture of the file name.
<br><br>
<img src="images/screenshots/tool_ctop.png" alt="The tool ctop opened in the tool list" width="320">
</details>

<details>
<summary><strong>yt-dlp</strong>: updates itself</summary>
<br>
The update runs through its own <code>--update</code> parameter. <code>yt-dlp</code> and <code>ytdl</code> are extra names for the same file.
<br><br>
<img src="images/screenshots/tool_ytdlp.png" alt="The tool yt-dlp opened in the tool list" width="320">
</details>

<details>
<summary><strong>MKVToolNix</strong>: AppImage update</summary>
<br>
Four tools in one AppImage, each its own command. Updates come from the update information inside the AppImage.
<br><br>
<img src="images/screenshots/tool_mkvtoolnix.png" alt="The tool MKVToolNix opened in the tool list" width="320">
</details>

<details>
<summary><strong>ImageMagick</strong>: AppImage with GitHub updates</summary>
<br>
Six commands from one file. Updates come from the GitHub releases, the file pattern picks the right download.
<br><br>
<img src="images/screenshots/tool_imagemagick.png" alt="The tool ImageMagick opened in the tool list" width="320">
</details>

<details>
<summary><strong>btop</strong>: tool bundle with one command</summary>
<br>
The archive was extracted into its own folder, its one command points to <code>bin/btop</code>. Updates come from a GitHub repository. btop is a single program, but it has no update parameter and its releases only come as archives. Adding the archive as a tool bundle is what makes these updates possible.
<br><br>
<img src="images/screenshots/tool_btop.png" alt="The tool btop opened in the tool list" width="320">
</details>

<details>
<summary><strong>ffmpeg</strong>: tool bundle with several commands</summary>
<br>
The archive was extracted into its own folder, the commands point to files in its <code>bin</code> folder. Updates come from a GitHub repository.
<br><br>
<img src="images/screenshots/tool_ffmpeg.png" alt="The tool ffmpeg opened in the tool list" width="320">
</details>

<details>
<summary><strong>Java</strong>: tool bundle with many commands</summary>
<br>
A whole Java runtime with five commands from its <code>bin</code> folder, updated from GitHub.
<br><br>
<img src="images/screenshots/tool_java.png" alt="The tool Java opened in the tool list" width="320">
</details>

<details>
<summary><strong>7-Zip</strong>: tool bundle with update scripts</summary>
<br>
Three commands, <code>7z</code> is an extra name for <code>7zz</code>. Updates come from GitHub, the <code>#</code> in the file pattern stands for the version number. The opened Pre/Post Update Scripts section can run your own script before and after every update.
<br><br>
<img src="images/screenshots/tool_7zz.png" alt="The tool 7-Zip opened in the tool list with its update scripts section" width="320">
</details>

<details>
<summary><strong>FileBot</strong>: tool bundle with environment variables</summary>
<br>
A portable tool bundle, Java comes from the Java tool bundle. Its start script keeps the license, settings, cache and history in a <code>data</code> folder inside its own folder, which an update of the tool bundle would replace. The environment variable <code>FILEBOT_OPTS</code> under <strong>Advanced</strong> moves all of it to <code>/mnt/cache/system/custom_cli_tools_FileBot</code>, next to the tool folder, where it survives every update. The <code>libmediainfo</code> that comes with FileBot needs libraries Unraid does not have, so <code>-Djna.library.path</code> points FileBot to a working copy in that folder. The copy was taken from the Python package <code>pymediainfo</code>, installed with the <a href="https://github.com/Kurotaku-sama/unraid.python.toolkit">Python Toolkit</a> plugin. The whole value under <strong>Environment Variables</strong>:

<pre>FILEBOT_OPTS=-Dapplication.dir=/mnt/cache/system/custom_cli_tools_FileBot \
    -Dapplication.cache=/mnt/cache/system/custom_cli_tools_FileBot/cache \
    -Duser.home=/mnt/cache/system/custom_cli_tools_FileBot \
    -Dnet.filebot.util.prefs.file=/mnt/cache/system/custom_cli_tools_FileBot/prefs.properties \
    -Dnet.filebot.license=/mnt/cache/system/custom_cli_tools_FileBot/.license \
    -Djna.library.path=/mnt/cache/system/custom_cli_tools_FileBot/lib</pre>

<img src="images/screenshots/tool_filebot.png" alt="The tool FileBot opened in the tool list with its environment variables" width="320">
</details>

---

## Support

For support or bug reports, check out the [Unraid forum thread](https://forums.unraid.net/topic/201495-plugin-custom-cli-tools/), open an [issue on GitHub](https://github.com/Kurotaku-sama/unraid.custom.cli.tools/issues) or contact me via Discord: **Kurotaku**. Please describe the exact steps to reproduce the problem, add your Unraid version and, if possible, logs or screenshots of the error.

---

## Notes

- Requires Unraid 6.9 or newer. The design is built on the styles of Unraid 7.2+, on older versions every feature works, but some colors and borders may be missing.
- The recommended place for your tools is a folder in the system share on the cache, e.g. `/mnt/cache/system/custom_cli_tools`. Apart from Docker and VM images the system share is hardly used, so the tools are out of the way there. Use the boot drive (`/boot`) only when Unraid boots from an internal drive. Unraid cannot run programs directly from a USB flash drive, and frequent writes wear it out.
- Commands that Unraid or other plugins bring along are never replaced.
- Every command runs as root. If others in your network can write to the share with your tool folder, they could swap a tool for a harmful file with the same name, which then runs as root the next time it is used. So only you should be able to change files there. Check it on the **Shares** tab under **SMB Security Settings** and **NFS Security Settings** of the share: **Export: No**, or **Private** with only your own user on Read/Write, is safe.
- Uninstalling removes all commands, your settings and tool files stay. Installing the plugin again brings everything back.
- The configuration is stored in `/boot/config/plugins/custom.cli.tools/` (`tools.json`, `commands.json`, `tags.json`). If one of these files is ever damaged, the [json_samples](json_samples) folder shows how they are built.

---

## Disclaimer

This plugin is provided as-is without warranty. The developer cannot be held responsible for any data loss or system instability. Always maintain backups of important scripts, tools and configurations.

---

## Libraries Used

- **[CodeMirror](https://codemirror.net/)**
  Used to provide a syntax-highlighted editor for custom commands.
- **[SweetAlert2](https://sweetalert2.github.io/)**
  Used for every dialog and notification, styled to match the Unraid theme.