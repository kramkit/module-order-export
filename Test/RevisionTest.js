'use strict';
const assert = require('assert');
let compare;
global.define = (dependencies, factory) => { compare = factory(value => value); };
require('../view/adminhtml/web/js/revisions.js');
const old = {id: 1, revision: 1, columns: [{field: 'sku', label: 'SKU'}, {field: 'qty', label: 'Quantity'}]};
assert.deepStrictEqual(compare({...old, id: 2, revision: 3, batch_size: 500, store_ids: [], groups: [], event_batch: false, lines: null, columns: old.columns.map(c => ({...c, width: 24, align: 'left'}))}, old), []);
const changed = compare({columns: [{field: 'qty', label: 'Count', required: true}, {field: 'sku', label: 'SKU', transform: 'upper', fallback: 'N/A'}]}, old);
assert(changed.some(c => c.path === 'Columns / Order'));
assert(changed.some(c => c.path === 'Columns / Count / Label' && c.previous === 'Quantity'));
assert(changed.some(c => c.path === 'Columns / Count / Required' && c.current === 'true'));
assert(changed.some(c => c.path === 'Columns / SKU / Transform'));
assert(changed.some(c => c.path === 'Columns / SKU / Fallback'));
assert(compare({columns: [{field: 'other', label: 'Other'}]}, old).length === 3);
const lines = {key: 'items', row: 'item', columns: [{field: 'sku', label: 'SKU'}], filters: [], groups: []};
assert(compare({lines: {...lines, row: 'product', columns: [{field: 'sku', label: 'Code'}]}}, {lines}).some(c => c.path === 'Lines / Columns / Code / Label'));
assert(compare({store_ids: [1, 2]}, {store_ids: [1]}).some(c => c.path === 'Store IDs'));
assert.deepStrictEqual(compare({...old, workers: 1, document_template: '', template_extension: 'txt'}, old), []);
assert.deepStrictEqual(compare({...old, workers: 3, document_template: '{{ record["Café"] }}', template_extension: 'csv'}, old), [
    {path: 'Document template', current: '{{ record["Café"] }}', previous: ''},
    {path: 'Template extension', current: 'csv', previous: 'txt'},
    {path: 'Parallel workers', current: '3', previous: '1'}
]);
const longTemplate = 'é'.repeat(32768);
assert.deepStrictEqual(compare({document_template: longTemplate + '\n'}, {document_template: longTemplate}), [
    {path: 'Document template', current: longTemplate + '\n', previous: longTemplate}
]);
assert.deepStrictEqual(compare({...old, encoding: 'utf-8',
    actions: {invoice: false, ship: false, source: '', status: '', note: ''}}, old), []);
assert.deepStrictEqual(compare({...old, encoding: 'utf-16le', actions: {
    invoice: true, ship: true, source: 'europe', status: 'complete', note: 'Exporté'
}}, old), [
    {path: 'After delivery / Create invoice', current: 'true', previous: 'false'},
    {path: 'After delivery / Create shipment', current: 'true', previous: 'false'},
    {path: 'After delivery / Inventory source code', current: 'europe', previous: ''},
    {path: 'After delivery / Order status', current: 'complete', previous: ''},
    {path: 'After delivery / Internal order history note', current: 'Exporté', previous: ''},
    {path: 'Character encoding', current: 'utf-16le', previous: 'utf-8'}
]);
const nested = {lines: {...lines, lines}};
assert.deepStrictEqual(compare(nested, {lines: {...lines, lines: {...lines, key: 'products'}}}), [
    {path: 'Lines / Second-level records / Key', current: 'items', previous: 'products'}
]);
console.log('Revision tests passed');
