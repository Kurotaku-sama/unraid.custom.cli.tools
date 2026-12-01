// The tag bar above the tool list and the custom command list: loading, sorting and collapsing the tags,
// the live search and the tag filters. The tag dialogs are in tag_dialogs.js.

// Creates the state of one tag bar, tools and custom commands each have their own tags, filters and collapse state
function create_tag_scope(config) {
    return {
        ...config,
        cached_tag_data: {}, // Tag id => { id, name, created, count }
        cached_tag_list: [], // Every tag in the order chosen in the settings
        active_tag_filters: [], // Supports selecting multiple tags at once
        tags_expanded: false, // Whether the person opened the collapsed bar, kept while the bar is rebuilt
        tags_list_width: 0, // Width of the bar at the last layout check, the check only runs again when it changes
        tags_width_observer: null // Watches the width of the bar, started with the first tag load
    };
}

// Every tag bar of the plugin by its section name, the name is also the section of tags.json on the server
const tag_scopes = {
    tools: create_tag_scope({
        list_id: 'tool-tags-list',
        toggle_id: 'tool-tags-toggle',
        search_input_id: 'tool-search-input',
        item_list_id: 'tool-list',
        items_selector: '#tool-list .tool-item',
        reload_items: () => load_tool_list()
    }),
    commands: create_tag_scope({
        list_id: 'command-tags-list',
        toggle_id: 'command-tags-toggle',
        search_input_id: 'command-search-input',
        item_list_id: 'command-list',
        items_selector: '#command-list .tool-item',
        reload_items: () => load_command_list()
    })
};

// Loads the list of all existing tags of one section and renders them into its top bar
async function load_tag_list(scope) {
    const tag_scope = tag_scopes[scope];
    const tags_list_el = document.getElementById(tag_scope.list_id);
    if (!tags_list_el) return;

    try {
        const tags = await fetch_tags_data(scope);

        // Rebuild the tag cache so the list items can resolve tag ids to their tag
        tag_scope.cached_tag_data = Object.fromEntries(tags.map(tag => [tag.id, tag]));
        tag_scope.cached_tag_list = tags;

        const html = tags.map(tag => {
            // Keep the pill highlighted if its id is still among the active filters
            const is_active = tag_scope.active_tag_filters.includes(tag.id) ? 'active' : '';

            return `
                    <div class="tool-tag ${is_active}" onclick="toggle_tag_filter('${scope}', this, '${escape_js_string(tag.id)}')">
                        ${escape_html(tag.name)} <span class="tag-count">(${escape_html(tag.count)})</span>
                    </div>`;
        }).join('');

        // The "Tags:" label and its buttons are the first entry of the bar and stay, only the pills are rebuilt,
        // so the pills wrap below the label and the buttons work even while the tags could not be loaded
        tags_list_el.querySelectorAll('.tool-tag').forEach(pill => pill.remove());
        tags_list_el.insertAdjacentHTML('beforeend', html);

        // The bar is measured again whenever its width changes, which also covers the moment its tab becomes visible
        if (!tag_scope.tags_width_observer && typeof ResizeObserver !== 'undefined') {
            tag_scope.tags_width_observer = new ResizeObserver(entries => {
                const width = Math.round(entries[0].contentRect.width);
                if (width === tag_scope.tags_list_width)
                    return;

                tag_scope.tags_list_width = width;
                update_tags_collapse(scope);
            });

            tag_scope.tags_width_observer.observe(tags_list_el);
        }

        update_tags_collapse(scope);
    } catch (error) {
        console.error(`[${plugin_name}] Error loading tag list:`, error);
    }
}

// Fetches the current tags (id, name, usage count) of one section fresh from the server, sorted like the settings say
async function fetch_tags_data(scope) {
    const data = await post_action('web_search_function_actions', {
        action: 'get_tags',
        scope: scope
    });

    // A refused request must not look like "no tags", the tag bar keeps its pills and the dialogs show the reason
    if (!data.success || !Array.isArray(data.tags))
        throw new Error(data.error || 'Could not load tags.');

    const tags = data.tags.map(tag => ({
        id: String(tag.id),
        name: String(tag.name),
        timestamp_added: Number(tag.timestamp_added),
        count: Number(tag.count) || 0
    }));
    const { order, direction } = get_tag_sort_settings();

    return sort_tags(tags, order, direction);
}

