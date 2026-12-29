'use strict';

/**
 * Issue #604 regression: render() used to clear filesEl.innerHTML and only
 * re-create nodes for uploaded photos, dropping any still-uploading or failed
 * placeholders (and their retry/remove buttons) whenever a later photo
 * succeeded. This test drives WXCPhotoPreview through the public create()
 * surface in a vm, with a tiny DOM stand-in.
 */
const fs = require('fs');
const vm = require('vm');

const sourcePath = process.env.PHOTO_PREVIEW_JS;
if (!sourcePath) {
    throw new Error('PHOTO_PREVIEW_JS is required');
}
const source = fs.readFileSync(sourcePath, 'utf8');

function ClassList() {
    this._set = new Set();
}
ClassList.prototype.add = function (name) { this._set.add(name); };
ClassList.prototype.remove = function (name) { this._set.delete(name); };
ClassList.prototype.contains = function (name) { return this._set.has(name); };
ClassList.prototype.toggle = function (name, force) {
    if (force === undefined) {
        if (this._set.has(name)) { this._set.delete(name); } else { this._set.add(name); }
    } else if (force) {
        this._set.add(name);
    } else {
        this._set.delete(name);
    }
};

var nextId = 1;
function El(tag) {
    this.tagName = tag.toUpperCase();
    this.children = [];
    this.parentNode = null;
    this.classList = new ClassList();
    this.attributes = {};
    this.listeners = {};
    this.textContent = '';
    this._innerHTML = '';
    this._classNameStr = '';
    this.id = 'el-' + (nextId++);
}
Object.defineProperty(El.prototype, 'className', {
    get: function () { return this._classNameStr; },
    set: function (v) {
        this._classNameStr = v;
        var set = this.classList._set;
        set.clear();
        String(v).split(/\s+/).forEach(function (c) { if (c) set.add(c); });
    }
});
Object.defineProperty(El.prototype, 'textContent', {
    get: function () { return this._textContent; },
    set: function (value) {
        this._textContent = value;
        this.children.forEach(function (child) { child.parentNode = null; });
        this.children = [];
    }
});
Object.defineProperty(El.prototype, 'innerHTML', {
    get: function () { return this._innerHTML; },
    set: function (v) {
        this._innerHTML = v;
        // mirror real DOM: assigning innerHTML drops all children
        this.children.forEach(function (c) { c.parentNode = null; });
        this.children = [];
    }
});
El.prototype.appendChild = function (child) {
    if (child.parentNode) {
        child.parentNode.removeChild(child);
    }
    this.children.push(child);
    child.parentNode = this;
    return child;
};
El.prototype.removeChild = function (child) {
    var i = this.children.indexOf(child);
    if (i >= 0) {
        this.children.splice(i, 1);
        child.parentNode = null;
    }
    return child;
};
El.prototype.remove = function () {
    if (this.parentNode) this.parentNode.removeChild(this);
};
El.prototype.setAttribute = function (k, v) { this.attributes[k] = String(v); };
El.prototype.getAttribute = function (k) { return this.attributes[k] === undefined ? null : this.attributes[k]; };
El.prototype.addEventListener = function (t, fn) {
    (this.listeners[t] = this.listeners[t] || []).push(fn);
};
El.prototype.removeEventListener = function () {};
El.prototype.dispatchEvent = function (t, ev) {
    (this.listeners[t] || []).slice().forEach(fn => fn.call(this, ev));
};
El.prototype.click = function () {
    this.dispatchEvent('click', { preventDefault: function () {}, target: this });
};
El.prototype.querySelector = function (sel) {
    var found = null;
    (function walk(node) {
        if (found) return;
        node.children.forEach(function (child) {
            if (found) return;
            if (sel === 'img' && child.tagName === 'IMG') { found = child; return; }
            if (sel === '.app-uploader-status' && child.classList && child.classList.contains('app-uploader-status')) { found = child; return; }
            walk(child);
        });
    })(this);
    return found;
};
El.prototype.querySelectorAll = function (sel) {
    var out = [];
    var sels = sel.split(',').map(function (s) { return s.trim(); });
    function matches(el, s) {
        if (s.charAt(0) !== '.') return false;
        var requiredClasses = s.split('.').slice(1);
        for (var i = 0; i < requiredClasses.length; i++) {
            if (!el.classList || !el.classList.contains(requiredClasses[i])) return false;
        }
        return true;
    }
    (function walk(node) {
        node.children.forEach(function (child) {
            for (var i = 0; i < sels.length; i++) {
                if (matches(child, sels[i])) { out.push(child); break; }
            }
            walk(child);
        });
    })(this);
    return out;
};
Object.defineProperty(El.prototype, 'isConnected', {
    get: function () {
        var n = this;
        while (n.parentNode) n = n.parentNode;
        return n.tagName === 'BODY' || n === documentRef.body;
    }
});

