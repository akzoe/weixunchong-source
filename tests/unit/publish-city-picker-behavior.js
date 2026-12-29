'use strict';

const fs = require('fs');
const vm = require('vm');
const assert = require('assert');

const sourcePath = process.env.PUBLISH_CITY_PICKER_JS;
if (!sourcePath) {
    throw new Error('PUBLISH_CITY_PICKER_JS is required');
}

const sandbox = { window: {}, console: console };
vm.createContext(sandbox);
vm.runInContext(fs.readFileSync(sourcePath, 'utf8'), sandbox);

const formatLabel = sandbox.window.WXCPublishCityPicker.formatLabel;
assert.strictEqual(typeof formatLabel, 'function');

assert.strictEqual(formatLabel(['北京市', '北京市', '朝阳区']), '北京市 朝阳区');
assert.strictEqual(formatLabel(['天津市', '天津市', '和平区']), '天津市 和平区');
assert.strictEqual(formatLabel(['上海市', '上海市', '浦东新区']), '上海市 浦东新区');
assert.strictEqual(formatLabel(['重庆市', '重庆市', '渝中区']), '重庆市 渝中区');
assert.strictEqual(formatLabel(['广东省', '清远市', '清城区']), '广东省 清远市 清城区');
assert.strictEqual(formatLabel(['河北省', '石家庄市', '长安区']), '河北省 石家庄市 长安区');
assert.strictEqual(formatLabel(['北京市']), '北京市');
assert.strictEqual(formatLabel(['', '北京市', '朝阳区']), '北京市 朝阳区');
assert.strictEqual(formatLabel([]), '');
assert.strictEqual(formatLabel(null), '');

const storedLabel = sandbox.window.WXCPublishCityPicker.storedLabel;
assert.strictEqual(storedLabel(['北京市', '北京市', '朝阳区']), '北京市 北京市 朝阳区');
assert.strictEqual(storedLabel(['广东省', '清远市', '清城区']), '广东省 清远市 清城区');
assert.strictEqual(storedLabel(['', '北京市', '朝阳区']), '北京市 朝阳区');

const expandForPicker = sandbox.window.WXCPublishCityPicker.expandForPicker;
assert.strictEqual(expandForPicker('北京市 朝阳区'), '北京市 北京市 朝阳区');
assert.strictEqual(expandForPicker('北京市 北京市 朝阳区'), '北京市 北京市 朝阳区');
assert.strictEqual(expandForPicker('广东省 清远市 清城区'), '广东省 清远市 清城区');
assert.strictEqual(expandForPicker('上海市 浦东新区'), '上海市 上海市 浦东新区');
assert.strictEqual(expandForPicker(''), '');

// The page owns validated submission; the picker must not rewrite visible text on submit.
for (const parts of [
    ['北京市', '北京市', '东城区'], ['天津市', '天津市', '和平区'],
    ['上海市', '上海市', '黄浦区'], ['重庆市', '重庆市', '万州区'],
    ['河北省', '石家庄市', '长安区'],
]) {
    const attrs = new Map();
    const handlers = {};
    const picker = { params: {}, open() {} };
    const input = {
        value: parts.join(' '),
        form: { addEventListener(name, handler) { handlers[name] = handler; } },
        getAttribute(name) { return attrs.has(name) ? attrs.get(name) : null; },
        setAttribute(name, value) { attrs.set(name, value); },
        removeAttribute(name) { attrs.delete(name); },
        addEventListener() {},
    };
    const jquery = () => ({ cityPicker() {}, data() { return picker; } });
    jquery.fn = { cityPicker() {} };
    sandbox.$ = jquery;
    sandbox.document = { addEventListener() {} };
    assert.strictEqual(sandbox.window.WXCPublishCityPicker.bind(input), true);
    const display = parts[0] === parts[1] ? `${parts[0]} ${parts[2]}` : parts.join(' ');
    assert.strictEqual(input.value, display, 'bind must keep the deduplicated display label');
    assert.strictEqual(input.getAttribute('data-stored-label'), parts.join(' '), 'canonical region must remain available to the page submit handler');
    assert.strictEqual(handlers.submit, undefined, 'the picker must not rewrite the field on form submit');
}

process.stdout.write('publish-city-picker-behavior ok\n');
