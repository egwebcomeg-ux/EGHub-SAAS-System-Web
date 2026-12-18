{{--
    Every form of the page is sent once (App\Http\Middleware\SubmitOnce): a form gets a one-time key when it is sent,
    and a second press while it is on its way does nothing. The key is remembered for the tab with what the form held:
    after the back button the same form sent again unchanged carries the same key (whether the browser kept the page
    or loaded it again), so the server saves nothing twice. A form with other values is a new form. Forms a script
    sends itself (preventDefault) are left alone.
--}}
<script>
    (() => {
        const FIELD = '{{ \App\Http\Middleware\SubmitOnce::FIELD }}';
        const newKey = () => (window.crypto?.randomUUID ? window.crypto.randomUUID() : Date.now().toString(36) + Math.random().toString(36).slice(2));
        const keyOf = (form) => form.querySelector(`input[type="hidden"][name="${FIELD}"]`);
        // what the form holds, without its own keys
        const contents = (form) => [...new FormData(form)].filter(([name]) => name !== FIELD && name !== '_token')
            .map(([name, value]) => name + '=' + (typeof value === 'string' ? value : value.name + ':' + value.size)).join('&');
        const slot = (form) => {
            const action = form.getAttribute('action') || '';
            const twins = [...document.forms].filter((other) => (other.getAttribute('action') || '') === action);
            return 'once:' + location.pathname + location.search + '|' + action + '|' + twins.indexOf(form);
        };
        const kept = (form) => { try { return JSON.parse(sessionStorage.getItem(slot(form)) || 'null'); } catch { return null; } };
        const keep = (form, key, held) => { try { sessionStorage.setItem(slot(form), JSON.stringify({ key, held })); } catch {} };
        // the page came back from the browser's history (back / forward), kept as it was or loaded again
        let cameBack = performance.getEntriesByType?.('navigation')[0]?.type === 'back_forward';

        // after the page's own scripts, so a form they handle themselves is already marked as prevented
        document.addEventListener('DOMContentLoaded', () => {
            document.addEventListener('submit', (e) => {
                const form = e.target;
                // (the attribute, not form.method: a field named "method" hides the property)
                if (e.defaultPrevented || !(form instanceof HTMLFormElement) || (form.getAttribute('method') || '').toLowerCase() !== 'post') {
                    return;
                }
                if (form.dataset.sending) {
                    e.preventDefault();
                    return;
                }
                let key = keyOf(form);
                if (!key) {
                    key = document.createElement('input');
                    key.type = 'hidden';
                    key.name = FIELD;
                    form.appendChild(key);
                }
                const held = contents(form);
                const before = kept(form);
                // sent from this page before and nothing changed since: the same send again, the same key
                key.value = (cameBack || key.value) && before?.held === held ? before.key : newKey();
                keep(form, key.value, held);
                form.dataset.sending = '1';
                // still on the page (the answer was a file, or the request never left): the button works again
                setTimeout(() => delete form.dataset.sending, 10000);
            });
        });

        window.addEventListener('pageshow', (e) => {
            if (e.persisted) {
                cameBack = true;
                document.querySelectorAll('form[data-sending]').forEach((form) => delete form.dataset.sending);
            }
        });
    })();
</script>