var documentRef = {
    createElement: function (tag) { return new El(tag); },
    querySelector: function () { return null; },
    getElementById: function () { return null; },
    body: new El('body')
};

var windowRef = { document: documentRef, HTMLElement: El };

var context = {
    window: windowRef,
    document: documentRef,
    HTMLElement: El,
    Image: function () { return { set src(v) {} }; },
    setImmediate: setImmediate
};
context.window.window = context.window;

vm.runInNewContext(source, context);

function assert(cond, msg) {
    if (!cond) throw new Error(msg);
}

function main() {
    var filesEl = new El('ul');
    documentRef.body.appendChild(filesEl);
    var hiddenFieldsEl = new El('div');
    var countEl = new El('span');

    var preview = context.window.WXCPhotoPreview.create({
        filesEl: filesEl,
        hiddenFieldsEl: hiddenFieldsEl,
        countEl: countEl,
        maxPhotos: 9,
        onChange: function () {}
    });

    // A fails first
    var itemA = preview.addUploadingItem('blob:a');
    var retryCalled = { a: false };
    preview.markUploadFailure(itemA, '网络错误', function () { retryCalled.a = true; });
    assert(itemA.classList.contains('app-is-upload-failed'), 'A must be marked failed');
    assert(filesEl.querySelectorAll('.weui-uploader__file.app-is-upload-failed').length === 1, 'one failed item in DOM');

    // B succeeds — this is the regression trigger: addPhoto → render()
    preview.addPhoto('https://img.weixunchong.com/b.jpg');

    var failed = filesEl.querySelectorAll('.weui-uploader__file.app-is-upload-failed');
    assert(failed.length === 1, 'failed A must still be in DOM after B succeeds, got ' + failed.length);
    assert(failed[0] === itemA, 'surviving failed node must be the original A');
    var buttons = [];
    itemA.children.forEach(function (c) { if (c.tagName === 'BUTTON') buttons.push(c); });
    assert(buttons.length === 2, 'A must keep retry + remove buttons, got ' + buttons.length);
    assert(preview.count() === 1, 'count must only include successful photos, got ' + preview.count());
    assert(filesEl.querySelectorAll('.weui-uploader__file').length === 2, 'DOM must hold A(failed) + B(success)');

    // A still-uploading (no failure yet) + another success
    var itemC = preview.addUploadingItem('blob:c');
    preview.addPhoto('https://img.weixunchong.com/d.jpg');
    assert(filesEl.querySelectorAll('.weui-uploader__file.app-is-uploading').length === 1, 'uploading C must survive later success');
    assert(filesEl.querySelectorAll('.weui-uploader__file.app-is-uploading')[0] === itemC, 'uploading node identity kept');
    assert(preview.count() === 2, 'count still only counts success');

    // remove button on failed A still works
    var removeBtn = null;
    itemA.children.forEach(function (c) {
        if (c.tagName === 'BUTTON' && c.getAttribute('aria-label') === '移除这张上传失败的照片') removeBtn = c;
    });
    assert(removeBtn, 'A must still expose its remove button');
    removeBtn.click();
    assert(filesEl.querySelectorAll('.weui-uploader__file.app-is-upload-failed').length === 0, 'removing A must drop it from DOM');

    process.stdout.write('photo-preview-lifecycle ok\n');
}

