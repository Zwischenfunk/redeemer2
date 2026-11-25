const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const SOURCE = fs.readFileSync(path.join(__dirname, '../../public/assets/mailbox-status.js'), 'utf8');
const settle = () => new Promise((resolve) => setImmediate(resolve));

function emitter() {
    const handlers = {};

    return {
        addEventListener(type, handler) {
            (handlers[type] = handlers[type] || []).push(handler);
        },
        fire(type) {
            (handlers[type] || []).forEach((handler) => handler());
        },
    };
}

function status(dataset, row = null) {
    return {
        ...emitter(),
        dataset: { url: '/wien/mailbox-status', token: 'tok', memberId: '3', ...dataset },
        textContent: '',
        title: '',
        className: '',
        closest: () => row,
        set innerHTML(html) {
            throw new Error(`innerHTML must not be used (${html})`);
        },
    };
}

function field(value) {
    const input = {
        ...emitter(),
        value,
        type(text) {
            input.value = text;
            input.fire('input');
        },
        leave() {
            input.fire('focusout');
        },
    };

    return input;
}

// A virtual clock: nothing happens until the test advances it.
function clock() {
    let now = 0;
    let last = 0;
    const timers = new Map();

    return {
        setTimeout(run, delay) {
            timers.set(++last, { at: now + delay, run });

            return last;
        },
        clearTimeout: (id) => timers.delete(id),
        async advance(milliseconds) {
            const end = now + milliseconds;
            for (;;) {
                const due = [...timers]
                    .filter(([, timer]) => timer.at <= end)
                    .sort(([a, x], [b, y]) => x.at - y.at || a - b)[0];
                if (!due) {
                    break;
                }
                timers.delete(due[0]);
                now = due[1].at;
                due[1].run();
                await settle();
            }
            now = end;
        },
    };
}

// A fetch whose answers the test hands out one by one.
function network() {
    const calls = [];
    const net = { calls, open: 0, peak: 0 };
    net.fetch = (url, options) => new Promise((resolve, reject) => {
        const call = {
            url,
            options,
            form: new URLSearchParams(options.body),
            settled: false,
            reply(code, body, json = true) {
                this.finish();
                resolve({ ok: code >= 200 && code < 300, status: code, json: () => (json ? Promise.resolve(body) : Promise.reject(new SyntaxError('not JSON'))) });
            },
            crash(error) {
                this.finish();
                reject(error);
            },
            finish() {
                if (!this.settled) {
                    this.settled = true;
                    net.open -= 1;
                }
            },
        };
        calls.push(call);
        net.open += 1;
        net.peak = Math.max(net.peak, net.open);
        options.signal.addEventListener('abort', () => call.crash(options.signal.reason));
    });

    return net;
}

function load(elements, fields = {}) {
    const timers = clock();
    const net = network();
    const document = {
        querySelectorAll(selector) {
            assert.equal(selector, '[data-mail-status]');

            return elements;
        },
        getElementById: (id) => fields[id] || null,
    };
    vm.runInNewContext(SOURCE, { document, fetch: net.fetch, setTimeout: timers.setTimeout, clearTimeout: timers.clearTimeout, AbortController });

    return { net, timers };
}

const answer = (call, code, extra = {}) => call.reply(200, { mail: 'a@example.test', code, formatvalidation: true, verbose: `server text ${code}`, id: '3', ca: '0', ...extra });
const states = (element) => `${element.className}|${element.textContent}`;

/** PAR-MAIL-02 */
const OUTCOMES = [
    ['250', '0', 'ok', '✔ erfolgreich verifiziert'],
    ['250', '250', 'warn', '⚠ verifiziert, CatchAll erkannt'],
    ['450', '0', 'ok', '! Greylisting, vermutlich in Ordnung'],
    ['451', '0', 'ok', '! Greylisting, vermutlich in Ordnung'],
    ['452', '0', 'ok', '! Greylisting, vermutlich in Ordnung'],
    ['498', '0', 'ok', '! Greylisting, Wartezeit läuft'],
    ['503', '0', 'warn', '! nicht abschließend geprüft'],
    ['530', '0', 'warn', '! nicht abschließend geprüft'],
    ['421', '0', 'warn', '! nicht geprüft, Absender greylisted'],
    ['454', '0', 'error', '✖ Relay verweigert'],
    ['499', '0', 'error', '✖ Postfach unbekannt'],
    ['550', '0', 'error', '✖ Postfach unbekannt'],
    ['552', '0', 'error', '✖ Postfach voll'],
    ['554', '0', 'error', '✖ Adresse abgelehnt'],
    ['000', '0', 'error', '⚠ falsches Format'],
    ['002', '0', 'error', '⚠ falsches Format'],
    ['994', '0', 'error', '⚠ kein MX-Eintrag'],
    ['995', '0', 'error', '⚠ Adresse inkorrekt'],
    ['996', '0', 'error', '⚠ keine Verbindung zum Mailserver möglich'],
    ['997', '0', 'error', '⚠ Verbindung zum Mailserver fehlgeschlagen'],
    ['998', '0', 'error', '⚠ Verbindung zum Mailserver fehlgeschlagen'],
    ['999', '0', 'warn', '? Ergebnis unbekannt'],
    ['418', '0', 'neutral', '? unbekannter Status'],
    ['constructor', '0', 'neutral', '? unbekannter Status'],
];

