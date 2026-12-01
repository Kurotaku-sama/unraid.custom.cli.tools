<?
// The Settings page: the update schedule, its cron file and the rendering of the setting rows.
// Unraid's own form handler stores every setting in the cfg file when Apply is clicked. Right before, the
// schedule becomes a cron file on the flash drive, which Unraid's update_cron merges into its cron table.
// The schedule choices that follow the array instead of the clock are run by event/disks_mounted.

require_once __DIR__ . '/helper_basics.php';
require_once __DIR__ . '/defaults/helper_settings_page.php';

// ========================
// Constants
// ========================

// Every schedule a person can choose with the label of its dropdown, the same choices User Scripts offers
const schedule_frequencies = [
    'disabled' => 'Schedule Disabled',
    'hourly' => 'Scheduled Hourly',
    'daily' => 'Scheduled Daily',
    'weekly' => 'Scheduled Weekly',
    'monthly' => 'Scheduled Monthly',
    'array_start' => 'At Startup of Array',
    'first_array_start' => 'At First Array Start Only',
    'custom' => 'Custom'
];

// What a scheduled run does with the tools set to Automatic Updates: Yes.
// Tools set to No are only checked and marked in the list in every mode except Disabled.
const update_modes = [
    'disabled' => 'Disabled',
    'notify' => 'Notify only',
    'install' => 'Install and notify',
    'install_silent' => 'Install silently'
];

// Cron times of the fixed schedules. Daily, weekly (Sunday) and monthly (1st) run at 4:10 at night.
const schedule_cron_times = ['hourly' => '10 * * * *', 'daily' => '10 4 * * *', 'weekly' => '10 4 * * 0', 'monthly' => '10 4 1 * *'];

// The five fields of a cron time in their order, with the values each one accepts.
// Day of week takes 0 and 7 for Sunday.
const cron_field_limits = [
    ['name' => 'minute', 'min' => 0, 'max' => 59],
    ['name' => 'hour', 'min' => 0, 'max' => 23],
    ['name' => 'day of month', 'min' => 1, 'max' => 31],
    ['name' => 'month', 'min' => 1, 'max' => 12],
    ['name' => 'day of week', 'min' => 0, 'max' => 7]
];

// Where size and date of a tool can be shown: next to its name, above its buttons, both or nowhere
const meta_placement_options = ['header' => 'Header', 'details' => 'Details', 'both' => 'Header and Details', 'hidden' => 'Hidden'];

// ========================
// Update schedules
// ========================

// Returns the update schedule (frequency, custom cron time, mode) with defaults for anything missing or invalid
function load_update_schedule() {
    // The person's values with default.cfg filled in
    $cfg = parse_plugin_cfg(plugin_name);
    $frequency = (string)($cfg['update_schedule'] ?? 'disabled');
    $custom = (string)($cfg['update_schedule_custom'] ?? '');
    $mode = (string)($cfg['update_mode'] ?? 'disabled');

    if (!array_key_exists($frequency, schedule_frequencies))
        $frequency = 'disabled';

    if (validate_cron_expression($custom) !== null)
        $custom = '';

    if (!array_key_exists($mode, update_modes))
        $mode = 'disabled';

    return ['frequency' => $frequency, 'custom' => $custom, 'mode' => $mode];
}

// A scheduled run only happens when both the schedule and the mode are set
function is_update_schedule_active($schedule) {
    return $schedule['frequency'] !== 'disabled' && $schedule['mode'] !== 'disabled';
}

// Checks a cron time, returns why it is not valid or null when it is.
// It needs exactly five fields separated by one space, the cron of Unraid knows no seconds or years.
// A field is a comma list of parts. A part is "*", a number or a range "a-b".
// "*" and a range may end with a step "/n". Names (MON, JAN) and shortcuts (@daily) are not accepted.
// The same function exists in JS under the same name, both give the same answers.
function validate_cron_expression($expression) {
    if (!is_string($expression) || preg_match('/^\S+( \S+){4}$/D', $expression) !== 1)
        return 'A cron time needs exactly five fields separated by a space, e.g. 0 4 * * *.';

    foreach (explode(' ', $expression) as $index => $field) {
        $limits = cron_field_limits[$index];
        $position = $index + 1;
        $field_error = "Field {$position} ({$limits['name']}) must be *, a number from {$limits['min']} to {$limits['max']}, a range like 1-5, a list like 1,15 or a step like */15.";

        foreach (explode(',', $field) as $part) {
            // Group 1 is "*", groups 2 and 3 are a number or a range, group 4 is the step
            if (preg_match('#^(?:(\*)|(\d+)(?:-(\d+))?)(?:/(\d+))?$#D', $part, $match) !== 1)
                return $field_error;

            $is_star = ($match[1] ?? '') === '*';
            $has_range = ($match[3] ?? '') !== '';
            $step = ($match[4] ?? '') !== '' ? (int)$match[4] : null;

            // A step only follows "*" or a range and lies between 1 and the largest value of the field
            if ($step !== null && (!($is_star || $has_range) || $step < 1 || $step > $limits['max']))
                return $field_error;

            if ($is_star)
                continue;

            // A range runs forward and stays inside the values of the field
            $start = (int)$match[2];
            $end = $has_range ? (int)$match[3] : $start;

            if ($start < $limits['min'] || $end > $limits['max'] || $start > $end)
                return $field_error;
        }
    }

    return null;
}