// ========================
// Tag sorting
// ========================

// Order and direction chosen in the settings, a missing or unknown value falls back to the defaults
function get_tag_sort_settings() {
    const order = cfg_cct['tag_sort_order'];
    const direction = cfg_cct['tag_sort_direction'];

    return {
        order: ['amount_name', 'amount_creation', 'name', 'creation'].includes(order) ? order : 'amount_name',
        direction: direction === 'asc' ? 'asc' : 'desc'
    };
}

// Sorts a copy of the tags. The direction only turns the main criterion around, tags that are equal in it
// are always ordered by the second criterion ascending (name A to Z, oldest first)
function sort_tags(tags, order, direction) {
    const sign = direction === 'desc' ? -1 : 1;

    const criteria = {
        amount_name: [(first, second) => first.count - second.count, compare_tag_names],
        amount_creation: [(first, second) => first.count - second.count, compare_tag_creation],
        name: [compare_tag_names, compare_tag_creation],
        creation: [compare_tag_creation, compare_tag_names]
    };

    const [main_criterion, second_criterion] = criteria[order] || criteria.amount_name;

    // The sign turns the main criterion around, a tie (0) falls through to the second criterion
    return [...tags].sort((first, second) => (sign * main_criterion(first, second)) || second_criterion(first, second));
}

// Compares names without regard to upper and lower case, numbers count by value (API2 before API10),
// names that only differ in their case are still ordered the same way every time
const tag_name_collator = new Intl.Collator(undefined, { sensitivity: 'accent', numeric: true });

// Tags with the same name in a different case fall back to the plain comparison
function compare_tag_names(first, second) {
    if (first.name === second.name)
        return 0;

    return tag_name_collator.compare(first.name, second.name) || (first.name < second.name ? -1 : 1);
}

// Older creation time first, tags without a known time (0) come first, the id settles a tie
function compare_tag_creation(first, second) {
    return (first.timestamp_added - second.timestamp_added) || (Number(first.id) - Number(second.id));
}

// Builds the tag pills shown inside an item's details, unknown and repeated ids are dropped
function build_item_tags_html(scope, tag_ids) {
    const tag_scope = tag_scopes[scope];

    // id is normalized to a string first, a manually edited backup could still contain numeric ids
    const assigned_tag_ids = new Set((tag_ids || []).map(id => String(id).trim()));
    const assigned_tags = Array.from(assigned_tag_ids).map(id => tag_scope.cached_tag_data[id]).filter(Boolean);

    if (assigned_tags.length === 0)
        return '';

    // The amount says nothing inside an item, an amount sorting falls back to its second criterion ascending
    let { order, direction } = get_tag_sort_settings();

    if (order === 'amount_name' || order === 'amount_creation') {
        order = order === 'amount_name' ? 'name' : 'creation';
        direction = 'asc';
    }

    const pills_html = sort_tags(assigned_tags, order, direction).map(tag => `<span class="tool-tag">${escape_html(tag.name)}</span>`).join('');
    return `<div class="in-tool-tags-list">${pills_html}</div>`;
}

// ========================
// Collapsing of the tag bar
// ========================

// Measures the bar and decides whether it has to collapse, the state is then applied without animation
function update_tags_collapse(scope) {
    const tag_scope = tag_scopes[scope];
    const list_el = document.getElementById(tag_scope.list_id);
    const toggle_el = document.getElementById(tag_scope.toggle_id);
    if (!list_el || !toggle_el) return;

    // Back to the natural height first, only then the rows can be measured
    list_el.classList.remove('collapsible-preview', 'expanded');
    list_el.style.maxHeight = '';
    toggle_el.style.display = 'none';

    // Rows of tags shown before the bar collapses, 0 or an unusable value means it never collapses
    const configured_rows = parseInt(cfg_cct['tag_collapse_rows'] ?? '3', 10);
    const collapse_rows = Number.isFinite(configured_rows) && configured_rows > 0 ? configured_rows : 0;

    // A hidden bar (another tab is open) has no layout, the observer measures it again once it is shown
    if (collapse_rows === 0 || list_el.children.length === 0 || list_el.offsetParent === null) return;

    const preview_height = get_collapsible_preview_height(list_el, collapse_rows);
    if (preview_height === 0) return;

    list_el.style.setProperty('--collapsible-preview-height', `${preview_height}px`);
    list_el.classList.add('collapsible-preview');
    toggle_el.style.display = '';
    apply_tags_collapse_state(scope, false);
}