for (const [code, ca, state, text] of OUTCOMES) {
    test(`PAR-MAIL-02: code ${code} (catch-all ${ca}) is shown as ${state}`, async () => {
        const mail = status({ address: 'a@example.test' });
        const { net } = load([mail]);

        answer(net.calls[0], code, { ca });
        await settle();

        assert.equal(states(mail), `mail-status mail-status-${state}|${text}`);
        assert.equal(mail.title, `server text ${code}`);
    });
}

test('PAR-MAIL-05: the source never writes markup', () => {
    assert.doesNotMatch(SOURCE, /innerHTML|outerHTML|insertAdjacentHTML|document\.write/);
});

test('PAR-MAIL-05: a hostile server text stays text', async () => {
    const hostile = '<img src=x onerror=alert(1)>';
    const mail = status({ address: 'a@example.test' });
    const { net } = load([mail]);

    answer(net.calls[0], '550', { verbose: hostile });
    await settle();

    assert.equal(mail.title, hostile);
    assert.equal(mail.textContent, '✖ Postfach unbekannt');
});

test('PAR-MAIL-01: the request carries token, address and member id as form fields', () => {
    const mail = status({ address: 'a+b@example.test', memberId: '17', token: 'tok&=' });
    const { net } = load([mail]);

    assert.equal(net.calls.length, 1);
    const [call] = net.calls;
    assert.equal(call.url, '/wien/mailbox-status');
    assert.equal(call.options.method, 'POST');
    assert.equal(call.options.credentials, 'same-origin');
    assert.equal(call.options.headers['Content-Type'], 'application/x-www-form-urlencoded');
    assert.deepEqual([...call.form], [['_csrf_token', 'tok&='], ['m', 'a+b@example.test'], ['i', '17']]);
    assert.equal(states(mail), 'mail-status mail-status-pending|… Prüfung läuft');
});

test('PAR-MAIL-05: an address is checked once when the page loads and never again by itself', async () => {
    const mail = status({ address: 'a@example.test' });
    const { net, timers } = load([mail]);

    answer(net.calls[0], '250');
    await settle();
    await timers.advance(10 * 60 * 1000);

    assert.equal(net.calls.length, 1);
    assert.equal(states(mail), 'mail-status mail-status-ok|✔ erfolgreich verifiziert');
});

test('PAR-MAIL-05: an empty or malformed address is not sent', () => {
    const empty = status({ address: '' });
    const malformed = status({ address: 'not an address' });
    const { net } = load([empty, malformed]);

    assert.equal(net.calls.length, 0);
    assert.equal(states(empty), 'mail-status mail-status-neutral|? noch nicht geprüft');
    assert.equal(states(malformed), 'mail-status mail-status-error|⚠ falsches Format');
});

test('PAR-MAIL-02: 001 keeps waiting and asks again every 2 seconds', async () => {
    const mail = status({ address: 'a@example.test' });
    const { net, timers } = load([mail]);

    answer(net.calls[0], '001');
    await settle();
    assert.equal(states(mail), 'mail-status mail-status-pending|… Prüfung läuft');
    await timers.advance(1999);
    assert.equal(net.calls.length, 1);
    await timers.advance(1);
    assert.equal(net.calls.length, 2);

    answer(net.calls[1], '250');
    await settle();
    assert.equal(states(mail), 'mail-status mail-status-ok|✔ erfolgreich verifiziert');
    await timers.advance(60000);
    assert.equal(net.calls.length, 2);
});

