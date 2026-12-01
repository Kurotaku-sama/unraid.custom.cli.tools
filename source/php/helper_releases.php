<?
// Updates of tools from the releases of a repository on GitHub, GitLab, Forgejo or Gitea.
// A tool bundle extracts the release file, a tool is replaced by it.

require_once __DIR__ . '/helper_basics.php';
require_once __DIR__ . '/helper_extraction.php';
require_once __DIR__ . '/helper_bundles.php';
require_once __DIR__ . '/helper_updates.php';

// ========================
// Constants
// ========================

// Release sources a tool can follow, by their stored name
const release_update_providers = ['github' => 'GitHub', 'gitlab' => 'GitLab', 'forgejo' => 'Forgejo', 'gitea' => 'Gitea'];

// Host used when only "owner/repo" is typed, the public instance of each provider.
// js/tool_updates.js has the same list, a repository on one of these hosts is shown without its domain.
const release_default_hosts = [
    'github' => 'github.com',
    'gitlab' => 'gitlab.com',
    'forgejo' => 'codeberg.org',
    'gitea' => 'gitea.com'
];

// Largest release file an update downloads, in bytes
const max_release_bytes = 4294967296;

// ========================
// Release sources
// ========================

function is_valid_update_provider($provider) {
    return is_string($provider) && array_key_exists($provider, release_update_providers);
}

// Brings a typed repository into the stored form "https://host/path", null when it does not fit the provider.
// Accepted are "owner/repo", "host/owner/repo" and full https addresses, also of a page inside the repository
// (e.g. ".../releases"). GitLab allows nested groups ("group/subgroup/project").
function normalize_update_source($provider, $value) {
    if (!is_valid_update_provider($provider))
        return null;

    $value = trim((string)$value);

    // Only https is accepted, an address without a scheme counts as https
    if (preg_match('#^https://#i', $value) === 1)
        $address = substr($value, 8);
    elseif (preg_match('#^[a-z][a-z0-9+.-]*://#i', $value) === 1)
        return null;
    else
        $address = $value;

    // Query, fragment, a trailing slash or ".git" are no part of the repository
    $address = preg_replace('#[?\#].*$#', '', $address);
    $address = preg_replace('#(\.git)?/*$#iD', '', $address);
    $segments = explode('/', $address);

    // A first segment with a dot or a port is a host, owners and groups never contain one
    $looks_like_host = preg_match('/^[a-z0-9-]+(\.[a-z0-9-]+)*(:\d{1,5})?$/iD', $segments[0]) === 1;
    $has_host = $looks_like_host && strpbrk($segments[0], '.:') !== false;
    $host = $has_host ? strtolower(array_shift($segments)) : release_default_hosts[$provider];

    if ($provider === 'github' && $host === 'www.github.com')
        $host = 'github.com';

    // GitHub releases are only read from github.com, the other providers are often self hosted
    if ($provider === 'github' && $host !== 'github.com')
        return null;

    // GitLab separates the project from its pages with "/-/", the others have exactly owner and repo
    if ($provider === 'gitlab') {
        $page_index = array_search('-', $segments, true);

        if ($page_index !== false)
            $segments = array_slice($segments, 0, $page_index);
    } else
        $segments = array_slice($segments, 0, 2);

    if (count($segments) < 2 || count($segments) > 20)
        return null;

    foreach ($segments as $segment)
        if (preg_match('/^[\w.-]+$/D', $segment) !== 1 || $segment === '.' || $segment === '..')
            return null;

    $path = implode('/', $segments);
    return "https://{$host}/{$path}";
}

// A release file pattern, its wildcards are explained at find_release_asset()
function is_valid_asset_pattern($pattern) {
    return has_only_safe_characters($pattern) && strlen($pattern) <= 255 && strpos($pattern, '/') === false;
}

// A release update needs a provider, its repository in the stored form and a pattern
function has_release_update_source($meta) {
    $settings = $meta['settings'] ?? [];
    $provider = $settings['update_provider'] ?? null;
    $source = (string)($settings['update_source'] ?? '');

    return is_valid_update_provider($provider)
        && $source !== ''
        && normalize_update_source($provider, $source) === $source
        && is_valid_asset_pattern($settings['update_asset'] ?? null);
}

