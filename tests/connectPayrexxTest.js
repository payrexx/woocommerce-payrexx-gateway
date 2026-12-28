/**
 * PP-22774 — The connect listener only accepts a message from the login window it opened and from
 * the login origin of the selected platform. Loads the REAL assets/js/connectPayrexx.js with
 * jQuery/window stubs, no dependencies.
 *
 * Run:
 *   node tests/connectPayrexxTest.js
 */
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const source = fs.readFileSync(path.join(__dirname, '../assets/js/connectPayrexx.js'), 'utf8');

function setup(platform = 'payrexx.com') {
    const state = { posts: [], platform, popup: null, url: null };
    let onClick, onMessage;
    const element = (selector) => ({
        on: (event, handler) => { onClick = handler; },
        val: () => (selector === '#payrexx_configs_platform' ? state.platform : undefined),
        prop() { return this; }, addClass() { return this; }, removeClass() { return this; },
        show() { return this; }, hide() { return this; }, text() { return this; }, css() { return this; }, before() {},
    });
    const $ = (selector) => element(selector);
    $.post = (url, data) => state.posts.push(data);
    const window = {
        screenLeft: 0, screenTop: 0, innerWidth: 1000, innerHeight: 1000,
        addEventListener: (type, handler) => { onMessage = handler; },
        open: (url) => { state.url = url; return state.popup; },
    };
    vm.runInNewContext(source, {
        window, URL, setInterval: (fn) => { state.tick = fn; }, clearInterval: () => {},
        jQuery: (ready) => ready($), payrexxConnectAjax: { ajax_url: '/ajax', nonce: 'n' },
    });
    state.connect = () => { state.popup = { closed: false }; onClick.call({}); return state.popup; };
    state.message = (origin, from, data = { instance: { name: 'shop', apikey: 'key' } }) => onMessage({ origin, source: from, data });
    return state;
}

let passed = 0;
let failed = 0;
function test(name, expected, fn) {
    let actual;
    try { actual = fn(); } catch (e) { actual = e.message; }
    if (actual === expected) { passed++; console.log(`  PASS  ${name}`); return; }
    failed++;
    console.log(`  FAIL  ${name}\n        -> expected ${expected}, got ${actual}`);
}

test('message of the opened login window is stored', 1, () => {
    const s = setup(); const popup = s.connect();
    s.message('https://login.payrexx.com', popup);
    return s.posts.length;
});
test('platform with its own domain is stored', 1, () => {
    const s = setup('pay.boukii.com'); const popup = s.connect();
    s.message('https://login.pay.boukii.com', popup);
    return s.posts.length;
});
test('message without a started connect is ignored', 0, () => {
    const s = setup();
    s.message('https://login.payrexx.com', {});
    s.message('https://login.payrexx.com', null);
    return s.posts.length;
});
test('message of another window is ignored', 0, () => {
    const s = setup(); s.connect();
    s.message('https://login.payrexx.com', {});
    return s.posts.length;
});
for (const origin of ['https://example.test', 'http://login.payrexx.com', 'https://login.payrexx.com.example.test', 'https://login.zahls.ch', 'null']) {
    test(`message from ${origin} is ignored`, 0, () => {
        const s = setup(); const popup = s.connect();
        s.message(origin, popup);
        return s.posts.length;
    });
}
test('an ignored message does not end the connect', 1, () => {
    const s = setup(); const popup = s.connect();
    s.message('https://example.test', {});
    s.message('https://login.payrexx.com', popup);
    return s.posts.length;
});
test('platform changed after opening: the opened login still counts', 1, () => {
    const s = setup(); const popup = s.connect(); s.platform = 'zahls.ch';
    s.message('https://login.payrexx.com', popup);
    return s.posts.length;
});
test('message right after the window closed is stored', 1, () => {
    const s = setup(); const popup = s.connect(); popup.closed = true; s.tick();
    s.message('https://login.payrexx.com', popup);
    return s.posts.length;
});

console.log(`\n${passed} passed, ${failed} failed`);
process.exit(failed > 0 ? 1 : 0);