test('PAR-MAIL-02: a check that stays pending is given up after 60 polls', async () => {
    const mail = status({ address: 'a@example.test' });
    const { net, timers } = load([mail]);

    for (let call = 0; call < 61; call++) {
        assert.equal(net.calls.length, call + 1);
        answer(net.calls[call], '001');
        await settle();
        await timers.advance(2000);
    }

    assert.equal(net.calls.length, 61);
    assert.equal(states(mail), 'mail-status mail-status-neutral|? Zeitüberschreitung');
});

test('PAR-MAIL-01: a request that takes longer than 90 seconds is given up', async () => {
    const mail = status({ address: 'a@example.test' });
    const { net, timers } = load([mail]);

    await timers.advance(89999);
    assert.equal(states(mail), 'mail-status mail-status-pending|… Prüfung läuft');
    await timers.advance(1);

    assert.equal(net.calls[0].options.signal.aborted, true);
    assert.equal(states(mail), 'mail-status mail-status-neutral|? Zeitüberschreitung');
});

test('PAR-MAIL-01: a timely answer cancels the timeout', async () => {
    const mail = status({ address: 'a@example.test' });
    const { net, timers } = load([mail]);

    answer(net.calls[0], '250');
    await settle();
    await timers.advance(90000);

    assert.equal(net.calls[0].options.signal.aborted, false);
    assert.equal(states(mail), 'mail-status mail-status-ok|✔ erfolgreich verifiziert');
});

const FAILURES = [
    ['a network error', (call) => call.crash(new TypeError('Failed to fetch')), '? Verbindungsfehler'],
    ['an answer that is not JSON', (call) => call.reply(200, null, false), '? Verbindungsfehler'],
    ['an answer that is JSON null', (call) => call.reply(200, null), '? Verbindungsfehler'],
    ['an answer without a code', (call) => call.reply(200, { error: 'something' }), '? Verbindungsfehler'],
    ['an answer with a numeric code', (call) => call.reply(200, { code: 250 }), '? Verbindungsfehler'],
    ['a server error', (call) => call.reply(500, null, false), '? Verbindungsfehler'],
    ['a missing login', (call) => call.reply(401, { error: 'login required' }), '? Anmeldung erforderlich'],
    ['a rejected token', (call) => call.reply(403, { error: 'invalid csrf token' }), '? Sitzung ungültig, Seite neu laden'],
];

for (const [name, fail, text] of FAILURES) {
    test(`PAR-MAIL-01: ${name} is shown as "${text}"`, async () => {
        const mail = status({ address: 'a@example.test' });
        const { net, timers } = load([mail]);

        fail(net.calls[0]);
        await settle();
        await timers.advance(60000);

        assert.equal(states(mail), `mail-status mail-status-neutral|${text}`);
        assert.equal(net.calls.length, 1);
    });
}

test('PAR-MAIL-05: rows are checked through a queue of at most four requests, each once', async () => {
    const rows = Array.from({ length: 10 }, (_, n) => status({ address: `m${n}@example.test`, memberId: String(n) }, emitter()));
    const { net } = load(rows);

    assert.equal(net.calls.length, 4);
    assert.equal(states(rows[4]), 'mail-status mail-status-neutral|? noch nicht geprüft');
    for (let call = 0; call < 10; call++) {
        answer(net.calls[call], '250');
        await settle();
    }

    assert.equal(net.peak, 4);
    assert.deepEqual(net.calls.map((call) => call.form.get('m')), rows.map((row) => row.dataset.address));
    assert.ok(rows.every((row) => states(row) === 'mail-status mail-status-ok|✔ erfolgreich verifiziert'));
});

test('PAR-MAIL-05: hovering a row that still waits moves it to the front of the queue', async () => {
    const tr = Array.from({ length: 10 }, emitter);
    const rows = tr.map((row, n) => status({ address: `m${n}@example.test` }, row));
    const { net } = load(rows);

    tr[9].fire('mouseover');
    tr[0].fire('mouseover');
    tr[9].fire('mouseover');
    answer(net.calls[0], '250');
    await settle();
    assert.equal(net.calls[4].form.get('m'), 'm9@example.test');

    for (let call = 1; call < 10; call++) {
        answer(net.calls[call], '250');
        await settle();
    }
    assert.equal(net.calls.length, 10);
    assert.deepEqual(net.calls.map((call) => call.form.get('m')).sort(), rows.map((row) => row.dataset.address));
});