// ========================
// Archive updates
// ========================

// Updates a tool bundle from its release source: finds the newest matching file, verifies it,
// extracts it and swaps the folder
function execute_bundle_update($target_path, $folder_name, $meta) {
    // A folder name that looks like a number is an integer key in PHP
    $folder_name = (string)$folder_name;

    if (!is_valid_bundle_folder_name($folder_name) || !is_safe_dir_path($target_path))
        return get_update_result(false, 'Error: Invalid folder name or folder path.');

    if (!has_release_update_source($meta))
        return get_update_result(false, 'Error: No update source, repository and file pattern are set for this tool bundle.');

    if (!is_dir($target_path))
        return get_update_result(false, "Error: The folder {$target_path} does not exist.");

    // Neither the time limit nor a closed browser tab may cut an update off halfway
    set_time_limit(0);
    ignore_user_abort(true);

    $lock_handle = acquire_update_lock("{$target_path}/{$folder_name}", $lock_error);
    if ($lock_handle === null)
        return get_update_result(false, "Error: {$lock_error}");

    // Every step below ends in a return, so the lock is released here for all of them
    $result = run_bundle_update($target_path, $folder_name, $meta);
    release_update_lock($lock_handle);

    return $result;
}

// The steps of an archive update, the caller holds the update lock
function run_bundle_update($target_path, $folder_name, $meta) {
    $settings = $meta['settings'];
    $allow_prerelease = filter_var($settings['update_prerelease'] ?? false, FILTER_VALIDATE_BOOLEAN);
    $full_tool_path = "{$target_path}/{$folder_name}";

    set_update_step($full_tool_path, 'Looking for the newest release...');

    $found = find_release_asset(
        $settings['update_provider'],
        $settings['update_source'],
        (string)$settings['update_asset'],
        $allow_prerelease
    );

    if (isset($found['error']))
        return get_update_result(false, "Error: {$found['error']}");

    $asset = $found['asset'];
    $asset_name = $asset['name'];
    $release_name = $found['release']['name'];

    if (is_release_asset_installed($target_path, $folder_name, $meta, $asset['marker']))
        return get_update_result(true, "Already up to date ({$asset_name}, {$release_name}).");

    // The file name comes from the provider and is checked like an uploaded name
    if (!is_safe_filename($asset_name) || get_archive_kind($asset_name) === null)
        return get_update_result(false, "Error: The release file '{$asset_name}' is no supported archive.");

    $download = download_release_asset($asset, $target_path, $full_tool_path);

    if (isset($download['error']))
        return get_update_result(false, "Error: {$download['error']}");

    $download_path = $download['path'];

    // From here on it works like an uploaded archive extracted as the update of this tool
    set_update_step($full_tool_path, 'Unpacking...');
    $extracted = extract_archive($download_path, $asset_name, $target_path);
    @unlink($download_path);

    if (isset($extracted['error']))
        return get_update_result(false, "Error: {$extracted['error']}");

    set_update_step($full_tool_path, 'Installing...');

    // The entry moves to the new folder name (e.g. a new version number) and keeps every setting
    $installed = install_bundle_tree($target_path, $extracted['name'], $extracted, [
        'archive_file' => $asset_name,
        'folder_size' => $extracted['size'],
        'release_marker' => $asset['marker']
    ], false, $folder_name);

    if ($installed['error'] !== null)
        return get_update_result(false, "Error: {$installed['error']}");

    $lines = ["Updated to {$asset_name} ({$release_name}, {$download['summary']})."];

    if ($installed['renamed_from'] !== null)
        $lines[] = "The folder is now named {$installed['name']}.";

    foreach ($installed['removed_commands'] as $removed_command)
        $lines[] = "Removed the command {$removed_command}, its program no longer exists in the new version.";

    $all_lines = array_merge($lines, $installed['warnings'], $installed['sync_errors']);
    return get_update_result(true, implode("\n", $all_lines));
}

// ========================
// File updates
// ========================

