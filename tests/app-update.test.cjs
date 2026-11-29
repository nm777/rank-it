const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');
const { test } = require('node:test');
const { setImmediate } = require('node:timers/promises');
const { runInNewContext } = require('node:vm');

const source = readFileSync(join(__dirname, '../public/app-update.js'), 'utf8');
const loadedVersion = 'a'.repeat(64);
const publishedVersion = 'b'.repeat(64);

function loadPage({ timeoutApi = AbortSignal } = {}) {
    const banner = {
        hidden: true,
        dataset: { appVersion: loadedVersion, versionUrl: '/app-version' },
    };
    const window = new EventTarget();
    const document = new EventTarget();
    const reloadButton = new EventTarget();
    let version = loadedVersion;
    let reloads = 0;

    window.location = { reload: () => { reloads++; } };
    window.setInterval = () => {};
    document.hidden = false;
    document.querySelector = selector => selector === '.app-update' ? banner : null;
    document.querySelectorAll = () => [reloadButton];

    runInNewContext(source, {
        window,
        document,
        AbortSignal: timeoutApi,
        AbortController,
        setTimeout,
        clearTimeout,
        fetch: async () => ({ ok: true, json: async () => ({ version }) }),
    });

    return {
        banner,
        window,
        document,
        reloadButton,
        publish: () => { version = publishedVersion; },
        reloadCount: () => reloads,
    };
}

test('a retained page shows the notice when it regains focus after a release', async () => {
    const page = loadPage();
    await setImmediate();
    assert.equal(page.banner.hidden, true);

    page.publish();
    page.window.dispatchEvent(new Event('focus'));
    await setImmediate();

    assert.equal(page.banner.hidden, false);
    assert.equal(page.reloadCount(), 0);
    page.reloadButton.dispatchEvent(new Event('click'));
    assert.equal(page.reloadCount(), 1);
});

test('a browser without AbortSignal.timeout can show the update notice', async () => {
    const page = loadPage({ timeoutApi: {} });
    await setImmediate();

    page.publish();
    page.document.dispatchEvent(new Event('visibilitychange'));
    await setImmediate();

    assert.equal(page.banner.hidden, false);
});
