// Run: node wp-content/plugins/pgevents-core/tests/test-native-logo.js
// DOM simulation only, no browser or network.
const fs = require('fs');
const vm = require('vm');
const assert = require('assert');
const path = require('path');
const source = fs.readFileSync(path.join(__dirname, '../../../themes/pgevents-pro/assets/js/hilwah-home-native.js'), 'utf8');
let checks = 0;
for (const state of ['loading', 'loaded', 'failed-before-init', 'missing-fallback']) {
    const fallback = { hidden: true };
    const image = {
        complete: state !== 'loading', naturalWidth: state === 'loaded' ? 120 : 0,
        hidden: false, parentElement: { querySelector: () => state === 'missing-fallback' ? null : fallback },
        addEventListener(type, callback, options) { assert.equal(type, 'error'); assert(options.once); this.error = callback; }
    };
    const document = { readyState: 'complete', querySelectorAll: selector => selector === '[data-pge-native-logo]' ? [image] : [] };
    vm.runInNewContext(source, { document });
    assert.equal(image.hidden, state === 'failed-before-init'); checks++;
    assert.equal(fallback.hidden, state !== 'failed-before-init'); checks++;
    if (image.error) {
        image.error(); assert(image.hidden && !fallback.hidden); checks++;
    }
}
console.log(`PASS ${checks} logo failure checks (DOM simulation)`);