// Updates a tool from its release source: finds the newest matching file, verifies it
// and puts it in place of the old one under the name of the release file
function execute_file_release_update($target_path, $filename, $meta) {
    // A file name that looks like a number is an integer key in PHP
    $filename = (string)$filename;
    $full_path = "{$target_path}/{$filename}";

    if (!is_safe_filename($filename) || !is_safe_dir_path($target_path))
        return get_update_result(false, 'Error: Invalid file name or folder path.');

    if (!has_release_update_source($meta))
        return get_update_result(false, 'Error: No update source, repository and file pattern are set for this tool.');

    if (!is_file($full_path))
        return get_update_result(false, "Error: File not found at {$full_path}");

    // Neither the time limit nor a closed browser tab may cut an update off halfway
    set_time_limit(0);
    ignore_user_abort(true);

    $lock_handle = acquire_update_lock($full_path, $lock_error);
    if ($lock_handle === null)
        return get_update_result(false, "Error: {$lock_error}");

    // Every step below ends in a return, so the lock is released here for all of them
    $result = run_file_release_update($target_path, $filename, $meta);
    release_update_lock($lock_handle);

    return $result;
}

// The steps of a file update from a release, the caller holds the update lock
function run_file_release_update($target_path, $filename, $meta) {
    $settings = $meta['settings'];
    $allow_prerelease = filter_var($settings['update_prerelease'] ?? false, FILTER_VALIDATE_BOOLEAN);
    $full_tool_path = "{$target_path}/{$filename}";

    set_update_step($full_tool_path, 'Looking for the newest release...');

    $found = find_release_asset(
        $settings['update_provider'],
        $settings['update_source'],
        (string)$settings['update_asset'],
        $allow_prerelease
    );

    if (isset($found['error']))
        return get_update_result(false, "Error: {$found['error']}");

    $asset = $found['asset'];
    $asset_name = $asset['name'];
    $release_name = $found['release']['name'];

    if (is_release_asset_installed($target_path, $filename, $meta, $asset['marker']))
        return get_update_result(true, "Already up to date ({$asset_name}, {$release_name}).");

    // The file name comes from the provider and becomes the new name of the tool
    if (!is_safe_filename($asset_name))
        return get_update_result(false, "Error: The release file '{$asset_name}' has a name that is not allowed.");

    // A packed program needs its whole folder, the tool cannot take it
    if (get_archive_kind($asset_name) !== null)
        return get_update_result(false, "Error: The release file '{$asset_name}' is an archive. Upload it once as a tool bundle, that one can update from it.");

    $download = download_release_asset($asset, $target_path, $full_tool_path);

    if (isset($download['error']))
        return get_update_result(false, "Error: {$download['error']}");

    // Only the header is checked (ELF of the right architecture), the file is never run
    $check = is_valid_file($download['path']);

    if (!$check['ok']) {
        @unlink($download['path']);
        return get_update_result(false, "Error: The downloaded file is not usable. {$check['error']}");
    }

    // The tool takes the name of the release file and keeps every setting
    set_update_step($full_tool_path, 'Installing...');
    $installed = install_file_replacement($target_path, $filename, $asset_name, $download['path'], [
        'release_marker' => $asset['marker']
    ]);

    if ($installed['error'] !== null) {
        @unlink($download['path']);
        return get_update_result(false, "Error: {$installed['error']}");
    }

    $lines = ["Updated to {$asset_name} ({$release_name}, {$download['summary']})."];
    return get_update_result(true, implode("\n", array_merge($lines, $installed['sync_errors'])));
}

// ========================
// Releases
// ========================

// Tells whether the release file with this marker is the installed version of a tool.
// A tool bundle remembers the marker of its last release update.
// A tool also counts as current when its content has the checksum the provider states,
// so a file uploaded by hand is recognized as well.
function is_release_asset_installed($target_path, $filename, $meta, $marker) {
    $tool_path = "{$target_path}/{$filename}";

    if ($marker === ($meta['meta']['release_marker'] ?? null))
        return file_exists($tool_path);

    if (is_bundle_entry($meta) || strpos($marker, 'sha256:') !== 0 || !is_file($tool_path))
        return false;

    $file_hash = hash_file('sha256', $tool_path);
    return "sha256:{$file_hash}" === $marker;
}

