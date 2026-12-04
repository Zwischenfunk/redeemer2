// Mailbox status: shows next to an e-mail address whether its mailbox accepts mail.
// Everything that comes from the server, and so from foreign mail servers, is shown through textContent/title only, never as markup.

(() => {
    'use strict';

    const REQUEST_TIMEOUT_MS = 90000;
    const POLL_INTERVAL_MS = 2000;
    const MAX_POLLS = 60;
    const TYPING_PAUSE_MS = 3000;
    const MAX_IN_FLIGHT = 4; // more parallel probes would starve the PHP workers

    // The profile form's rule without quoted local parts and IP literals, which the server refuses as well.
    const ADDRESS = /^[^<>()[\]\\.,;:\s@"]+(\.[^<>()[\]\\.,;:\s@"]+)*@([a-zA-Z\-0-9]+\.)+[a-zA-Z]{2,}$/;

    // What is shown: [state, symbol, label]. The state is the suffix of the CSS class mail-status-<state>.
    const IDLE = ['neutral', '?', 'noch nicht geprüft'];
    const RUNNING = ['pending', '…', 'Prüfung läuft'];
    const MALFORMED = ['error', '⚠', 'falsches Format'];
    const UNKNOWN = ['neutral', '?', 'unbekannter Status'];
    const CATCH_ALL = ['ok', '⚠', 'verifiziert, CatchAll erkannt']; // like the legacy script: only the symbol warns, the colour stays that of 250
    const FAILURES = {
        login: ['neutral', '?', 'Anmeldung erforderlich'],
        token: ['neutral', '?', 'Sitzung ungültig, Seite neu laden'],
        timeout: ['neutral', '?', 'Zeitüberschreitung'],
        network: ['neutral', '?', 'Verbindungsfehler'],
    };

    // The server's result codes (status contract: docs/paritaet.md, PAR-MAIL-02).
    const OUTCOMES = [
        [['000', '002'], MALFORMED],
        [['001'], RUNNING],
        [['250'], ['ok', '✔', 'erfolgreich verifiziert']],
        [['421'], ['warn', '!', 'nicht geprüft, Absender greylisted']],
        [['450', '451', '452'], ['ok', '!', 'Greylisting, vermutlich in Ordnung']],
        [['454'], ['error', '✖', 'Relay verweigert']],
        [['498'], ['ok', '!', 'Greylisting, Wartezeit läuft']],
        [['499', '550'], ['error', '✖', 'Postfach unbekannt']],
        [['503', '530'], ['warn', '!', 'nicht abschließend geprüft']],
        [['552'], ['error', '✖', 'Postfach voll']],
        [['554'], ['error', '✖', 'Adresse abgelehnt']],
        [['994'], ['error', '⚠', 'kein MX-Eintrag']],
        [['995'], ['error', '⚠', 'Adresse inkorrekt']],
        [['996'], ['error', '⚠', 'keine Verbindung zum Mailserver möglich']],
        [['997', '998'], ['error', '⚠', 'Verbindung zum Mailserver fehlgeschlagen']],
        [['999'], ['warn', '?', 'Ergebnis unbekannt']],
    ];

    const render = (element, [state, symbol, label], title = '') => {
        element.className = `mail-status mail-status-${state}`;
        element.textContent = `${symbol} ${label}`;
        element.title = title;
    };

    // Requests wait here for one of MAX_IN_FLIGHT slots; the job that is next comes first.
    const queue = [];
    let open = 0;

    const drain = () => {
        while (open < MAX_IN_FLIGHT && queue.length > 0) {
            const job = queue.shift();
            open += 1;
            new Promise((resolve) => resolve(job())).finally(() => {
                open -= 1;
                drain();
            });
        }
    };

    const enqueue = (job) => {
        queue.push(job);
        drain();
    };

    const prioritise = (job) => {
        const at = queue.indexOf(job);
        if (at > 0) {
            queue.unshift(...queue.splice(at, 1));
        }
    };

    // Resolves to [view, title]; never rejects.
    const ask = (element, address) => {
        const controller = new AbortController();
        let timedOut = false;
        const timer = setTimeout(() => {
            timedOut = true;
            controller.abort();
        }, REQUEST_TIMEOUT_MS);
        const form = [['_csrf_token', element.dataset.token], ['m', address], ['i', element.dataset.memberId]];

        return fetch(element.dataset.url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: form.map(([name, value]) => `${name}=${encodeURIComponent(value)}`).join('&'),
            signal: controller.signal,
        })
            .then((response) => {
                if (response.status === 401) {
                    return [FAILURES.login, ''];
                }
                if (response.status === 403) {
                    return [FAILURES.token, ''];
                }
                if (!response.ok) {
                    throw new Error(`HTTP ${response.status}`);
                }

                return response.json().then((body) => {
                    if (typeof body.code !== 'string') {
                        throw new Error('unexpected answer');
                    }
                    const known = OUTCOMES.find(([codes]) => codes.includes(body.code));
                    const view = body.code === '250' && body.ca === '250' ? CATCH_ALL : (known ? known[1] : UNKNOWN);

                    return [view, typeof body.verbose === 'string' ? body.verbose : ''];
                });
            })
            .catch(() => [timedOut ? FAILURES.timeout : FAILURES.network, ''])
            .finally(() => clearTimeout(timer));
    };

    const watch = (element) => {
        const input = element.dataset.input ? document.getElementById(element.dataset.input) : null;
        const typed = () => (input ? input.value : element.dataset.address).trim();
        let shown = null; // the address the status is about; null while it is being edited
        let version = 0; // a newer check or edit makes older answers stale
        let waiting = null; // the queued job of the current check
        let timer;

        const start = (current, address, polls) => {
            if (current !== version) {
                return Promise.resolve();
            }
            render(element, RUNNING);

            return ask(element, address).then(([view, title]) => {
                if (current !== version) {
                    return;
                }
                render(element, view, title);
                if (view !== RUNNING) {
                    return;
                }
                if (polls >= MAX_POLLS) {
                    render(element, FAILURES.timeout);
                    return;
                }
                timer = setTimeout(() => enqueue(() => start(current, address, polls + 1)), POLL_INTERVAL_MS);
            });
        };

        const check = (address) => {
            clearTimeout(timer);
            version += 1;
            shown = address;
            waiting = null;
            if (address === '') {
                render(element, IDLE);
            } else if (!ADDRESS.test(address)) {
                render(element, MALFORMED);
            } else {
                const current = version;
                waiting = () => start(current, address, 0);
                enqueue(waiting);
            }
        };

        render(element, IDLE);
        check(typed());
        if (input) {
            input.addEventListener('input', () => {
                clearTimeout(timer);
                version += 1;
                shown = null;
                render(element, IDLE);
                timer = setTimeout(() => check(typed()), TYPING_PAUSE_MS);
            });
            input.addEventListener('focusout', () => {
                if (typed() !== shown) {
                    check(typed());
                }
            });
        } else {
            (element.closest('tr') || element).addEventListener('mouseover', () => prioritise(waiting));
        }
    };

    document.querySelectorAll('[data-mail-status]').forEach(watch);
})();
