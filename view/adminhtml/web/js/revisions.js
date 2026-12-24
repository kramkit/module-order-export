define(['mage/translate'], function ($t) {
    'use strict';

    var defaults = {
        workers: 1, document_template: '', template_extension: 'txt', encoding: 'utf-8',
        naming: '{prefix}-{date}-{time}-{run}', batch_size: 500, store_ids: [], event_batch: false, groups: [], lines: null,
        filters: [], columns: [], width: 24, align: 'left', transform: 'raw',
        required: false, fallback: '', prefix: '', suffix: '', lookup: ''
    };
    var actionDefaults = {invoice: false, ship: false, source: '', status: '', note: ''};
    var actionNames = {
        invoice: 'Create invoice', ship: 'Create shipment', source: 'Inventory source code',
        status: 'Order status', note: 'Internal order history note'
    };
    var names = {
        workers: 'Parallel workers', document_template: 'Document template', template_extension: 'Template extension',
        encoding: 'Character encoding',
        name: 'Name', naming: 'File pattern', template: 'Field template', entity: 'Entity', format: 'Format', mode: 'Mode', match: 'Match',
        items: 'Items', days: 'Days', split: 'Split', retention: 'Retention', prefix: 'Prefix',
        delimiter: 'Delimiter', xml_root: 'XML root', xml_row: 'XML row', schedule: 'Schedule',
        event: 'Event', time: 'Time', weekday: 'Weekday', timezone: 'Time zone',
        destination: 'Destination', enabled: 'Enabled', bom: 'BOM', header: 'Header',
        safe_csv: 'Safe CSV', zip: 'ZIP', batch_size: 'Batch size', store_ids: 'Store IDs',
        event_batch: 'Event batch', groups: 'Groups', filters: 'Filters', columns: 'Columns',
        lines: 'Lines', key: 'Key', row: 'Row', require_match: 'Require match', field: 'Field',
        label: 'Label', transform: 'Transform', required: 'Required', fallback: 'Fallback',
        suffix: 'Suffix', lookup: 'Lookup', width: 'Width', align: 'Alignment'
    };
    function title(key) {
        return $t(names[key] || key.replace(/_/g, ' '));
    }
    function normalized(value) {
        if (Array.isArray(value)) {
            return value.map(normalized);
        }
        if (value && typeof value === 'object') {
            return Object.keys(value).sort().reduce(function (result, key) {
                result[key] = normalized(value[key]);
                return result;
            }, {});
        }
        return value;
    }
    function display(value) {
        if (value === undefined || value === null) { return ''; }
        if (typeof value === 'object') { return JSON.stringify(normalized(value)); }
        return String(value);
    }
    function value(object, key) {
        return object[key] === undefined ? defaults[key] : object[key];
    }
    return function (currentProfile, earlierProfile) {
        var changes = [];
        function add(path, current, previous) {
            var a = display(current), b = display(previous);
            if (a !== b) { changes.push({path: path, current: a, previous: b}); }
        }
        function columns(current, previous, path) {
            var used = [], pairs = [], old = previous || [], now = current || [];
            now.forEach(function (column, index) {
                var match = old.findIndex(function (candidate, i) {
                    return !used[i] && candidate.label === column.label;
                });
                if (match < 0) {
                    var candidates = old.map(function (candidate, i) { return !used[i] && candidate.field === column.field ? i : -1; }).filter(function (i) { return i >= 0; });
                    var sameField = now.filter(function (candidate) { return candidate.field === column.field; });
                    if (candidates.length === 1 && sameField.length === 1) { match = candidates[0]; }
                }
                if (match < 0) {
                    add(path + ' / ' + column.label, column, null);
                } else {
                    used[match] = true;
                    pairs.push({current: index, previous: match, column: column, old: old[match]});
                }
            });
            old.forEach(function (column, index) {
                if (!used[index]) { add(path + ' / ' + column.label, null, column); }
            });
            if (pairs.length > 1 && pairs.some(function (pair, i) { return i > 0 && pair.previous < pairs[i - 1].previous; })) {
                add(path + ' / ' + $t('Order'), pairs.map(function (pair) { return pair.column.label; }), pairs.slice().sort(function (a, b) { return a.previous - b.previous; }).map(function (pair) { return pair.old.label; }));
            }
            pairs.forEach(function (pair) {
                var keys = Object.keys(Object.assign({}, pair.old, pair.column)).sort();
                keys.forEach(function (key) {
                    add(path + ' / ' + pair.column.label + ' / ' + title(key), value(pair.column, key), value(pair.old, key));
                });
            });
        }
        function compare(current, previous, path) {
            var keys = Object.keys(Object.assign({}, defaults, previous, current)).sort();
            keys.forEach(function (key) {
                if (key === 'id' || key === 'revision' || ['width', 'align', 'transform', 'required', 'fallback', 'lookup', 'suffix'].indexOf(key) >= 0) { return; }
                var name = key === 'lines' && path ? $t('Second-level records') : title(key);
                var a = value(current, key), b = value(previous, key), label = path ? path + ' / ' + name : name;
                if (key === 'columns') { columns(a, b, label); }
                else if (key === 'lines' && a && b) { compare(a, b, label); }
                else if (key === 'actions') {
                    var now = Object.assign({}, actionDefaults, a), old = Object.assign({}, actionDefaults, b);
                    Object.keys(actionDefaults).forEach(function (action) {
                        add($t('After delivery') + ' / ' + $t(actionNames[action]), now[action], old[action]);
                    });
                }
                else { add(label, a, b); }
            });
        }
        compare(currentProfile || {}, earlierProfile || {}, '');
        return changes;
    };
});
