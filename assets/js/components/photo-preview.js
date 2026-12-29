/**
 * 首页照片预览组件。
 *
 * 职责：持有已上传照片状态；渲染缩略图/上传中占位；同步隐藏域 pay_photos[] 与计数；
 *       按 WeUI demo/form12 多图上传示例，点缩略图确认删除，支持查看大图。
 * 压缩/上传管线在共享组件 photo-uploader.js（WXCPhotoUploader），本组件只管预览与状态。
 * 用法：var preview = window.WXCPhotoPreview.create({ filesEl, hiddenFieldsEl, countEl, maxPhotos, onChange });
 */
(function () {
    'use strict';

    function create(opts) {
        var filesEl = opts.filesEl;
        var hiddenFieldsEl = opts.hiddenFieldsEl;
        var countEl = opts.countEl;
        var maxPhotos = opts.maxPhotos;
        var onChange = typeof opts.onChange === 'function' ? opts.onChange : function () {};
        var photos = [];
        function syncFields() {
            if (countEl) countEl.textContent = String(photos.length);
            hiddenFieldsEl.textContent = '';
            photos.forEach(function (url) {
                var field = document.createElement('input');
                field.type = 'hidden';
                field.name = 'pay_photos[]';
                field.value = url;
                hiddenFieldsEl.appendChild(field);
            });
            var inputBox = document.querySelector('.weui-uploader__input-box');
            if (inputBox) {
                inputBox.classList.toggle('app-is-hidden', photos.length >= maxPhotos);
            }
            onChange();
        }

        function render() {
            var pending = filesEl.querySelectorAll('.weui-uploader__file.app-is-uploading, .weui-uploader__file.app-is-upload-failed');
            filesEl.innerHTML = '';
            pending.forEach(function (node) {
                filesEl.appendChild(node);
            });
            photos.forEach(function (url, index) {
                var li = document.createElement('li');
                li.className = 'weui-uploader__file';
                li.setAttribute('data-index', String(index));
                li.setAttribute('data-url', url);
                li.setAttribute('role', 'button');
                li.setAttribute('tabindex', '0');
                li.setAttribute('aria-haspopup', 'dialog');
                li.setAttribute('aria-label', '查看或删除第 ' + (index + 1) + ' 张照片');
                var img = document.createElement('img');
                img.src = url;
                img.alt = '已上传的宠物照片';
                li.appendChild(img);
                filesEl.appendChild(li);
            });
            syncFields();
        }

        // form12 的点击删除用 WeUI 对话框确认。异步上传可能重绘列表，按照片定位。
        function confirmRemoval(url, sourceEl) {
            var dialog = document.getElementById('photoRemoveDialog');
            var image = dialog.querySelector('img');
            var originalIndex = Number(sourceEl.getAttribute('data-index'));
            image.src = url;

            function finish(action) {
                dialog.removeEventListener('click', choose);
                dialog.removeEventListener('cancel', cancel);
                dialog.close();
                image.removeAttribute('src');
                var index = photos[originalIndex] === url ? originalIndex : photos.indexOf(url);
                if (action === 'delete' && index > -1) {
                    photos.splice(index, 1);
                    render();
                }
                var items = filesEl.querySelectorAll('[data-index]');
                var target = items[Math.min(index, items.length - 1)] || document.getElementById('photoInput');
                if (action === 'preview' && index > -1) showGallery(url, target);
                else target.focus();
            }

            function choose(event) {
                var button = event.target.closest('[data-photo-action]');
                if (button) finish(button.getAttribute('data-photo-action'));
            }

            function cancel(event) {
                event.preventDefault();
                finish('cancel');
            }

            dialog.addEventListener('click', choose);
            dialog.addEventListener('cancel', cancel);
            dialog.showModal();
            dialog.querySelector('[data-photo-action="cancel"]').focus();
        }

        function showGallery(url, sourceEl) {
            var galleryEl = document.getElementById('photoGallery');
            var galleryImg = galleryEl.querySelector('.app-gallery-image');
            var deleteBtn = galleryEl.querySelector('.app-gallery-delete');

            function hideGallery(focusTarget) {
                galleryEl.close();
                delete galleryEl.dataset.previewUrl;
                galleryImg.removeAttribute('src');
                galleryImg.removeEventListener('click', hideGallery);
                deleteBtn.removeEventListener('click', deletePhoto);
                galleryEl.removeEventListener('cancel', cancelGallery);
                var target = focusTarget instanceof HTMLElement ? focusTarget : sourceEl;
                if (target && target.isConnected) target.focus();
            }

            function cancelGallery(event) {
                event.preventDefault();
                hideGallery();
            }

            function deletePhoto() {
                hideGallery();
                confirmRemoval(url, sourceEl);
            }

            galleryImg.src = url;
            galleryEl.dataset.previewUrl = url;
            galleryEl.showModal();
            galleryEl.focus();
            galleryImg.addEventListener('click', hideGallery);
            deleteBtn.addEventListener('click', deletePhoto);
            galleryEl.addEventListener('cancel', cancelGallery);

            // 草稿恢复的旧 URL 可能已失效：大图加载失败时关闭预览并明确反馈，不静默黑屏。
            // 竞态守卫：探针回落可能晚于「关闭 A → 打开 B」，仅当预览层仍展示本 URL 时才收口。
            var probe = new Image();
            probe.onerror = function () {
                if (!galleryEl.open || galleryEl.dataset.previewUrl !== url) return;
                hideGallery();
                if (opts.onError) {
                    opts.onError('照片加载失败，请重试');
                }
            };
            probe.src = url;
        }

        function showUploading(item) {
            item.classList.add('app-is-uploading');
            item.classList.add('weui-uploader__file_status');
            item.setAttribute('aria-busy', 'true');
            item.setAttribute('aria-label', '照片上传中');
            item.querySelector('img').alt = '正在上传的宠物照片';
            var status = document.createElement('button');
            status.type = 'button';
            status.className = 'app-uploader-status';
            status.setAttribute('aria-label', '移除这张正在上传的照片');
            var spinner = document.createElement('i');
            spinner.className = 'weui-loading weui-loading_transparent';
            spinner.setAttribute('aria-hidden', 'true');
            status.appendChild(spinner);
            var label = document.createElement('span');
            label.textContent = '上传中 · 移除';
            status.appendChild(label);
            status.addEventListener('click', function () {
                if (item.cancelUpload) item.cancelUpload();
                item.remove();
                onChange();
            });
            item.appendChild(status);
            onChange();
        }

        function addUploadingItem(previewUrl, cancelUpload) {
            var li = document.createElement('li');
            li.cancelUpload = cancelUpload;
            li.className = 'weui-uploader__file app-is-uploading';
            var img = document.createElement('img');
            img.onload = img.onerror = function (event) {
                URL.revokeObjectURL(previewUrl);
                // 预览解码失败时由状态文字说明原因，避免破图和替代文字盖住操作按钮。
                if (event.type === 'error') img.hidden = true;
            };
            img.src = previewUrl;
            li.appendChild(img);
            filesEl.appendChild(li);
            showUploading(li);
            return li;
        }

        function markUploadFailure(item, message, onRetry) {
            if (!item) return;
            item.classList.remove('app-is-uploading');
            item.classList.add('app-is-upload-failed');
            item.setAttribute('aria-busy', 'false');
            item.setAttribute('aria-label', '照片上传失败：' + message);
            var image = item.querySelector('img');
            if (image) image.alt = '上传失败的宠物照片';
            var uploading = item.querySelector('.app-uploader-status');
            if (uploading) uploading.remove();
            var status = document.createElement('span');
            status.className = 'app-uploader-status';
            status.textContent = '上传失败';
            item.appendChild(status);
            var retry = document.createElement('button');
            retry.type = 'button';
            retry.className = 'app-file-retry';
            retry.textContent = '重试';
            retry.setAttribute('aria-label', '重新上传这张照片');
            retry.addEventListener('click', function () {
                item.classList.remove('app-is-upload-failed');
                status.remove();
                retry.remove();
                remove.remove();
                showUploading(item);
                onRetry();
            });
            var remove = document.createElement('button');
            remove.type = 'button';
            remove.className = 'app-file-clear';
            remove.setAttribute('aria-label', '移除这张上传失败的照片');
            remove.textContent = '移除';
            remove.addEventListener('click', function () {
                item.remove();
                onChange();
            });
            item.appendChild(retry);
            item.appendChild(remove);
            onChange();
        }

        function openFromItem(item) {
            if (!item || item.classList.contains('app-is-upload-failed') || item.classList.contains('app-is-uploading')) {
                return false;
            }
            var url = item.getAttribute('data-url');
            var index = parseInt(item.getAttribute('data-index') || '-1', 10);
            if (url && index > -1) {
                confirmRemoval(url, item);
                return true;
            }
            return false;
        }

        filesEl.addEventListener('click', function (event) {
            var item = event.target.closest('.weui-uploader__file');
            if (!item) return;
            openFromItem(item);
        });

        filesEl.addEventListener('keydown', function (event) {
            if (event.key !== 'Enter' && event.key !== ' ') return;
            var item = event.target.closest('.weui-uploader__file');
            if (!item) return;
            if (openFromItem(item)) event.preventDefault();
        });

        return {
            count: function () { return photos.length; },
            failedCount: function () { return filesEl.querySelectorAll('.weui-uploader__file.app-is-upload-failed').length; },
            hasUploading: function () { return filesEl.querySelectorAll('.weui-uploader__file.app-is-uploading').length > 0; },
            list: function () { return photos.slice(0); },
            setPhotos: function (list) {
                photos = Array.isArray(list) ? list.slice(0, maxPhotos) : [];
                render();
            },
            addPhoto: function (url) {
                photos.push(url);
                render();
            },
            addUploadingItem: addUploadingItem,
            markUploadFailure: markUploadFailure,
            render: render,
            syncFields: syncFields
        };
    }

    window.WXCPhotoPreview = { create: create };
})();
