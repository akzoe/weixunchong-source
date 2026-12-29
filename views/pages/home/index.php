<?php
// views/pages/home/index.php — base.php 提供文档层，partial 只输出 body 内容
// 首页独立使用 assets/home 下的 WeUI 资源和业务样式。

$plans = is_array($plans ?? null) ? $plans : [];
$hasPlans = !empty($plans);
$defaultPlanKey = $hasPlans && isset($plans['standard']) ? 'standard' : ($hasPlans ? (string) array_key_first($plans) : '');
$privacyUrl = '/app/public/legal/privacy.html';
$agreementUrl = '/app/public/legal/agreement.html';
$valueAddedServiceUrl = '/app/public/legal/value-added-service-agreement.html';
$submitPriceText = $hasPlans ? (string) ($plans[$defaultPlanKey]['price'] ?? '0') : '0';
?>
<div class="app-home-page">
    <header class="app-home-top" data-od-id="hero">
        <nav class="app-home-nav" aria-label="微寻宠首页">
            <div class="app-home-brand">
                <img class="app-home-logo" src="/app/assets/img/logo.png" alt="" width="40" height="40">
                <div>
                    <h1>微寻宠</h1>
                    <p>同城寻猫寻狗AI工具</p>
                </div>
            </div>
            <?php if (!empty($isLoggedIn)): ?>
                <a href="/app/user">我的</a>
            <?php endif; ?>
        </nav>

        <section class="app-home-hero-card" aria-labelledby="home-hero-title">
            <div class="app-home-hero-copy">
                <h2 id="home-hero-title">制作寻宠启事</h2>
                <p>填写走失信息，付款后生成寻宠网页、手机海报与 A4 传单，由你自行分享。</p>
            </div>
        </section>
    </header>

    <div class="app-home-main" id="content">
        <?php // 原始文件仅由上传器处理，购买表单只提交已上传的 pay_photos[]。 ?>
        <form id="photoUpload" method="dialog" hidden></form>
        <form id="buyForm" class="app-home-form" method="post" action="/app/buy" data-od-id="buy-form" aria-label="填写宠物信息，制作寻宠启事和海报">
            <?= CsrfProtection::getHiddenField() ?>
            <input type="hidden" name="auto_use" value="1">

            <section id="homeStepSpecies" class="app-home-form-section app-form-section app-species" data-od-id="species-section">
                <h2 class="app-form-section__title">选择类型 <span class="app-required" aria-label="必填">*</span></h2>
                <div class="weui-cells app-group app-selector-list" data-toggle-group="species" role="radiogroup" aria-label="选择类型">
                    <div class="weui-cell app-selector-card app-selector-item app-is-active" data-toggle-item>
                        <input type="radio" class="app-choice" id="homeSpeciesDog" name="species" value="DOG" checked>
                        <label class="app-selector-label" for="homeSpeciesDog"><span class="app-selector-mark" aria-hidden="true">🐶</span><p>寻找狗狗</p></label>
                    </div>
                    <div class="weui-cell app-selector-card app-selector-item" data-toggle-item>
                        <input type="radio" class="app-choice" id="homeSpeciesCat" name="species" value="CAT">
                        <label class="app-selector-label" for="homeSpeciesCat"><span class="app-selector-mark" aria-hidden="true">🐱</span><p>寻找猫咪</p></label>
                    </div>
                </div>
            </section>

            <section id="homeStepPet" class="app-home-form-section app-form-section" data-od-id="pet-section">
                <h2 class="app-form-section__title">宠物信息</h2>
                <div class="weui-cells weui-cells_form app-group">
                    <div class="weui-cell app-form-field">
                        <div class="weui-cell__hd"><label class="weui-label" for="homePetName">名字 <span class="app-required" aria-label="必填">*</span></label></div>
                        <div class="weui-cell__bd"><input class="weui-input app-form-input" id="homePetName" type="text" name="pet_name" maxlength="50" placeholder="例如：豆包、雪球"></div>
                        <div class="app-field-error"></div>
                    </div>
                    <div class="weui-cell weui-cell_select weui-cell_select-after app-form-field">
                        <div class="weui-cell__hd"><label class="weui-label" for="breedSelect">品种 <span class="app-required" aria-label="必填">*</span></label></div>
                        <div class="weui-cell__bd">
                            <select class="weui-select app-form-select" name="breed" id="breedSelect" required>
                                <option value="">请选择</option>
                            </select>
                        </div>
                        <div class="app-field-error"></div>
                    </div>
                    <div class="weui-cell weui-cell_select weui-cell_select-after app-form-field">
                        <div class="weui-cell__hd"><label class="weui-label" for="homeGenderSelect">性别 <span class="app-required" aria-label="必填">*</span></label></div>
                        <div class="weui-cell__bd">
                            <select class="weui-select app-form-select" id="homeGenderSelect" name="gender">
                                <option value="">请选择</option>
                                <option value="公">公</option>
                                <option value="母">母</option>
                                <option value="未知">未知</option>
                            </select>
                        </div>
                        <div class="app-field-error"></div>
                    </div>
                    <div class="weui-cell weui-cell_select weui-cell_select-after app-form-field">
                        <div class="weui-cell__hd"><label class="weui-label" for="colorSelect">毛色 <span class="app-required" aria-label="必填">*</span></label></div>
                        <div class="weui-cell__bd">
                            <select class="weui-select app-form-select" name="color" id="colorSelect">
                                <option value="">请选择</option>
                            </select>
                        </div>
                        <div class="app-field-error"></div>
                    </div>
                    <div class="weui-cell weui-cell_select weui-cell_select-after app-form-field">
                        <div class="weui-cell__hd"><label class="weui-label" for="sizeSelect">体型 <span class="app-required" aria-label="必填">*</span></label></div>
                        <div class="weui-cell__bd">
                            <select class="weui-select app-form-select" name="size" id="sizeSelect">
                                <option value="">请选择</option>
                                <option value="小型">小型</option>
                                <option value="中型">中型</option>
                                <option value="大型">大型</option>
                            </select>
                        </div>
                        <div class="app-field-error"></div>
                    </div>
                </div>
            </section>

            <section id="homeStepLost" class="app-home-form-section app-form-section" data-od-id="lost-section">
                <h2 class="app-form-section__title">走失信息</h2>
                <div class="weui-cells weui-cells_form app-group">
                    <div class="weui-cell app-form-field">
                        <div class="weui-cell__hd"><label class="weui-label" for="homeLostDate">丢失时间 <span class="app-required" aria-label="必填">*</span></label></div>
                        <div class="weui-cell__bd"><input class="weui-input app-form-input" id="homeLostDate" type="date" lang="zh-CN" name="lost_date" max="<?= date('Y-m-d') ?>"></div>
                        <div class="app-field-error"></div>
                    </div>
                    <div class="weui-cell app-form-field app-home-picker-field">
                        <div class="weui-cell__hd"><label class="weui-label" for="lostAreaInput">丢失地区 <span class="app-required" aria-label="必填">*</span></label></div>
                        <div class="weui-cell__bd"><input class="weui-input app-form-input" id="lostAreaInput" type="text" name="lost_area" maxlength="100" placeholder="请输入省/市/区"></div>
                        <p id="lostAreaManualTip" class="app-field-help" role="status" hidden>地区选择器暂不可用，请手工填写省/市/区，例如：广东省/深圳市/南山区。</p>
                        <div class="app-field-error"></div>
                    </div>
                    <div class="weui-cell app-form-field">
                        <div class="weui-cell__hd"><label class="weui-label" for="homeLostLocation">丢失位置 <span class="app-required" aria-label="必填">*</span></label></div>
                        <div class="weui-cell__bd"><input class="weui-input app-form-input" id="homeLostLocation" type="text" name="lost_location" maxlength="200" placeholder="如：朝阳公园北门"></div>
                        <div class="app-field-error"></div>
                    </div>
                </div>
            </section>

            <section class="app-home-form-section app-form-section" aria-labelledby="homeContactTitle">
                <h2 class="app-form-section__title" id="homeContactTitle">联系方式</h2>
                <div class="weui-cells weui-cells_form app-group">
                    <div class="weui-cell app-form-field">
                        <div class="weui-cell__hd"><label class="weui-label" for="homeContactName">您的称呼 <span class="app-required" aria-label="必填">*</span></label></div>
                        <div class="weui-cell__bd"><input class="weui-input app-form-input" id="homeContactName" type="text" name="contact_name" autocomplete="name" maxlength="20" placeholder="例如：张先生"></div>
                        <div class="app-field-error"></div>
                    </div>
                    <div class="weui-cell app-form-field">
                        <div class="weui-cell__hd"><label class="weui-label" for="homeContactPhone">联系电话 <span class="app-required" aria-label="必填">*</span></label></div>
                        <div class="weui-cell__bd"><input class="weui-input app-form-input" id="homeContactPhone" type="tel" name="contact_phone" autocomplete="tel-national" inputmode="numeric" maxlength="11" pattern="[0-9]*" placeholder="请输入手机号"></div>
                        <div class="app-field-error"></div>
                    </div>
                </div>
            </section>

            <section class="app-home-form-section app-form-section" data-od-id="photos-section">
                <h2 class="app-form-section__title"><label for="photoInput">上传照片（1 至 9 张）</label> <span class="app-required" aria-label="必填">*</span></h2>
                <div class="app-uploader-panel">
                    <div class="weui-uploader__hd">
                        <p class="weui-uploader__title" id="photoHint">清晰正面照更利于识别和转发</p>
                        <div class="weui-uploader__info" role="status"><span id="photoCount">0</span>/9</div>
                    </div>
                    <div class="weui-uploader__bd">
                        <ul class="weui-uploader__files" id="uploaderFiles"></ul>
                        <div class="weui-uploader__input-box">
                            <input class="weui-uploader__input" id="photoInput" type="file" accept="image/*" aria-label="上传宠物照片" aria-required="true" aria-describedby="photoHint" name="photo" form="photoUpload" multiple>
                        </div>
                    </div>
                    <div id="photoHiddenFields"></div>
                </div>
                <dialog class="app-photo-dialog" id="photoRemoveDialog" aria-labelledby="photoRemoveTitle">
                    <div class="weui-dialog__hd">
                        <strong class="weui-dialog__title" id="photoRemoveTitle">要删除这张照片吗？</strong>
                    </div>
                    <div class="weui-dialog__bd">
                        <button type="button" class="app-photo-preview app-link" data-photo-action="preview">
                            <img alt="待删除的宠物照片">
                            查看大图
                        </button>
                    </div>
                    <div class="weui-dialog__ft">
                        <button type="button" class="weui-dialog__btn weui-dialog__btn_default" data-photo-action="cancel">取消</button>
                        <button type="button" class="weui-dialog__btn weui-dialog__btn_primary" data-photo-action="delete">删除</button>
                    </div>
                </dialog>
                <dialog class="app-gallery" id="photoGallery" tabindex="-1" aria-label="照片预览">
                    <img class="app-gallery-image" alt="已上传的宠物照片预览">
                    <div class="weui-gallery__opr">
                        <button type="button" class="app-gallery-delete app-link" aria-label="删除这张照片">
                            <i class="weui-icon-delete weui-icon_gallery-delete" aria-hidden="true"></i>
                        </button>
                    </div>
                </dialog>
            </section>

            <section class="app-home-form-section app-form-section" data-od-id="description-section">
                <h2 class="app-form-section__title"><label for="homeDescription">寻宠启事正文</label> <span class="app-required" aria-label="必填">*</span></h2>
                <div class="weui-cells weui-cells_form app-group">
                    <div class="weui-cell app-form-field app-textarea-field">
                        <div class="weui-cell__bd">
                            <textarea class="weui-textarea app-form-textarea" id="homeDescription" name="description" maxlength="500" rows="5" data-counter-target="descriptionCount" aria-label="寻宠启事正文" aria-required="true" aria-describedby="descriptionCount" placeholder="描述它的特征、走失经过、常去地点和回应方式"></textarea>
                            <div class="app-textarea-meta">
                                <div class="app-field-error"></div>
                                <span class="weui-textarea-counter app-textarea-counter"><span id="descriptionCount">0</span>/500</span>
                            </div>
                        </div>
                    </div>
                </div>
            </section>

            <?php if ($hasPlans): ?>
            <section id="homeStepPlan" class="app-home-form-section app-form-section" data-od-id="plan-section">
                <h2 class="app-form-section__title">选择工具包</h2>
                <div class="weui-cells app-group app-plan-list" data-toggle-group="plan_type" role="radiogroup" aria-label="选择工具包">
                    <?php foreach ($plans as $planKey => $plan): ?>
                        <?php $isActive = $planKey === $defaultPlanKey; ?>
                        <div class="weui-cell app-plan-card app-plan-item<?= View::e($isActive ? ' app-is-active' : '') ?>" data-toggle-item>
                            <input type="radio" class="app-choice" id="homePlan<?= View::e($planKey) ?>" name="plan_type" value="<?= View::e($planKey) ?>"<?= $isActive ? ' checked' : '' ?>>
                            <label class="app-plan-label" for="homePlan<?= View::e($planKey) ?>">

                                <span class="app-plan-body">
                                    <span><span class="app-plan-item__name"><?= View::e($plan['name_short'] ?? $plan['name'] ?? $planKey) ?></span><?php if (!empty($plan['recommended'])): ?> <span class="app-plan-card__flag">推荐</span><?php endif; ?></span>
                                    <span class="app-plan-item__desc">服务期 <?= (int)($plan['days'] ?? 0) ?> 天</span>
                                    <b class="app-plan-card__price app-plan-item__price">¥<?= View::e((string)($plan['price'] ?? '0')) ?></b>
                                </span>
                            </label>
                        </div>
                    <?php endforeach; ?>
                </div>

                <?php
                $allFeatures = [];
                foreach ($plans as $p) {
                    foreach ($p['features'] ?? [] as $f) {
                        $allFeatures[$f['name']] = $f;
                    }
                }
                ?>
                <section class="app-plan-comparison" aria-label="权益对比">
                <div class="weui-cells app-group app-plan-cmp app-plan-preview">
                    <div class="weui-cell app-plan-cmp__row app-plan-cmp__row--head">
                        <div class="weui-cell__bd app-plan-cmp__bd app-plan-cmp__bd--strong">权益对比</div>
                        <?php foreach ($plans as $pk => $pv): ?>
                        <div class="weui-cell__ft app-plan-cmp__ft app-plan-cmp__ft--strong"><?= View::e($pv['name_short'] ?? $pk) ?></div>
                        <?php endforeach; ?>
                    </div>
                    <div class="weui-cell app-plan-cmp__row">
                        <div class="weui-cell__bd app-plan-cmp__bd">服务有效期</div>
                        <?php foreach ($plans as $pv): ?>
                        <div class="weui-cell__ft app-plan-cmp__ft"><?= (int)($pv['days'] ?? 0) ?>天</div>
                        <?php endforeach; ?>
                    </div>
                    <div class="weui-cell app-plan-cmp__row">
                        <div class="weui-cell__bd app-plan-cmp__bd">网页公开期</div>
                        <div class="weui-cell__ft">自公开起 <?= PetMaterialDelivery::PUBLIC_DAYS ?> 天</div>
                    </div>
                    <?php foreach ($allFeatures as $fname => $fdata): ?>
                    <?php $fdesc = (string)($fdata['desc'] ?? ''); ?>
                    <?php if ($fdesc !== ''): ?>
                    <button type="button" class="app-plan-cmp__row--info app-link"
                        aria-expanded="false" aria-controls="planSheet" data-desc="<?= View::e($fdesc) ?>" aria-label="<?= View::e($fname . '，点击查看说明') ?>">
                    <?php endif; ?>
                    <span class="weui-cell app-plan-cmp__row">
                        <span class="weui-cell__bd app-plan-cmp__bd"><?= View::e($fname) ?><?php if ($fdesc !== ''): ?><i class="weui-icon-info-circle app-plan-cmp__info" aria-hidden="true"></i><?php endif; ?></span>
                        <?php foreach ($plans as $pv): ?>
                        <?php
                            $hasFeature = false;
                            foreach ($pv['features'] ?? [] as $pf) {
                                if ($pf['name'] === $fname) { $hasFeature = true; break; }
                            }
                        ?>
                        <span class="weui-cell__ft app-plan-cmp__ft"><?= View::trustedHtml($hasFeature ? '<span class="app-plan-cmp__mark--has">✓</span>' : '<span class="app-plan-cmp__mark--miss">—</span>') ?></span>
                        <?php endforeach; ?>
                    </span>
                    <?php if ($fdesc !== ''): ?></button><?php endif; ?>
                    <?php endforeach; ?>
                </div>
                </section>
                <div class="app-form-section__tips app-disclosure-card">
                    <span>付款后生成寻宠网页、手机海报和 A4 海报。您可在订单详情下载素材、阅读寻宠指南或申请人工处理。请自行分享，不承诺最终曝光或找回结果。</span>
                </div>
            </section>
            <?php endif; ?>

            <section class="app-home-form-section app-form-section" data-od-id="agreement-section">
                <h2 class="app-form-section__title">公开设置与协议</h2>
                <div class="app-agreement-field">
                    <div class="weui-agree">
                        <label for="autoPublicAuthorized">
                            <input id="autoPublicAuthorized" type="checkbox" class="weui-agree__checkbox" name="auto_public_authorized" value="1" aria-describedby="autoPublicAuthorizedText autoPublicAuthorizedNote" tabindex="0">
                            <span class="weui-agree__text" id="autoPublicAuthorizedText">（可选）我同意在素材生成后，自动公开我的寻宠信息、称呼和手机号。</span>
                        </label>
                    </div>
                    <p class="weui-cells__tips" id="autoPublicAuthorizedNote">不勾选，寻宠信息就不会自动公开。可稍后手动公开。公开链接自公开起有效 <?= PetMaterialDelivery::PUBLIC_DAYS ?> 天，您可随时在订单详情关闭。</p>
                    <div class="weui-agree">
                        <label for="agreementConfirmed">
                            <input id="agreementConfirmed" type="checkbox" class="weui-agree__checkbox" name="agreement_confirmed" value="1" aria-labelledby="agreementConsentText agreementConfirmedText" tabindex="0">
                            <span id="agreementConsentText">已阅读并同意</span>
                        </label>
                        <span class="weui-agree__text" id="agreementConfirmedText">《<a href="<?= View::e($agreementUrl) ?>" target="_blank" rel="noopener">用户协议</a>》、《<a href="<?= View::e($privacyUrl) ?>" target="_blank" rel="noopener">隐私政策</a>》、《<a href="<?= View::e($valueAddedServiceUrl) ?>" target="_blank" rel="noopener">寻+服务协议</a>》，尤其是争议解决条款；我已知晓并同意将我的称呼、手机号等个人信息用于本服务</span>
                    </div>
                </div>
                <div class="app-submit-box">
                    <button class="weui-btn weui-btn_primary" type="submit">去确认订单 <span aria-live="polite" class="app-home-submit-price">¥<?= View::e($submitPriceText) ?></span></button>
                </div>
            </section>
        </form>

        <?php if (($adminDashboardUrl ?? '') !== ''): ?>
        <footer class="app-home-footer">
            <p class="weui-footer__links">
                <a class="weui-footer__link" href="<?= View::e($adminDashboardUrl) ?>">管理后台</a>
            </p>
        </footer>
        <?php endif; ?>
    </div>

    <div class="app-home-toast" id="homeToast" role="status" aria-live="polite"></div>

    <div id="planSheet" class="weui-popup__container popup-bottom" hidden inert aria-labelledby="planSheetTitle" aria-hidden="true" tabindex="-1">
        <div class="weui-popup__overlay"></div>
        <div class="weui-popup__modal">
            <div class="app-toolbar">
                <div class="app-toolbar-inner">
                    <button type="button" class="app-picker-button close-popup app-link" aria-label="关闭">关闭</button>
                    <div class="app-title" id="planSheetTitle">工具包说明</div>
                </div>
            </div>
            <div class="app-modal-content">
                <div class="weui-cells weui-cells_form app-group">
                    <div class="weui-cell">
                        <div class="weui-cell__bd" id="planSheetBody"></div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