const test = require('node:test');
const check = require('node:assert/strict');
const homeSource = fs.readFileSync(require('node:path').join(__dirname, '../../assets/js/pages/home.js'), 'utf8');

function homePage(serverPrefill = false, realUploads = false, draftScope = 'owner') {
    const form = new El('form');
    const fields = form.elements = [];
    for (const name of ['species', 'pet_name', 'breed', 'gender', 'color', 'size', 'lost_date', 'lost_area',
        'lost_location', 'contact_name', 'contact_phone', 'description', 'agreement_confirmed', 'auto_public_authorized']) {
        const field = fields[name] = new El('input');
        field.name = name;
        field.value = '1';
        field.closest = () => form;
        fields.push(field);
    }
    fields.plan_type = { type: 'radio', value: 'standard', checked: true };
    fields.lost_date.value = '2025-01-01';
    fields.contact_phone.value = '13800138000';
    fields.auto_public_authorized.type = fields.agreement_confirmed.type = 'checkbox';
    const nodes = { buyForm: form, homeToast: new El('div'), autoPublicAuthorized: fields.auto_public_authorized, agreementConfirmed: fields.agreement_confirmed,
        photoInput: new El('input'), photoHiddenFields: new El('div'), uploaderFiles: new El('ul'), descriptionCount: new El('span') };
    nodes.photoInput.closest = () => form;
    form.querySelector = selector => ({ '[name="contact_phone"]': fields.contact_phone, '[name="description"]': fields.description, '[name="lost_date"]': fields.lost_date,
        'input[name="species"]:checked': fields.species, '[data-od-id="photos-section"]': form })[selector] || null;
    const document = Object.assign(new El('document'), { createElement: tag => new El(tag), getElementById: id => nodes[id] });
    const draft = { draft_scope: 'owner', plan_type: 'enhanced', pet_name: '豆包', pay_photos: ['one.jpg'], agreement_confirmed: '1', auto_public_authorized: '1' };
    const storage = new Map(serverPrefill ? [] : [['wxc_home_form', JSON.stringify(draft)]]);
    const window = new El('window');
    window.__APP_DATA__ = { draftScope, homePrefill: serverPrefill ? draft : null };
    window.WXCPageUI = { notify() {} };
    let errors, uploader;
    const cleared = [];
    window.WXCFormValidation = { create: () => ({
        markFieldError: (key, message) => message, clearFieldError(field) { cleared.push(field.name); }, clearSectionError() {}, moveToError() {}, clearAllErrors() { errors = []; },
        markSectionError: (section, selector, message) => message, showValidationSummary: list => { errors = list; }
    }) };
    const scope = { window, document, RadioNodeList: class extends Array {}, setTimeout() {}, clearTimeout() {},
        sessionStorage: { getItem: key => storage.get(key), setItem: (key, value) => storage.set(key, value), removeItem: key => storage.delete(key) },
        WXCPhotoUploader: { bind(input, opts) { uploader = opts; } } };
    vm.runInNewContext(source, scope);
    if (realUploads) {
        scope.URL = { createObjectURL: file => 'blob:' + file.name };
        window.lrz = () => new Promise(() => {});
        vm.runInNewContext(fs.readFileSync(require('node:path').join(__dirname, '../../assets/js/components/photo-uploader.js'), 'utf8'), scope);
        scope.WXCPhotoUploader = window.WXCPhotoUploader;
    }
    vm.runInNewContext(homeSource, scope);
    function submit() {
        let blocked = false;
        form.dispatchEvent('submit', { preventDefault() { blocked = true; } });
        return blocked ? errors.join(' ') : 'submitted';
    }
    return { fields, form, window, nodes, uploader, submit, validationErrors: () => errors, cleared, storage, saved: () => JSON.parse(storage.get('wxc_home_form')) };
}

