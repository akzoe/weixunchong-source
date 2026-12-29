'use strict';

/**
 * Drive WXCPhotoUploader.bind through a Node vm (same seam as poster-public.js).
 * Expected values come from issue #391 / homepage upload: empty canvas must not POST;
 * compressed payload over 7MB must not POST; decode/Invalid image format maps to the
 * Chinese recognition message.
 */
const fs = require('fs');
const vm = require('vm');

const sourcePath = process.env.PHOTO_UPLOADER_JS;
if (!sourcePath) {
    throw new Error('PHOTO_UPLOADER_JS is required');
}
const source = fs.readFileSync(sourcePath, 'utf8');

const USABLE = 'data:image/jpeg;base64,' + 'A'.repeat(80);
const SHORT_MATCHING = 'data:image/jpeg;base64,AAAA';
const EMPTY_SHELL = 'data:,';
const HUGE = 'data:image/jpeg;base64,' + 'A'.repeat(7 * 1024 * 1024 + 8);

function flush() {
    return new Promise(function (resolve) {
        setImmediate(resolve);
    });
}

function settle() {
    return flush().then(flush).then(flush).then(flush).then(flush).then(flush);
}

function bodyOf(init) {
    return init && typeof init.body === 'string' ? init.body : '';
}

function imgbase64(init) {
    var match = /(?:^|&)imgbase64=([^&]*)/.exec(bodyOf(init));
    return match ? decodeURIComponent(match[1]) : '';
}

function runScenario(opts) {
    var fetches = [];
    var errors = [];
    var uploaded = [];
    var uploadingCalls = 0;
    var uploadedHandleTypes = [];
    var lrzCalls = 0;
    var changeHandler = null;

    var canvas = {
        width: 0,
        height: 0,
        getContext: function () {
            return { fillStyle: '', fillRect: function () {}, drawImage: function () {} };
        },
        toDataURL: function () {
            return opts.canvasDataUrl;
        }
    };

    var input = {
        value: 'picked',
        files: [],
        addEventListener: function (type, fn) {
            if (type === 'change') {
                changeHandler = fn;
            }
        }
    };

    var documentRef = {
        querySelector: function (sel) {
            if (sel === 'meta[name="csrf-token"]') {
                return {
                    getAttribute: function () {
                        return 'csrf-test';
                    }
                };
            }
            return null;
        },
        createElement: function (tag) {
            if (tag === 'img') {
                return {
                    set src(value) {
                        assert(value === 'blob:test', 'fallback must decode the selected file');
                        setImmediate(() => opts.imageReject ? this.onerror() : this.onload());
                    }
                };
            }
            return tag === 'canvas' ? canvas : {};
        }
    };

    function FileReaderStub() {
        this.onload = null;
        this.onerror = null;
        this.result = '';
        this.readAsDataURL = function () {
            var self = this;
            setImmediate(function () {
                self.result = opts.fileReaderResult !== undefined ? opts.fileReaderResult : USABLE;
                if (self.onload) {
                    self.onload();
                }
            });
        };
    }

    var context = {
        Array: Array,
        Promise: Promise,
        String: String,
        Number: Number,
        Math: Math,
        Error: Error,
        RegExp: RegExp,
        Object: Object,
        JSON: JSON,
        encodeURIComponent: encodeURIComponent,
        setImmediate: setImmediate,
        FileReader: FileReaderStub,
        URL: {
            createObjectURL: function () {
                return 'blob:test';
            },
            revokeObjectURL: function (value) {
                assert(value === 'blob:test', 'unexpected object URL');
            }
        },
        fetch: function (url, init) {
            fetches.push({ url: url, init: init });
            var status = opts.fetchStatus || 200;
            if (opts.primaryStatus && url === '/app/upload/h5') {
                status = opts.primaryStatus;
            }
            var payload = opts.fetchJson || { src: 'https://img.weixunchong.com/x.jpg' };
            if (status >= 400 && !opts.fetchJson) {
                payload = { error: '上传失败' };
            }
            return Promise.resolve({
                ok: status >= 200 && status < 300,
                status: status,
                json: function () {
                    return Promise.resolve(payload);
                }
            });
        }
    };

    var windowRef = { document: documentRef };
    if (opts.lrz !== false) {
        windowRef.lrz = function (file, config) {
            if (opts.lrzWidth) assert(config.width === 750 && config.fieldName === 'file', 'expected form12 compression settings');
            lrzCalls += 1;
            if (opts.lrzReject) {
                return Promise.reject(new Error('lrz fail'));
            }
            return Promise.resolve({ base64: opts.lrzBase64 || USABLE });
        };
    }

    function bitmapFn() {
        if (opts.bitmapReject) {
            return Promise.reject(new Error('could not be decoded'));
        }
        return Promise.resolve({
            width: 100,
            height: 80,
            close: function () {}
        });
    }
    if (opts.noBitmap !== true) {
        context.createImageBitmap = bitmapFn;
        windowRef.createImageBitmap = bitmapFn;
    }

    context.window = windowRef;
    context.document = documentRef;

    vm.runInNewContext(source, context);

    context.window.WXCPhotoUploader.bind(input, {
        endpoint: '/app/upload/h5',
        fallbackEndpoint: '/app/index.php?_route=upload/h5',
        encode: 'urlencoded',
        extraFields: function () {
            return { upload_token: 'tok' };
        },
        maxCount: 9,
        lrzWidth: opts.lrzWidth,
        maxSizeBytes: 30 * 1024 * 1024,
        currentCount: function () {
            return 0;
        },
        onUploading: function () {
            uploadingCalls += 1;
            return { id: 'ph-' + uploadingCalls };
        },
        onUploaded: function (src, handle) {
            uploaded.push(src);
            uploadedHandleTypes.push(typeof handle);
        },
        onError: function (message, handle, retry) {
            errors.push({
                message: message,
                hasRetry: typeof retry === 'function'
            });
        }
    });

    var defaultFile = { type: 'image/jpeg', name: 'pet.jpg', size: 1200 };
    input.files = opts.files || [opts.file || defaultFile];
    changeHandler({ target: input });

    return settle().then(function () {
        return {
            fetches: fetches,
            errors: errors,
            uploaded: uploaded,
            uploadingCalls: uploadingCalls,
            uploadedHandleTypes: uploadedHandleTypes,
            lrzCalls: lrzCalls
        };
    });
}

