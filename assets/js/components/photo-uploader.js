;(function (window, document) {
    'use strict';

    /**
     * WXCPhotoUploader — 宠物照片上传共享组件（C1 架构深化 2026-07-03）
     *
     * 职责（implementation，interface 之下不可见）：
     *   压缩（指定 lrzWidth 时优先使用 form12 的 lrz，多图逐张独立处理）
     *   上传（fetch，formdata|urlencoded 两种编码，主端点失败按状态码降级 fallbackEndpoint）
     *   逐文件张数/体积校验
     * 预览渲染、隐藏域同步、持久化等宿主差异经回调承接，不进组件。
     *
     * 用法：
     *   WXCPhotoUploader.bind(inputEl, {
     *     endpoint: '/app/upload/h5',
     *     fallbackEndpoint: '/app/index.php?_route=upload/h5',   // 可空
     *     encode: 'formdata',                                    // 或 'urlencoded'
     *     extraFields: function () { return { upload_token: '…' }; },
     *     maxCount: 9,
     *     maxSizeBytes: 30 * 1024 * 1024,
     *     currentCount: function () { return n; },
     *     onTooMany: function (max) {},
     *     onTooLarge: function (maxMB) {},
     *     onUploading: function (previewUrl) { return handle; },
     *     onUploaded: function (src, handle) {},
     *     onError: function (message, handle) {}
     *   });
     */

    function isImageFile(file) {
        var type = String(file && file.type ? file.type : '').toLowerCase();
        if (type.indexOf('image/') === 0) return true;
        if (type && type !== 'application/octet-stream') return false;
        return /\.(jpe?g|png|gif|webp|bmp|heic|heif)$/i.test(String(file && file.name ? file.name : ''));
    }

    function isUsableImageDataUrl(value) {
        return typeof value === 'string'
            && /^data:image\/[a-zA-Z0-9+.-]+;base64,[A-Za-z0-9+/]/.test(value)
            && value.length > 64;
    }

    function compressFile(file, lrzWidth) {
        var readOriginal = function () {
            return new Promise(function (resolve, reject) {
                var reader = new FileReader();
                reader.onload = function () {
                    if (isUsableImageDataUrl(reader.result)) {
                        resolve(reader.result);
                        return;
                    }
                    reject(new Error('无法识别该图片，请换一张重试'));
                };
                reader.onerror = reject;
                reader.readAsDataURL(file);
            });
        };
        var viaLrz = function () {
            if (!window.lrz) {
                return readOriginal();
            }
            // lrz 在图片解码失败时从 onerror 直接抛错，上传 Promise 会一直等待。
            // 调用 lrz 前先验证浏览器能否加载该文件，让坏图进入可移除的失败状态。
            return new Promise(function (resolve, reject) {
                var probe = document.createElement('img');
                var url = URL.createObjectURL(file);
                probe.onload = function () {
                    URL.revokeObjectURL(url);
                    resolve();
                };
                probe.onerror = function () {
                    URL.revokeObjectURL(url);
                    reject(new Error('无法识别该图片，请换一张重试'));
                };
                probe.src = url;
            }).then(function () {
                return window.lrz(file, { width: lrzWidth || 1600, fieldName: "file", quality: 0.85 }).then(function (rst) {
                    return isUsableImageDataUrl(rst && rst.base64) ? rst.base64 : readOriginal();
                }).catch(readOriginal);
            });
        };
        if (lrzWidth && window.lrz) return viaLrz();
        if (typeof createImageBitmap === 'function') {
            return createImageBitmap(file).then(function (bitmap) {
                var maxW = lrzWidth || 1600;
                var w = bitmap.width;
                var h = bitmap.height;
                if (w > maxW) {
                    h = Math.round(h * maxW / w);
                    w = maxW;
                }
                var canvas = document.createElement('canvas');
                canvas.width = w;
                canvas.height = h;
                var ctx = canvas.getContext('2d');
                ctx.fillStyle = '#fff';
                ctx.fillRect(0, 0, w, h);
                ctx.drawImage(bitmap, 0, 0, w, h);
                bitmap.close();
                var dataUrl = canvas.toDataURL('image/jpeg', 0.85);
                // canvas 成功返回不等于可用图片：受限 webview 会给 data:, 且不 throw，原先会直传并标上传失败
                if (!isUsableImageDataUrl(dataUrl)) {
                    return viaLrz();
                }
                return dataUrl;
            }).catch(viaLrz);
        }
        return viaLrz();
    }

    function uploadErrorMessage(error) {
        var msg = error && error.message ? String(error.message) : '';
        if (/could not be decoded|InvalidStateError|encoding error|Invalid image format/i.test(msg)) {
            return '无法识别该图片，请换一张重试';
        }
        if (/[\u4e00-\u9fff]/.test(msg)) {
            return msg;
        }
        if (msg) {
            return '照片上传失败';
        }
        return '照片上传失败';
    }

    function csrfToken() {
        var meta = document.querySelector('meta[name="csrf-token"]');
        return meta ? (meta.getAttribute('content') || '') : '';
    }

    function postBase64(url, base64Data, opts) {
        var token = csrfToken();
        var fields = { imgbase64: base64Data, csrf_token: token };
        var extra = typeof opts.extraFields === 'function' ? (opts.extraFields() || {}) : {};
        for (var k in extra) {
            if (Object.prototype.hasOwnProperty.call(extra, k)) fields[k] = extra[k];
        }

        var init = {
            method: 'POST',
            headers: { 'X-CSRF-Token': token },
            credentials: 'same-origin'
        };
        if (opts.encode === 'urlencoded') {
            var pairs = [];
            for (var key in fields) {
                if (Object.prototype.hasOwnProperty.call(fields, key)) {
                    pairs.push(encodeURIComponent(key) + '=' + encodeURIComponent(fields[key]));
                }
            }
            init.headers['Content-Type'] = 'application/x-www-form-urlencoded';
            init.body = pairs.join('&');
        } else {
            var body = new FormData();
            for (var name in fields) {
                if (Object.prototype.hasOwnProperty.call(fields, name)) body.append(name, fields[name]);
            }
            init.body = body;
        }

        return fetch(url, init).then(function (response) {
            return response.json().catch(function () { return {}; }).then(function (json) {
                if (!response.ok || !json || !json.src) {
                    var error = new Error((json && (json.message || json.msg || json.error)) || '上传失败');
                    error.status = response.status;
                    throw error;
                }
                return json.src;
            });
        });
    }

    function upload(base64Data, opts) {
        return postBase64(opts.endpoint, base64Data, opts).catch(function (error) {
            // 端点缺席形态（本地 dev/rewrite 漂移）才降级；业务失败原样抛出
            if (!opts.fallbackEndpoint || [0, 404, 405].indexOf(Number(error.status || 0)) === -1) {
                throw error;
            }
            return postBase64(opts.fallbackEndpoint, base64Data, opts);
        });
    }

    function bind(input, opts) {
        if (!input) return null;
        opts = opts || {};
        var maxCount = opts.maxCount || 9;
        var maxSize = opts.maxSizeBytes || 30 * 1024 * 1024;
        var currentCount = typeof opts.currentCount === 'function' ? opts.currentCount : function () { return 0; };
        var noop = function () {};
        var onTooMany = opts.onTooMany || noop;
        var onTooLarge = opts.onTooLarge || noop;
        var onUploading = opts.onUploading || noop;
        var onUploaded = opts.onUploaded || noop;
        var onError = opts.onError || noop;
        var pendingCount = 0;

        function reservedCount() {
            return currentCount() + pendingCount;
        }

        function failFile(file, existingHandle, message) {
            var handle = existingHandle;
            if (!handle) {
                handle = onUploading(URL.createObjectURL(file));
            }
            function retry() {
                uploadFile(file, handle);
            }
            onError(message, handle, retry);
        }

        function uploadFile(file, existingHandle, slot) {
            if (!isImageFile(file)) {
                failFile(file, existingHandle, '请选择图片文件');
                return;
            }
            if (reservedCount() >= maxCount) {
                onTooMany(maxCount);
                return;
            }
            pendingCount += 1;
            slot = slot || {};
            slot.active = true;
            function releasePending() {
                if (!slot.active) return;
                slot.active = false;
                pendingCount -= 1;
            }
            var handle = existingHandle || onUploading(URL.createObjectURL(file), releasePending);
            compressFile(file, opts.lrzWidth)
                .then(function (base64) {
                    // ponytail: PHP 默认 post_max_size=8M，超限后 $_POST 被清空，服务端误报凭证无效
                    if (!slot.active) return;
                    if (base64.length > 7 * 1024 * 1024) {
                        throw new Error('图片太大，请换一张较小的照片或裁剪后再试');
                    }
                    return upload(base64, opts);
                })
                .then(function (src) {
                    if (!slot.active) return;
                    onUploaded(src, handle); releasePending();
                })
                .catch(function (error) {
                    if (!slot.active) return;
                    releasePending();
                    function retry() {
                        uploadFile(file, handle, slot);
                    }
                    onError(uploadErrorMessage(error), handle, retry);
                });
        }

        input.addEventListener('change', function (event) {
            var files = Array.prototype.slice.call(event.target.files || []);
            if (!files.length) return;

            var images = [];
            var rejected = [];
            files.forEach(function (file) {
                if (isImageFile(file)) images.push(file);
                else rejected.push(file);
            });
            rejected.forEach(function (file) { failFile(file, null, '请选择图片文件'); });
            var oversize = images.filter(function (f) { return f.size > maxSize; });
            if (oversize.length) {
                onTooLarge(Math.round(maxSize / (1024 * 1024)));
                input.value = '';
                return;
            }
            if (images.length && reservedCount() + images.length > maxCount) {
                onTooMany(maxCount);
                input.value = '';
                return;
            }
            images.forEach(function (file) { uploadFile(file); });
            input.value = '';
        });

        return { upload: function (base64) { return upload(base64, opts); } };
    }

    window.WXCPhotoUploader = { bind: bind };
})(window, document);
