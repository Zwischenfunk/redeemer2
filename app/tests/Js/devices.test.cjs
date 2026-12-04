const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '../../public/assets/devices.js'), 'utf8');

// A form element with the parts that devices.js uses.
function element(value = '', dataset = {}) {
    const listeners = {};

    return {
        value,
        dataset,
        readOnly: false,
        validationMessage: '',
        reported: 0,
        addEventListener(type, listener) { listeners[type] = listener; },
        fire(type) { listeners[type](); },
        setCustomValidity(message) { this.validationMessage = message; },
        reportValidity() { this.reported++; },
    };
}

// Runs devices.js on an IPv6 form of node 26 with a node option and a device option.
function load() {
    const options = [element('n-26'), element('d-9', { name: 'router' })];
    const fields = { '#f-ids': element('n-26'), '#f-name': element('own'), '#f-mac': element(''), '#f-ip6': element('') };
    fields['#f-ids'].selectedOptions = [options[0]];
    const buttons = [element('', { propose: 'eui64' }), element('', { propose: 'userblock' })];
    const form = { dataset: { node: '26' }, querySelector: (selector) => fields[selector], querySelectorAll: () => buttons };
    const context = { document: { querySelectorAll: () => [form] } };
    vm.runInNewContext(source, context);

    return { context, fields, options, buttons };
}

test('EUI-64 flips the local bit, inserts ff:fe and drops leading zeros', () => {
    const { context } = load();
    assert.equal(context.eui64('02:00:00:00:00:01'), '2a02:61:0:ff:0:ff:fe00:1');
    assert.equal(context.eui64('AA-BB-CC-DD-EE-0F'), '2a02:61:0:ff:a8bb:ccff:fedd:ee0f');
    assert.equal(context.eui64('aabbccddee'), null);
    assert.equal(context.eui64(''), null);
});

test('the user block uses the node id in hex', () => {
    const { context } = load();
    assert.equal(context.userBlock('26'), '2a02:61:1a::1');
    assert.equal(context.userBlock(1), '2a02:61:1::1');
});

test('the proposal buttons fill the address or point at a missing MAC', () => {
    const { fields, buttons } = load();
    buttons[0].fire('click');
    assert.equal(fields['#f-ip6'].value, '');
    assert.notEqual(fields['#f-mac'].validationMessage, '');
    assert.equal(fields['#f-mac'].reported, 1);

    fields['#f-mac'].value = '02:00:00:00:00:01';
    buttons[0].fire('click');
    assert.equal(fields['#f-ip6'].value, '2a02:61:0:ff:0:ff:fe00:1');
    assert.equal(fields['#f-mac'].validationMessage, '');

    buttons[1].fire('click');
    assert.equal(fields['#f-ip6'].value, '2a02:61:1a::1');
});

test('a device assignment shows the device name read-only and gives the own name back', () => {
    const { fields, options } = load();
    const ids = fields['#f-ids'];
    const name = fields['#f-name'];
    assert.equal(name.readOnly, false);

    ids.selectedOptions = [options[1]];
    ids.fire('change');
    assert.equal(name.value, 'router');
    assert.equal(name.readOnly, true);

    ids.selectedOptions = [options[0]];
    ids.fire('change');
    assert.equal(name.value, 'own');
    assert.equal(name.readOnly, false);
});
