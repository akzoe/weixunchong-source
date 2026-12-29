<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class PosterInteractionContractTest extends TestCase
{
    private const ROOT = __DIR__ . '/../..';

    public function testPublicPosterOffersShareAndRecoverablePhotoStatesWithoutNestedMain(): void
    {
        $view = (string) file_get_contents(self::ROOT . '/views/pages/poster/page.php');
        $controller = (string) file_get_contents(self::ROOT . '/controllers/PosterController.php');

        self::assertStringContainsString('data-poster-share', $view);
        self::assertStringContainsString('id="posterShareStatus"', $view);
        self::assertStringContainsString('role="status"', $view);
        self::assertStringContainsString('aria-live="polite" aria-atomic="true"', $view);
        self::assertStringContainsString('data-photo-error', $view);
        self::assertStringContainsString('data-photo-retry', $view);
        self::assertStringContainsString('照片加载失败，请重试。', $view);
        self::assertStringContainsString('aria-hidden="true"', $view);
        self::assertStringContainsString(' inert', $view);
        self::assertStringNotContainsString('role="alert" hidden', $view);
        self::assertStringContainsString('暂无可用照片', $view);
        self::assertStringNotContainsString('<main class="flow-content"', $view, 'base layout 已提供主地标，页面不得嵌套 main');
        self::assertStringContainsString("'js/pages/poster-public.js'", $controller);
        self::assertStringContainsString("'js/pages/poster-photo-recovery.js'", $controller);
    }

    public function testPosterScriptsProvideShareFallbackAndRetryStateMachine(): void
    {
        $share = (string) file_get_contents(self::ROOT . '/assets/js/pages/poster-public.js');
        $photos = (string) file_get_contents(self::ROOT . '/assets/js/pages/poster-photo-recovery.js');

        self::assertStringContainsString('navigator.share', $share);
        self::assertStringContainsString('navigator.clipboard', $share);
        self::assertStringContainsString('data-poster-share', $share);
        self::assertStringContainsString("status.setAttribute('role', failed ? 'alert' : 'status')", $share);
        self::assertStringContainsString("button.setAttribute('aria-busy', pending ? 'true' : 'false')", $share);
        self::assertStringContainsString('image.decode', $photos);
        self::assertStringContainsString("addEventListener('error'", $photos);
        self::assertStringContainsString('data-photo-retry', $photos);
        self::assertStringContainsString('正在重新加载照片', $photos);
        self::assertStringContainsString("setAttribute('aria-hidden', show ? 'false' : 'true')", $photos);
        self::assertStringContainsString('error.inert = !show', $photos);
        self::assertStringContainsString("setAttribute('role', 'alert')", $photos);
        self::assertStringContainsString("removeAttribute('role')", $photos);
    }

    public function testShareClickLeavesIdleStatusAndCopiesWhenSystemShareIsMissing(): void
    {
        $node = trim((string) shell_exec('command -v node'));
        if ($node === '') {
            self::markTestSkipped('node is required to exercise poster-public.js');
        }

        $scriptPath = self::ROOT . '/assets/js/pages/poster-public.js';
        $runner = <<<'JS'
const fs = require('fs');
const vm = require('vm');
const path = process.env.POSTER_SHARE_JS;
const source = fs.readFileSync(path, 'utf8');
const idle = '无法分享时会复制链接。';
const shareUrl = 'http://127.0.0.1:8788/page/20260604000000abcdef01.html';

function flush() {
  return new Promise((resolve) => setImmediate(resolve));
}

function makeDom(nav, execCopy) {
  const listeners = {};
  const status = {
    textContent: idle,
    className: 'weui-msg__desc',
    classList: { toggle() {} },
    setAttribute(name, value) { this[name] = value; },
    getAttribute(name) { return this[name]; },
  };
  const button = {
    disabled: false,
    attributes: {
      'data-share-title': '急寻清城区走失狗狗 · 雪球',
      'data-share-url': shareUrl,
    },
    getAttribute(name) { return this.attributes[name] || null; },
    setAttribute(name, value) { this.attributes[name] = value; },
    addEventListener(type, fn) { listeners[type] = fn; },
  };
  const body = { children: [], appendChild(node) { this.children.push(node); }, removeChild() { this.children.pop(); } };
  const textarea = {
    value: '',
    className: '',
    select() {},
  };
  const document = {
    body,
    getElementById(id) { return id === 'posterShareStatus' ? status : null; },
    querySelector(sel) { return sel === '[data-poster-share]' ? button : null; },
    createElement(tag) { return tag === 'textarea' ? textarea : {}; },
    execCommand(cmd) { return cmd === 'copy' ? execCopy() : false; },
  };
  const context = {
    document,
    navigator: nav,
    window: { location: { href: 'http://127.0.0.1:8788/app/poster/page/x' } },
  };
  context.window.document = document;
  context.window.navigator = nav;
  vm.runInNewContext(source, context);
  return { status, button, listeners, textarea };
}

async function click(dom) {
  dom.listeners.click();
  await flush();
  await flush();
  await flush();
}

async function main() {
  const clipboardOk = {
    clipboard: { writeText() { return Promise.resolve(); } },
  };
  const noShare = makeDom(clipboardOk, () => false);
  await click(noShare);
  if (noShare.status.textContent === idle) throw new Error('clipboard success left idle status');
  if (noShare.status.textContent.indexOf('已复制') === -1) throw new Error('clipboard success did not copy: ' + noShare.status.textContent);
  if (noShare.button.disabled) throw new Error('button stayed disabled after clipboard copy');
  if (noShare.button.attributes['aria-busy'] === 'true') throw new Error('aria-busy stayed true after clipboard copy');

  const abortShare = makeDom({
    share() { return Promise.reject(Object.assign(new Error('cancel'), { name: 'AbortError' })); },
    clipboard: { writeText() { return Promise.resolve(); } },
  }, () => false);
  await click(abortShare);
  if (abortShare.status.textContent.indexOf('已取消') === -1) throw new Error('abort did not announce cancel: ' + abortShare.status.textContent);
  if (abortShare.status.textContent.indexOf('已复制') !== -1) throw new Error('abort announced copy');

  const failedShare = makeDom({
    share() { return Promise.reject(new Error('share failed')); },
    clipboard: { writeText() { return Promise.resolve(); } },
  }, () => false);
  await click(failedShare);
  if (failedShare.status.textContent === idle) throw new Error('failed share left idle status');
  if (failedShare.status.textContent.indexOf('已复制') === -1) throw new Error('failed share did not copy: ' + failedShare.status.textContent);

  const legacyCopy = makeDom({}, () => true);
  await click(legacyCopy);
  if (legacyCopy.status.textContent === idle) throw new Error('execCommand path left idle status');
  if (legacyCopy.status.textContent.indexOf('已复制') === -1) throw new Error('execCommand path did not copy: ' + legacyCopy.status.textContent);
  if (legacyCopy.textarea.value !== shareUrl) throw new Error('execCommand copied the wrong text: ' + legacyCopy.textarea.value);

  const copyFailed = makeDom({}, () => false);
  await click(copyFailed);
  if (copyFailed.status.textContent === idle) throw new Error('copy failure left idle status');
  if (copyFailed.status.textContent.indexOf('长按下方链接') === -1) throw new Error('copy failure missed long-press hint: ' + copyFailed.status.textContent);
  if (copyFailed.status.role !== 'alert') throw new Error('copy failure missed warning role: ' + copyFailed.status.role);
}

main().catch((error) => {
  console.error(error.message || error);
  process.exit(1);
});
JS;

        $process = proc_open(
            [$node, '-'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            self::ROOT,
            ['POSTER_SHARE_JS' => $scriptPath]
        );
        self::assertIsResource($process);
        fwrite($pipes[0], $runner);
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);
        self::assertSame(0, $code, trim($stderr . "\n" . $stdout));
    }

    public function testFormalPublicPagePromotesTheSelectedClueTimelineWithoutLosingPublicActions(): void
    {
        $view = (string) file_get_contents(self::ROOT . '/views/pages/poster/page.php');

        self::assertStringContainsString("和走失地点。<?php if (\$contactPhone !== ''): ?>确认后，请拨打下方电话联系主人。", $view);
        self::assertStringContainsString('aria-labelledby="poster-timeline-title"', $view);
        self::assertStringContainsString('id="poster-timeline-title">走失时间线</h2>', $view);
        self::assertStringContainsString('class="weui-media-box weui-media-box_text"', $view);
        self::assertStringContainsString('最后出现在 <?= View::e($lostPlaceText) ?>', $view);
        self::assertStringContainsString('>明显特征</h3>', $view);
        self::assertStringContainsString('href="tel:<?= View::e($contactPhone) ?>"', $view);
        self::assertStringContainsString('data-poster-share', $view);
        self::assertStringContainsString('track.php?page=poster-page', $view);
        self::assertStringNotContainsString('PROTO', $view);

        $photo = strpos($view, 'data-photo-frame');
        $cluePriority = strpos($view, '请先核对');
        $call = strpos($view, 'class="poster-cta"');
        $timeline = strpos($view, 'aria-labelledby="poster-timeline-title"');
        self::assertIsInt($photo);
        self::assertIsInt($cluePriority);
        self::assertIsInt($call);
        self::assertIsInt($timeline);
        self::assertLessThan($cluePriority, $photo, '照片须先于线索提示');
        self::assertLessThan($call, $cluePriority, '线索提示须直接引向电话主任务');
        self::assertLessThan($timeline, $call, '联系主任务须先于支持性时间线');
    }

    public function testFormalPhonePosterPromotesTheSelectedPhotoContactClueOrder(): void
    {
        $view = (string) file_get_contents(self::ROOT . '/views/pages/poster/phone.php');

        self::assertStringContainsString('aria-label="<?= View::e($shareTitle) ?>"', $view);
        self::assertStringContainsString('最后出现：<?= View::e($lostPlaceText) ?>', $view);
        self::assertStringContainsString('role="status" aria-label="已走失 <?= (int)$lostDays ?> 天"', $view);
        self::assertStringContainsString('>线索核对</h2>', $view);
        self::assertStringContainsString('href="tel:<?= View::e($contactPhone) ?>"', $view);
        self::assertStringContainsString('data-photo-error', $view);
        self::assertStringContainsString(' inert', $view);
        self::assertStringNotContainsString('role="alert" hidden', $view);
        self::assertStringContainsString('class="ph-gallery ph-gallery--cols"', $view);
        self::assertStringContainsString('poster-photo-recovery.js', $view);
        self::assertStringContainsString('track.php?page=poster-phone', $view);
        self::assertStringNotContainsString('data-prototype-variant', $view);

        $photo = strpos($view, '<div class="ph-photo">');
        $identity = strpos($view, '<header class="ph-head">');
        $call = strpos($view, 'class="ph-cta"');
        $clues = strpos($view, 'class="ph-info"');
        $message = strpos($view, 'class="ph-letter"');
        self::assertIsInt($photo);
        self::assertIsInt($identity);
        self::assertIsInt($call);
        self::assertIsInt($clues);
        self::assertIsInt($message);
        self::assertLessThan($identity, $photo, '宠物照片须先于身份和地点');
        self::assertLessThan($call, $identity, '身份和地点须引向电话主任务');
        self::assertLessThan($clues, $call, '电话主任务须先于线索核对');
        self::assertLessThan($message, $clues, '线索核对须先于主人留言');
    }
}