// Downloads a release file into a hidden file of the target folder and verifies it against what the provider
// states. $full_tool_path is the tool whose update step shows the progress.
// Returns path and a summary of the size and how far it was verified, or an error.
function download_release_asset($asset, $target_path, $full_tool_path) {
    $asset_name = $asset['name'];
    $asset_size = $asset['size'];
    $marker = $asset['marker'];

    // GitLab states no size, its download is then only limited by the largest allowed release file
    if ($asset_size < 0 || $asset_size > max_release_bytes)
        return ['error' => "The release file '{$asset_name}' is larger than allowed."];

    $has_size = $asset_size > 0;
    $free_space = @disk_free_space($target_path);

    if ($has_size && $free_space !== false && $free_space < $asset_size + space_reserve_bytes)
        return ['error' => 'Not enough free space in the folder for the update.'];

    remove_stale_part_entries($target_path);

    // The download goes straight into a hidden file of the target folder, /tmp lives in RAM
    $download_path = get_part_path($target_path, '.download');
    $size_limit = $has_size ? $asset_size : max_release_bytes;
    $curl_options = "--fail --max-filesize {$size_limit} --speed-limit 10240 --speed-time 30";

    // Without a stated size the step shows no percentage
    set_update_step($full_tool_path, "Downloading {$asset_name}...", $download_path, $has_size ? $asset_size : 0);
    $download_error = run_curl($asset['url'], $download_path, $curl_options, $full_tool_path, $http_code);

    if ($download_error !== null) {
        @unlink($download_path);
        return ['error' => "The download failed. {$download_error}"];
    }

    // PHP caches file sizes, the cache is cleared to read the size of the finished download
    set_update_step($full_tool_path, 'Verifying the download...');
    clearstatcache(true, $download_path);
    $downloaded_size = (int)filesize($download_path);
    $has_digest = strpos($marker, 'sha256:') === 0;
    $downloaded_hash = hash_file('sha256', $download_path);

    // A download that does not match what the provider states is never installed
    $size_differs = $has_size && $downloaded_size !== $asset_size;
    $hash_differs = $has_digest && "sha256:{$downloaded_hash}" !== $marker;

    if ($size_differs || $hash_differs) {
        @unlink($download_path);
        return ['error' => 'The downloaded file does not match the size and checksum the source states for it.'];
    }

    // The summary tells how far the download could be verified
    $size_text = format_file_size($downloaded_size);

    if ($has_digest)
        $verified_text = 'size and checksum verified';
    elseif ($has_size)
        $verified_text = 'size verified, the source states no checksum for this file';
    else
        $verified_text = 'the source states neither size nor checksum for this file';

    return ['path' => $download_path, 'summary' => "{$size_text}, {$verified_text}"];
}

// Finds the newest release file of a repository that matches the pattern.
// In the pattern * stands for any text, ? for one character and # for a version number (9.0 or 10.1.2).
// # keeps a pattern from matching variants of the same file: "gpl-#" never matches "gpl-shared-9.0".
// Releases are ordered by publishing time, drafts never count and pre-releases only when allowed.
// When several files of the newest release match, the highest version wins (n10.0 before n9.0).
function find_release_asset($provider, $source, $pattern, $allow_prerelease) {
    $host = (string)parse_url($source, PHP_URL_HOST);
    $port = parse_url($source, PHP_URL_PORT);
    $host_with_port = $port !== null ? "{$host}:{$port}" : $host;
    $path = ltrim((string)parse_url($source, PHP_URL_PATH), '/');

    // GitLab addresses a project by its whole path in one url encoded segment
    if ($provider === 'github')
        $api_url = "https://api.github.com/repos/{$path}/releases?per_page=20";
    elseif ($provider === 'gitlab') {
        $encoded_path = rawurlencode($path);
        $api_url = "https://{$host_with_port}/api/v4/projects/{$encoded_path}/releases?per_page=20";
    } else
        $api_url = "https://{$host_with_port}/api/v1/repos/{$path}/releases?limit=20";

    $response = fetch_json($api_url, 16777216);

    if (isset($response['error']))
        return $response;

    $provider_name = release_update_providers[$provider];
    $http_code = $response['http_code'];

    // 403 and 429 mean the limit of anonymous API requests is used up for now
    if ($http_code === 403 || $http_code === 429)
        return ['error' => "The {$provider_name} API limit is reached or access was refused, please try again later."];

    // A private repository answers like a missing one
    if ($http_code === 401 || $http_code === 404)
        return ['error' => "{$provider_name} knows no public repository {$source}."];

    if ($http_code !== 200 || !is_array($response['data']))
        return ['error' => "The releases of {$source} could not be loaded (HTTP {$http_code})."];

    $releases = [];

    foreach ($response['data'] as $release) {
        if (!is_array($release))
            continue;

        if ($provider === 'gitlab')
            $normalized = normalize_gitlab_release($release);
        else
            $normalized = normalize_github_style_release($release);

        if (!$normalized['draft'] && ($allow_prerelease || !$normalized['prerelease']))
            $releases[] = $normalized;
    }

    // Providers write times with different time zones ("Z" or "+01:00"), so they are compared as points in time
    usort($releases, fn($a, $b) => ((int)strtotime($b['published_at'])) <=> ((int)strtotime($a['published_at'])));

    $name_regex = str_replace(['\\*', '\\?', '\\#'], ['.*', '.', '[0-9]+(?:\\.[0-9]+)*'], preg_quote($pattern, '#'));

    foreach ($releases as $release) {
        $matching_assets = [];

        foreach ($release['assets'] as $asset)
            if (preg_match("#^{$name_regex}$#D", $asset['name']) === 1)
                $matching_assets[] = $asset;

        if (empty($matching_assets))
            continue;

        usort($matching_assets, fn($a, $b) => strnatcmp($b['name'], $a['name']));

        return ['asset' => $matching_assets[0], 'release' => $release];
    }

    $release_kind = $allow_prerelease ? 'release or pre-release' : 'release';
    return ['error' => "No {$release_kind} of {$source} has a file matching '{$pattern}'."];
}