for (const server of [false, true]) {
    test(`restore ${server ? 'server prefill' : 'old draft'} without either consent`, () => {
        const { fields, saved, submit } = homePage(server);
        check.equal(fields.pet_name.value, '豆包');
        check.equal(fields.plan_type.value, 'standard');
        check.equal(fields.plan_type.checked, true);
        check.deepEqual(saved().pay_photos, ['one.jpg']);
        check.equal(fields.agreement_confirmed.checked, false);
        check.equal(fields.auto_public_authorized.checked, false);
        check.match(submit(), /协议/);
        fields.agreement_confirmed.checked = true;
        check.equal(submit(), 'submitted');
    });
}

test('fresh consent stays on the form only and clears on pet change and history return', () => {
    const { fields, form, window, saved } = homePage();
    function consent() { fields.agreement_confirmed.checked = fields.auto_public_authorized.checked = true; }
    function cleared() {
        check.equal(fields.agreement_confirmed.checked, false);
        check.equal(fields.auto_public_authorized.checked, false);
    }
    consent();
    form.dispatchEvent('change', { target: fields.agreement_confirmed });
    check.equal('agreement_confirmed' in saved(), false);
    check.equal('auto_public_authorized' in saved(), false);
    check.equal(fields.auto_public_authorized.checked, true);
    fields.pet_name.value = '团团';
    form.dispatchEvent('input', { target: fields.pet_name });
    cleared();
    consent();
    form.dispatchEvent('change', { target: fields.species });
    cleared();
    consent();
    window.dispatchEvent('pageshow', { persisted: true });
    cleared();
});

test('block partial uploads through failure and retry, release only after success or removal', () => {
    const { uploader, fields, submit, saved } = homePage();
    fields.agreement_confirmed.checked = true;
    const slow = uploader.onUploading('blob:slow');
    const failed = uploader.onUploading('blob:failed');
    check.match(submit(), /上传中/);
    let retries = 0;
    uploader.onError('网络错误', failed, () => { retries++; });
    uploader.onUploaded('two.jpg', slow);
    check.match(submit(), /重试.*移除/);
    failed.querySelectorAll('.app-file-retry')[0].click();
    check.equal(retries, 1);
    check.match(submit(), /上传中/);
    uploader.onError('网络错误', failed, () => {});
    failed.querySelectorAll('.app-file-clear')[0].click();
    check.deepEqual(saved().pay_photos, ['one.jpg', 'two.jpg']);
    check.equal(submit(), 'submitted');
});

test('a removed upload releases its slot immediately at the nine-photo limit', () => {
    const { nodes } = homePage(false, true);
    const pick = names => {
        nodes.photoInput.files = names.map(name => ({ name, type: 'image/jpeg', size: 100 }));
        nodes.photoInput.dispatchEvent('change', { target: nodes.photoInput });
    };
    const uploading = () => nodes.uploaderFiles.querySelectorAll('.weui-uploader__file.app-is-uploading');
    pick(Array.from({ length: 8 }, (_, i) => i + '.jpg'));
    check.equal(uploading().length, 8);
    uploading()[7].querySelector('.app-uploader-status').click();
    pick(['replacement.jpg']);
    check.equal(uploading().length, 8);
    check.equal(uploading()[7].querySelector('img').src, 'blob:replacement.jpg');
    pick(['too-many.jpg']);
    check.equal(uploading().length, 8);
});

test('discard a slow photo even when its success arrives after removal', () => {
    const { uploader, fields, submit, saved, nodes } = homePage();
    fields.agreement_confirmed.checked = true;
    const slow = uploader.onUploading('blob:removed');
    const other = uploader.onUploading('blob:other');
    slow.querySelector('.app-uploader-status').click();
    uploader.onUploaded('removed.jpg', slow);
    check.match(submit(), /上传中/);
    uploader.onUploaded('other.jpg', other);
    check.deepEqual(saved().pay_photos, ['one.jpg', 'other.jpg']);
    check.doesNotMatch(nodes.photoHiddenFields.children.map(el => el.value).join(','), /removed.jpg/);
    check.equal(submit(), 'submitted');
});

try { main(); } catch (err) {
    process.stderr.write(String(err && err.stack ? err.stack : err) + '\n');
    process.exit(1);
}
