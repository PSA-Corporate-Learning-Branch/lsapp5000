const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const { test } = require('node:test');

const source = fs.readFileSync(path.join(__dirname, '../../analytics/a.js'), 'utf8');

function runBeacon(referrer) {
    const requests = [];
    const document = {
        referrer,
        currentScript: {
            src: 'https://collector.example/lsapp/analytics/a.js',
            getAttribute(name) {
                return { 'data-site': 'COURSE-123' }[name] || null;
            },
        },
    };
    // The beacon must not inspect the learner's course URL or page title.
    for (const property of ['location', 'URL', 'title']) {
        Object.defineProperty(document, property, {
            get() { throw new Error(`Read forbidden document.${property}`); },
        });
    }
    function Image() {
        requests.push(this);
    }
    vm.runInNewContext(source, { document, Image, URL, Date, encodeURIComponent });
    return requests;
}

test('only the referring hostname leaves the browser through the public collector', () => {
    const secret = 'DO-NOT-SEND-learner-8472';
    const requests = runBeacon(
        `https://user:${secret}@LearningHub.Example:8443/people/${secret}?email=${secret}#${secret}`
    );
    assert.equal(requests.length, 1);
    assert.equal(new URL(requests[0].src).origin, 'https://collector.example');
    for (const request of requests) {
        const url = new URL(request.src);
        assert.equal(request.referrerPolicy, 'no-referrer');
        assert.deepEqual([...url.searchParams.keys()].sort(), ['_', 'rh', 's']);
        assert.equal(url.searchParams.get('rh'), 'learninghub.example');
        assert.equal(url.searchParams.get('s'), 'COURSE-123');
        assert(!request.src.includes(secret));
        assert(!request.src.includes('8443'));
        assert(!request.src.includes('people'));
    }
});

test('empty, invalid and unsupported referrers still count the course view', () => {
    for (const referrer of ['', 'not a URL', '/relative', 'javascript:alert(1)', 'file:///secret',
        'https://bad_label.example/path', `https://${'a'.repeat(64)}.example/`,
        'https://[2001:db8::1]/private']) {
        const [request] = runBeacon(referrer);
        const url = new URL(request.src);
        assert.equal(url.searchParams.has('rh'), false, referrer);
        assert.equal(url.searchParams.get('s'), 'COURSE-123');
        assert.equal(request.referrerPolicy, 'no-referrer');
    }
});

test('hostnames are canonicalized without sending the origin, port or path', () => {
    for (const [referrer, hostname] of [
        ['https://LearningHub.Example./directory/', 'learninghub.example'],
        ['http://intranet:8080/home', 'intranet'],
        ['https://bücher.example/path', 'xn--bcher-kva.example'],
    ]) {
        const [request] = runBeacon(referrer);
        assert.equal(new URL(request.src).searchParams.get('rh'), hostname);
    }
});