// One release of GitHub, Forgejo or Gitea in the common form, all three share the same fields.
// GitHub states a checksum and an update time for every file, Forgejo and Gitea only a creation time.
function normalize_github_style_release($release) {
    $assets = [];

    foreach ((array)($release['assets'] ?? []) as $asset) {
        if (!is_array($asset))
            continue;

        $asset_time = $asset['updated_at'] ?? ($asset['created_at'] ?? '');
        $assets[] = [
            'name' => (string)($asset['name'] ?? ''),
            'size' => (int)($asset['size'] ?? 0),
            'url' => (string)($asset['browser_download_url'] ?? ''),
            'marker' => get_asset_marker($asset['id'] ?? 0, $asset['digest'] ?? '', $asset_time)
        ];
    }

    return [
        'name' => trim((string)($release['name'] ?? '')) ?: (string)($release['tag_name'] ?? ''),
        'published_at' => (string)($release['published_at'] ?? ($release['created_at'] ?? '')),
        'draft' => !empty($release['draft']),
        'prerelease' => !empty($release['prerelease']),
        'assets' => $assets
    ];
}

// One GitLab release in the common form. Its files are links without size or checksum.
// A release dated in the future is marked as upcoming, which counts as a pre-release.
function normalize_gitlab_release($release) {
    $assets = [];
    $released_at = (string)($release['released_at'] ?? '');

    foreach ((array)($release['assets']['links'] ?? []) as $link) {
        if (!is_array($link))
            continue;

        $assets[] = [
            'name' => (string)($link['name'] ?? ''),
            'size' => 0,
            'url' => (string)($link['direct_asset_url'] ?? ($link['url'] ?? '')),
            'marker' => get_asset_marker($link['id'] ?? 0, '', $released_at)
        ];
    }

    return [
        'name' => trim((string)($release['name'] ?? '')) ?: (string)($release['tag_name'] ?? ''),
        'published_at' => $released_at,
        'draft' => false,
        'prerelease' => !empty($release['upcoming_release']),
        'assets' => $assets
    ];
}

// Identifies the exact file of a release: its SHA-256 when the provider states one,
// otherwise its id and time, which change with every new upload
function get_asset_marker($asset_id, $digest, $time) {
    $digest = strtolower((string)$digest);

    if (preg_match('/^sha256:[0-9a-f]{64}$/D', $digest) === 1)
        return $digest;

    $asset_id = (int)$asset_id;
    $time = preg_replace('/[^0-9A-Za-z:.+\-]/', '', (string)$time);

    return "id:{$asset_id}:{$time}";
}