// Checks the posted schedule and writes the cron table. Unraid's form handler stores the values in the cfg file
// right after. Returns the error message or null.
function apply_update_schedule($posted) {
    $frequency = is_string($posted['frequency'] ?? null) ? $posted['frequency'] : '';
    $mode = is_string($posted['mode'] ?? null) ? $posted['mode'] : '';

    // Space around is removed, runs of spaces become one
    $custom = trim((string)preg_replace('/\s+/', ' ', (string)($posted['custom'] ?? '')));

    if (!array_key_exists($frequency, schedule_frequencies))
        return 'Unknown schedule.';

    if (!array_key_exists($mode, update_modes))
        return 'Unknown update mode.';

    // Only a custom schedule needs its cron time, the others keep a valid one for a later switch back
    $cron_error = validate_cron_expression($custom);

    if ($frequency === 'custom' && $cron_error !== null)
        return $cron_error;

    $custom = $cron_error === null ? $custom : '';
    return apply_schedule_cron(['frequency' => $frequency, 'custom' => $custom, 'mode' => $mode]);
}

// Writes the cron file of the schedule, or removes it when nothing runs on the clock, and lets Unraid reload
// its cron table. Returns the error message or null.
// One run checks and, depending on the mode, installs. --scheduled lets run_updates.php read the mode itself.
function apply_schedule_cron($schedule) {
    $update_script = emhttp_dir . '/php/run_updates.php';
    $frequency = $schedule['frequency'];
    $cron_time = schedule_cron_times[$frequency] ?? '';

    if ($frequency === 'custom')
        $cron_time = $schedule['custom'];

    // A disabled schedule or mode and the schedules that follow the array have no cron line
    if (!is_update_schedule_active($schedule))
        $cron_time = '';

    // The last line needs its line break: Unraid joins the cron files of every plugin, and a line without one
    // would run into the next file. This is the one file that ends with a line break on purpose.
    $plugin = plugin_name;
    $cron_content = "# Generated cron schedule for {$plugin}\n{$cron_time} /usr/bin/php {$update_script} --all --scheduled > /dev/null 2>&1\n";

    if ($cron_time === '')
        @unlink(cron_file);
    elseif (file_put_contents(cron_file, $cron_content) === false)
        return 'Could not write the cron schedule.';

    // update_cron collects the cron files of every plugin on the flash drive into the system's cron table
    if (is_executable('/usr/local/sbin/update_cron'))
        exec('/usr/local/sbin/update_cron 2>&1');

    return null;
}

// ========================
// Setting rows
// ========================
// The rows only this plugin has, the general ones are in helper_settings_page.php.
// Unraid runs its pages through a markdown parser that takes indented lines of a longer block for code,
// so every row is rendered by one PHP call in a single line of the page.

// "yes" and "no" are the values of the earlier on and off setting
function normalize_meta_placement($value) {
    if ($value === 'no')
        return 'hidden';

    return array_key_exists((string)$value, meta_placement_options) ? (string)$value : 'header';
}

// The choice of what the search looks at: a checkbox per field and the hidden field that carries the choice
// into the cfg file. Checkboxes have no name, update_search_fields() of the JS fills the hidden field.
function render_search_fields_row($stored_value) {
    $fields = ['display_name' => 'Display Name', 'file_name' => 'File Name', 'commands' => 'Commands'];
    $chosen = array_intersect(explode(',', (string)$stored_value), array_keys($fields));

    // Nothing valid stored counts as every field, the search needs at least one
    if (empty($chosen))
        $chosen = array_keys($fields);

    $checkboxes = '';

    foreach ($fields as $value => $label) {
        $checked = in_array($value, $chosen, true) ? 'checked' : '';
        $checkbox = "<input type=\"checkbox\" class=\"search-field-checkbox\" value=\"{$value}\" {$checked} onchange=\"update_search_fields(this)\">";
        $checkboxes = "{$checkboxes}<label class=\"search-field-option\">{$checkbox} {$label}</label>";
    }

    $stored = htmlspecialchars(implode(',', $chosen), ENT_QUOTES);

    echo "
    <dl>
        <dt>Search Behaviour:</dt>
        <dd>
            {$checkboxes}
            <input type=\"hidden\" id=\"search-fields-value\" name=\"search_fields\" value=\"{$stored}\">
        </dd>
    </dl>";
}

// The schedule row: the dropdown of every schedule and the cron field shown for the custom one
function render_schedule_row() {
    $schedule = load_update_schedule();
    $frequency = $schedule['frequency'];
    $custom = htmlspecialchars($schedule['custom'], ENT_QUOTES);
    $custom_style = $frequency === 'custom' ? '' : 'display: none;';
    $options = build_select_options_html(schedule_frequencies, $frequency);

    echo "
    <dl>
        <dt>Update Schedule:</dt>
        <dd>
            <select id=\"schedule-frequency\" name=\"update_schedule\" class=\"schedule-frequency\" onchange=\"toggle_schedule_custom()\">{$options}</select>
            <input type=\"text\" id=\"schedule-custom\" name=\"update_schedule_custom\" class=\"schedule-custom-input\" value=\"{$custom}\" placeholder=\"e.g. 0 4 * * *\" style=\"{$custom_style}\">
        </dd>
    </dl>";
}