// Shows the bar either collapsed to the configured rows or fully open, animated when the person used the arrow
function apply_tags_collapse_state(scope, animate) {
    const tag_scope = tag_scopes[scope];
    const list_el = document.getElementById(tag_scope.list_id);
    const toggle_el = document.getElementById(tag_scope.toggle_id);
    if (!list_el || !toggle_el || !list_el.classList.contains('collapsible-preview')) return;

    toggle_el.setAttribute('aria-expanded', String(tag_scope.tags_expanded));
    toggle_el.title = tag_scope.tags_expanded ? 'Show fewer tags' : 'Show all tags';

    set_collapsible_preview_open(list_el, tag_scope.tags_expanded, animate);
}

// Opens or closes the collapsed tag bar, called by the arrow below the tags
function toggle_tags_expanded(scope) {
    tag_scopes[scope].tags_expanded = !tag_scopes[scope].tags_expanded;
    apply_tags_collapse_state(scope, true);
}

// ========================
// Filtering
// ========================

// Toggles a tag filter on/off, supports combining multiple filters at once
function toggle_tag_filter(scope, element, tag_id) {
    const active_tag_filters = tag_scopes[scope].active_tag_filters;
    const tid = String(tag_id);
    const index = active_tag_filters.indexOf(tid);

    if (index > -1) {
        active_tag_filters.splice(index, 1);
        element.classList.remove('active'); // Visual update
    } else {
        active_tag_filters.push(tid);
        element.classList.add('active'); // Visual update
    }

    // Trigger the combined filtering, which walks the list dom of this section
    apply_combined_filters(scope);
}

// Search fields of the Settings by their stored name and the data attribute of a list item that holds that name
const search_field_attributes = { display_name: 'searchDisplay', commands: 'searchCommands', file_name: 'searchFile' };

// Applies both the live search and the active tag filters to the list of one section
function apply_combined_filters(scope) {
    const tag_scope = tag_scopes[scope];
    // The fields chosen in the Settings, every field when nothing valid is set
    const stored_fields = String(cfg_cct['search_fields'] || '').split(',');
    const chosen_fields = stored_fields.filter(field => field in search_field_attributes);
    const search_fields = chosen_fields.length > 0 ? chosen_fields : Object.keys(search_field_attributes);
    const active_tag_filters = tag_scope.active_tag_filters;
    const search_query = document.getElementById(tag_scope.search_input_id)?.value.toLowerCase().trim() || "";
    const items = document.querySelectorAll(tag_scope.items_selector);

    items.forEach(item => {
        // Check the search term against the names chosen in the Settings: the shown name, the command names and the
        // file or folder name, an item without one of them (a custom command has no file) simply has nothing there
        const searched_text = search_fields
            .map(field => item.dataset[search_field_attributes[field]] || '')
            .join(' ')
            .toLowerCase();
        const matches_search = searched_text.includes(search_query);

        // Check the assigned tags against the active tag filters
        const item_tags_raw = item.getAttribute('data-tags') || "";
        const item_tags = item_tags_raw ? item_tags_raw.split(";") : [];

        // Only filter by tags when filters are actually set, otherwise everything matches
        const matches_tags = active_tag_filters.length === 0 ||
                             active_tag_filters.every(filter_id => item_tags.includes(filter_id));

        item.style.display = (matches_search && matches_tags) ? "" : "none";
    });

    // The remaining items close the gaps of the hidden ones
    layout_list_columns(document.getElementById(tag_scope.item_list_id));
}