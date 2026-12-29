(function () {
    'use strict';

    var form = document.getElementById('buyForm');
    if (!form) {
        return;
    }

    var description = form.querySelector('[name="description"]');
    var descriptionCount = document.getElementById('descriptionCount');
    var photoInput = document.getElementById('photoInput');
    var photoCount = document.getElementById('photoCount');
    var photoHiddenFields = document.getElementById('photoHiddenFields');
    var uploaderFiles = document.getElementById('uploaderFiles');
    var lostDateInput = form.querySelector('[name="lost_date"]');
    var agreementInput = form.elements.agreement_confirmed;
    var consentInputs = [agreementInput, document.getElementById('autoPublicAuthorized')].filter(Boolean);
    var toast = document.getElementById('homeToast');
    var submitBtn = form.querySelector('button[type="submit"]');
    var storageKey = 'wxc_home_form';
    var draftStorageKeys = [storageKey, 'wxc_landing_form_data', 'wxc_publish_form_data'];
    var draftScope = String((window.__APP_DATA__ || {}).draftScope || '');
    var maxPhotos = 9;
    function showToast(message) {
        if (!message) return;
        toast.textContent = message;
        toast.classList.add('app-is-visible');
        clearTimeout(showToast.timer);
        showToast.timer = setTimeout(function () {
            toast.classList.remove('app-is-visible');
        }, 2200);
    }

    // 校验反馈（字段/分区错误、聚焦滚动）走共享组件（Q-05 拆分）
    var validation = window.WXCFormValidation.create(form, {
        fallbackTip: showToast
    });

    // 照片预览/gallery/隐藏域同步走共享组件（Q-05 拆分）；压缩上传走 WXCPhotoUploader（C1）
    var preview = window.WXCPhotoPreview.create({
        filesEl: uploaderFiles,
        hiddenFieldsEl: photoHiddenFields,
        countEl: photoCount,
        maxPhotos: maxPhotos,
        onError: showToast,
        onChange: function () {
            persistForm();
            if (photoInput.getAttribute('aria-invalid') === 'true') {
                var message = photoError();
                if (message) validation.markSectionError(photoInput.closest('.app-form-section'), '.app-uploader-panel', message, photoInput);
                else validation.clearSectionError(photoInput.closest('.app-form-section'));
            }
        }
    });

    function photoError() {
        if (preview.failedCount() > 0) return '照片上传失败，请重试或移除失败的照片';
        if (preview.hasUploading()) return '照片上传中，请等待上传完成或移除该照片';
        return preview.count() === 0 ? '请至少上传 1 张宠物照片' : '';
    }

    // 权益说明：优先使用 WeUI popup；若 Zepto 未挂载，使用原生 class 兜底。
    var planCmp = document.querySelector('.app-plan-cmp');
    var planSheet = document.getElementById('planSheet');
    if (planCmp && planSheet) {
        var sheetTitle = document.getElementById('planSheetTitle');
        var sheetBody = document.getElementById('planSheetBody');
        var activeRow = null;
        var planSheetOpener = null;
        var sheetOpen = false;
        var background = document.querySelectorAll('.app-home-top, .app-home-main, .app-home-footer, #homeToast');

        function setBackgroundInert(inert) {
            Array.prototype.forEach.call(background, function (node) {
                if (inert) node.setAttribute('inert', '');
                else node.removeAttribute('inert');
            });
        }

        function clearActiveRow() {
            if (activeRow) activeRow.setAttribute('aria-expanded', 'false');
            activeRow = null;
        }

        // #469：不走 Zepto popup 的 close/transitionend。开闭只改本页 hidden/inert/aria/--visible，
        // 可重入且幂等，避免连续开关留下 --visible 但按钮不可见的残层。
        function restoreSheetFocus() {
            if (sheetOpen) return;
            planSheet.classList.remove('weui-popup__container--visible');
            setBackgroundInert(false);
            planSheet.hidden = true;
            planSheet.inert = true;
            planSheet.removeAttribute('role');
            planSheet.removeAttribute('aria-modal');
            planSheet.setAttribute('aria-hidden', 'true');
            clearActiveRow();
            if (planSheetOpener && planSheetOpener.isConnected) planSheetOpener.focus();
            planSheetOpener = null;
        }

        function closeSheet() {
            if (!sheetOpen) {
                restoreSheetFocus();
                return;
            }
            sheetOpen = false;
            restoreSheetFocus();
        }

        function showSheet() {
            sheetOpen = true;
            planSheet.hidden = false;
            planSheet.inert = false;
            planSheet.setAttribute('role', 'dialog');
            planSheet.setAttribute('aria-modal', 'true');
            planSheet.setAttribute('aria-hidden', 'false');
            setBackgroundInert(true);
            planSheet.classList.add('weui-popup__container--visible');
            window.setTimeout(function () { planSheet.focus(); }, 0);
        }

        function openSheet(row) {
            var desc = row.getAttribute('data-desc');
            if (!desc) return;
            var name = (row.querySelector('.app-plan-cmp__bd') || {}).textContent || '';
            sheetTitle.textContent = name.trim();
            sheetBody.textContent = desc;
            if (activeRow && activeRow !== row) activeRow.setAttribute('aria-expanded', 'false');
            row.setAttribute('aria-expanded', 'true');
            activeRow = row;
            planSheetOpener = row;
            showSheet();
        }

        function focusableInSheet() {
            return planSheet.querySelectorAll('button:not([disabled]), [href], [tabindex]:not([tabindex="-1"])');
        }

        planCmp.addEventListener('click', function (e) {
            var row = e.target.closest('.app-plan-cmp__row--info');
            if (row) openSheet(row);
        });
        planSheet.addEventListener('click', function (e) {
            if (e.target === planSheet || e.target.classList.contains('weui-popup__overlay') || e.target.closest('.close-popup')) {
                e.preventDefault();
                closeSheet();
            }
        });
        document.addEventListener('keydown', function (event) {
            if (!activeRow) return;
            if (event.key === 'Escape') {
                event.preventDefault();
                closeSheet();
                return;
            }
            if (event.key === 'Tab') {
                var focusable = focusableInSheet();
                if (!focusable.length) return;
                var first = focusable[0];
                var last = focusable[focusable.length - 1];
                if (event.shiftKey && document.activeElement === first) {
                    event.preventDefault();
                    last.focus();
                } else if (!event.shiftKey && document.activeElement === last) {
                    event.preventDefault();
                    first.focus();
                }
            }
        });
    }

    var breedOptions = {
        CAT: ['中华田园猫','橘猫','狸花猫','三花猫','白猫','黑猫','奶牛猫','英短','美短','布偶','暹罗','蓝猫','金渐层','银渐层','加菲','波斯','缅因','无毛猫','折耳猫','曼基康','其他'],
        DOG: ['中华田园犬','金毛','拉布拉多','泰迪','比熊','柯基','柴犬','哈士奇','萨摩耶','边牧','博美','雪纳瑞','德牧','法斗','英斗','巴哥','吉娃娃','马尔济斯','约克夏','贵宾','松狮','阿拉斯加','杜宾','其他']
    };
    var colorOptions = {
        CAT: ['橘色','白色','黑色','灰色','狸花色','三花','玳瑁','奶牛色','蓝色','银色','金色','虎斑','黑白','橘白','其他'],
        DOG: ['白色','黑色','黄色','棕色','金色','灰色','黑白','黄白','棕白','花色','黑棕','奶油色','红棕','巧克力色','其他']
    };
    function syncBreedOptions() {
        var species = (form.querySelector('input[name="species"]:checked') || {}).value || 'DOG';
        var breeds = breedOptions[species] || breedOptions.DOG;
        var sel = document.getElementById('breedSelect');
        if (!sel) return;
        var cur = sel.value;
        while (sel.options.length > 0) { sel.remove(0); }
        var def = document.createElement('option');
        def.value = '';
        def.textContent = '请选择';
        sel.appendChild(def);
        breeds.forEach(function (b) {
            var opt = document.createElement('option');
            opt.value = b;
            opt.textContent = b;
            if (b === cur) opt.selected = true;
            sel.appendChild(opt);
        });
    }
    function syncColorOptions() {
        var species = (form.querySelector('input[name="species"]:checked') || {}).value || 'DOG';
        var colors = colorOptions[species] || colorOptions.DOG;
        var sel = document.getElementById('colorSelect');
        if (!sel) return;
        var cur = sel.value;
        while (sel.options.length > 0) { sel.remove(0); }
        var def = document.createElement('option');
        def.value = '';
        def.textContent = '请选择';
        sel.appendChild(def);
        colors.forEach(function (c) {
            var opt = document.createElement('option');
            opt.value = c;
            opt.textContent = c;
            if (c === cur) opt.selected = true;
            sel.appendChild(opt);
        });
    }
    var sizeRanges = {
        CAT: { '小型': '小型（不足 3 公斤）', '中型': '中型（3 至 6 公斤）', '大型': '大型（超过 6 公斤）' },
        DOG: { '小型': '小型（不足 10 公斤）', '中型': '中型（10 至 25 公斤）', '大型': '大型（超过 25 公斤）' }
    };
    function syncSizeOptions() {
        var species = (form.querySelector('input[name="species"]:checked') || {}).value || 'DOG';
        var ranges = sizeRanges[species] || sizeRanges.DOG;
        var sel = document.getElementById('sizeSelect');
        if (!sel) return;
        Array.prototype.forEach.call(sel.options, function (opt) {
            if (opt.value && ranges[opt.value]) opt.text = ranges[opt.value];
        });
    }

    function setToggleState(groupName) {
        var selector = '[data-toggle-group="' + groupName + '"] [data-toggle-item]';
        Array.prototype.forEach.call(document.querySelectorAll(selector), function (item) {
            var input = item.querySelector('input');
            var active = !!(input && input.checked);
            item.classList.toggle('app-is-active', active);
        });
    }

    function syncDescriptionCounter() {
        descriptionCount.textContent = String((description.value || '').length);
    }

    function syncSubmitPrice() {
        var selectedPlan = form.querySelector('input[name="plan_type"]:checked');
        var submitPrice = document.querySelector('.app-home-submit-price');
        if (!selectedPlan || !submitPrice) return;
        var planItem = selectedPlan.closest('.app-plan-item');
        var priceEl = planItem ? planItem.querySelector('.app-plan-item__price') : null;
        var priceText = priceEl ? priceEl.textContent.trim() : '';
        submitPrice.textContent = priceText || submitPrice.textContent;
    }

    function clearConsent() {
        consentInputs.forEach(function (input) { input.checked = false; });
    }

    function removeStoredDraft(key) {
        try { sessionStorage.removeItem(key); } catch (err) {}
    }

    function purgeMismatchedDrafts() {
        for (var i = 0; i < draftStorageKeys.length; i++) {
            var raw;
            try { raw = sessionStorage.getItem(draftStorageKeys[i]); } catch (err) { return; }
            if (!raw) continue;
            try {
                var stored = JSON.parse(raw);
                if (!draftScope || !stored || typeof stored !== 'object' || stored.draft_scope !== draftScope) {
                    removeStoredDraft(draftStorageKeys[i]);
                } else if (consentInputs.some(function (input) { return input.name in stored; })) {
                    consentInputs.forEach(function (input) { delete stored[input.name]; });
                    sessionStorage.setItem(draftStorageKeys[i], JSON.stringify(stored));
                }
            } catch (err) {
                removeStoredDraft(draftStorageKeys[i]);
            }
        }
    }

    function persistForm() {
        if (!draftScope) return;
        var data = { draft_scope: draftScope };
        Array.prototype.forEach.call(form.elements, function (el) {
            if (!el.name || el.name === 'csrf_token' || el.name === 'pay_photos[]') return;
            if (consentInputs.indexOf(el) !== -1) return;
            if ((el.type === 'radio' || el.type === 'checkbox') && !el.checked) return;
            if (el.name === 'lost_area' && el.getAttribute('data-stored-label')) {
                data[el.name] = el.getAttribute('data-stored-label');
                return;
            }
            data[el.name] = el.value;
        });
        data.pay_photos = preview.list();
        try {
            sessionStorage.setItem(storageKey, JSON.stringify(data));
        } catch (err) {}
    }

    function applyDraft(data) {
        if (!data || typeof data !== 'object') {
            return false;
        }
        if (data.species) {
            var speciesField = form.elements['species'];
            if (speciesField instanceof RadioNodeList) {
                Array.prototype.forEach.call(speciesField, function (input) {
                    input.checked = input.value === data.species;
                });
            }
        }
        syncBreedOptions();
        syncColorOptions();
        syncSizeOptions();

        Object.keys(data).forEach(function (key) {
            if (key === 'pay_photos' || key === 'species' || key === 'draft_scope' || key === 'photos') {
                return;
            }
            var field = form.elements[key];
            if (!field || consentInputs.indexOf(field) !== -1) return;
            if (field instanceof RadioNodeList) {
                Array.prototype.forEach.call(field, function (input) {
                    // 旧草稿可能引用已下架的套餐，只有匹配时才切换默认选项。
                    if (input.value === data[key]) input.checked = true;
                });
            } else if (field.type === 'radio') {
                if (field.value === data[key]) field.checked = true;
            } else if (field.type === 'checkbox') {
                field.checked = ['1', 'true', 'on', 'yes'].indexOf(String(data[key])) !== -1;
            } else {
                field.value = data[key];
            }
        });
        preview.setPhotos(Array.isArray(data.pay_photos) ? data.pay_photos : []);
        if (window.WXCPublishCityPicker && typeof window.WXCPublishCityPicker.syncField === 'function') {
            var lostAreaField = document.getElementById('lostAreaInput');
            if (lostAreaField) window.WXCPublishCityPicker.syncField(lostAreaField);
        }
        setToggleState('species');
        setToggleState('plan_type');
        syncSubmitPrice();
        syncDescriptionCounter();
        return true;
    }

    function hasCorePrefillData(data) {
        if (!data || typeof data !== 'object') {
            return false;
        }
        var photos = data.pay_photos || data.photos;
        return !!(data.pet_name || data.lost_location || (Array.isArray(photos) && photos.length > 0));
    }

    function mapServerPrefill(prefill) {
        if (!prefill || typeof prefill !== 'object') {
            return null;
        }
        var data = {};
        Object.keys(prefill).forEach(function (key) {
            if (key === 'captured_at') {
                return;
            }
            data[key] = prefill[key];
        });
        if (Array.isArray(prefill.photos)) {
            data.pay_photos = prefill.photos;
            delete data.photos;
        }
        return data;
    }

    function restoreForm() {
        var raw;
        try {
            raw = sessionStorage.getItem(storageKey);
        } catch (err) {
            raw = null;
        }
        if (raw) {
            try {
                var data = JSON.parse(raw);
                if (draftScope && data && data.draft_scope === draftScope) {
                    applyDraft(data);
                    return;
                }
                removeStoredDraft(storageKey);
            } catch (err) {
                removeStoredDraft(storageKey);
            }
        }

        var appData = window.__APP_DATA__ || {};
        var serverDraft = mapServerPrefill(appData.homePrefill);
        if (hasCorePrefillData(serverDraft)) {
            applyDraft(serverDraft);
            persistForm();
        }
    }

    function initLostAreaPicker() {
        var input = document.getElementById('lostAreaInput');
        var manualTip = document.getElementById('lostAreaManualTip');
        var field = input && input.closest('.app-home-picker-field');
        if (!input) return;

        function setManualFallback() {
            var picker = null;
            try { picker = typeof window.$ === 'function' ? window.$(input).data('picker') : null; } catch (err) {}
            if (picker && typeof picker.destroy === 'function') picker.destroy();
            input.readOnly = false;
            input.placeholder = '请输入省/市/区';
            input.removeAttribute('aria-haspopup');
            input.removeAttribute('data-code');
            input.removeAttribute('data-codes');
            if (manualTip) {
                manualTip.hidden = false;
                input.setAttribute('aria-describedby', manualTip.id);
            }
            if (field) field.classList.add('app-is-manual');
        }

        if (!window.WXCPublishCityPicker || typeof window.WXCPublishCityPicker.bind !== 'function') {
            setManualFallback();
            return;
        }

        var available = window.WXCPublishCityPicker.bind(input, {
            title: '选择丢失地区',
            dialogLabel: '选择丢失地区',
            onCommit: function () {
                input.dispatchEvent(new Event('change', { bubbles: true }));
            },
            onUnavailable: setManualFallback
        });
        if (!available) return;

        input.readOnly = true;
        input.placeholder = '点击选择省/市/区';
        if (manualTip) {
            manualTip.hidden = true;
            input.removeAttribute('aria-describedby');
        }
        if (field) field.classList.remove('app-is-manual');
    }

    function defaultLostDate() {
        if (lostDateInput.value) return;
        var now = new Date();
        var month = String(now.getMonth() + 1).padStart(2, '0');
        var day = String(now.getDate()).padStart(2, '0');
        lostDateInput.value = now.getFullYear() + '-' + month + '-' + day;
    }

    // 压缩/上传/校验走共享组件（C1 架构深化）；预览与 pay_photos[] 同步走 WXCPhotoPreview
    WXCPhotoUploader.bind(photoInput, {
        endpoint: '/app/upload/h5',
        fallbackEndpoint: '/app/index.php?_route=upload/h5',
        encode: 'formdata',
        extraFields: function () {
            var appData = window.__APP_DATA__ || {};
            return { upload_token: appData.h5UploadToken || '' };
        },
        maxCount: maxPhotos,
        lrzWidth: 750, // WeUI demo/form12 多图压缩上传
        maxSizeBytes: 30 * 1024 * 1024,
        currentCount: function () { return preview.count() + preview.failedCount(); },
        onTooMany: function () { showToast('最多只能添加 9 张照片'); },
        onTooLarge: function () { showToast('单张图片不能超过 30MB'); },
        onUploading: function (previewUrl, cancelUpload) {
            return preview.addUploadingItem(previewUrl, cancelUpload);
        },
        onUploaded: function (url, placeholder) {
            if (!placeholder || placeholder.parentNode !== uploaderFiles) return;
            uploaderFiles.removeChild(placeholder);
            preview.addPhoto(url);
        },
        onError: function (message, placeholder, retry) {
            if (!placeholder || placeholder.parentNode !== uploaderFiles) return;
            showToast(message || '照片上传失败');
            preview.markUploadFailure(placeholder, message || '照片上传失败', retry);
        }
    });

    function isCurrentFieldValid(field) {
        if (!field || !field.name) return false;
        var value = String(field.value || '').trim();
        if (!value) return false;
        if (field.name === 'contact_phone') return /^1[3-9]\d{9}$/.test(value);
        if (field.name === 'lost_date') {
            var today = new Date();
            today.setHours(0, 0, 0, 0);
            return new Date(value + 'T00:00:00') <= today;
        }
        return true;
    }

    form.addEventListener('input', function (event) {
        if (isCurrentFieldValid(event.target)) {
            validation.clearFieldError(event.target);
        }
        if (event.target === agreementInput) {
            validation.clearSectionError(agreementInput.closest('.app-form-section'));
        }
        if (event.target.name === 'pet_name') clearConsent();
        if (event.target.name === 'description') syncDescriptionCounter();
        persistForm();
    });

    form.addEventListener('change', function (event) {
        if (isCurrentFieldValid(event.target)) {
            validation.clearFieldError(event.target);
        }
        if (event.target.name === 'pet_name' || event.target.name === 'species') clearConsent();
        if (event.target.name === 'species') {
            validation.clearSectionError(event.target.closest('.app-form-section'));
            setToggleState('species');
            syncBreedOptions();
            syncColorOptions();
            syncSizeOptions();
        }
        if (event.target.name === 'plan_type') {
            setToggleState('plan_type');
            syncSubmitPrice();
        }
        if (event.target === agreementInput) {
            validation.clearSectionError(agreementInput.closest('.app-form-section'));
        }
        persistForm();
    });

    consentInputs.forEach(function (input) { input.setAttribute('autocomplete', 'off'); });
    clearConsent();
    defaultLostDate();
    purgeMismatchedDrafts();
    restoreForm();
    setToggleState('species');
    setToggleState('plan_type');
    syncSubmitPrice();
    syncDescriptionCounter();
    syncBreedOptions();
    syncColorOptions();
    syncSizeOptions();
    preview.syncFields();

    var submitting = false;

    function lockSubmit() {
        submitting = true;
        if (submitBtn) {
            submitBtn.disabled = true;
            submitBtn.setAttribute('aria-busy', 'true');
            submitBtn.classList.add('weui-btn_loading');
        }
    }

    function unlockSubmit() {
        submitting = false;
        if (submitBtn) {
            submitBtn.disabled = false;
            submitBtn.removeAttribute('aria-busy');
            submitBtn.classList.remove('weui-btn_loading');
        }
    }

    var phoneInput = form.querySelector('[name="contact_phone"]');
    if (phoneInput) {
        var phoneComposing = false;
        function normalizeContactPhone(raw) {
            var s = String(raw || '').trim().replace(/[\s-]/g, '');
            if (s.indexOf('+86') === 0) s = s.slice(3);
            else if (s.indexOf('0086') === 0) s = s.slice(4);
            else if (/^86[1][3-9]\d{9}$/.test(s)) s = s.slice(2);
            s = s.replace(/[^0-9]/g, '');
            return s.length > 11 ? s.slice(0, 11) : s;
        }
        phoneInput.addEventListener('compositionstart', function () { phoneComposing = true; });
        phoneInput.addEventListener('compositionend', function () {
            phoneComposing = false;
            this.value = normalizeContactPhone(this.value);
        });
        phoneInput.addEventListener('paste', function (event) {
            event.preventDefault();
            var clip = '';
            if (event.clipboardData && typeof event.clipboardData.getData === 'function') {
                clip = event.clipboardData.getData('text') || '';
            } else if (window.clipboardData && typeof window.clipboardData.getData === 'function') {
                clip = window.clipboardData.getData('text') || '';
            }
            this.value = normalizeContactPhone(clip);
        });
        phoneInput.addEventListener('input', function () {
            if (phoneComposing) return;
            this.value = normalizeContactPhone(this.value);
        });
        phoneInput.addEventListener('blur', function () {
            var val = this.value.trim();
            if (!val) return;
            if (!/^1[3-9]\d{9}$/.test(val)) {
                validation.markFieldError('contact_phone', '请输入正确的 11 位手机号');
                validation.showValidationTip('请输入正确的 11 位手机号');
            }
        });
    }

    form.addEventListener('submit', function (event) {
        if (submitting) {
            event.preventDefault();
            return;
        }
        validation.clearAllErrors();
        var errors = [];
        var speciesSelected = form.querySelector('input[name="species"]:checked');
        if (!speciesSelected) {
            errors.push(validation.markSectionError(
                form.querySelector('[data-od-id="species-section"]'),
                '.app-selector-list',
                '请先选择宠物类型',
                validation.getNamedField('species')
            ));
        }
        var required = {
            pet_name: '请填写宠物名',
            breed: '请选择品种',
            gender: '请选择性别',
            color: '请选择毛色',
            size: '请选择体型',
            lost_date: '请选择丢失时间',
            lost_area: '请填写丢失地区',
            lost_location: '请填写丢失位置',
            contact_name: '请填写您的称呼',
            contact_phone: '请输入正确的 11 位手机号',
            description: '请填写寻宠启事正文'
        };
        for (var key in required) {
            var field = form.elements[key];
            if (!field || !String(field.value || '').trim()) {
                errors.push(validation.markFieldError(key, required[key]));
            }
        }
        if (form.elements.contact_phone.value && !/^1[3-9]\d{9}$/.test(String(form.elements.contact_phone.value || ''))) {
            errors.push(validation.markFieldError('contact_phone', '请输入正确的 11 位手机号'));
        }
        var today = new Date();
        today.setHours(0, 0, 0, 0);
        var lostVal = form.elements.lost_date.value;
        if (lostVal && new Date(lostVal + 'T00:00:00') > today) {
            errors.push(validation.markFieldError('lost_date', '丢失时间不能晚于今天'));
        }
        var photoMessage = photoError();
        if (photoMessage) {
            errors.push(validation.markSectionError(
                form.querySelector('[data-od-id="photos-section"]'),
                '.app-uploader-panel',
                photoMessage,
                photoInput
            ));
        }
        if (!agreementInput.checked) {
            errors.push(validation.markSectionError(
                agreementInput.closest('.app-form-section'),
                '.app-agreement-field',
                '请阅读三份协议，同意后勾选“已阅读并同意”',
                agreementInput
            ));
        }
        errors = errors.filter(Boolean);
        if (errors.length) {
            event.preventDefault();
            form.classList.add('app-show-required');
            validation.showValidationSummary(errors);
            validation.moveToError(errors[0]);
            return;
        }
        persistForm();
        var lostAreaField = form.elements.lost_area;
        if (lostAreaField && lostAreaField.getAttribute('data-stored-label')) {
            lostAreaField.value = lostAreaField.getAttribute('data-stored-label');
        }
        lockSubmit();
        setTimeout(unlockSubmit, 60000);
    });
    form.noValidate = true;

    window.addEventListener('pageshow', function () {
        clearConsent();
        unlockSubmit();
    });

    // 切到外部 App 再切回时不会触发 pageshow，需用 visibilitychange 恢复提交按钮
    document.addEventListener('visibilitychange', function () {
        if (document.visibilityState === 'visible') unlockSubmit();
    });

    document.addEventListener('DOMContentLoaded', initLostAreaPicker);
})();