function assert(cond, msg) {
    if (!cond) {
        throw new Error(msg);
    }
}

function main() {
    return runScenario({ canvasDataUrl: USABLE }).then(function (happy) {
        assert(happy.fetches.length === 1, 'usable canvas must POST once, got ' + happy.fetches.length);
        assert(imgbase64(happy.fetches[0].init) === USABLE, 'usable canvas must POST the canvas data URL');
        assert(happy.uploaded.length === 1, 'usable canvas must call onUploaded');
        assert(happy.errors.length === 0, 'usable canvas must not call onError');
        assert(happy.lrzCalls === 0, 'usable canvas must not fall back to lrz');
    }).then(function () {
        return runScenario({ canvasDataUrl: EMPTY_SHELL, lrzBase64: USABLE });
    }).then(function (emptyCanvas) {
        assert(emptyCanvas.lrzCalls === 1, 'empty canvas data URL must fall back to lrz');
        assert(emptyCanvas.fetches.length === 1, 'empty canvas must still POST after lrz');
        assert(imgbase64(emptyCanvas.fetches[0].init) === USABLE, 'must not POST data:,');
        assert(imgbase64(emptyCanvas.fetches[0].init).indexOf('data:,') !== 0, 'POST body must not start with empty data URL');
        assert(emptyCanvas.errors.length === 0, 'rescued empty canvas must not error');
    }).then(function () {
        return runScenario({ canvasDataUrl: SHORT_MATCHING, lrzBase64: USABLE });
    }).then(function (shortUrl) {
        assert(shortUrl.lrzCalls === 1, 'short matching data URL must be treated as unusable');
        assert(shortUrl.fetches.length === 1, 'short URL must POST lrz result');
        assert(imgbase64(shortUrl.fetches[0].init) === USABLE, 'must not POST the short canvas URL');
    }).then(function () {
        return runScenario({ canvasDataUrl: HUGE });
    }).then(function (huge) {
        assert(huge.fetches.length === 0, 'compressed payload over 7MB must not POST');
        assert(huge.errors.length === 1, 'oversize compressed payload must error');
        assert(huge.errors[0].message === '图片太大，请换一张较小的照片或裁剪后再试', 'oversize must keep the Chinese size message, got ' + (huge.errors[0] && huge.errors[0].message));
        assert(huge.errors[0].hasRetry === true, 'oversize error must be retryable');
    }).then(function () {
        return runScenario({
            canvasDataUrl: USABLE,
            fetchStatus: 400,
            fetchJson: { error: 'Invalid image format' }
        });
    }).then(function (fmt) {
        assert(fmt.uploaded.length === 0, 'Invalid image format must not count as uploaded');
        assert(fmt.errors.length === 1, 'Invalid image format must error');
        assert(fmt.errors[0].message === '无法识别该图片，请换一张重试', 'server Invalid image format must map to recognition copy, got ' + (fmt.errors[0] && fmt.errors[0].message));
        assert(fmt.errors[0].hasRetry === true, 'recognition failure must be retryable');
    }).then(function () {
        return runScenario({ canvasDataUrl: USABLE, bitmapReject: true, lrzBase64: USABLE });
    }).then(function (bitmapFail) {
        assert(bitmapFail.lrzCalls === 1, 'createImageBitmap rejection must fall back to lrz');
        assert(bitmapFail.fetches.length === 1, 'bitmap rejection must still POST lrz result');
        assert(imgbase64(bitmapFail.fetches[0].init) === USABLE, 'bitmap rejection must POST lrz data URL');
    }).then(function () {
        return runScenario({ lrzWidth: 750, canvasDataUrl: USABLE, files: ['a.jpg', 'b.jpg'].map(name => ({ name, type: 'image/jpeg', size: 1200 })) });
    }).then(function (form12) {
        assert(form12.lrzCalls === 2 && form12.fetches.length === 2, 'form12 must compress and POST each selected image with lrz');
        assert(form12.uploaded.length === 2 && form12.errors.length === 0, 'form12 should accept both uploaded URLs');
    }).then(function () {
        return runScenario({ lrzWidth: 750, imageReject: true });
    }).then(function (broken) {
        assert(broken.lrzCalls === 0, 'a corrupt image must not enter lrz and leave the upload pending');
        assert(broken.fetches.length === 0 && broken.uploaded.length === 0, 'a corrupt image must never post');
        assert(broken.errors.length === 1 && broken.errors[0].hasRetry, 'a failed decode must be recoverable');
        assert(broken.errors[0].message === '无法识别该图片，请换一张重试', 'missing decode error message');
    }).then(function () {
        return runScenario({
            noBitmap: true,
            lrz: false,
            fileReaderResult: EMPTY_SHELL
        });
    }).then(function (readerEmpty) {
        assert(readerEmpty.fetches.length === 0, 'unusable FileReader result must not POST');
        assert(readerEmpty.errors.length === 1, 'unusable FileReader result must error');
        assert(readerEmpty.errors[0].message === '无法识别该图片，请换一张重试', 'unusable original must use recognition copy, got ' + (readerEmpty.errors[0] && readerEmpty.errors[0].message));
    }).then(function () {
        return runScenario({ canvasDataUrl: USABLE, primaryStatus: 405 });
    }).then(function (missing405) {
        assert(missing405.fetches.length === 2, '405 on the primary upload endpoint must try fallback, got ' + missing405.fetches.length);
        assert(missing405.fetches[1].url.indexOf('index.php?_route=upload/h5') !== -1, '405 fallback must use fallbackEndpoint');
        assert(missing405.uploaded.length === 1, '405 fallback success must call onUploaded');
        assert(missing405.errors.length === 0, '405 fallback success must not error');
    }).then(function () {
        return runScenario({
            canvasDataUrl: USABLE,
            files: [
                { type: 'image/jpeg', name: 'a.jpg', size: 1200 },
                { type: 'image/jpeg', name: 'b.jpg', size: 1200 }
            ]
        });
    }).then(function (batch) {
        assert(batch.fetches.length === 2, 'two-image batch must POST twice, got ' + batch.fetches.length);
        assert(batch.uploadingCalls === 2, 'each image must get its own uploading handle, got ' + batch.uploadingCalls);
        assert(batch.uploaded.length === 2, 'two-image batch must call onUploaded twice');
        assert(batch.uploadedHandleTypes.join(',') === 'object,object',
            'every uploaded handle must be the placeholder object, got ' + batch.uploadedHandleTypes.join(','));
        assert(batch.errors.length === 0, 'two-image batch must not error');
    }).then(function () {
        process.stdout.write('photo-uploader-behavior ok\n');
    });
}

main().catch(function (err) {
    process.stderr.write(String(err && err.stack ? err.stack : err) + '\n');
    process.exit(1);
});
