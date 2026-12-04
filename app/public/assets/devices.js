// IPv6 form: proposes an address (EUI-64 from the MAC or the user block of the node) and takes the device name
// for a device-bound address, as legacy js/main.js and js/eui64.js did. The server checks every value again.

// The modified EUI-64 address in 2a02:61:0:ff::/64 for a MAC, or null for an invalid MAC.
function eui64(mac) {
    const hex = mac.trim().toLowerCase().replace(/[:-]/g, '');
    if (!/^[0-9a-f]{12}$/.test(hex)) {
        return null;
    }
    // Flip the universal/local bit of the first byte and put ff:fe in the middle.
    const bytes = [(parseInt(hex.slice(0, 2), 16) ^ 0x02).toString(16).padStart(2, '0'), hex.slice(2, 6), 'fffe', hex.slice(6)].join('');
    const groups = bytes.match(/.{4}/g).map((group) => group.replace(/^0+(?=.)/, ''));

    return '2a02:61:0:ff:' + groups.join(':');
}

// The first address of the user block of a node: the node id in hex is the third group.
function userBlock(nodeId) {
    return '2a02:61:' + Number(nodeId).toString(16) + '::1';
}

document.querySelectorAll('form[data-form^="ip6-"]').forEach((form) => {
    const ids = form.querySelector('#f-ids');
    const name = form.querySelector('#f-name');
    const mac = form.querySelector('#f-mac');
    const ip6 = form.querySelector('#f-ip6');
    // Keeps the typed name while a device is selected, to give it back on a switch to the node.
    let ownName = name.value;
    // A device-bound address takes the device name, so the name field shows it and is read-only.
    const showName = () => {
        const option = ids?.selectedOptions[0];
        if (option?.dataset.name !== undefined) {
            if (!name.readOnly) {
                ownName = name.value;
            }
            name.value = option.dataset.name;
            name.readOnly = true;
        } else if (name.readOnly) {
            name.value = ownName;
            name.readOnly = false;
        }
    };

    ids?.addEventListener('change', showName);
    showName();
    form.querySelectorAll('[data-propose]').forEach((button) => button.addEventListener('click', () => {
        // Fills the address field with the proposal of the button; a missing MAC is shown at the MAC field.
        const proposal = button.dataset.propose === 'eui64' ? eui64(mac.value) : userBlock(form.dataset.node);
        mac.setCustomValidity(proposal === null ? 'Bitte zuerst eine gültige MAC-Adresse eintragen.' : '');
        if (proposal === null) {
            mac.reportValidity();
            return;
        }
        ip6.value = proposal;
    }));
});