test('PAR-MAIL-05: a pending row is asked again through the same queue', async () => {
    const rows = Array.from({ length: 6 }, (_, n) => status({ address: `m${n}@example.test` }));
    const { net, timers } = load(rows);

    answer(net.calls[0], '001');
    await settle();
    await timers.advance(2000);
    assert.equal(net.calls.length, 5);

    answer(net.calls[1], '250');
    await settle();
    answer(net.calls[2], '250');
    await settle();

    assert.deepEqual(net.calls.slice(5).map((call) => call.form.get('m')), ['m5@example.test', 'm0@example.test']);
    assert.equal(net.peak, 4);
});

function profile(address, typed = address) {
    const input = field(typed);
    const mail = status({ address, input: 'f-email' });
    const { net, timers } = load([mail], { 'f-email': input });

    return { input, mail, net, timers };
}

test('PAR-MAIL-05: the profile form checks what the input holds, not the stored address', () => {
    const { net } = profile('old@example.test', ' new@example.test ');

    assert.equal(net.calls.length, 1);
    assert.equal(net.calls[0].form.get('m'), 'new@example.test');
});

test('PAR-MAIL-05: typing shows "noch nicht geprüft" and checks 3 seconds after the last keystroke', async () => {
    const { input, mail, net, timers } = profile('a@example.test');
    answer(net.calls[0], '250');
    await settle();

    input.type('b@example.t');
    assert.equal(states(mail), 'mail-status mail-status-neutral|? noch nicht geprüft');
    await timers.advance(2000);
    input.type('b@example.test');
    await timers.advance(2999);
    assert.equal(net.calls.length, 1);
    assert.equal(states(mail), 'mail-status mail-status-neutral|? noch nicht geprüft');
    await timers.advance(1);

    assert.equal(net.calls.length, 2);
    assert.equal(net.calls[1].form.get('m'), 'b@example.test');
    answer(net.calls[1], '550');
    await settle();
    assert.equal(states(mail), 'mail-status mail-status-error|✖ Postfach unbekannt');
});

test('PAR-MAIL-05: leaving the field checks at once when the address changed, and only then', async () => {
    const { input, net, timers } = profile('a@example.test');
    answer(net.calls[0], '250');
    await settle();

    input.leave();
    assert.equal(net.calls.length, 1);

    input.type('b@example.test');
    input.leave();
    assert.equal(net.calls.length, 2);
    await timers.advance(10000);
    input.leave();
    assert.equal(net.calls.length, 2);
});

test('PAR-MAIL-05: a malformed address is reported without a request', async () => {
    const { input, mail, net, timers } = profile('a@example.test');
    answer(net.calls[0], '250');
    await settle();

    input.type('a@example');
    await timers.advance(3000);

    assert.equal(net.calls.length, 1);
    assert.equal(states(mail), 'mail-status mail-status-error|⚠ falsches Format');
});

test('PAR-MAIL-05: an answer for an address that was edited meanwhile is dropped', async () => {
    const { input, mail, net, timers } = profile('a@example.test');

    input.type('b@example.test');
    answer(net.calls[0], '250');
    await settle();
    assert.equal(states(mail), 'mail-status mail-status-neutral|? noch nicht geprüft');

    await timers.advance(3000);
    answer(net.calls[1], '550');
    await settle();
    assert.equal(states(mail), 'mail-status mail-status-error|✖ Postfach unbekannt');
});

test('PAR-MAIL-05: editing stops the polling of the old address', async () => {
    const { input, net, timers } = profile('a@example.test');

    answer(net.calls[0], '001');
    await settle();
    input.type('b@example.test');
    await timers.advance(2000);

    assert.equal(net.calls.length, 1);
});

test('PAR-MAIL-05: the insert form sends nothing until an address was typed', async () => {
    const { input, mail, net, timers } = profile('', '');

    assert.equal(states(mail), 'mail-status mail-status-neutral|? noch nicht geprüft');
    input.leave();
    await timers.advance(10000);
    assert.equal(net.calls.length, 0);

    input.type('new@example.test');
    await timers.advance(3000);
    assert.equal(net.calls.length, 1);
    assert.equal(net.calls[0].form.get('m'), 'new@example.test');
    assert.equal(net.calls[0].form.get('i'), '3');
});

test('PAR-MAIL-05: a page without status elements does nothing', () => {
    const { net } = load([]);

    assert.equal(net.calls.length, 0);
});
