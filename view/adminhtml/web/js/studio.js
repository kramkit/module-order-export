define(['mage/translate', 'KramKit_OrderExport/js/revisions'], function (t, compare) {
    'use strict';

    const clone = obj => JSON.parse(JSON.stringify(obj));
    const words = {
        eq: 'Equals', neq: 'Does not equal', contains: 'Contains', starts: 'Starts with', in: 'One of',
        nin: 'None of', gt: 'Greater than', gte: 'At least', lt: 'Less than', lte: 'At most',
        empty: 'Is empty', notempty: 'Has a value'
    };
    const transforms = {
        raw: 'Original', trim: 'Trim spaces', upper: 'Uppercase', lower: 'Lowercase', single_line: 'Single line',
        digits: 'Digits only', date: 'Local date', iso8601: 'Local ISO 8601', decimal: 'Two decimals', cents: 'Cents',
        mask: 'Hide value', last4: 'Last four', sha256: 'SHA-256', lookup: 'Value map'
    };
    const schedules = {
        manual: 'No schedule', '5min': 'Every 5 minutes', '15min': 'Every 15 minutes',
        hourly: 'Hourly', daily: 'Daily', weekly: 'Weekly'
    };
    const events = {
        none: 'No event', order: 'Order saved', invoice: 'Invoice saved',
        shipment: 'Shipment saved', creditmemo: 'Credit memo saved'
    };
    const templateNames = {twig: 'Twig', xslt: 'XSLT 1.0'};
    const templateExtensions = ['txt', 'csv', 'tsv', 'xml', 'json', 'jsonl'];
    const templateLimit = 65536;
    const previewLimit = 16384;
    const delimitedFormats = ['csv', 'tsv', 'txt'];
    const bomEncodings = ['utf-8', 'utf-16le'];
    const noActions = () => ({invoice: false, ship: false, source: '', status: '', note: ''});
    const hasActions = actions => Boolean(actions && (actions.invoice || actions.ship || actions.status || actions.note?.trim()));
    const isTemplate = format => Object.prototype.hasOwnProperty.call(templateNames, format);
    const templateBytes = source => new TextEncoder().encode(source).length;
    function decodeSample(bytes, encoding, truncated) {
        if (encoding === 'iso-8859-1' || encoding === 'iso-8859-15') {
            // TextDecoder aliases Latin-1 to Windows-1252 and does not support Latin-9.
            const latin9 = {164: '€', 166: 'Š', 168: 'š', 180: 'Ž', 184: 'ž', 188: 'Œ', 189: 'œ', 190: 'Ÿ'};
            return Array.from(bytes, byte => (encoding === 'iso-8859-15' && latin9[byte]) ||
                String.fromCharCode(byte)).join('');
        }
        return new TextDecoder(encoding).decode(bytes, {stream: truncated});
    }
    const twigKey = value => "'" + value.replace(/\\/g, '\\\\').replace(/'/g, "\\'") + "'";
    const xmlAttribute = value => value.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/"/g, '&quot;');
    function xpathKey(value) {
        if (!value.includes("'")) {
            return "'" + value + "'";
        }
        if (!value.includes('"')) {
            return '"' + value + '"';
        }
        return "concat('" + value.split("'").join("', \"'\", '") + "')";
    }

    function templateField(format, name, collections = []) {
        if (format === 'twig') {
            const variables = ['record', 'related_record', 'detail_record'];
            const field = '{{ ' + variables[collections.length] + '[' + twigKey(name) + '] }}';
            return collections.reduceRight((body, key, i) => '{% for ' + variables[i + 1] + ' in ' +
                variables[i] + '[' + twigKey(key) + '] %}' + body + '{% endfor %}', field);
        }
        const field = '<xsl:value-of select="' + xmlAttribute('field[@name=' + xpathKey(name) + ']') + '"/>';
        return collections.reduceRight((body, key) => '<xsl:for-each select="' +
            xmlAttribute('collection[@name=' + xpathKey(key) + ']/record') +
            '">' + body + '</xsl:for-each>', field);
    }

    function starter(format, heading) {
        const field = templateField(format, heading);
        if (format === 'twig') {
            return '{% for record in records -%}\n' + field + '\n{% endfor %}\n';
        }
        return '<?xml version="1.0" encoding="UTF-8"?>\n' +
            '<xsl:stylesheet version="1.0" xmlns:xsl="http://www.w3.org/1999/XSL/Transform">\n' +
            '  <xsl:output method="text" encoding="UTF-8"/>\n' +
            '  <xsl:template match="/">\n' +
            '    <xsl:for-each select="records/record">\n' +
            '      ' + field + '\n' +
            '      <xsl:text>&#10;</xsl:text>\n' +
            '    </xsl:for-each>\n' +
            '  </xsl:template>\n' +
            '</xsl:stylesheet>\n';
    }

    // All profile, catalog and customer values enter the document as text.
    function h(tag, props, ...children) {
        const node = document.createElement(tag);
        Object.entries(props || {}).forEach(([name, value]) => {
            if (name.startsWith('on')) {
                node.addEventListener(name.slice(2), value);
            } else if (['value', 'checked', 'disabled', 'selected', 'open', 'draggable'].includes(name)) {
                node[name] = value;
            } else if (value !== false && value !== undefined) {
                node.setAttribute(name, value);
            }
        });
        children.flat(Infinity).forEach(child => {
            if (child !== null && child !== false && child !== undefined) {
                node.append(child);
            }
        });
        return node;
    }

    const div = (cls, ...children) => h('div', {class: cls}, ...children);
    const text = value => h('span', {}, value);
    const small = value => h('small', {}, value);
    const label = (name, control) => h('label', {class: 'kx-label'}, text(t(name)), control);
    const button = (name, fn, cls = '', disabled = false, hint = '') =>
        h('button', {type: 'button', class: 'kx-btn ' + cls, onclick: fn, disabled, title: t(hint || name)}, t(name));
    const heading = (title, help) => div('kx-intro', h('h3', {}, t(title)), help && small(t(help)));
    const choice = (options, value, change, name) => h('select', {
        'aria-label': t(name), onchange: e => change(e.target.value)
    }, Object.entries(options).map(([v, display]) =>
        h('option', {value: v, selected: String(value) === v}, t(String(display)))));
    const field = (value, change, name, type = 'text', attrs = {}) =>
        h('input', {type, 'aria-label': t(name), value, oninput: e => change(e.target.value), ...attrs});
    const check = (val, change, name) => h('label', {class: 'kx-check'},
        h('input', {type: 'checkbox', checked: val, onchange: e => change(e.target.checked)}), t(name));
    const asMap = list => Object.fromEntries(list.map(key => [key, key]));
    const cells = (values, tag = 'td') => h('tr', {}, values.map(v => h(tag, {}, v)));
    const table = (names, rows) => div('kx-scroll', h('table', {}, h('thead', {}, cells(names, 'th')), h('tbody', {}, rows)));
    const badge = (value, cls = '') => h('span', {class: 'kx-badge ' + cls}, t(value));
    const icon = (mark, name, fn, disabled = false) => h('button', {
        type: 'button', class: 'kx-icon', title: t(name), 'aria-label': t(name), onclick: fn, disabled
    }, mark);

    return function (config, root) {
        let data, p, tab = 'columns', dirty = false, busy = false, preview,
            jobs = [], orderSearch = '', runProfile = 0, issues = false, hasOlder = false, versions = [], scope = root.dataset.scope || '',
            numbers = '', repeat = false, choosing = false, comparison = null;
        let dragged = null;
        const mappingState = new WeakMap();
        const actionNames = {invoice: 'Offline invoice', ship: 'Shipment', status: 'Status change', note: 'Internal note'};
        const actionKeys = settings => Object.keys(actionNames).filter(key => settings?.[key]);
        const allowedAction = key => data.can.actions && data.can.sales?.[key] !== false;
        const permitted = settings => actionKeys(settings).every(allowedAction);
        const summary = keys => keys.map(key => t(actionNames[key])).join(' · ');
        const nestedFormats = ['json', 'jsonl', 'xml', ...Object.keys(templateNames)];
        const templateDrafts = new Map();
        const lineTypes = {all: 'All lines', parents: 'Top level and standalone', children: 'Leaf and standalone'};
        const column = (key, title) => ({
            field: key, label: title, transform: 'raw', fallback: '', required: false,
            width: 24, align: 'left', prefix: '', suffix: '', lookup: ''
        });
        function draft(profile) {
            const item = {
                naming: '{prefix}-{date}-{time}-{run}', batch_size: 500, event_batch: false,
                store_ids: [], groups: [], lines: null, workers: 1, document_template: '',
                template_extension: 'txt', encoding: 'utf-8', ...clone(profile)
            };
            item.columns = item.columns.map(col => ({width: 24, align: 'left', ...col}));
            item.actions = {...noActions(), ...item.actions};
            if (isTemplate(item.format) && !Number(item.split)) {
                item.workers = 1;
            }
            return item;
        }
        const notice = div('kx-notice');
        notice.setAttribute('role', 'status');
        const workspace = div('kx-layout');
        const report = (message = '', error = false) => {
            notice.textContent = message;
            notice.classList.toggle('kx-error', error);
            if (message) {
                notice.scrollIntoView({block: 'nearest'});
            }
        };

        async function api(action, args = {}) {
            if (['queue', 'preview', 'sample', 'audit'].includes(action)) {
                if (choosing && !scope && !numbers.trim()) {
                    throw new Error(t('Enter order numbers or clear the selection to use all matching orders.'));
                }
                args = {...args, numbers, repeat};
            }
            const response = await fetch(root.dataset.endpoint, {
                method: 'POST', credentials: 'same-origin', cache: 'no-store',
                headers: {'X-Requested-With': 'XMLHttpRequest'},
                body: new URLSearchParams({form_key: window.FORM_KEY, payload: JSON.stringify({action, scope, ...args})})
            });
            if (!response.ok || !response.headers.get('content-type')?.includes('application/json')) {
                throw new Error(t('Request failed. Check your admin session and reload.'));
            }
            const result = await response.json();
            if (!result.ok) {
                throw new Error(result.error || t('The request could not be completed.'));
            }
            return result.data;
        }

        function task(fn) {
            return async () => {
                if (busy) {
                    return;
                }
                busy = true;
                workspace.inert = true;
                root.setAttribute('aria-busy', 'true');
                report();
                try {
                    await fn();
                } catch (e) {
                    report(e.message, true);
                } finally {
                    busy = false;
                    workspace.inert = false;
                    root.removeAttribute('aria-busy');
                }
            };
        }

        function mark() {
            dirty = true;
            preview = null;
            comparison = null;
            root.querySelectorAll('.kx-template-preview').forEach(result => result.replaceChildren());
            const run = root.querySelector('.kx-run'), state = root.querySelector('.kx-state');
            if (run) {
                run.disabled = true;
            }
            if (state) {
                state.textContent = t('Unsaved changes');
            }
        }

        function update(obj, key, redraw = false, numeric = false) {
            return value => {
                obj[key] = numeric ? (value === '' ? '' : Number(value)) : value;
                mark();
                if (redraw) {
                    render();
                }
            };
        }
        const input = (obj, key, name, type = 'text', attrs = {}) =>
            label(name, field(obj[key], update(obj, key, false, type === 'number'), name, type, attrs));
        const select = (obj, key, name, options, redraw = false, numeric = false) =>
            label(name, choice(options, obj[key], update(obj, key, redraw, numeric), name));
        const toggle = (obj, key, name, redraw = false) => check(obj[key], update(obj, key, redraw), name);
        const discard = () => !dirty || window.confirm(t('Discard your unsaved changes?'));

        function openProfile(profile, fresh = false) {
            if (!discard()) {
                return;
            }
            p = draft(profile);
            templateDrafts.clear();
            comparison = null;
            repeat = false;
            if (fresh) {
                Object.assign(p, {id: 0, revision: 0, enabled: false, destination: 'local', actions: noActions()});
            }
            preview = null;
            dirty = fresh;
            tab = 'columns';
            report();
            render();
        }

        function overview() {
            const status = data.health;
            if (!status || (!data.profiles.length && !status.attention)) {
                return null;
            }
            const metric = (name, count, warn = false) => div('kx-metric' + (warn ? ' kx-alert' : ''),
                h('strong', {}, String(count)), small(t(name)));
            return div('kx-health', div('kx-stats',
                metric('Queued', status.queued, status.oldest_seconds >= 900),
                metric('Processing', status.processing),
                metric('Held', status.held, status.held > 0),
                metric('Failed in 24h', status.failed_24h, status.failed_24h > 0),
                metric('Order actions failed', status.action_failed ?? 0, status.action_failed > 0)),
            div('kx-actions',
                status.queued > 0 && small(t('Oldest queued') + ' · ' + Math.floor(status.oldest_seconds / 60) + ' ' + t('min')),
                status.attention && button('Review runs', task(() => {
                    issues = status.oldest_seconds < 900;
                    orderSearch = '';
                    return history(0);
                })),
                button('Refresh counts', task(async () => { data.health = await api('health'); render(); }), 'kx-link')));
        }

        function library() {
            const list = div('kx-stack');
            function filter(search) {
                const matches = data.profiles.filter(item => item.name.toLowerCase().includes(search.toLowerCase()));
                list.replaceChildren(...matches.map(item => h('button', {
                    type: 'button', class: 'kx-profile' + (p?.id === item.id ? ' current' : ''),
                    onclick: () => openProfile(item)
                }, div('kx-row', h('strong', {}, item.name), badge(item.enabled ? 'On' : 'Off', item.enabled ? 'good' : '')),
                small(t(data.entities[item.entity]) + ' · ' + item.format.toUpperCase() + ' · v' + item.revision))));
                if (!matches.length) {
                    list.append(small(t('No matching profiles.')));
                }
            }
            filter('');
            return h('aside', {class: 'kx-library'}, div('kx-row', h('h3', {}, t('Profiles')), badge(String(data.profiles.length))),
                button('+ New profile', () => {
                    if (discard()) {
                        dirty = false;
                        p = null;
                        tab = 'recipes';
                        render();
                    }
                }, 'kx-main', !data.can.manage),
                data.profiles.length > 4 && field('', filter, 'Find a profile', 'search', {placeholder: t('Find a profile')}),
                list, button('All runs', task(() => { orderSearch = ''; issues = false; return history(0); }), 'kx-subtle'),
                small(t('Exports use your saved profile revision. Existing jobs keep their original settings.')));
        }

        function recipePanel() {
            const upload = h('input', {type: 'file', accept: '.json,application/json', hidden: true});
            upload.onchange = task(async () => {
                const file = upload.files[0];
                if (!file || file.size > 1048576) {
                    throw new Error(t('Select a JSON file up to 1 MiB.'));
                }
                const value = JSON.parse(await file.text());
                if (!value || !Array.isArray(value.columns) || !Object.hasOwn(data.fields, value.entity)) {
                    throw new Error(t('Select a KramKit profile definition.'));
                }
                const profile = await api('draft', {profile: {...value, actions: noActions()}});
                openProfile(profile, true);
            });
            const cards = div('kx-cards');
            function find(term) {
                cards.replaceChildren(...data.recipes.filter(item => [item.name, t(item.name), item.format,
                    t(data.entities[item.entity]), item.lines ? t(data.entities[item.lines.entity]) : ''].join(' ')
                    .toLowerCase().includes(term.trim().toLowerCase())).map(item =>
                    h('button', {type: 'button', class: 'kx-card', onclick: () => openProfile(item, true)},
                        div('kx-row', badge(item.format.toUpperCase()), text('↗')),
                        h('strong', {}, t(item.name)),
                        small(t(data.entities[item.entity]) + ' · ' + item.columns.length + ' ' + t('columns')),
                        item.lines && badge('+ ' + t(data.entities[item.lines.entity]), 'good'))));
                if (!cards.childElementCount) {
                    cards.append(small(t('No matching recipes.')));
                }
            }
            find('');
            return div('kx-recipes', div('kx-row', heading('Choose a starting point',
                'Each recipe opens as a disabled profile. Adjust its columns and check a sample before enabling it.'),
            data.can.manage && button('Import JSON', () => upload.click()), upload),
            field('', find, 'Search recipes', 'search', {placeholder: t('Find a recipe by task, record or format…')}), cards);
        }

        function saveDefinition() {
            saveBlob('export-profile.json', new Blob([JSON.stringify(p, null, 2)], {type: 'application/json'}));
        }

        function saveBlob(name, blob) {
            const url = URL.createObjectURL(blob);
            const link = h('a', {download: name, href: url});
            link.click();
            setTimeout(() => URL.revokeObjectURL(url), 1000);
        }

        function header() {
            const saved = p.id && !dirty;
            const existing = data.profiles.find(profile => Number(profile.id) === Number(p.id));
            const actionPermission = permitted(p.actions) && permitted(existing?.actions);
            const save = task(async () => {
                validateTemplate();
                if (hasActions(p.actions)) {
                    if (!p.store_ids.length || p.store_ids.includes(0)) {
                        throw new Error(t('Select at least one store view before saving after-delivery actions.'));
                    }
                    if (p.actions.ship && !p.actions.source.trim()) {
                        throw new Error(t('Enter an inventory source code before saving shipments.'));
                    }
                    if (data.can.actions && !window.confirm(t('Save after-delivery actions for this profile? Successful exports can change orders and inventory.'))) {
                        return;
                    }
                }
                p = await api('save', {profile: p});
                data.profiles = [p, ...data.profiles.filter(item => item.id !== p.id)];
                p = draft(p);
                comparison = null;
                dirty = false;
                if (tab === 'versions') {
                    versions = await api('versions', {id: p.id});
                }
                render();
                report(t('Saved revision') + ' ' + p.revision + '.');
            });
            const run = task(async () => {
                const message = t('Queue this revision for') + ' ' + data.destinations[p.destination] + '? ' +
                    (scope || choosing ? selectionCount() + ' ' + t('selected orders') : t('All matching rows')) +
                    (repeat ? ' · ' + t('Include previously delivered rows') : '') +
                    (hasActions(p.actions) ? ' · ' + summary(actionKeys(p.actions)) : '');
                if (!window.confirm(message)) {
                    return;
                }
                const item = await api('queue', {id: p.id, revision: p.revision});
                issues = false;
                repeat = false;
                preview = null;
                orderSearch = '';
                await history(p.id);
                report(t('Queued run') + ' #' + item.id + '. ' + t('Cron will process it. Use Process now to start it here.'));
            });
            const sample = task(async () => {
                preview = await api('preview', {profile: p});
                tab = 'preview';
                render();
            });
            return div('kx-head', div('kx-row kx-title',
                field(p.name, update(p, 'name'), 'Profile name', 'text', {maxlength: 100}),
                div('kx-actions',
                    data.can.data && button('Preview', sample),
                    data.can.manage && button('Save profile', save, '', !actionPermission,
                        actionPermission ? '' : 'Order actions permission is required'),
                    data.can.run && button('Queue export', run, 'kx-main kx-run',
                        !saved || !p.enabled || !permitted(p.actions),
                        !permitted(p.actions) ? 'Order actions and Sales permissions are required' : ''))),
            div('kx-row', div('kx-actions', toggle(p, 'enabled', 'Enabled'),
                h('span', {class: 'kx-state'}, dirty ? t('Unsaved changes') : '#' + p.id + ' · v' + p.revision),
                badge(p.format.toUpperCase()), text(data.destinations[p.destination] || t('Missing destination'))),
            div('kx-actions', data.can.manage && button('Duplicate', () => {
                const copy = clone(p);
                copy.name += ' ' + t('copy');
                dirty = false;
                openProfile(copy, true);
            }, 'kx-link'), button('Export JSON', saveDefinition, 'kx-link'))));
        }

        function nav() {
            const items = {columns: 'Columns', ...(data.related[p.entity] ? {related: 'Related records'} : {}), filters: 'Filters', output: 'File & delivery', automation: 'Automation',
                preview: 'Preview', versions: 'Revisions', runs: 'Runs'};
            return h('nav', {'aria-label': t('Export settings'), class: 'kx-tabs'},
                Object.entries(items).map(([key, title]) => button(title, task(async () => {
                    if (key === 'runs') {
                        await history(p.id);
                        return;
                    }
                    if (key === 'versions') {
                        versions = await api('versions', {id: p.id});
                    }
                    if (key === 'preview') {
                        preview = await api('preview', {profile: p});
                    }
                    if (tab !== key) {
                        comparison = null;
                    }
                    tab = key;
                    render();
                }), key === tab ? 'current' : '', (key === 'preview' && !data.can.data) ||
                    (!p.id && ['versions', 'runs'].includes(key)))));
        }

        function mapping(part = p) {
            if (!mappingState.has(part)) {
                mappingState.set(part, {query: '', expanded: -1});
            }
            const state = mappingState.get(part);
            const fields = data.fields[part.entity];
            const picker = div('kx-picklist');
            const available = {'@template': t('Combine fields'), '@constant': t('Constant value'), ...fields};
            const fill = term => {
                state.query = term;
                const keys = Object.keys(available).filter(key =>
                    (key + ' ' + t(available[key])).toLowerCase().includes(term.trim().toLowerCase()));
                picker.replaceChildren(...keys.map(key =>
                    h('button', {class: 'kx-add', type: 'button', onclick: () => {
                        const name = key === '@template' ? 'combined' : key.replace('@', '').replace('.', '_');
                        let suffix = 1, title = name;
                        while (part.columns.some(col => col.label === title)) {
                            title = name + '_' + (++suffix);
                        }
                        const entry = column(key, title);
                        if (key === '@template') {
                            entry.template = '{{' + Object.keys(fields)[0] + '}}';
                        }
                        part.columns.push(entry);
                        state.expanded = key.startsWith('@') ? part.columns.length - 1 : -1;
                        mark();
                        render();
                        const mappings = root.querySelectorAll('.kx-mapping');
                        mappings[part === p.lines?.lines ? 1 : 0]?.querySelector('.kx-map:last-child')
                            ?.scrollIntoView({block: 'nearest'});
                    }}, h('strong', {}, t(available[key])), small(key), text('+'))));
                if (!keys.length) {
                    picker.append(small(t('No fields found.')));
                }
            };
            fill(state.query);

            function move(from, to) {
                if (from === null || from === to || to < 0 || to >= part.columns.length) {
                    return;
                }
                part.columns.splice(to, 0, part.columns.splice(from, 1)[0]);
                state.expanded = -1;
                mark();
                render();
            }

            const source = part === p ? choice(data.entities, part.entity, key => {
                const catalog = data.fields[key];
                const keep = fieldName => fieldName === '@constant' || Object.hasOwn(catalog, fieldName);
                const columns = part.columns.filter(col => col.field === '@template'
                    ? [...col.template.matchAll(/\{\{([^{}]+)\}\}/g)].every(match => keep(match[1]))
                    : keep(col.field));
                const filters = part.filters.filter(rule => keep(rule.field));
                const groups = part.groups.map(g => ({...g, filters: g.filters.filter(rule => keep(rule.field))}))
                    .filter(g => g.filters.length);
                if ((columns.length !== part.columns.length || filters.length !== part.filters.length || p.lines ||
                    hasActions(p.actions) || JSON.stringify(groups) !== JSON.stringify(part.groups)) &&
                    !window.confirm(t('Changing the source removes related records, after-delivery actions and incompatible columns and rules. Continue?'))) {
                    render();
                    return;
                }
                Object.assign(p, {entity: key, columns, filters, groups, lines: null, actions: noActions()});
                mappingState.delete(p);
                mark();
                render();
            }, 'Row source') : badge(data.entities[part.entity], 'good');

            function row(col, i) {
                const more = state.expanded === i;
                return div('kx-map', h('div', {
                    class: 'kx-map-line',
                    ondragover: e => e.preventDefault(),
                    ondrop: e => {
                        e.preventDefault();
                        if (dragged?.part === part) {
                            move(dragged.index, i);
                        }
                        dragged = null;
                    }
                }, h('span', {class: 'kx-grip', draggable: true, title: t('Drag to reorder'),
                    ondragstart: e => {
                        dragged = {part, index: i};
                        e.dataTransfer.setData('text/plain', String(i));
                    }, ondragend: () => { dragged = null; }}, '⠿'),
                div('kx-source', h('strong', {}, t(available[col.field])), small(col.field)),
                field(col.label, update(col, 'label'), 'Column heading', 'text', {maxlength: 128}),
                choice(transforms, col.transform, value => {
                    if (value === 'lookup') {
                        state.expanded = i;
                    }
                    update(col, 'transform', true)(value);
                }, 'Transform'),
                div('kx-actions kx-tight',
                    icon('↑', 'Move up', () => move(i, i - 1), i === 0),
                    icon('↓', 'Move down', () => move(i, i + 1), i === part.columns.length - 1),
                    icon(more ? '−' : (col.required ? '✱' : '···'), 'Column options', () => {
                        state.expanded = more ? -1 : i;
                        render();
                    }),
                    icon('×', 'Remove column', () => {
                        part.columns.splice(i, 1);
                        state.expanded = -1;
                        mark();
                        render();
                    }))),
                p.format === 'fixed' && div('kx-fixed',
                    input(col, 'width', 'Width in bytes', 'number', {min: 1, max: 4096}),
                    select(col, 'align', 'Alignment', {left: 'Left', right: 'Right'})),
                more && div('kx-options', col.field === '@template' && div('kx-stack',
                    input(col, 'template', 'Field template', 'text', {maxlength: 1024}),
                    choice({'': 'Append a field…', ...fields}, '', key => {
                        if (key) {
                            update(col, 'template', true)(col.template + '{{' + key + '}}');
                        }
                    }, 'Append a field'),
                    small(t('Use up to 16 tokens, for example {{order.increment_id}} / {{order.status}}. Missing fields become empty text.'))),
                div('kx-grid',
                    input(col, 'fallback', col.field === '@constant' ? 'Constant value' : 'Fallback if empty'),
                    input(col, 'prefix', 'Prefix'), input(col, 'suffix', 'Suffix')),
                toggle(col, 'required', 'Stop the export if this value is missing'),
                col.transform === 'lookup' && input(col, 'lookup', 'JSON value map', 'text', {placeholder: '{"pending":"P","complete":"C"}'})));
            }
            return div('kx-mapping', div('kx-pick', part === p ? label('One row per', source) : source,
                field(state.query, fill, 'Search fields', 'search', {placeholder: t('Search fields…')}), picker),
            div('kx-ordered', div('kx-row', heading(part === p ? 'Output columns' : 'Related columns', 'Drag the handle or use arrows. Open column options for a required value or fallback.'),
                badge(String(part.columns.length) + ' / 200')),
            div('kx-maps', part.columns.map(row)), !part.columns.length && small(t('Choose a field on the left.'))));
        }

        function conditions(part) {
            const fields = data.fields[part.entity];
            const count = part.filters.length + part.groups.reduce((n, group) => n + group.filters.length, 0);
            const first = Object.hasOwn(fields, 'order.increment_id') ? 'order.increment_id' : Object.keys(fields)[0];
            const rule = key => ({field: key, operator: 'eq', value: ''});
            function group(target, i) {
                const add = key => {
                    target.filters.push(rule(key));
                    mark();
                    render();
                };
                const rules = target.filters.map((f, index) => {
                    const known = {'order.status': data.statuses, 'order.store_id': data.stores}[f.field];
                    const selectKnown = known && ['eq', 'neq'].includes(f.operator);
                    return div('kx-filter', choice(fields, f.field, value => {
                        f.value = '';
                        update(f, 'field', true)(value);
                    }, 'Filter field'),
                    choice(words, f.operator, update(f, 'operator', true), 'Operator'),
                    ['empty', 'notempty'].includes(f.operator) ? text('') :
                        (selectKnown ? choice({'': t('Choose a value'), ...known}, f.value, update(f, 'value'), 'Filter value') :
                            field(f.value, update(f, 'value'), 'Filter value', 'text', {
                                placeholder: ['in', 'nin'].includes(f.operator) ? t('Comma-separated values') : t('Value')
                            })),
                    icon('×', 'Remove filter', () => {
                        target.filters.splice(index, 1);
                        if (i && !target.filters.length) {
                            part.groups.splice(i - 1, 1);
                        }
                        mark();
                        render();
                    }));
                });
                return div('kx-group', div('kx-row', h('strong', {}, i ? t('AND group') + ' ' + (i + 1) : t('Conditions')),
                    choice({all: 'Match all', any: 'Match any'}, target.match, update(target, 'match'), 'Combine conditions')),
                rules,
                div('kx-actions', button('+ Add condition', () => add(first), '', count >= 32),
                    fields['order.status'] && button('+ Status', () => add('order.status'), 'kx-link', count >= 32)));
            }
            return div('kx-stack', heading('Condition groups', 'Every group must pass. Within each group, match all or any rule.'),
                [part, ...part.groups].map(group),
                div('kx-row', button('+ Add group', () => {
                    part.groups.push({match: 'any', filters: [rule(first)]});
                    mark();
                    render();
                }, '', count >= 32 || part.groups.length >= 8), badge(count + ' / 32')));
        }

        function filters() {
            return div('kx-panel', heading('Choose records', 'The date window, line scope and selected orders always apply. Filter dates use UTC.'),
                div('kx-grid', select(p, 'mode', 'Delivery history', {all: 'All matching rows', new: 'Only rows never delivered', changed: 'New or changed values'}),
                    input(p, 'days', 'Last N days of orders · 0 for all', 'number', {min: 0, max: 36500}),
                    p.entity.includes('item') && select(p, 'items', 'Product lines', {
                        all: 'All lines', parents: 'Top level and standalone', children: 'Leaf and standalone'
                    })),
                small(t('New or changed compares column headings and mapped values against the last successful delivery for this profile.')),
                div('kx-group', div('kx-row', heading('Store views', 'An empty selection includes every store. This scope applies to every group.'),
                    badge(p.store_ids.length ? String(p.store_ids.length) : 'All stores', 'good')),
                div('kx-stores', Object.entries(data.stores).map(([id, name]) =>
                    check(p.store_ids.includes(Number(id)), on => {
                        p.store_ids = on ? [...p.store_ids, Number(id)] : p.store_ids.filter(v => v !== Number(id));
                        mark();
                        render();
                    }, name)))),
                conditions(p));
        }

        function relatedLevel(parent, detail = false) {
            const current = parent.lines;
            function choose(entity) {
                if (current && !window.confirm(t('Remove this related mapping, its conditions and any mappings below it?'))) {
                    render();
                    return;
                }
                if (!entity) {
                    parent.lines = null;
                } else {
                    if (!nestedFormats.includes(p.format)) {
                        if (!window.confirm(t('Switch the file format to JSON to include related records?'))) {
                            render();
                            return;
                        }
                        p.format = 'json';
                        p.encoding = 'utf-8';
                        p.bom = false;
                    }
                    const key = entity.endsWith('item') ? 'item' : entity;
                    const keys = Object.keys(data.fields[entity]).filter(k => k.startsWith(entity + '.'));
                    const useful = keys.filter(k => /\.(sku|name|qty|qty_ordered|increment_id|grand_total|track_number|title|total_qty)$/.test(k));
                    parent.lines = {
                        entity, key: key + 's', row: key, items: 'all', match: 'all', groups: [],
                        require_match: false, filters: [], lines: null,
                        columns: (useful.length ? useful : keys.slice(0, 3)).map(k => column(k, k.replace('.', '_')))
                    };
                }
                mark();
                render();
            }
            const options = Object.fromEntries((data.related[parent.entity] || []).map(key => [key, data.entities[key]]));
            const sourceLabel = detail ? 'Attach to each related record' : 'Attach to each record';
            return div(detail ? 'kx-related-level' : 'kx-related', div('kx-panel',
            detail ? heading('Second-level records', 'Map records below the first collection, such as items on each invoice.') :
                heading('Related records', 'Group records under their parent in JSON, JSONL, XML, Twig or XSLT. Changes to related values count as changes to the parent.'),
            div('kx-grid', label(sourceLabel, choice({'': 'No related records', ...options}, current?.entity || '', choose, sourceLabel)),
                current && input(current, 'key', p.format === 'xml' ? 'Container element' : (isTemplate(p.format) ? 'Collection name' : 'Array name')),
                current && p.format === 'xml' && input(current, 'row', 'Child element'),
                current && current.entity.includes('item') && select(current, 'items', 'Product lines', lineTypes)),
            current && toggle(current, 'require_match', 'Skip parents without matching related records')),
            current && mapping(current),
            current && div('kx-panel', conditions(current)),
            !detail && current && (data.related[current.entity]?.length || current.lines) && relatedLevel(current, true));
        }

        function templateAvailable(format) {
            return data.formats.includes(format) && data.capabilities?.[format] !== false;
        }

        function starterFor(format) {
            const heading = p.columns.find(col => col.label.trim())?.label.trim() || 'order_increment_id';
            return starter(format, heading);
        }

        function chooseFormat(format) {
            if (p.lines && !nestedFormats.includes(format)) {
                if (!window.confirm(t('This format cannot include related records. Remove the related mapping?'))) {
                    render();
                    return;
                }
                p.lines = null;
            }
            if (isTemplate(p.format)) {
                templateDrafts.set(p.format, {document_template: p.document_template, template_extension: p.template_extension});
            }
            if (isTemplate(format)) {
                Object.assign(p, templateDrafts.get(format) || {
                    document_template: starterFor(format), template_extension: 'txt'
                });
                if (!Number(p.split)) {
                    p.workers = 1;
                }
            } else {
                Object.assign(p, {document_template: '', template_extension: 'txt'});
            }
            if (!delimitedFormats.includes(format)) {
                p.encoding = 'utf-8';
                p.bom = false;
            } else if (!bomEncodings.includes(p.encoding)) {
                p.bom = false;
            }
            update(p, 'format', true)(format);
        }

        function validateTemplate() {
            if (isTemplate(p.format) && templateBytes(p.document_template) > templateLimit) {
                throw new Error(t('Keep the document template within 65,536 UTF-8 bytes.'));
            }
        }

        function sampleFile() {
            validateTemplate();
            return api('sample', {profile: p});
        }

        const sampleBytes = file => Uint8Array.from(atob(file.data), c => c.charCodeAt(0));
        const downloadSample = (file, bytes) =>
            saveBlob(file.name, new Blob([bytes], {type: 'application/octet-stream'}));

        function renderSample(result, disabled = false, primary = false) {
            return button('Render sample output', task(async () => {
                result.replaceChildren();
                const file = await sampleFile();
                const bytes = sampleBytes(file);
                const truncated = bytes.length > previewLimit;
                const encoding = delimitedFormats.includes(p.format) ? p.encoding : 'utf-8';
                const content = h('pre', {
                    class: 'kx-template-result', tabindex: '0', 'aria-label': t('Rendered sample output')
                });
                content.textContent = decodeSample(bytes.subarray(0, previewLimit), encoding, truncated);
                result.replaceChildren(div('kx-row', h('strong', {}, t('Sample output')),
                    button('Download sample', () => downloadSample(file, bytes))),
                small(file.name + ' · ' + file.rows + ' ' + t('rows') + ' · ' + file.bytes + ' B'),
                truncated && small(t('Showing the first 16 KiB. Download the sample to view the full file.')),
                !content.textContent && small(t('The sample file is empty.')),
                content);
            }), primary ? 'kx-main' : '', disabled);
        }

        function templateEditor() {
            const format = p.format;
            const available = templateAvailable(format);
            const result = h('div', {class: 'kx-template-preview', 'aria-live': 'polite'});
            const count = h('small', {id: 'kx-template-count', role: 'status'});
            const source = h('textarea', {
                class: 'kx-template-source', rows: 12, value: p.document_template, spellcheck: 'false',
                autocapitalize: 'off', autocomplete: 'off', 'aria-label': t('Document template source'),
                'aria-describedby': 'kx-template-help kx-template-count', oninput: changeSource
            });
            const previewButton = renderSample(result, !available, true);

            function updateCount() {
                const bytes = templateBytes(source.value);
                const overLimit = bytes > templateLimit;
                count.textContent = bytes.toLocaleString() + ' / ' + templateLimit.toLocaleString() + ' ' + t('UTF-8 bytes');
                count.classList.toggle('kx-template-over', overLimit);
                source.setAttribute('aria-invalid', String(overLimit));
                previewButton.disabled = !available || overLimit;
            }

            function changeSource() {
                p.document_template = source.value;
                updateCount();
                mark();
            }

            const fields = p.columns.map(col => ({name: col.label.trim(), collections: []}));
            const relatedName = p.lines?.key?.trim() || '';
            const relatedFields = relatedName ? p.lines.columns.map(col => ({
                name: col.label.trim(), collections: [relatedName]
            })) : [];
            const detailName = p.lines?.lines?.key?.trim() || '';
            const detailFields = relatedName && detailName ? p.lines.lines.columns.map(col => ({
                name: col.label.trim(), collections: [relatedName, detailName]
            })) : [];
            const mapped = fields.concat(relatedFields, detailFields);
            const options = (columns, offset) => columns.map(({name}, index) =>
                name && h('option', {value: index + offset}, name));
            const fieldPicker = h('select', {'aria-label': t('Mapped heading')},
                h('option', {value: ''}, t('Choose a mapped heading')),
                h('optgroup', {label: t('Parent fields')}, options(fields, 0)),
                relatedFields.length ? h('optgroup', {label: t('Related fields')}, options(relatedFields, fields.length)) : null,
                detailFields.length ? h('optgroup', {label: t('Second-level fields')},
                    options(detailFields, fields.length + relatedFields.length)) : null);
            const insert = button('Insert field', () => {
                const {name, collections} = mapped[Number(fieldPicker.value)];
                source.setRangeText(templateField(format, name, collections), source.selectionStart, source.selectionEnd, 'end');
                source.focus();
                changeSource();
            }, '', true);
            fieldPicker.addEventListener('change', () => {
                insert.disabled = fieldPicker.value === '';
            });
            updateCount();

            return div('kx-template', div('kx-row', heading('Document template',
                'Render one UTF-8 document for each output part.'), badge(templateNames[format])),
            !available && div('kx-warning', t(format === 'twig' ?
                'Twig rendering is unavailable on this server. Ask your administrator to enable Twig support.' :
                'XSLT rendering is unavailable on this server. Ask your administrator to enable the PHP XSL extension.')),
            div('kx-template-toolbar', select(p, 'template_extension', 'Output file extension', asMap(templateExtensions)),
                label('Mapped heading', fieldPicker), insert,
                button('Reset to starter', () => {
                    if (window.confirm(t('Replace this template with the starter for the current format?'))) {
                        source.value = starterFor(format);
                        changeSource();
                        source.focus();
                    }
                }, 'kx-link')),
            source, div('kx-row', h('small', {id: 'kx-template-help'}, t(format === 'twig' ?
                'Loop over records. Access fields by mapped heading. Use each configured collection name on its parent record to loop over related records.' :
                'Loop over records/record. Use the name attribute on fields and collections. Repeat collection/record at each related level.')), count),
            small(t('Each part can contain up to 5,000 parent records, 100,000 mapped values and 8 MiB of input. Split larger exports into smaller parts.')),
            ['csv', 'tsv'].includes(p.template_extension) && div('kx-warning',
                t('Custom templates control quoting and formula protection. Check the sample before opening it in a spreadsheet.')),
            data.can.data && div('kx-actions', previewButton,
                small(t('Uses up to 10 matching rows and the current order selection. Nothing is delivered.'))),
            result);
        }

        function output() {
            const delimited = delimitedFormats.includes(p.format);
            const columns = delimited || p.format === 'fixed' || ['xlsx', 'ods', 'excelxml'].includes(p.format);
            const formats = [...new Set([...data.formats, ...Object.keys(templateNames), p.format])];
            const needsSetup = Object.keys(templateNames).some(key => data.capabilities?.[key] === false);
            const formatPicker = h('select', {'aria-label': t('Format'), onchange: e => chooseFormat(e.target.value)},
                formats.map(key => {
                    const name = t(({excelxml: 'Excel XML', fixed: 'Fixed-width text', ...templateNames})[key] || key.toUpperCase());
                    const disabled = isTemplate(key) && !templateAvailable(key);
                    return h('option', {value: key, selected: p.format === key, disabled},
                        name + (disabled ? ' · ' + t('Unavailable') : ''));
                }));
            return div('kx-panel', heading('File settings', 'The run ID keeps names unique. Spreadsheet cells are written as text.'),
                div('kx-grid', label('Format', formatPicker),
                    input(p, 'prefix', 'File prefix'),
                    delimited && data.encodings && label('Character encoding', choice(data.encodings, p.encoding, value => {
                        if (!bomEncodings.includes(value)) {
                            p.bom = false;
                        }
                        update(p, 'encoding', true)(value);
                    }, 'Character encoding')),
                    delimited && p.format !== 'tsv' && input(p, 'delimiter', 'Delimiter', 'text', {maxlength: 1}),
                    p.format === 'xml' && input(p, 'xml_root', 'Root element'),
                    p.format === 'xml' && input(p, 'xml_row', 'Row element')),
                needsSetup && !isTemplate(p.format) &&
                    small(t('Ask your administrator to enable any unavailable document template formats.')),
                div('kx-stack', input(p, 'naming', 'File name pattern', 'text', {maxlength: 140}),
                    small(t('Include {run}. Optional tokens are {prefix}, {date}, {time}, {profile}, {revision}, {entity} and {format}. Dates and times use UTC. File extensions are added automatically.'))),
                div('kx-actions', columns && toggle(p, 'header', 'Write column headings'),
                    delimited && bomEncodings.includes(p.encoding) && toggle(p, 'bom', 'Write byte order mark (BOM)'),
                    delimited && toggle(p, 'safe_csv', 'Protect against formulas', true)),
                p.format === 'fixed' && div('kx-audit', h('strong', {},
                    p.columns.reduce((n, col) => n + Number(col.width), 0) + ' ' + t('bytes per row before the line ending')),
                small(t('Set the width and alignment in Columns. Values that exceed the UTF-8 byte limit block delivery.'))),
                delimited && !p.safe_csv && div('kx-warning', t('Unprotected values can execute as formulas in spreadsheet applications.')),
                isTemplate(p.format) && templateEditor(),
                heading('Delivery and retention', 'Connections are configured on the server. Files remain in the private archive until expiration.'),
                div('kx-grid', select(p, 'destination', 'Destination', data.destinations),
                    input(p, 'retention', 'Keep files for days', 'number', {min: 1, max: 365}),
                    label('Rows per part · 0 for one file', field(p.split, value => {
                        if (!Number(value) && isTemplate(p.format)) {
                            p.workers = 1;
                        }
                        update(p, 'split', false, true)(value);
                    }, 'Rows per part · 0 for one file', 'number', {min: 0, max: isTemplate(p.format) ? 5000 : 1000000}))),
                toggle(p, 'zip', 'ZIP with checksum manifest'), small(t('Splitting always creates a ZIP. A run with no matching rows creates no file.')),
                p.entity === 'order' && afterDelivery());
        }

        function afterDelivery() {
            const actions = p.actions;
            const control = (key, node) => {
                if (!allowedAction(key)) {
                    const el = node.querySelector('input, select, textarea');
                    el.disabled = true;
                    node.title = t('Missing Sales or order actions permission.');
                }
                return node;
            };
            const warning = div('kx-warning', t('Actions apply to the entire order even when the file contains only selected lines. A private archive also counts as delivery. Preview and check the matching orders first.'));
            warning.hidden = !hasActions(actions);
            const note = h('textarea', {
                class: 'kx-action-note', rows: 3, maxlength: 500, value: actions.note,
                'aria-label': t('Internal order history note'), oninput: e => {
                    update(actions, 'note')(e.target.value);
                    warning.hidden = !hasActions(actions);
                }
            });
            return div('kx-group kx-after-delivery', div('kx-row', heading('After delivery',
                'Apply the configured actions once per order and profile after delivery succeeds. Magento validates the current order state before applying changes. No email is sent.')),
            !data.can.actions && div('kx-warning', t('Order actions permission is required to configure these settings or run this profile with actions.')),
            h('fieldset', {class: 'kx-stack kx-order-actions', disabled: !data.can.actions, 'aria-label': t('After-delivery order actions')},
                control('invoice', toggle(actions, 'invoice', 'Create an invoice', true)),
                small(t('Only offline payment methods are eligible. Magento may record payment for an offline invoice. No online payment capture is attempted.')),
                control('ship', check(actions.ship, value => {
                    if (!value) {
                        actions.source = '';
                    }
                    update(actions, 'ship', true)(value);
                }, 'Create a shipment')),
                small(t('Ships all available units and deducts stock from the selected inventory source.')),
                div('kx-grid',
                    actions.ship && control('ship', input(actions, 'source', 'Inventory source code', 'text', {maxlength: 255})),
                    control('status', select(actions, 'status', 'Order status after actions', {'': 'Keep the resulting status', ...data.statuses}, true))),
                control('note', label('Internal order history note', note)),
                small(t('A note can be saved on its own. Use up to 500 characters of plain text without angle brackets.')),
                warning,
                (!p.store_ids.length || p.store_ids.includes(0)) && div('kx-row', small(t('Select at least one store view before saving actions.')),
                    button('Choose store views', () => { tab = 'filters'; render(); }, 'kx-link'))));
        }

        function automation() {
            const workerLimit = Math.min(4, Math.max(1, Math.floor(Number(data.capabilities?.workers) || 1)));
            const onePartTemplate = isTemplate(p.format) && !Number(p.split);
            const availableWorkers = onePartTemplate ? 1 : workerLimit;
            const workerChoices = asMap(Array.from({length: availableWorkers}, (_, i) => i + 1));
            const savedWorkers = Number(p.workers);
            if (savedWorkers > availableWorkers) {
                workerChoices[savedWorkers] = String(savedWorkers) + ' · ' + t('Unavailable');
            }
            return div('kx-panel', heading('Run automatically',
                'Schedules and events can work together. Enabled profiles use Magento cron to process queued runs.'),
            div('kx-grid', select(p, 'schedule', 'Repeat', schedules, true),
                ['daily', 'weekly'].includes(p.schedule) && input(p, 'time', 'Local start time', 'time'),
                p.schedule === 'weekly' && select(p, 'weekday', 'Day', {
                    1: 'Monday', 2: 'Tuesday', 3: 'Wednesday', 4: 'Thursday', 5: 'Friday', 6: 'Saturday', 7: 'Sunday'
                }, false, true),
                select(p, 'timezone', 'Schedule and date timezone', asMap(data.zones)),
                select(p, 'event', 'Queue after a change', events, true)),
            small(t('Intervals use UTC clock boundaries. Daily and weekly runs start on the first cron tick after the chosen local time that day.')),
            p.event !== 'none' && toggle(p, 'event_batch', 'Group up to 250 changed orders into one queued run'),
            p.event !== 'none' && div('kx-warning', t('Each save selects the affected order and all its matching records. Choose only new rows in Filters to avoid repeat delivery.')),
            div('kx-group', heading('Export performance', 'Start with one worker. Additional workers share the encoding work. They use more CPU and memory.'),
                div('kx-grid', select(p, 'workers', 'Parallel workers', workerChoices, true, true),
                    input(p, 'batch_size', 'Rows per database page', 'number', {min: 25, max: 2000})),
                small(t(isTemplate(p.format) ?
                    'Template workers process separate output parts. Set Rows per part in File & delivery to use more than one worker.' :
                    'Workers encode blocks within each file. Try three for large XML or ODS exports. One is usually faster for small files, CSV and JSON.')),
                workerLimit === 1 && small(t('This server supports one worker.')),
                savedWorkers > availableWorkers && div('kx-warning', t('Choose a supported worker count before running this profile.')),
                small(t('Use smaller database pages for wide records and larger pages to reduce round trips. The default is 500.'))));
        }

        function sample() {
            if (!preview) {
                return small(t('Refresh the preview after editing your profile.'));
            }
            const rows = preview.rows;
            const result = h('div', {class: 'kx-template-preview', 'aria-live': 'polite'});
            const lines = p.lines;
            const details = lines?.lines;
            const relatedValues = (columns, values) => columns.map((col, i) =>
                div('kx-pair', h('strong', {}, col.label), text(values[i] || '—')));
            function relatedSample(row) {
                return h('details', {}, h('summary', {}, String(row.line_count) + ' ' + t('related')),
                    row.lines.map((line, i) => {
                        const detailRows = line[lines.columns.length];
                        return div('kx-detail', relatedValues(lines.columns, line),
                            details && Array.isArray(detailRows) && h('details', {class: 'kx-preview-level'},
                                h('summary', {}, details.key + ' · ' + (row.detail_counts?.[i] ?? detailRows.length)),
                                detailRows.map(values => div('kx-detail', relatedValues(details.columns, values))),
                                row.detail_counts?.[i] > detailRows.length && small(t('Showing the first three.'))));
                    }),
                    row.line_count > row.lines.length && small(t('Showing the first three.')));
            }
            return div('kx-panel', heading('Sample of matching records',
                'Up to 10 mapped rows. Long values are shortened here. The full run checks every required field before delivery.'),
            div('kx-actions', button('Check up to 10,000 rows', task(async () => {
                preview.audit = await api('audit', {profile: p});
                render();
            })), button('Download sample', task(async () => {
                const file = await sampleFile();
                downloadSample(file, sampleBytes(file));
                report(t('Sample prepared') + ' · ' + file.rows + ' ' + t('rows') + ' · ' + file.bytes + ' B');
            }), '', !rows.length), delimitedFormats.includes(p.format) && renderSample(result, !rows.length),
            small(t('Sample files use the selected format without splitting, ZIP or delivery.'))),
            result,
            preview.audit && diagnostics(preview.audit),
            !rows.length ? div('kx-warning', t('No matching rows. Review filters, selection and delivery history.')) :
                table([t('Check'), ...(p.lines ? [p.lines.key] : []), ...p.columns.map((col, i) =>
                    div('kx-colname', text(col.label), preview.empty[i] > 0 && small(preview.empty[i] + ' ' + t('empty'))))],
                rows.map(row => cells([row.issues.length ? badge(row.issues.join(' · '), 'bad') : badge('Ready', 'good'),
                    ...(lines ? [relatedSample(row)] : []),
                    ...row.values.map(v => v || '—')]))),
            preview.more && small(t('There are more matching rows.')));
        }

        function diagnostics(audit) {
            const gaps = audit.empty.map((n, i) => n > 0 ? audit.labels[i] + ' · ' + n : '').filter(Boolean);
            return div('kx-audit', div('kx-actions',
                badge(audit.scanned + ' ' + t('checked'), audit.partial ? 'bad' : 'good'),
                p.lines && badge(audit.related + ' ' + t('related')),
                p.lines?.lines && badge((audit.details ?? 0) + ' ' + t('second-level records')),
                badge(audit.invalid + ' ' + t('blocked'), audit.invalid ? 'bad' : 'good'),
                audit.partial && small(t('Partial check. Use the CLI audit for the full selection.'))),
            audit.actions && div('kx-warning',
                h('strong', {}, t('Orders eligible for first-time actions') + ' · ' + audit.actions.candidates),
                small(t('Already processed') + ' · ' + audit.actions.already_applied + '. ' +
                    t('Counts cover the checked rows. Magento checks payment, stock and state when actions run.'))),
            Object.entries(audit.totals).map(([currency, total]) => h('strong', {},
                t('Source grand total') + ' · ' + currency + ' ' + total.amount +
                (total.missing ? ' · ' + total.missing + ' ' + t('missing') : ''))),
            gaps.length > 0 && small(t('Empty fields') + ' · ' + gaps.join(' / ')),
            audit.examples.map(row => small('#' + row.id + ' · ' + row.issues.join(' / '))));
        }

        function revisions() {
            const revisionValue = (change, value) => (change.path === t('Document template') && value) ?
                h('details', {}, h('summary', {}, t('View template')), h('pre', {class: 'kx-template-diff'}, value)) :
                value || '—';
            return div('kx-panel', heading('Revisions', 'Loading an earlier revision creates an editable draft. Save to make it current.'),
                comparison && div('kx-group', div('kx-row', h('strong', {}, t('Changes since revision') + ' ' + comparison.revision),
                    button('Close', () => { comparison = null; render(); }, 'kx-link')),
                comparison.diff.length ? table([t('Setting'), t('Previous'), t('Current draft')],
                    comparison.diff.map(change => cells([change.path, revisionValue(change, change.previous),
                        revisionValue(change, change.current)]))) :
                    small(t('No differences.'))),
                table([t('Revision'), t('Saved in UTC'), t('Author'), ''],
                    versions.map(v => cells(['v' + v.revision, v.created_at, v.actor, div('kx-actions',
                        button('Compare', task(async () => {
                            const prev = await api('revision', {id: p.id, revision: v.revision});
                            comparison = {revision: v.revision, diff: compare(p, prev)};
                            render();
                        })),
                        button('Load as draft', task(async () => {
                        if (discard()) {
                            const prev = await api('revision', {id: p.id, revision: v.revision});
                            prev.revision = p.revision;
                            p = draft(prev);
                            templateDrafts.clear();
                            repeat = false;
                            tab = 'columns';
                            mark();
                            render();
                        }
                    }), '', !data.can.manage))]))));
        }

        function download(id) {
            const form = h('form', {method: 'post', action: root.dataset.file},
                h('input', {type: 'hidden', name: 'form_key', value: window.FORM_KEY}),
                h('input', {type: 'hidden', name: 'id', value: id}));
            root.append(form);
            form.submit();
            form.remove();
        }

        async function history(id, before = 0) {
            const [batch, status] = await Promise.all([
                api('history', {id, order: orderSearch, before, issues}), api('health')
            ]);
            data.health = status;
            hasOlder = batch.length === 50;
            runProfile = id;
            jobs = before ? jobs.concat(batch) : batch;
            tab = 'runs';
            render();
        }

        function runs() {
            const op = (job, action, title, prompt = '') => button(title, task(async () => {
                if (prompt && !window.confirm(t(prompt))) {
                    return;
                }
                const result = await api(action, {id: job.job_id});
                await history(runProfile);
                report('#' + job.job_id + ' · ' + t(result.status));
            }), 'kx-link');
            const records = jobs.map(job => {
                const state = job.status, held = state === 'held';
                const actionPhase = ['actions', 'action_failed'].includes(state);
                const needsActionAcl = job.has_actions || actionPhase;
                const canProcess = data.can.run && (!needsActionAcl || (data.can.actions && (job.action_types || []).every(allowedAction)));
                const profile = data.profiles.find(item => Number(item.id) === Number(job.profile_id));
                const cls = ['failed', 'held', 'action_failed'].includes(state) ? 'bad' : (state === 'complete' ? 'good' : '');
                const stateLabel = ({actions: 'Order actions pending', action_failed: 'Order actions failed'})[state] || state;
                return cells([div('kx-stack', h('strong', {}, '#' + job.job_id + ' · ' + (job.profile_name || profile?.name || job.profile_id)),
                    small('v' + job.revision + ' · ' + job.actor), small(job.created_at + ' UTC'),
                    small((job.format || '').toUpperCase() + ' · ' + (data.destinations[job.destination] || job.destination)),
                    job.action_types?.length > 0 && small(summary(job.action_types)),
                    job.repeat && badge('Included delivered rows'),
                    job.selected > 0 && small(job.selected + ' ' + t('selected orders'))),
                div('kx-stack', badge(stateLabel, cls), job.attempts > 0 && small(job.attempts + ' ' + t('delivery attempts')), job.message && small(job.message)),
                div('kx-stack', text(job.row_count + ' ' + t('rows')), job.bytes > 0 && small(job.bytes + ' B'),
                    job.filename && h('details', {}, h('summary', {}, t('File details')),
                        small(job.filename), small('SHA-256 · ' + job.sha256), small(t('Expires') + ' ' + job.expires_at + ' UTC'))),
                div('kx-stack',
                    data.can.data && job.filename && (held || actionPhase || state === 'complete') && button('Download', () => download(job.job_id)),
                    canProcess && state === 'queued' && op(job, 'process', 'Process now',
                        needsActionAcl ? 'Process this export and run its order actions after delivery?' : ''),
                    canProcess && state === 'actions' && op(job, 'process', 'Process order actions',
                        'Run the remaining order actions for this delivered export?'),
                    canProcess && state === 'action_failed' && op(job, 'retry_actions', 'Retry order actions',
                        'Retry the remaining order actions? The export file will stay delivered.'),
                    canProcess && state === 'action_failed' && op(job, 'skip_actions', 'Skip remaining actions',
                        'Skip remaining actions for this run? A later export can still apply them. Completed actions and the file stay in place.'),
                    canProcess && held && job.filename && op(job, 'retry', 'Retry file', 'The receiver may already have this file. Send the same bytes again?'),
                    canProcess && held && op(job, 'confirm', 'Confirm receipt', needsActionAcl ?
                        'Verify receipt first. Confirm delivery and run the configured order actions now?' :
                        'Mark these rows delivered without sending again? Verify receipt first.'),
                    data.can.run && needsActionAcl && !canProcess && small(t('Order actions and Sales permissions are required.')),
                    canProcess && (held || state === 'queued') && op(job, 'cancel', 'Cancel', 'Cancel this run without marking any rows as delivered?'))]);
            });
            return div('kx-panel', div('kx-row', heading(runProfile ? 'Profile runs' : 'All export runs',
                'Check the destination before retrying an unconfirmed delivery.'),
            div('kx-actions', check(issues, value => {
                issues = value;
                task(() => history(runProfile))();
            }, 'Needs attention'), field(orderSearch, value => { orderSearch = value; }, 'Order entity ID', 'number',
                {min: 1, placeholder: t('Order entity ID')}), button('Refresh', task(() => history(runProfile))))),
            !jobs.length ? small(t('No runs found.')) :
                table([t('Run'), t('Status'), t('Output'), t('Actions')], records),
            hasOlder && button('Older runs', task(() => history(runProfile, jobs[jobs.length - 1].job_id))));
        }

        function selectionCount() {
            return scope ? data.selected : new Set(numbers.split(/[,\r\n]/).map(s => s.trim()).filter(Boolean)).size;
        }

        function selection() {
            function reset() {
                if (scope) {
                    const url = new URL(window.location.href);
                    url.pathname = url.pathname.replace(/\/scope\/[^/]+\/?/, '/');
                    window.history.replaceState({}, '', url.toString());
                }
                scope = numbers = '';
                repeat = choosing = false;
                preview = null;
                render();
            }
            if (!scope && !choosing) {
                return div('kx-row kx-selection', small(t('Manual run') + ' · ' + t('All matching orders')),
                    button('Select order numbers', () => {
                        choosing = true;
                        preview = null;
                        render();
                        root.querySelector('.kx-numbers')?.focus();
                    }, 'kx-link'));
            }
            const total = h('strong', {}, selectionCount() + ' ' + t('orders selected'));
            const numbersBox = !scope && h('textarea', {class: 'kx-numbers', rows: 2, 'aria-label': t('Order numbers'),
                placeholder: t('Paste up to 250 order numbers, separated by commas or new lines'),
                oninput: e => {
                    numbers = e.target.value;
                    total.textContent = selectionCount() + ' ' + t('orders selected');
                    preview = null;
                    root.querySelectorAll('.kx-template-preview').forEach(result => result.replaceChildren());
                    root.querySelector('.kx-results')?.replaceChildren(small(t('Refresh the preview after changing the selection.')));
                }}, numbers);
            return div('kx-scope kx-stack', div('kx-row', total, button('Clear selection', reset, 'kx-link')),
                numbersBox, check(repeat, val => { repeat = val; preview = null; render(); }, 'Include delivered rows once'),
                small(t('Applies to previews and manual runs only. Scheduled and event runs use the saved profile filters.')));
        }

        function render() {
            const body = {columns: mapping, related: () => relatedLevel(p), filters, output, automation,
                preview: () => div('kx-results', sample()), versions: revisions, runs};
            const main = tab === 'runs' && !runProfile ? div('kx-all', p && button('Back to profile', () => {
                tab = 'columns';
                render();
            }), runs()) : (!p ? recipePanel() : div('kx-profile-panel', header(), (data.can.run || data.can.data) && selection(), nav(), body[tab]()));
            workspace.replaceChildren(library(), div('kx-work', overview(), main));
            const active = root.querySelector('.kx-tabs .current');
            if (active) {
                active.parentNode.scrollLeft = Math.max(0, active.offsetLeft - active.parentNode.offsetLeft - 16);
            }
        }

        window.addEventListener('beforeunload', e => {
            if (dirty) {
                e.preventDefault();
                e.returnValue = '';
            }
        });
        root.replaceChildren(notice, workspace);
        task(async () => {
            data = await api('load');
            const historyOrder = Number(root.dataset.historyOrder || 0);
            const recipesFirst = root.dataset.recipesFirst === '1' && data.can.manage && !scope && historyOrder === 0;
            p = !recipesFirst && data.profiles.length ? draft(data.profiles[0]) : null;
            if (!scope && historyOrder > 0) {
                orderSearch = root.dataset.historyOrder;
                await history(0);
                return;
            }
            render();
        })();
    };
});
