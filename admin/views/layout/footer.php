        </main>
        <footer role="contentinfo" class="weui-footer admin-footer"><a href="/app/" class="admin-footer__front">返回前台</a></footer>
    </div>
</div><!-- /.admin-shell -->

<?php
// JS 版本参数与 header 的 common.css 同款 filemtime 口径：无版本参数时改动 JS 后浏览器长缓存命中旧版
$adminJsVersion = static function (string $rel): string {
    return View::fileVersion(__DIR__ . '/../../assets/' . ltrim($rel, '/'));
};
?>
<script src="/app/assets/js/common/csrf-interceptor.js"></script>
<script src="/app/admin/assets/js/components.js?v=<?= htmlspecialchars($adminJsVersion('js/components.js'), ENT_QUOTES) ?>"></script>
<script src="/app/admin/assets/js/secure-actions.js?v=<?= htmlspecialchars($adminJsVersion('js/secure-actions.js'), ENT_QUOTES) ?>"></script>
<script type="application/json" id="adminShortcutHelp"><?= AdminPageDefinition::shortcutHelpJson($dashboardCurrentPage) ?></script>
<script src="/app/admin/assets/js/interactions.js?v=<?= htmlspecialchars($adminJsVersion('js/interactions.js'), ENT_QUOTES) ?>"></script>
<?php foreach (($pageJs ?? []) as $src): ?>
<script src="/app/admin/assets/<?= htmlspecialchars($src, ENT_QUOTES) ?>?v=<?= htmlspecialchars($adminJsVersion($src), ENT_QUOTES) ?>"></script>
<?php endforeach; ?>
</body>
</html>
