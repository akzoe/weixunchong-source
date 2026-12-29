<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class DashboardAccessibilityContractTest extends TestCase
{
    private const DASHBOARD_DIR = APP_ROOT . '/admin';

    private function dashboardViewFiles(): array
    {
        $files = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(self::DASHBOARD_DIR . '/views', FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if ($file instanceof SplFileInfo && $file->isFile() && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }

        sort($files);
        return $files;
    }

    private function dashboardJsFiles(): array
    {
        $files = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(self::DASHBOARD_DIR . '/assets/js', FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if ($file instanceof SplFileInfo && $file->isFile() && $file->getExtension() === 'js') {
                $files[] = $file->getPathname();
            }
        }

        sort($files);
        return $files;
    }

    private function stripPhpBlocks(string $source): string
    {
        return (string) preg_replace_callback('/<\?(?:php|=)?[\s\S]*?\?>/', static function (array $match): string {
            return 'PHP' . str_repeat("\n", substr_count($match[0], "\n"));
        }, $source);
    }

    public function testDashboardButtonsDeclareExplicitType(): void
    {
        $violations = [];
        foreach ($this->dashboardViewFiles() as $file) {
            $source = $this->stripPhpBlocks((string) file_get_contents($file));
            if (preg_match_all('/<button\b[^>]*>/i', $source, $matches, PREG_OFFSET_CAPTURE)) {
                foreach ($matches[0] as [$tag, $offset]) {
                    if (!preg_match('/\btype\s*=/i', $tag)) {
                        $violations[] = $this->formatViolation($file, $source, $offset, $tag);
                    }
                }
            }
        }

        self::assertSame([], $violations);
    }

    public function testDashboardInputsAndTextareasHaveAccessibleNames(): void
    {
        $violations = [];
        foreach ($this->dashboardViewFiles() as $file) {
            $source = $this->stripPhpBlocks((string) file_get_contents($file));
            $labels = [];
            if (preg_match_all('/<label\b[^>]*\bfor=["\']([^"\']+)["\']/i', $source, $matches)) {
                $labels = array_fill_keys($matches[1], true);
            }

            if (preg_match_all('/<input\b[^>]*>/i', $source, $matches, PREG_OFFSET_CAPTURE)) {
                foreach ($matches[0] as [$tag, $offset]) {
                    $type = 'text';
                    if (preg_match('/\btype\s*=\s*["\']?([^"\'\s>]+)/i', $tag, $typeMatch)) {
                        $type = strtolower($typeMatch[1]);
                    }
                    if (in_array($type, ['hidden', 'radio', 'checkbox', 'file', 'submit', 'button'], true)) {
                        continue;
                    }
                    if (preg_match('/\baria-label\s*=|\baria-labelledby\s*=/i', $tag)) {
                        continue;
                    }
                    if (preg_match('/\bid\s*=\s*["\']([^"\']+)["\']/i', $tag, $idMatch) && isset($labels[$idMatch[1]])) {
                        continue;
                    }
                    $violations[] = $this->formatViolation($file, $source, $offset, $tag);
                }
            }

            if (preg_match_all('/<textarea\b[^>]*>/i', $source, $matches, PREG_OFFSET_CAPTURE)) {
                foreach ($matches[0] as [$tag, $offset]) {
                    if (preg_match('/\baria-label\s*=|\baria-labelledby\s*=/i', $tag)) {
                        continue;
                    }
                    if (preg_match('/\bid\s*=\s*["\']([^"\']+)["\']/i', $tag, $idMatch) && isset($labels[$idMatch[1]])) {
                        continue;
                    }
                    $violations[] = $this->formatViolation($file, $source, $offset, $tag);
                }
            }
        }

        self::assertSame([], $violations);
    }

    public function testDashboardAvoidsJavascriptActionAnchors(): void
    {
        $violations = [];
        foreach ($this->dashboardViewFiles() as $file) {
            $source = $this->stripPhpBlocks((string) file_get_contents($file));
            if (preg_match_all('/<a\b[^>]*href=["\']javascript:;["\'][^>]*>/i', $source, $matches, PREG_OFFSET_CAPTURE)) {
                foreach ($matches[0] as [$tag, $offset]) {
                    $violations[] = $this->formatViolation($file, $source, $offset, $tag);
                }
            }
        }

        self::assertSame([], $violations);
    }

    public function testDashboardLayoutKeepsBannerOutsideMain(): void
    {
        $header = (string) file_get_contents(self::DASHBOARD_DIR . '/views/layout/header.php');
        $footer = (string) file_get_contents(self::DASHBOARD_DIR . '/views/layout/footer.php');

        self::assertStringContainsString('<header class="admin-header" role="banner">', $header);
        self::assertStringContainsString('<main id="adminMainContent" role="main" aria-labelledby="adminPageTitle"', $header);
        self::assertLessThan(strpos($header, '<main id="adminMainContent"'), strpos($header, '<header class="admin-header"'), 'banner 必须位于 main 外部');
        self::assertStringContainsString('<footer role="contentinfo" class="weui-footer admin-footer">', $footer);
    }

    public function testDashboardTabbarExposesCurrentPageState(): void
    {
        $source = (string) file_get_contents(self::DASHBOARD_DIR . '/views/layout/sidebar.php');

        self::assertStringContainsString('aria-current="page"', $source);
        self::assertStringContainsString('$ariaCurrent = $active ? \' aria-current="page"\' : \'\'', $source);
        self::assertStringNotContainsString('aria-current="false"', $source);
    }

    public function testDashboardDialogsExposeTitleAndDescription(): void
    {
        $violations = [];
        foreach ($this->dashboardViewFiles() as $file) {
            $source = $this->stripPhpBlocks((string) file_get_contents($file));
            if (preg_match_all('/<div\b[^>]*\brole=["\']dialog["\'][^>]*>/i', $source, $matches, PREG_OFFSET_CAPTURE)) {
                foreach ($matches[0] as [$tag, $offset]) {
                    if (
                        !preg_match('/\baria-labelledby\s*=/i', $tag)
                        || !preg_match('/\baria-describedby\s*=/i', $tag)
                    ) {
                        $violations[] = $this->formatViolation($file, $source, $offset, $tag);
                    }
                }
            }
            if (preg_match_all('/<dialog\b[^>]*>/i', $source, $matches, PREG_OFFSET_CAPTURE)) {
                foreach ($matches[0] as [$tag, $offset]) {
                    if (
                        !preg_match('/\baria-labelledby\s*=/i', $tag)
                        || !preg_match('/\baria-describedby\s*=/i', $tag)
                    ) {
                        $violations[] = $this->formatViolation($file, $source, $offset, $tag);
                    }
                }
            }
        }

        self::assertSame([], $violations);
    }

    public function testDashboardSharedModalCreatesAccessibleNameAndDescription(): void
    {
        $source = (string) file_get_contents(self::DASHBOARD_DIR . '/assets/js/components.js');

        /* 2026-05-12 PureCSS 重写：模态切换到 HTML5 <dialog>，组件由 ensureDialog() 创建并设置
         * aria-labelledby / aria-describedby。具体属性名稍有调整（dlg / modal），契约保留语义。 */
        self::assertMatchesRegularExpression(
            "/setAttribute\\(\\s*['\"]aria-labelledby['\"]/",
            $source,
            '共享模态必须为 dialog 设置 aria-labelledby'
        );
        self::assertMatchesRegularExpression(
            "/setAttribute\\(\\s*['\"]aria-describedby['\"]/",
            $source,
            '共享模态必须为 dialog 设置 aria-describedby'
        );
        self::assertStringContainsString("id + 'Title'", $source);
        self::assertStringContainsString("id + 'Body'", $source);
    }

    public function testDashboardSharedModalRestoresFocusOnClose(): void
    {
        $source = (string) file_get_contents(self::DASHBOARD_DIR . '/assets/js/components.js');

        /* 2026-05-12 PureCSS 重写：从私有 focus trap 切换到原生 <dialog> + showModal()，
         * 浏览器自动处理 Tab 循环、Esc 关闭与 inert 背景；JS 仅需保证：
         *   1. 使用 dialog.showModal() / dialog.close()
         *   2. close 事件被监听，触发 cleanup（含可选 onCancel 回调） */
        self::assertStringContainsString("dlg.showModal()", $source,
            '共享模态必须调用 dialog.showModal()（浏览器原生 focus trap + Esc + inert 背景）');
        self::assertStringContainsString("addEventListener('close'", $source,
            '共享模态必须监听 close 事件以做 cleanup');
        self::assertStringContainsString('previousFocus = document.activeElement', $source,
            '共享模态必须记录打开前焦点');
        self::assertStringContainsString('previousFocus.focus()', $source,
            '共享模态关闭后必须恢复触发元素焦点');
        self::assertMatchesRegularExpression(
            "/(dlg|modal)\\.close\\(/",
            $source,
            '共享模态必须能通过 dialog.close() 关闭'
        );
    }

    public function testDashboardConfirmFormsAreHandledBySharedComponents(): void
    {
        $header = (string) file_get_contents(self::DASHBOARD_DIR . '/views/layout/header.php');
        $source = (string) file_get_contents(self::DASHBOARD_DIR . '/assets/js/components.js');

        self::assertStringContainsString('form[data-confirm]', $source);
        self::assertStringContainsString('bodyText', $source);
        self::assertStringContainsString('form.submit()', $source);
        self::assertStringContainsString('data-confirm="确认退出登录？"', $header);
        self::assertStringContainsString('data-confirm-title="退出登录"', $header);
        self::assertStringContainsString("form.getAttribute('data-confirm-title')", $source);
    }

    public function testDashboardDecorativeSvgIconsAreHiddenFromAssistiveTech(): void
    {
        $violations = [];
        foreach ($this->dashboardViewFiles() as $file) {
            $source = $this->stripPhpBlocks((string) file_get_contents($file));
            if (preg_match_all('/<svg\b[^>]*>/i', $source, $matches, PREG_OFFSET_CAPTURE)) {
                foreach ($matches[0] as [$tag, $offset]) {
                    if (!preg_match('/\baria-hidden\s*=\s*["\']true["\']/i', $tag)) {
                        $violations[] = $this->formatViolation($file, $source, $offset, $tag);
                    }
                }
            }
        }

        self::assertSame([], $violations);
    }

    public function testDashboardDynamicSvgIconsAreHiddenFromAssistiveTech(): void
    {
        $violations = [];
        foreach ($this->dashboardJsFiles() as $file) {
            $source = (string) file_get_contents($file);
            if (preg_match_all('/<svg\b[^>]*>/i', $source, $matches, PREG_OFFSET_CAPTURE)) {
                foreach ($matches[0] as [$tag, $offset]) {
                    if (!preg_match('/\baria-hidden\s*=\s*["\']true["\']/i', $tag)) {
                        $violations[] = $this->formatViolation($file, $source, $offset, $tag);
                    }
                }
            }
        }

        self::assertSame([], $violations);
    }

    public function testOrdersWarningVisibilityUsesClassToggleNotInlineStyle(): void
    {
        $js = (string) file_get_contents(self::DASHBOARD_DIR . '/assets/js/pages/orders.js');

        /* 2026-05-12 纯 WeUI 重写：admin.css 删除后 .is-hidden 私有 class 不复存在，
         * 改用 HTML5 `hidden` 属性切换（同样无 inline style，浏览器原生支持）。 */
        self::assertStringContainsString('conseq.hidden = !text', $js);
        self::assertStringNotContainsString('conseq.style.display', $js);
        self::assertStringNotContainsString("conseq.style.cssText", $js);
    }

    public function testCollectionListsAreKeyboardReachableAndNamed(): void
    {
        $orders = (string) file_get_contents(self::DASHBOARD_DIR . '/views/orders/index.php');
        $refund = (string) file_get_contents(self::DASHBOARD_DIR . '/views/refund/index.php');
        $systemJs = (string) file_get_contents(self::DASHBOARD_DIR . '/assets/js/pages/system.js');

        self::assertStringContainsString('class="admin-list" aria-label="订单列表"', $orders);
        self::assertStringContainsString('tabindex="-1"', $orders);
        self::assertStringContainsString('class="admin-list" aria-label="退款申请列表"', $refund);
        self::assertStringContainsString('tabindex="-1"', $refund);
        self::assertStringContainsString("list.className = 'admin-list'", $systemJs);
        self::assertStringContainsString("list.setAttribute('aria-label', ariaLabel)", $systemJs);
        self::assertStringContainsString("'资金补偿逐笔结果'", $systemJs);
        self::assertStringContainsString("'最近操作日志'", $systemJs);
        self::assertStringNotContainsString('admin-table-wrap', $orders . $refund . $systemJs);
    }

    public function testSystemDynamicRegionsExposeLoadingState(): void
    {
        $view = (string) file_get_contents(self::DASHBOARD_DIR . '/views/system/index.php');
        $js = (string) file_get_contents(self::DASHBOARD_DIR . '/assets/js/pages/system.js');

        self::assertStringContainsString('id="logContainer" role="region" aria-label="最近操作日志" aria-busy="false"', $view);
        self::assertStringContainsString("container.setAttribute('aria-busy', 'true')", $js);
        self::assertStringContainsString("container.setAttribute('aria-busy', 'false')", $js);
    }

    private function formatViolation(string $file, string $source, int $offset, string $tag): string
    {
        $relative = str_replace(APP_ROOT . '/', '', $file);
        $line = substr_count(substr($source, 0, $offset), "\n") + 1;

        return $relative . ':' . $line . ' ' . trim(preg_replace('/\s+/', ' ', $tag));
    }
}
